<?php

declare(strict_types=1);

namespace App\SecureNotes\Tui\Dashboard;

use App\SecureNotes\Data\KeyringConfig;
use App\SecureNotes\Tui\ScreenData;
use Throwable;

/**
 * What the dashboard shows, through the service: the keyring (whether there is one, its policy), the projects and
 * spaces with their links and whether each is unlocked and open in a TUI, and the templates. It holds no keys.
 */
final class DashboardData extends ScreenData
{
    /** @var array<string, mixed>|null keyring.get's keyring */
    public ?array $keyring = null;

    public string $policy = '';

    /** @var list<array<string, mixed>> container.list */
    public array $containers = [];

    /** @var list<array<string, mixed>> template.list */
    public array $templates = [];

    /** @var array<string, mixed> access.list: requests and tokens */
    public array $access = [];

    /** Whether there is a keyring.json that is not a keyring. */
    public bool $keyringDamaged = false;

    /**
     * How often everything is read again (as mdvrc's): a viewer that opens or closes sends no event, and ages and
     * access tokens run on by themselves.
     */
    private const float REFRESH_SECONDS = 2.0;

    private float $loadedAt = 0.0;

    public function tick(): bool
    {
        if (microtime(true) - $this->loadedAt >= self::REFRESH_SECONDS) {
            $this->reload();
        }

        return parent::tick();
    }

    protected function load(): void
    {
        $this->loadedAt = microtime(true);
        $keyring = $this->backend->call('keyring.get');
        $this->keyringDamaged = $keyring['hash'] !== null && ! $this->isKeyring($keyring['keyring']);
        $this->keyring = $this->keyringDamaged ? null : $keyring['keyring'];
        // The service cannot give the status of a damaged keyring.
        $this->policy = $this->keyring === null ? '' : (string) ($this->backend->call('status')['keyring']['policy'] ?? '');
        $this->containers = $this->backend->call('container.list')['containers'];
        $this->templates = $this->backend->call('template.list')['templates'];
        $this->access = $this->backend->call('access.list');
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function projects(): array
    {
        return array_values(array_filter($this->containers, fn (array $container): bool => $container['kind'] === 'project'));
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function spaces(): array
    {
        return array_values(array_filter($this->containers, fn (array $container): bool => $container['kind'] === 'space'));
    }

    /**
     * Every project and space, the last changed first.
     *
     * @return list<array<string, mixed>>
     */
    public function recent(): array
    {
        $all = $this->containers;
        usort($all, fn (array $a, array $b): int => (string) $b['changed_at'] <=> (string) $a['changed_at']);

        return $all;
    }

    /**
     * @param  array<string, mixed>|null  $keyring
     */
    private function isKeyring(?array $keyring): bool
    {
        try {
            return $keyring !== null && KeyringConfig::fromArray($keyring)->encryption->unlock !== [];
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * The other side of a container's links by name: a project's spaces, or a space's projects.
     *
     * @param  array<string, mixed>  $container
     * @return list<string> such as "Team (write)"
     */
    public function linked(array $container): array
    {
        $other = $container['kind'] === 'space' ? 'project' : 'space';
        $names = array_column($other === 'project' ? $this->projects() : $this->spaces(), 'name', 'slug');

        return array_values(array_map(
            fn (array $link): string => ($names[$link[$other]] ?? $link[$other])." ({$link['mode']})",
            $container[$other === 'project' ? 'links' : 'linked'] ?? [],
        ));
    }
}
