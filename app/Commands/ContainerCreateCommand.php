<?php

declare(strict_types=1);

namespace App\Commands;

use App\Client\KeyringCheck;
use App\Client\OwnRecords;
use App\Containers\ContainerPaths;
use App\Containers\Keypairs;
use App\Crypto\CryptoService;
use App\Data\KeyringConfig;
use App\Exceptions\HardwareKeyUnavailable;
use App\Exceptions\InvalidCredentials;
use App\Exceptions\KeyringUnavailable;
use App\Keyring\Keyring;
use App\Keyring\KeyringStore;
use App\Unlock\UnlockCredentials;
use App\Unlock\UnlockService;
use InvalidArgumentException;

/**
 * project:create and space:create. A keyring or plain container is made by the service; one with its own password
 * gets its records made here, so the password never leaves this process.
 */
abstract class ContainerCreateCommand extends ToolCommand
{
    abstract protected function kind(): string;

    /**
     * @return array<string, string> more container.create parameters of this kind
     */
    protected function extraParams(): array
    {
        return [];
    }

    public function handle(): int
    {
        $protection = (string) $this->option('protection');
        if (! in_array($protection, ['keyring', 'own', 'none'], true)) {
            $this->sayError('--protection is keyring, own or none.');

            return self::FAILURE;
        }
        $params = ['name' => (string) $this->argument('name'), 'kind' => $this->kind(), 'protection' => $protection];
        $params += $this->extraParams();
        $recovery = null;
        if ($protection === 'own') {
            $password = $this->askNewPassword('Its own password (at least 8 characters)');
            if ($password === null) {
                return self::FAILURE;
            }
            try {
                $records = OwnRecords::make($password);
            } catch (InvalidArgumentException $problem) {
                $this->sayError($problem->getMessage());

                return self::FAILURE;
            } finally {
                sodium_memzero($password);
            }
            $params += ['encryption' => $records['encryption'], 'keypair' => $records['keypair']];
            $recovery = $records['recovery_key'];
        }

        if ($protection === 'keyring' && ! $this->keyringChecked()) {
            return self::FAILURE;
        }
        $result = $this->callService('container.create', $params);
        if ($result === null) {
            return self::FAILURE;
        }
        $this->info("Made {$this->kind()} {$result['container']['slug']}.");
        if ($result['linked'] !== []) {
            $this->line('Linked (read): '.implode(', ', $result['linked']).'.');
        }
        if ($result['missing'] !== []) {
            $this->warn('The template links spaces that do not exist: '.implode(', ', $result['missing']).'.');
        }
        if ($recovery !== null) {
            $this->line('Its recovery key, shown once. Write it down:');
            $this->line("  {$recovery}");
        }

        return self::SUCCESS;
    }

    /**
     * The service seals a new keyring container only to a keyring public key checked this run. When none is, the
     * keyring is unlocked here (the password stays in this process) and the check is reported.
     */
    private function keyringChecked(): bool
    {
        $service = $this->caller();
        $current = $service->call('keyring.get');
        if (! is_array($current['keyring'])) {
            $this->sayError('There is no keyring yet. Create one with `securenotes keyring:create`.');

            return false;
        }
        $config = KeyringConfig::fromArray($current['keyring']);
        if (($service->call('status')['keyring']['checked'] ?? false) === true) {
            return true;
        }
        $typed = (string) $this->secret('Keyring password or recovery key (to check the keyring before a new key is sealed to it; empty for a security key)');
        $store = KeyringStore::inMemory(resolve(ContainerPaths::class), $config);
        try {
            (new Keyring($store, resolve(UnlockService::class), resolve(Keypairs::class), resolve(CryptoService::class)))
                ->verify($typed === '' ? UnlockCredentials::hardware() : UnlockCredentials::typed($typed));
        } catch (InvalidCredentials) {
            $this->sayError('That did not open the keyring.');

            return false;
        } catch (KeyringUnavailable|HardwareKeyUnavailable $problem) {
            $this->sayError($problem->getMessage());

            return false;
        } finally {
            if ($typed !== '') {
                sodium_memzero($typed);
            }
        }

        return KeyringCheck::report($service, $config);
    }
}
