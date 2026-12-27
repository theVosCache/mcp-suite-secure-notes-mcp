<?php

declare(strict_types=1);

use App\SecureNotes\Client\KeyringEditor;
use App\SecureNotes\Client\OwnRecords;
use App\SecureNotes\Support\AiJson;
use App\SecureNotes\Tui\ApiBackend;
use App\SecureNotes\Tui\Viewer\ViewerData;
use App\SecureNotes\Tui\Viewer\ViewerScreen;
use PhpTui\Term\Event\CharKeyEvent;
use PhpTui\Term\KeyCode;
use PhpTui\Term\KeyModifiers;
use Tests\Support\InProcess;
use Tests\Support\InProcessBackend;
use Tests\Support\McpSession;
use Tests\Support\Processes as Tool;
use TheVosCache\McpSuite\Common\Time\LocalTime;
use TheVosCache\McpSuite\Tui\Notifier;
use TheVosCache\McpSuite\Tui\TabbedViewer;
use TheVosCache\McpSuite\Tui\Testing\Keys;
use TheVosCache\McpSuite\Tui\Testing\Render;

beforeEach(function (): void {
    LocalTime::use('UTC');
    $this->svc = new InProcess;
    $this->cli = $this->svc->client('cli');
    (new KeyringEditor($this->cli))->create('keyring password');
    $this->cli->call('container.create', ['name' => 'Acme', 'kind' => 'project', 'protection' => 'none']);
    $this->cli->call('container.create', ['name' => 'Team', 'kind' => 'space', 'protection' => 'none']);
    $this->cli->call('container.create', ['name' => 'Docs', 'kind' => 'space', 'protection' => 'none']);
    $this->cli->call('container.link', ['project' => 'acme', 'space' => 'team', 'mode' => 'write']);
    $this->cli->call('container.link', ['project' => 'acme', 'space' => 'docs', 'mode' => 'read']);
});

afterEach(fn () => LocalTime::use(null));

/** Writes a note as the user, in the project or a space. */
function wrote(object $test, string $title, ?string $folder = null, string $body = '', string $slug = 'acme', string $kind = 'project'): array
{
    return $test->cli->call('notes.create', ['kind' => $kind, 'slug' => $slug, 'title' => $title, 'summary' => "About {$title}.", 'body' => $body === '' ? "The text of {$title}." : $body, ...($folder === null ? [] : ['folder' => $folder])])['note'];
}

/** @return array{TabbedViewer, ViewerData} a viewer on its Notes tab */
function notesOf(object $test, string $kind = 'project', string $slug = 'acme', int $tab = 1): array
{
    $data = new ViewerData(new InProcessBackend($test->svc->client('viewer')), $kind, $slug, notifier: new Notifier(fn (string $out) => null));
    $data->open();
    $viewer = ViewerScreen::viewer($data, fn (Closure $work, ?string $notice = null): mixed => $work());
    if ($viewer->showsLockScreen()) {
        openScreen($viewer);
    }
    Keys::press($viewer, KeyCode::Tab, $tab);

    return [$viewer, $data];
}

/** The tree's rows as drawn, without the frame. */
function tree(TabbedViewer $viewer): array
{
    $rows = [];
    foreach (array_slice(explode("\n", Render::text($viewer->build(), 140, 40)), 4) as $line) {
        if (str_starts_with($line, '╰')) {
            break;
        }
        $rows[] = rtrim(explode('│', $line)[1] ?? '');
    }

    return array_values(array_filter($rows, fn (string $row): bool => trim($row) !== ''));
}

function screenText(TabbedViewer $viewer, int $width = 140, int $height = 40): string
{
    return trim((string) preg_replace('/[\s│]+/u', ' ', Render::text($viewer->build(), $width, $height)));
}

function saveWithCtrlS(TabbedViewer $viewer): void
{
    $viewer->handle(CharKeyEvent::new('s', KeyModifiers::CONTROL));
    $viewer->tick();
}

it('shows the notes as a folder tree, with each linked space as a branch of its own', function (): void {
    wrote($this, 'Root');
    wrote($this, 'Naming', 'php/style');
    wrote($this, 'Handbook', 'hr', slug: 'docs', kind: 'space');
    [$viewer] = notesOf($this);

    expect(tree($viewer))->toBe([
        ' > ▾ php (1)',
        '     ▾ style (1)',
        '         Naming',
        '     Root',
        '   ▾ Space Docs (read, 1)',
        '     ▾ hr (1)',
        '         Handbook',
        '   ▾ Space Team (write, 0)',
    ])->and(Render::text($viewer->build(), 140, 40))->toContain('╭Notes (2)');
});

it('folds and unfolds with Left, Right and Enter, and moves with them', function (): void {
    wrote($this, 'Naming', 'php/style');
    wrote($this, 'Handbook', slug: 'docs', kind: 'space');
    [$viewer] = notesOf($this);

    Keys::press($viewer, KeyCode::Left);
    expect(tree($viewer)[0])->toBe(' > ▸ php (1)')->and(tree($viewer)[1])->toContain('Space Docs');
    Keys::press($viewer, KeyCode::Right);
    Keys::press($viewer, KeyCode::Right, 2);
    expect(tree($viewer)[2])->toBe(' >       Naming');
    Keys::press($viewer, KeyCode::Left);
    expect(tree($viewer)[1])->toBe(' >   ▾ style (1)');
    Keys::press($viewer, KeyCode::Enter);
    expect(tree($viewer)[1])->toBe(' >   ▸ style (1)');

    Keys::press($viewer, KeyCode::Down);
    Keys::press($viewer, KeyCode::Enter);
    expect(tree($viewer)[2])->toBe(' > ▸ Space Docs (read, 1)')
        ->and(screenText($viewer))->toContain('Space: Docs')->toContain('read link');
});

it('previews a note as markdown and, with m, as raw text', function (): void {
    wrote($this, 'Naming', 'php', "# Rules\n\nUse **camelCase**.");
    [$viewer] = notesOf($this);
    expect(screenText($viewer))->toContain('Folder: php')->toContain('1 note in total');

    Keys::press($viewer, KeyCode::Down);
    expect(screenText($viewer))->toContain('Preview · markdown')->toContain('Folder: php')->toContain('Updated: ')->toContain('Summary: About Naming.')
        ->toContain('Use camelCase.')->not->toContain('**');
    Keys::type($viewer, 'm');
    expect(screenText($viewer))->toContain('Preview · raw')->toContain('# Rules')->toContain('Use **camelCase**.');
});

it('scrolls the preview, and hides the tree with f so the arrows scroll it', function (): void {
    wrote($this, 'Long', body: implode("\n\n", array_map(fn (int $number): string => "paragraph {$number}.", range(1, 60))));
    wrote($this, 'Other');
    [$viewer] = notesOf($this);
    expect(Render::text($viewer->build(), 120, 30))->toContain('Preview · markdown · 1-')->toContain('paragraph 1.');
    Keys::press($viewer, KeyCode::PageDown);
    expect(Render::text($viewer->build(), 120, 30))->not->toContain('paragraph 1.');
    Keys::press($viewer, KeyCode::End);
    expect(Render::text($viewer->build(), 120, 30))->toContain('paragraph 60.');
    Keys::press($viewer, KeyCode::Home);
    expect(Render::text($viewer->build(), 120, 30))->toContain('paragraph 1.');

    Keys::type($viewer, 'f');
    $text = Render::text($viewer->build(), 120, 30);
    expect($text)->not->toContain('Notes (2)')->and(explode("\n", $text)[3])->toStartWith('╭Preview');
    Keys::press($viewer, KeyCode::Down, 3);
    expect(Render::text($viewer->build(), 120, 30))->toContain('Preview · markdown · 4-')->toContain('Tree hidden:');
    Keys::type($viewer, 'f');
    expect(Render::text($viewer->build(), 120, 30))->toContain('Notes (2)')->toContain('> ');
});

it('draws a wide table as a grid that scrolls sideways and wraps with w', function (): void {
    $columns = array_map(fn (int $number): string => "Column{$number}", range(1, 12));
    $this->cli->call('notes.create', ['kind' => 'project', 'slug' => 'acme', 'format' => 'table', 'title' => 'Wide', 'summary' => 'A wide one.', 'columns' => $columns, 'rows' => [
        array_combine($columns, array_map(fn (int $number): string => "value {$number} ".str_repeat('long ', 9).'END'.$number, range(1, 12))),
        ['Column1' => 'second'],
    ]]);
    [$viewer] = notesOf($this);
    expect(tree($viewer)[0])->toBe(' > ▦ Wide');
    $text = Render::text($viewer->build(), 140, 40);
    expect($text)->toContain('Preview · table · 2 rows · e or Enter edits')->toContain('Summary: A wide one.')
        ->toContain('Column1 ')->toContain('▶')->not->toContain('◀')->not->toContain('Column12')->toContain('END1 ')->toContain('second');

    Keys::type($viewer, 'w');
    expect(Render::text($viewer->build(), 140, 40))->toContain('…')->not->toContain('END1 ');
    Keys::type($viewer, str_repeat(']', 15));
    expect(Render::text($viewer->build(), 140, 40))->toContain('Column12')->toContain('◀')->not->toContain('Column1 ');
    Keys::type($viewer, str_repeat('[', 15));
    expect(Render::text($viewer->build(), 140, 40))->toContain('Column1 ');
});

it('pages through a long table', function (): void {
    $this->cli->call('notes.create', ['kind' => 'project', 'slug' => 'acme', 'format' => 'table', 'title' => 'Tall', 'summary' => 'x', 'columns' => ['Name'], 'rows' => array_map(fn (int $number): array => ['Name' => "row {$number}."], range(1, 100))]);
    [$viewer] = notesOf($this);
    expect(Render::text($viewer->build(), 120, 30))->toContain('row 1.')->toContain('of 100');
    Keys::press($viewer, KeyCode::End);
    expect(Render::text($viewer->build(), 120, 30))->toContain('row 100.')->not->toContain('row 1.');
    Keys::press($viewer, KeyCode::PageUp);
    expect(Render::text($viewer->build(), 120, 30))->not->toContain('row 100.');
});

it('writes, edits and deletes a note from the tab', function (): void {
    wrote($this, 'Naming', 'php');
    [$viewer, $data] = notesOf($this);
    Keys::press($viewer, KeyCode::Down);
    Keys::type($viewer, 'n');
    expect(screenText($viewer))->toContain('New note in Project Acme: title *')->toContain('Folder (optional')->toContain('php');
    Keys::type($viewer, 'Testing');
    Keys::press($viewer, KeyCode::Tab, 2);
    Keys::type($viewer, 'How we test.');
    saveWithCtrlS($viewer);
    expect($viewer->activeTab()->isEditing())->toBeTrue('a refused note keeps the form')->and($data->message->text())->toContain('body');
    Keys::press($viewer, KeyCode::Tab);
    Keys::type($viewer, 'Pest.');
    saveWithCtrlS($viewer);
    expect($data->message->text())->toBe("Saved 'Testing'.")
        ->and(tree($viewer))->toBe(['   ▾ php (2)', '       Naming', ' >     Testing', '   ▾ Space Docs (read, 0)', '   ▾ Space Team (write, 0)'])
        ->and(screenText($viewer))->toContain('Pest.');

    Keys::press($viewer, KeyCode::Enter);
    Keys::type($viewer, 'My ');
    Keys::press($viewer, KeyCode::Tab);
    $viewer->handle(CharKeyEvent::new('u', KeyModifiers::CONTROL));
    saveWithCtrlS($viewer);
    expect(array_column($data->notes(), 'path'))->toBe(['My Testing', 'php/Naming'])->and(tree($viewer))->toContain(' >   My Testing');

    Keys::press($viewer, KeyCode::Delete);
    expect(screenText($viewer))->toContain("Delete 'My Testing'? This cannot be undone.");
    Keys::press($viewer, KeyCode::Right);
    Keys::press($viewer, KeyCode::Enter);
    $viewer->tick();
    expect(array_column($data->notes(), 'path'))->toBe(['php/Naming']);
});

it('makes a table and goes straight to its editor', function (): void {
    [$viewer, $data] = notesOf($this);
    expect(screenText($viewer))->toContain('Space Docs');
    Keys::press($viewer, KeyCode::End);
    Keys::press($viewer, KeyCode::Down, 5);
    Keys::type($viewer, 't');
    expect(screenText($viewer))->toContain('New table in Space Team: title *')->toContain('Columns, separated by commas');
    Keys::type($viewer, 'Systems');
    Keys::press($viewer, KeyCode::Tab, 2);
    Keys::type($viewer, 'What runs where.');
    Keys::press($viewer, KeyCode::Tab);
    Keys::type($viewer, 'Name, Owner');
    Keys::press($viewer, KeyCode::Enter);
    expect(screenText($viewer))->toContain('Table: Systems (0 rows) · Name');

    Keys::type($viewer, 'a');
    Keys::press($viewer, KeyCode::Enter);
    Keys::type($viewer, 'ERP');
    Keys::press($viewer, KeyCode::Enter);
    Keys::press($viewer, KeyCode::Esc);
    $viewer->tick();
    // The selection was in the space Team (a write link), so the table went there.
    expect($data->spaceNotes('team')[0])->toMatchArray(['path' => 'Systems', 'row_count' => 1])
        ->and(tree($viewer))->toContain(' >   ▦ Systems')->and(screenText($viewer))->toContain('ERP');
});

it('keeps the marker of a note an AI wrote, and drops it when the user edits it', function (): void {
    [$viewer, $data] = notesOf($this);
    $ai = $this->svc->client('mcp', 'claude-code');
    $ai->call('session.use', ['code' => $data->unlocker->code]);
    $ai->call('notes.create', ['title' => 'Plan', 'summary' => 'x', 'body' => 'From the AI.']);
    $viewer->tick();
    Keys::press($viewer, KeyCode::Up, 5);
    expect(tree($viewer)[0])->toBe(' > ◆ Plan · new')->and(screenText($viewer))->toContain('Unreviewed (new by claude-code,');

    Keys::type($viewer, 'e');
    Keys::type($viewer, 'A ');
    saveWithCtrlS($viewer);
    expect(tree($viewer)[0])->toBe(' >   A Plan')->and($data->review)->toBe([]);
});

it('only reads a space with a read link, and says how to change that', function (): void {
    wrote($this, 'Handbook', slug: 'docs', kind: 'space');
    [$viewer, $data] = notesOf($this);
    Keys::press($viewer, KeyCode::Down, 2);
    foreach (['n', 't', 'e', 'd'] as $key) {
        $data->message->set('');
        Keys::type($viewer, $key);
        expect($viewer->activeTab()->isEditing())->toBeFalse()->and($data->message->text())->toContain('Give it a write link in Settings');
    }
});

it('says where to unlock a locked space', function (): void {
    $records = OwnRecords::make('vault password');
    $this->cli->call('container.create', ['name' => 'Vault', 'kind' => 'space', 'protection' => 'own', 'encryption' => $records['encryption'], 'keypair' => $records['keypair']]);
    $this->cli->call('container.link', ['project' => 'acme', 'space' => 'vault']);
    [$viewer, $data] = notesOf($this);
    Keys::press($viewer, KeyCode::Down, 5);
    expect(Render::text($viewer->build(), 140, 40))->toContain('Space Vault (read, locked)')->toContain('Unlock it in the Spaces tab');
    Keys::press($viewer, KeyCode::Enter);
    expect($data->message->text())->toContain('unlock it in the Spaces tab');
});

it('keeps the same note selected when others appear above it, and tells a slash in a title from a folder', function (): void {
    wrote($this, 'Input/output');
    [$viewer, $data] = notesOf($this);
    expect(tree($viewer)[0])->toBe(' >   Input/output');
    wrote($this, 'Before', 'a');
    $viewer->tick();
    expect(tree($viewer))->toContain(' >   Input/output')->toContain('   ▾ a (1)');
});

it('shows a space\'s own notes in its viewer', function (): void {
    wrote($this, 'Handbook', slug: 'docs', kind: 'space');
    [$viewer] = notesOf($this, 'space', 'docs');
    expect(tree($viewer))->toBe([' >   Handbook'])->and(screenText($viewer))->toContain('Overview Notes Notes Index');
});

it('invites to write the first note', function (): void {
    [$viewer] = notesOf($this, 'space', 'docs');
    expect(screenText($viewer))->toContain('(no notes yet)')->toContain('No notes yet. n writes one.');
    Keys::type($viewer, 'edm');
    expect($viewer->activeTab()->isEditing())->toBeFalse();
});

it('shows the index readable and as raw JSON', function (): void {
    wrote($this, 'Naming', 'php');
    $this->cli->call('notes.create', ['kind' => 'space', 'slug' => 'team', 'format' => 'table', 'title' => 'Systems', 'summary' => 'What runs.', 'columns' => ['Name', 'Owner']]);
    [$viewer, $data] = notesOf($this, tab: 4);
    expect(screenText($viewer))->toContain('What AIs read with notes_index (2 notes)')
        ->toContain('## Project Acme')->toContain('php/Naming')->toContain('About Naming.')
        ->toContain('## Space Docs (read link) No notes.')->toContain('## Space Team (write link)')->toContain('Table · 0 rows · columns: Name, Owner');

    Keys::type($viewer, 'r');
    $raw = Render::text($viewer->build(), 160, 80);
    expect($raw)->toContain('· raw JSON')->toContain('    "project": {')->toContain('"path": "php/Naming"')
        ->and($viewer->activeTab()->hint())->toStartWith('r shows it readable.');

    wrote($this, 'New one');
    $viewer->tick();
    expect(screenText($viewer))->toContain('(3 notes)');
});

it('shows exactly what the MCP tool notes_index gives an AI', function (): void {
    $this->svc->stop();
    Tool::serve($this->home);
    $cli = Tool::client($this->home);
    $cli->call('notes.create', ['kind' => 'project', 'slug' => 'acme', 'title' => 'Café — naming', 'folder' => 'php', 'summary' => 'How/why.', 'body' => 'x']);
    $data = new ViewerData(new ApiBackend(Tool::client($this->home, 'viewer')), 'project', 'acme', notifier: new Notifier(fn (string $out) => null));
    $data->open();
    $session = new McpSession($this->home);
    $session->initialize();
    $session->text('target_use', ['code' => $data->unlocker->code]);

    expect(AiJson::encode($data->index))->toBe($session->text('notes_index'));
});

it('writes the first note of a project in the project, not in a linked space', function (string $key): void {
    [$viewer, $data] = notesOf($this);
    expect(tree($viewer))->toBe([' >   Project Acme (no notes yet)', '   ▾ Space Docs (read, 0)', '   ▾ Space Team (write, 0)'])
        ->and(screenText($viewer))->toContain('n writes the first one here');
    Keys::type($viewer, $key);
    expect(screenText($viewer))->toContain('in Project Acme: title');
    Keys::type($viewer, 'First');
    Keys::press($viewer, KeyCode::Tab, 2);
    Keys::type($viewer, 'x');
    Keys::press($viewer, KeyCode::Tab);
    Keys::type($viewer, 'Name');
    saveWithCtrlS($viewer);

    expect(array_column($data->notes(), 'path'))->toBe(['First'])->and($data->spaceNotes('team'))->toBe([]);
    Keys::press($viewer, KeyCode::Esc);
    expect(implode("\n", tree($viewer)))->toContain('First')->not->toContain('no notes yet');
})->with(['n', 't']);

it('does not delete a note that changed while the question was open', function (): void {
    $note = wrote($this, 'Mine');
    [$viewer, $data] = notesOf($this);
    Keys::type($viewer, 'd');
    $this->cli->call('notes.update', ['kind' => 'project', 'slug' => 'acme', 'id' => $note['id'], 'body' => 'Something else now']);
    $viewer->tick();
    Keys::press($viewer, KeyCode::Right);
    Keys::press($viewer, KeyCode::Enter);
    $viewer->tick();
    expect($data->notes())->toHaveCount(1)->and($data->message->text())->toContain('changed elsewhere');
});

it('keeps two spaces apart when one is named as the other\'s slug', function (): void {
    $this->cli->call('container.link.mode', ['project' => 'acme', 'space' => 'docs', 'mode' => 'write']);
    wrote($this, 'In team', slug: 'team', kind: 'space');
    wrote($this, 'In docs', slug: 'docs', kind: 'space');
    $this->cli->call('container.rename', ['kind' => 'space', 'slug' => 'team', 'name' => 'Alpha']);
    $this->cli->call('container.rename', ['kind' => 'space', 'slug' => 'docs', 'name' => 'Team']);
    [$viewer, $data] = notesOf($this);
    expect(tree($viewer))->toBe([' >   Project Acme (no notes yet)', '   ▾ Space Alpha (write, 1)', '       In team', '   ▾ Space Team (write, 1)', '       In docs']);

    $viewerCall = $data->backend->call('notes.create', ['space' => 'team', 'title' => 'New', 'summary' => 'x', 'body' => 'y']);
    expect($viewerCall['note']['title'])->toBe('New')->and(array_column($this->cli->call('notes.list', ['kind' => 'space', 'slug' => 'team'])['notes'], 'title'))->toContain('New');
    // A name still works when no slug is called that.
    expect($data->backend->call('notes.list', ['space' => 'alpha'])['notes'])->toHaveCount(2);
});

it('does not open a form for a locked space', function (): void {
    $this->cli->call('container.create', ['name' => 'Vault', 'kind' => 'space', 'protection' => 'keyring']);
    $this->cli->call('container.link', ['project' => 'acme', 'space' => 'vault', 'mode' => 'write']);
    [$viewer, $data] = notesOf($this);
    Keys::press($viewer, KeyCode::Down, 5);
    expect(tree($viewer)[3])->toContain('Vault');
    Keys::type($viewer, 'n');
    expect($viewer->activeTab()->isEditing())->toBeFalse()->and($data->message->text())->toContain('unlock it in the Spaces tab first');
});

it('says that an AI wrote a table, and shows the marker first on a small terminal', function (): void {
    [$viewer, $data] = notesOf($this, 'space', 'team');
    $ai = $this->svc->client('mcp', 'claude-code');
    $ai->call('session.use', ['code' => $data->unlocker->code]);
    $ai->call('notes.create', ['format' => 'table', 'title' => 'Systems', 'summary' => str_repeat('A long summary ', 8), 'columns' => ['Name'], 'rows' => [['Name' => 'ERP']]]);
    $viewer->tick();
    expect(Render::text($viewer->build(), 80, 24))->toContain('claude-code')->toContain('ERP');

    [$project, $acme] = notesOf($this);
    $other = $this->svc->client('mcp', 'claude-code');
    $other->call('session.use', ['code' => $acme->unlocker->code]);
    $other->call('notes.create', ['title' => 'A title that is too long for the tree', 'summary' => 'x', 'body' => 'y']);
    $project->tick();
    expect(Render::text($project->build(), 80, 24))->toContain('◆ A title');
});

it('shows the raw index to its last line with wide characters', function (): void {
    foreach (range(1, 6) as $number) {
        $this->cli->call('notes.create', ['kind' => 'project', 'slug' => 'acme', 'title' => "N{$number}", 'summary' => str_repeat('東京都港区六本木', 12), 'body' => 'x']);
    }
    [$viewer] = notesOf($this, tab: 4);
    Keys::type($viewer, 'r');
    Keys::press($viewer, KeyCode::End);
    $lines = explode("\n", rtrim(Render::text($viewer->build(), 80, 24)));
    expect(implode("\n", array_slice($lines, -6)))->toMatch('/│ }\s+│/');
});
