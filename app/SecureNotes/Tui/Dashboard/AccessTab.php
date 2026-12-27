<?php

declare(strict_types=1);

namespace App\SecureNotes\Tui\Dashboard;

use App\SecureNotes\Containers\ContainerKeys;
use App\SecureNotes\Containers\ContainerPaths;
use App\SecureNotes\Containers\Keypairs;
use App\SecureNotes\Crypto\CryptoService;
use App\SecureNotes\Crypto\Keyring\Keyring;
use App\SecureNotes\Crypto\Keyring\KeyringStore;
use App\SecureNotes\Crypto\Keyring\UnlockedKeyring;
use App\SecureNotes\Crypto\Unlock\UnlockCredentials;
use App\SecureNotes\Crypto\Unlock\UnlockService;
use App\SecureNotes\Data\ContainerConfig;
use App\SecureNotes\Data\KeyringConfig;
use App\SecureNotes\Enums\Protection;
use App\SecureNotes\Exceptions\HardwareKeyUnavailable;
use App\SecureNotes\Exceptions\InvalidCredentials;
use App\SecureNotes\Exceptions\KeyringUnavailable;
use App\SecureNotes\Tui\ListTab;
use TheVosCache\McpSuite\Tui\Form;

/**
 * Access requests from AIs and the tokens given (decision 9). Approve only the code your own AI showed in the chat:
 * a approves (the keyring's credentials, and a project's own password when it has one, are used here to seal the
 * master keys to the request's key; nothing is kept), d denies, r revokes a token.
 */
final class AccessTab extends ListTab
{
    public function __construct(private readonly DashboardData $dashboard)
    {
        parent::__construct($dashboard);
    }

    public function title(): string
    {
        $waiting = count($this->dashboard->access['requests'] ?? []);

        return 'Access'.($waiting === 0 ? '' : " ({$waiting})");
    }

    protected function listTitle(): string
    {
        return 'Requests and tokens';
    }

    protected function detailTitle(): string
    {
        return ($this->current()['type'] ?? '') === 'request' ? 'Request' : 'Token';
    }

    protected function empty(): string
    {
        return 'No requests or tokens. An AI asks only when you tell it to.';
    }

    protected function items(): array
    {
        return array_map(fn (array $item): string => $item['type'] === 'request'
            ? "request  {$item['code']}  {$item['project']}  {$item['duration']}"
            : "token    {$item['project']}  until {$item['expires_at']}", $this->entries());
    }

    protected function itemKeys(): array
    {
        return array_map(fn (array $item): string => "{$item['type']}:{$item['id']}", $this->entries());
    }

    protected function detail(): string
    {
        $item = $this->current();
        if ($item['type'] === 'request') {
            return implode("\n", [
                "Code       {$item['code']}   (approve only the code your AI showed you)",
                "Client     {$item['client']}   (as it reported itself)",
                "Project    {$item['project']}",
                "Duration   {$item['duration_label']}",
                "Reason     {$item['reason']}",
                "Asked at   {$item['requested_at']}",
            ]);
        }

        return implode("\n", ["Client     {$item['client']}", "Project    {$item['project']}", "Until      {$item['expires_at']}", 'r revokes it.']);
    }

    protected function keys(): string
    {
        return '↑↓ choose · a approve a request · d deny · r revoke a token · Tab next tab';
    }

    protected function key(string $char): void
    {
        $item = $this->current();
        if ($item === []) {
            return;
        }
        match (true) {
            $char === 'a' && $item['type'] === 'request' => $this->openForm(
                (new Form("Approve {$item['code']}", 'The keyring password (or recovery key; empty: a security key), and the project\'s own password only if it has one.'))
                    ->secret('keyring', 'Keyring')
                    ->secret('own', 'Own password'),
                fn (Form $form): bool => $this->approve($item, $form),
            ),
            $char === 'd' && $item['type'] === 'request' => $this->ask('Deny', "Deny {$item['code']}, the access to {$item['project']}?", 'Deny', function () use ($item): void {
                $this->dashboard->act('access.deny', ['id' => $item['id']], "Denied {$item['code']}.");
            }),
            $char === 'r' && $item['type'] === 'token' => $this->ask('Revoke', "Revoke the access to {$item['project']}?", 'Revoke', function () use ($item): void {
                $this->dashboard->act('access.revoke', ['id' => $item['id']], 'Revoked.');
            }),
            default => null,
        };
    }

    /**
     * Seal the project's master key (and each linked keyring space's) to the request's public key, here; send the
     * seals; wipe the keyring and the keys.
     *
     * @param  array<string, mixed>  $item
     */
    private function approve(array $item, Form $form): bool
    {
        [$typed, $own] = [$form->value('keyring'), $form->value('own')];
        $form->clearSecrets();
        $public = base64_decode((string) ($item['public_key'] ?? ''), true);
        $project = ContainerConfig::fromArray($item['project_config']);
        $targets = [$project, ...array_map(ContainerConfig::fromArray(...), $item['spaces'] ?? [])];
        $keyring = null;
        $crypto = resolve(CryptoService::class);
        $seals = [];
        try {
            if ($public === false || $public === '') {
                $this->dashboard->message->set('The request has no key.', true);

                return false;
            }
            $needsKeyring = array_filter($targets, fn (ContainerConfig $target): bool => $target->protection === Protection::Keyring) !== [];
            if ($needsKeyring && is_array($this->dashboard->keyring)) {
                $store = KeyringStore::inMemory(resolve(ContainerPaths::class), KeyringConfig::fromArray($this->dashboard->keyring));
                $keyring = (new Keyring($store, resolve(UnlockService::class), resolve(Keypairs::class), $crypto))->unlock($typed === '' ? UnlockCredentials::hardware() : UnlockCredentials::typed($typed));
            }
            foreach ($targets as $target) {
                $key = $this->masterKey($target, $keyring, $target === $project && $own !== '' ? UnlockCredentials::typed($own) : null);
                if ($key !== null) {
                    $seals[$target->id] = base64_encode($crypto->seal($key, $public));
                    $crypto->wipe($key);
                }
            }
        } catch (InvalidCredentials) {
            $this->dashboard->message->set('That password did not open it.', true);

            return false;
        } catch (KeyringUnavailable|HardwareKeyUnavailable $problem) {
            $this->dashboard->message->set($problem->getMessage(), true);

            return false;
        } finally {
            $keyring?->wipe();
            if ($typed !== '') {
                sodium_memzero($typed);
            }
            if ($own !== '') {
                sodium_memzero($own);
            }
        }

        return $this->change('access.approve', ['id' => $item['id'], 'seals' => $seals], "Approved {$item['code']}.");
    }

    private function masterKey(ContainerConfig $config, ?UnlockedKeyring $keyring, ?UnlockCredentials $own): ?string
    {
        return match ($config->protection) {
            Protection::None => null,
            Protection::Keyring => $keyring === null ? null : resolve(ContainerKeys::class)->masterKey($config, $keyring),
            // A linked space with its own password is left out (its notes stay closed to the token).
            Protection::Own => $own === null ? null : resolve(ContainerKeys::class)->masterKey($config, null, $own),
        };
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function entries(): array
    {
        return array_values([
            ...array_map(fn (array $request): array => [...$request, 'type' => 'request'], $this->dashboard->access['requests'] ?? []),
            ...array_map(fn (array $token): array => [...$token, 'type' => 'token'], $this->dashboard->access['tokens'] ?? []),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function current(): array
    {
        return $this->entries()[$this->selected] ?? [];
    }
}
