<?php

declare(strict_types=1);

namespace App\SecureNotes\Tui\Dashboard;

use App\SecureNotes\Client\OwnRecords;
use App\SecureNotes\Tui\Launch\Launcher;
use App\SecureNotes\Tui\ListTab;
use Closure;
use InvalidArgumentException;
use PhpTui\Term\KeyCode;
use RuntimeException;
use TheVosCache\McpSuite\Tui\Form;

/**
 * The projects and spaces: whether each is locked and open in a TUI, its protection and links. n new, r rename,
 * l link a space to a project, u unlink, w toggle read/write, d delete (asks, then the name typed), o or Enter opens
 * its TUI.
 */
final class ContainersTab extends ListTab
{
    /**
     * @param  Closure(Closure, ?string): mixed  $suspend  runs work on the normal terminal (opening a TUI here)
     */
    public function __construct(private readonly DashboardData $dashboard, private readonly Launcher $launcher, private readonly Closure $suspend)
    {
        parent::__construct($dashboard);
    }

    public function title(): string
    {
        return 'Projects and spaces';
    }

    protected function listTitle(): string
    {
        return 'Projects and spaces';
    }

    protected function detailTitle(): string
    {
        return (string) ($this->current()['name'] ?? '');
    }

    protected function empty(): string
    {
        return 'No projects or spaces yet: n makes one.';
    }

    protected function items(): array
    {
        return array_map(fn (array $c): string => sprintf(
            '%-7s %-24s %s%s',
            $c['kind'],
            $c['slug'],
            $c['protection'] === 'none' ? 'no password' : ($c['locked'] ? 'locked' : 'unlocked'),
            $c['tui'] ? '  ● open' : '',
        ), $this->dashboard->containers);
    }

    protected function detail(): string
    {
        $c = $this->current();
        $lines = [
            "Name        {$c['name']}",
            'Protection  '.match ($c['protection']) {
                'keyring' => 'the keyring',
                'own' => 'its own password',
                default => 'none (plain files)',
            },
            'State       '.($c['protection'] === 'none' ? 'no password' : ($c['locked'] ? 'locked' : 'unlocked')).($c['tui'] ? ', open in a TUI' : ''),
        ];
        $links = $c['kind'] === 'space' ? ($c['links'] ?? []) : ($c['linked'] ?? []);
        $lines[] = '';
        $lines[] = $c['kind'] === 'space' ? 'Linked projects' : 'Linked spaces';
        foreach ($links === [] ? [['none' => true]] : $links as $link) {
            $lines[] = isset($link['none']) ? '  none' : '  '.($link['project'] ?? $link['space']).' ('.$link['mode'].')';
        }

        return implode("\n", $lines);
    }

    protected function keys(): string
    {
        return '↑↓ choose · o/Enter open its TUI · n new · r rename · l link · u unlink · w read/write · d delete (asks) · Tab next tab';
    }

    protected function codedKey(KeyCode $code): void
    {
        if ($code === KeyCode::Enter) {
            $this->key('o');
        }
    }

    protected function key(string $char): void
    {
        $c = $this->current();
        match ($char) {
            'o' => $c === [] ? null : $this->open($c),
            'n' => $this->openForm(
                (new Form('New project or space', 'Its own password only for "own". A recovery key is shown once.'))
                    ->choice('kind', 'Kind', ['project' => 'project', 'space' => 'space'])
                    ->text('name', 'Name')
                    ->choice('protection', 'Protection', ['keyring' => 'the keyring', 'own' => 'its own password', 'none' => 'none'])
                    ->secret('password', 'Own password')
                    ->text('template', 'Template (projects)'),
                fn (Form $form): bool => $this->create($form),
            ),
            'r' => $c === [] ? null : $this->openForm(
                (new Form("Rename {$c['name']}", 'Only the name changes; the slug stays.'))->text('name', 'Name', (string) $c['name']),
                fn (Form $form): bool => $this->change('container.rename', ['kind' => $c['kind'], 'slug' => $c['slug'], 'name' => trim($form->value('name'))], 'Renamed it.'),
            ),
            'l' => $this->openForm(
                (new Form('Link a space to a project', 'Read only by default.'))
                    ->text('project', 'Project slug', ($c['kind'] ?? '') === 'project' ? (string) $c['slug'] : '')
                    ->text('space', 'Space slug', ($c['kind'] ?? '') === 'space' ? (string) $c['slug'] : '')
                    ->choice('mode', 'Mode', ['read' => 'read only', 'write' => 'read and write']),
                fn (Form $form): bool => $this->change('container.link', ['project' => trim($form->value('project')), 'space' => trim($form->value('space')), 'mode' => $form->value('mode')], 'Linked.'),
            ),
            'u', 'w' => $this->linkChange($char, $c),
            'd' => $c === [] ? null : $this->ask('Delete', "Delete {$c['kind']} {$c['name']} and all its notes? This cannot be undone.", 'Delete', function () use ($c): void {
                $this->openForm(
                    (new Form("Type '{$c['name']}' to delete it", 'Its notes are gone for good.'))->text('confirm', 'Name'),
                    fn (Form $form): bool => $this->change('container.delete', ['kind' => $c['kind'], 'slug' => $c['slug'], 'confirm' => $form->value('confirm')], "Deleted {$c['name']}."),
                );
            }),
            default => null,
        };
    }

    /**
     * @param  array<string, mixed>  $c
     */
    private function open(array $c): void
    {
        try {
            $this->dashboard->message->set($this->launcher->open($c, $this->suspend));
        } catch (RuntimeException $problem) {
            $this->dashboard->message->set($problem->getMessage(), true);
        }
        $this->dashboard->reload();
    }

    private function create(Form $form): bool
    {
        $params = ['name' => trim($form->value('name')), 'kind' => $form->value('kind'), 'protection' => $form->value('protection')];
        $template = trim($form->value('template'));
        if ($template !== '' && $params['kind'] === 'project') {
            $params['template'] = $template;
        }
        $recovery = null;
        if ($params['protection'] === 'own') {
            $password = $form->value('password');
            $form->clearSecrets();
            try {
                $records = OwnRecords::make($password);
            } catch (InvalidArgumentException $problem) {
                $this->dashboard->message->set($problem->getMessage(), true);

                return false;
            } finally {
                sodium_memzero($password);
            }
            $params += ['encryption' => $records['encryption'], 'keypair' => $records['keypair']];
            $recovery = $records['recovery_key'];
        }
        $form->clearSecrets();
        if (! $this->change('container.create', $params, "Made {$params['kind']} {$params['name']}.")) {
            return false;
        }
        if ($recovery !== null) {
            $this->ask('Recovery key', "Write this recovery key down now; it is shown only once:\n\n{$recovery}", 'Done', fn () => null);
        }

        return true;
    }

    /**
     * @param  array<string, mixed>  $c
     */
    private function linkChange(string $char, array $c): void
    {
        if ($c === []) {
            return;
        }
        $links = $c['kind'] === 'space'
            ? array_map(fn (array $l): array => ['project' => $l['project'], 'space' => $c['slug'], 'mode' => $l['mode']], $c['links'] ?? [])
            : array_map(fn (array $l): array => ['project' => $c['slug'], 'space' => $l['space'], 'mode' => $l['mode']], $c['linked'] ?? []);
        if ($links === []) {
            $this->dashboard->message->set('It has no links.', true);

            return;
        }
        $this->openForm(
            (new Form($char === 'u' ? 'Remove a link' : 'Switch a link between read and write', 'Pick the link.'))
                ->choice('link', 'Link', array_combine(
                    array_map(fn (array $l): string => "{$l['project']}|{$l['space']}", $links),
                    array_map(fn (array $l): string => "{$l['project']} ↔ {$l['space']} ({$l['mode']})", $links),
                )),
            function (Form $form) use ($char, $links): bool {
                [$project, $space] = explode('|', $form->value('link'), 2);
                if ($char === 'u') {
                    return $this->change('container.unlink', ['project' => $project, 'space' => $space], "Unlinked {$space} from {$project}.");
                }
                $mode = collect($links)->first(fn (array $l): bool => $l['project'] === $project && $l['space'] === $space)['mode'] ?? 'read';

                return $this->change('container.link.mode', ['project' => $project, 'space' => $space, 'mode' => $mode === 'read' ? 'write' : 'read'], 'Changed the link.');
            },
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function current(): array
    {
        return $this->dashboard->containers[$this->selected] ?? [];
    }
}
