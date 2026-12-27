<?php

declare(strict_types=1);

namespace App\SecureNotes\Tui\Dashboard;

use App\SecureNotes\Client\OwnRecords;
use App\SecureNotes\Containers\ContainerStore;
use App\SecureNotes\Enums\ContainerKind;
use App\SecureNotes\Tui\Format;
use App\SecureNotes\Tui\Launch\Launcher;
use App\SecureNotes\Tui\ListTab;
use Closure;
use Illuminate\Support\Str;
use InvalidArgumentException;
use PhpTui\Term\KeyCode;
use PhpTui\Tui\Extension\Core\Widget\GridWidget;
use PhpTui\Tui\Layout\Constraint;
use PhpTui\Tui\Text\Line;
use PhpTui\Tui\Text\Span;
use PhpTui\Tui\Widget\Direction;
use PhpTui\Tui\Widget\Widget;
use TheVosCache\McpSuite\Tui\Form;
use TheVosCache\McpSuite\Tui\Theme;

/**
 * The projects, or the spaces: a list (● is open in a viewer) and the details of the selected one. n new, r rename,
 * l link a space to a project, u unlink, w toggle read/write, d delete (asks, then the name typed), o or Enter opens
 * its viewer.
 */
final class ContainersTab extends ListTab
{
    use OpensViewers;

    /**
     * @param  Closure(Closure, ?string): mixed  $suspend  runs work on the normal terminal (a viewer opened here)
     */
    public function __construct(private readonly DashboardData $dashboard, private readonly ContainerKind $kind, private readonly Launcher $launcher, private readonly Closure $suspend)
    {
        parent::__construct($dashboard);
    }

    public function title(): string
    {
        return $this->kind === ContainerKind::Space ? 'Spaces' : 'Projects';
    }

    protected function listTitle(): string
    {
        return $this->title().' ('.Format::OPEN.' open in a viewer)';
    }

    protected function detailTitle(): string
    {
        return 'Details';
    }

    protected function empty(): string
    {
        return "None yet. Press n to create a {$this->kind->value}.";
    }

    protected function items(): array
    {
        return array_map(fn (array $container): Line => Line::fromSpans(
            Span::styled(($container['tui'] ? Format::OPEN : ' ').' ', Theme::notice()),
            Span::fromString(Format::column($container['name'], 28).' '),
            Span::fromString(Format::column(Format::protection($container['protection']), 13)),
            Span::fromString(Format::column(Format::count($container['items'], 'item'), 11)),
            Span::fromString(Format::ago($container['changed_at'])),
        ), $this->containers());
    }

    protected function itemKeys(): array
    {
        return array_map(fn (array $container): string => "slug:{$container['slug']}", $this->containers());
    }

    protected function detail(): string
    {
        $c = $this->current();
        if ($c === null) {
            return '';
        }
        $linked = $this->dashboard->linked($c);

        return implode("\n", [
            "{$c['name']} ({$c['slug']})",
            'Protection: '.Format::protection($c['protection']).($c['protection'] === 'none' ? '' : ($c['locked'] ? ', locked now' : ', unlocked now')),
            'Items: '.$c['items'].', last change '.Format::ago($c['changed_at']),
            $c['tui'] ? 'Open in a viewer now.' : 'Not open in a viewer.',
            // Last: many links may not fit.
            ($this->kind === ContainerKind::Space ? 'Projects: ' : 'Spaces: ').($linked === [] ? 'none' : implode(', ', $linked)),
        ]);
    }

    /** The details under the list, as in mdvrc: a row needs the width. */
    protected function arrange(Widget $list, Widget $detail): Widget
    {
        return GridWidget::default()
            ->direction(Direction::Vertical)
            ->constraints(Constraint::min(5), Constraint::length(9))
            ->widgets($list, $detail);
    }

    protected function keys(): string
    {
        return $this->containers() === []
            ? 'n creates one.'
            : 'Up and Down select. o or Enter opens it in a viewer, n new, r rename, l link, u unlink, w read/write, d delete.';
    }

    protected function codedKey(KeyCode $code): void
    {
        if ($code === KeyCode::Enter) {
            $this->openViewer($this->current());
        }
    }

    protected function key(string $char): void
    {
        $c = $this->current();
        match ($char) {
            'o' => $this->openViewer($c),
            'n' => $this->openForm(
                $this->createForm(),
                fn (Form $form): bool => $this->create($form),
            ),
            'r' => $c === null ? null : $this->openForm(
                (new Form("Rename {$c['name']}", 'Only the name changes; the slug stays.'))->text('name', 'Name', (string) $c['name']),
                fn (Form $form): bool => $this->change('container.rename', ['kind' => $c['kind'], 'slug' => $c['slug'], 'name' => trim($form->value('name'))], 'Renamed it.'),
            ),
            'l' => $this->link($c),
            'u', 'w' => $this->linkChange($char, $c),
            'd' => $c === null ? null : $this->ask('Delete', "Delete {$c['kind']} {$c['name']} and all its notes? This cannot be undone.", 'Delete', function () use ($c): void {
                $this->openForm(
                    (new Form("Type '{$c['name']}' to delete it", 'Its notes are gone for good.'))->text('confirm', 'Name'),
                    fn (Form $form): bool => $this->change('container.delete', ['kind' => $c['kind'], 'slug' => $c['slug'], 'confirm' => $form->value('confirm')], "Deleted {$c['name']}."),
                );
            }),
            default => null,
        };
    }

    /**
     * Links the selected project or space to one of the other kind, by its slug; the form names the ones there are.
     *
     * @param  array<string, mixed>|null  $c
     */
    private function link(?array $c): void
    {
        $other = $this->kind === ContainerKind::Space ? 'project' : 'space';
        $slugs = array_column($other === 'project' ? $this->dashboard->projects() : $this->dashboard->spaces(), 'slug');
        if ($c === null || $slugs === []) {
            $this->dashboard->message->set('A link needs a project and a space: make the '.($c === null ? $this->kind->value : $other).' first.', true);

            return;
        }
        $this->openForm(
            (new Form(
                $other === 'space' ? "Link a space to {$c['name']} ({$c['slug']})" : "Link {$c['name']} ({$c['slug']}) to a project",
                "Read only by default. Every {$other}: ".implode(', ', $slugs).'.',
            ))
                ->text('other', ucfirst($other).' slug', count($slugs) === 1 ? $slugs[0] : '')
                ->choice('mode', 'Mode', ['read' => 'read only', 'write' => 'read and write']),
            fn (Form $form): bool => $this->change('container.link', [
                $this->kind->value => $c['slug'],
                $other => trim($form->value('other')),
                'mode' => $form->value('mode'),
            ], 'Linked.'),
        );
    }

    private function createForm(): Form
    {
        $form = (new Form("New {$this->kind->value}", 'Its own password only for "own". A recovery key is shown once.'))
            ->text('name', 'Name')
            ->choice('protection', 'Protection', ['keyring' => 'the keyring', 'own' => 'its own password', 'none' => 'none'])
            ->secret('password', 'Own password');

        return $this->kind === ContainerKind::Project ? $form->text('template', 'Template') : $form;
    }

    private function create(Form $form): bool
    {
        $params = ['name' => trim($form->value('name')), 'kind' => $this->kind->value, 'protection' => $form->value('protection')];
        $template = $form->has('template') ? trim($form->value('template')) : '';
        if ($template !== '') {
            $params['template'] = $template;
        }
        $make = fn (): bool => $this->change('container.create', $params, "Made {$params['kind']} {$params['name']}.");
        if ($params['protection'] !== 'own') {
            $form->clearSecrets();

            return $make();
        }
        // Before the recovery key is made and written down: the service would refuse it only after that.
        $refused = match (true) {
            Str::slug($params['name']) === '' => 'The name must contain letters or numbers.',
            mb_strlen($params['name']) > ContainerStore::MAX_NAME_LENGTH => 'The name must not exceed '.ContainerStore::MAX_NAME_LENGTH.' characters.',
            $template !== '' && ! in_array($template, array_column($this->dashboard->templates, 'slug'), true) => "There is no template '{$template}'.",
            default => null,
        };
        if ($refused !== null) {
            $this->dashboard->message->set($refused, true);

            return false;
        }
        foreach ($this->dashboard->containers as $container) {
            if ($container['kind'] === $params['kind'] && (strcasecmp((string) $container['name'], $params['name']) === 0 || $container['slug'] === Str::slug($params['name']))) {
                $this->dashboard->message->set("There already is a {$params['kind']} '{$container['name']}'.", true);

                return false;
            }
        }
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
        $this->showRecoveryKey($records['recovery_key'], fn (): bool => $this->change('container.create', $params, "Made {$params['kind']} {$params['name']}."));

        return true;
    }

    /**
     * @param  array<string, mixed>|null  $c
     */
    private function linkChange(string $char, ?array $c): void
    {
        if ($c === null) {
            return;
        }
        $other = $this->kind === ContainerKind::Space ? 'project' : 'space';
        $links = $c[$other === 'project' ? 'links' : 'linked'] ?? [];
        if ($links === []) {
            $this->dashboard->message->set('It has no links.', true);

            return;
        }
        $this->openForm(
            (new Form(
                ($char === 'u' ? 'Remove a link of ' : 'Switch between read and write: a link of ')."{$c['name']} ({$c['slug']})",
                'Its links: '.implode(', ', array_map(fn (array $link): string => "{$link[$other]} ({$link['mode']})", $links)).'.',
            ))->text('other', ucfirst($other).' slug', count($links) === 1 ? (string) $links[0][$other] : ''),
            function (Form $form) use ($char, $c, $links, $other): bool {
                $slug = trim($form->value('other'));
                $own = (string) $c['slug'];
                $link = $other === 'project' ? ['project' => $slug, 'space' => $own] : ['project' => $own, 'space' => $slug];
                if ($char === 'u') {
                    return $this->change('container.unlink', $link, "Unlinked {$link['space']} from {$link['project']}.");
                }
                $mode = array_column($links, 'mode', $other)[$slug] ?? 'read';

                return $this->change('container.link.mode', [...$link, 'mode' => $mode === 'read' ? 'write' : 'read'], 'Changed the link.');
            },
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function containers(): array
    {
        return $this->kind === ContainerKind::Space ? $this->dashboard->spaces() : $this->dashboard->projects();
    }

    /**
     * @return array<string, mixed>|null
     */
    private function current(): ?array
    {
        return $this->containers()[$this->selected] ?? null;
    }
}
