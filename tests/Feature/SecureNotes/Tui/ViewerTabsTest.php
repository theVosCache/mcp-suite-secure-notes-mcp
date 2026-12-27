<?php

declare(strict_types=1);

use App\SecureNotes\Client\KeyringEditor;
use App\SecureNotes\Client\OwnRecords;
use App\SecureNotes\Crypto\CryptoService;
use App\SecureNotes\Server\ServiceState;
use App\SecureNotes\Tui\Viewer\TableEditor;
use App\SecureNotes\Tui\Viewer\ViewerData;
use App\SecureNotes\Tui\Viewer\ViewerScreen;
use PhpTui\Term\Event\CharKeyEvent;
use PhpTui\Term\Event\MouseEvent;
use PhpTui\Term\KeyCode;
use PhpTui\Term\KeyModifiers;
use PhpTui\Term\MouseButton;
use PhpTui\Term\MouseEventKind;
use Tests\Support\InProcess;
use Tests\Support\InProcessBackend;
use Tests\Support\RecordingCaller;
use TheVosCache\McpSuite\Common\Time\LocalTime;
use TheVosCache\McpSuite\Tui\Notifier;
use TheVosCache\McpSuite\Tui\TabbedViewer;
use TheVosCache\McpSuite\Tui\Testing\Keys;
use TheVosCache\McpSuite\Tui\Testing\Render;

const OVERVIEW = 0;
const SPACES = 2;
const REVIEW = 3;
const INFO = 5;

beforeEach(function (): void {
    LocalTime::use('UTC');
    $this->svc = new InProcess;
    $this->cli = $this->svc->client('cli');
    (new KeyringEditor($this->cli))->create('keyring password');
    $this->dashboard = $this->svc->client('dashboard');
    $template = $this->dashboard->call('template.create', ['name' => 'Customer'])['template'];
    $this->dashboard->call('template.save', ['template' => [...$template, 'fields' => [
        ['key' => 'company', 'label' => 'Company', 'type' => 'text'],
        ['key' => 'about', 'label' => 'About', 'type' => 'long_text'],
        ['key' => 'folders', 'label' => 'Folders', 'type' => 'list'],
        ['key' => 'contacts', 'label' => 'Contacts', 'type' => 'table', 'columns' => ['Name', 'id']],
    ]]]);
    $this->cli->call('container.create', ['name' => 'Acme', 'kind' => 'project', 'protection' => 'keyring', 'template' => 'customer']);
    $this->cli->call('container.create', ['name' => 'Team', 'kind' => 'space', 'protection' => 'keyring']);
    $this->cli->call('container.create', ['name' => 'Docs', 'kind' => 'space', 'protection' => 'none']);
    $this->cli->call('container.link', ['project' => 'acme', 'space' => 'team', 'mode' => 'write']);
    $this->cli->call('container.link', ['project' => 'acme', 'space' => 'docs', 'mode' => 'read']);
    $this->cli->call('notes.create', ['kind' => 'space', 'slug' => 'docs', 'title' => 'Handbook', 'summary' => 'How we work.', 'body' => 'Read me.']);
});

afterEach(fn () => LocalTime::use(null));

/** @return array{TabbedViewer, ViewerData} an open viewer on this tab */
function openTab(object $test, int $tab, string $kind = 'project', string $slug = 'acme'): array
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

function ctrlS(TabbedViewer $viewer): void
{
    $viewer->handle(CharKeyEvent::new('s', KeyModifiers::CONTROL));
    $viewer->tick();
}

function aiOf(object $test, ViewerData $data, string $name = 'claude-code'): RecordingCaller
{
    $ai = $test->svc->client('mcp', $name);
    $ai->call('session.use', ['code' => $data->unlocker->code]);

    return $ai;
}

/** The screen's text without its frame characters and double spaces, so wrapped text can be found. */
function flat(TabbedViewer $viewer, int $width = 140, int $height = 40): string
{
    return trim((string) preg_replace('/[\s│]+/u', ' ', Render::text($viewer->build(), $width, $height)));
}

it('titles the viewer "Project X" or "Space X", with the code at the right and hints without the frame\'s keys', function (): void {
    [$project, $data] = openTab($this, OVERVIEW);
    $first = explode("\n", Render::text($project->build(), 120, 34))[0];
    expect($first)->toStartWith('╭Project Acme─')->toContain("AI {$data->unlocker->code} · 0");
    for ($tab = 0; $tab < 7; $tab++) {
        expect($project->activeTab()->hint())->not->toContain('Tab next tab')->not->toContain('Esc lock');
        Keys::press($project, KeyCode::Tab);
    }

    [$space] = openTab($this, OVERVIEW, 'space', 'docs');
    expect(explode("\n", Render::text($space->build(), 120, 34))[0])->toStartWith('╭Space Docs─');
});

it('shows a project on the Overview: the summary, who reaches it, what AIs did, and its info beside that', function (): void {
    [$viewer, $data] = openTab($this, OVERVIEW);
    $data->saveInfo(['company' => 'Mattech', 'folders' => ['~/one', '~/two']]);
    $ai = aiOf($this, $data);
    $ai->call('notes.create', ['title' => 'From the AI', 'summary' => 'x', 'body' => 'y']);
    $ai->client->error('notes.get', ['id' => 'nope']);
    $viewer->tick();

    $lines = explode("\n", Render::text($viewer->build(), 140, 40));
    expect(mb_strpos($lines[3], '╭Project info'))->toBe(63, 'the info starts at 45% of the width');
    $text = implode("\n", $lines);
    expect($text)->toContain('Project Acme (acme)')->toContain('Protection: keyring')->toContain('Notes: 1')->toContain('Review: 1 waiting')
        ->toContain('Template: Customer')->toContain('Docs (read)')
        ->toContain('AI access')->toContain('▸ claude-code (says so itself)')
        ->toContain('AI activity in this session')->toMatch('/\d\d:\d\d:\d\d  ok      notes_create  claude-code/')->toMatch('/failed  notes_get \(invalid\)  claude-code/')
        ->toContain('Company')->toContain('Mattech')->toContain('• ~/one')->toContain('(empty)');
});

it('scrolls the project info with PgDn and PgUp and the wheel', function (): void {
    [$viewer, $data] = openTab($this, OVERVIEW);
    $data->saveInfo(['folders' => array_map(fn (int $number): string => "folder {$number}", range(1, 60))]);
    $viewer->tick();
    expect(Render::text($viewer->build(), 120, 30))->toContain('Project info · 1-')->toContain('• folder 1 ')->not->toContain('folder 60');

    Keys::press($viewer, KeyCode::PageDown, 6);
    expect(Render::text($viewer->build(), 120, 30))->toContain('folder 60');
    Keys::press($viewer, KeyCode::PageUp, 6);
    expect(Render::text($viewer->build(), 120, 30))->toContain('• folder 1 ');
    $viewer->handle(MouseEvent::new(MouseEventKind::ScrollDown, MouseButton::None, 100, 10, KeyModifiers::NONE));
    expect(Render::text($viewer->build(), 120, 30))->toContain('Project info · 4-');
});

it('shows a space on the Overview with its projects, over the full width', function (): void {
    [$viewer] = openTab($this, OVERVIEW, 'space', 'docs');
    $text = Render::text($viewer->build(), 120, 34);

    expect($text)->toContain('Space Docs (docs)')->toContain('Protection: no password')->toContain('Linked projects: Acme (read)')
        ->toContain('No calls yet.')->not->toContain('Project info')->not->toContain('Review:');
});

it('names an access token and its calls on the Overview', function (): void {
    $this->svc->now = time();
    [$viewer, $data] = openTab($this, OVERVIEW);
    $crypto = new CryptoService;
    $pair = $crypto->generateKeypair();
    $ai = $this->svc->client('mcp', 'codex');
    $request = $ai->call('access.request', ['project' => 'acme', 'duration' => '1h', 'reason' => 'Read it.', 'public_key' => base64_encode($pair['public'])]);
    $held = app(ServiceState::class)->allHeld()['project:acme']->session;
    $key = (string) $held->masterKey();
    $id = $held->config()->id;
    $this->dashboard->call('access.approve', ['id' => $request['code'], 'seals' => [$id => base64_encode($crypto->seal($key, $pair['public']))]]);
    $ai->call('access.token');
    $ai->call('session.use', ['kind' => 'project', 'slug' => 'acme']);
    $ai->call('notes.index', ['access_keys' => [$id => base64_encode($key)]]);
    $data->reload();
    $viewer->tick();

    expect(flat($viewer))->toContain('Access token: codex (says so itself), until ')->toContain('ok notes_index access token');
});

it('keeps the code, h, c and d on the Overview', function (): void {
    [$viewer, $data] = openTab($this, OVERVIEW);
    $ai = aiOf($this, $data);
    $viewer->tick();
    Keys::type($viewer, 'h');
    expect(flat($viewer))->toContain('The code is hidden (h shows it).')->not->toContain((string) $data->unlocker->code);
    Keys::type($viewer, 'dd');
    $viewer->tick();
    expect($data->sessions)->toBe([])->and($ai->client->error('notes.index')['reason'])->toBe('dropped');
    $old = $data->unlocker->code;
    Keys::type($viewer, 'c');
    expect($data->unlocker->code)->not->toBe($old);
});

it('lists the linked spaces with their mode and how they open, and explains itself when there are none', function (): void {
    [$viewer] = openTab($this, SPACES);
    expect(flat($viewer))->toContain('Linked spaces')->toContain('read Docs no password')->toContain('write Team opened with the keyring')
        ->toContain('Space Docs')->toContain('may only read it')->toContain('Notes: 1');

    $this->cli->call('container.create', ['name' => 'Alone', 'kind' => 'project', 'protection' => 'none']);
    [$alone] = openTab($this, SPACES, 'project', 'alone');
    expect(flat($alone))->toContain('No spaces are linked to this project.')->toContain('A space holds knowledge shared by several projects');
    Keys::press($alone, KeyCode::Enter);
    expect($alone->activeTab()->isEditing())->toBeFalse();
});

it('opens a space\'s notes inside the tab, goes back with Esc, and keeps them open over a tab switch', function (): void {
    [$viewer] = openTab($this, SPACES);
    Keys::press($viewer, KeyCode::Enter);
    expect(flat($viewer))->toContain('Handbook')->toContain('Read me.')->toContain('Esc back to the spaces.');

    Keys::press($viewer, KeyCode::Tab);
    Keys::press($viewer, KeyCode::BackTab);
    expect(flat($viewer))->toContain('Read me.');

    Keys::press($viewer, KeyCode::Esc);
    expect($viewer->showsLockScreen())->toBeFalse('Esc belongs to the tab here')
        ->and(flat($viewer))->toContain('Linked spaces');
});

it('writes a space\'s notes through a write link, and only reads them through a read link', function (): void {
    [$viewer, $data] = openTab($this, SPACES);
    Keys::press($viewer, KeyCode::Right);
    foreach (['n', 'e', 'd'] as $key) {
        Keys::type($viewer, $key);
        expect($viewer->activeTab()->isEditing())->toBeFalse()
            ->and($data->message->text())->toContain("This project may only read 'Docs'.");
    }
    Keys::press($viewer, KeyCode::Esc);

    Keys::press($viewer, KeyCode::Down);
    Keys::press($viewer, KeyCode::Enter);
    $data->act('notes.create', ['space' => 'team', 'title' => 'Naming', 'summary' => 'How we name.', 'body' => 'camelCase']);
    $viewer->tick();
    Keys::type($viewer, 'e');
    Keys::press($viewer, KeyCode::Tab, 3);
    Keys::press($viewer, KeyCode::End);
    Keys::type($viewer, ' always');
    ctrlS($viewer);

    expect($this->svc->client('cli')->client->error('notes.update', ['kind' => 'project', 'slug' => 'acme', 'space' => 'docs', 'id' => 'x', 'body' => 'y'])['code'])->toBe('invalid')
        ->and(flat($viewer))->toContain('camelCase always')->toContain("Saved 'Naming'.");
});

it('unlocks a locked space in place and opens it, and says why when that fails', function (): void {
    $records = OwnRecords::make('vault password');
    $this->cli->call('container.create', ['name' => 'Vault', 'kind' => 'space', 'protection' => 'own', 'encryption' => $records['encryption'], 'keypair' => $records['keypair']]);
    $this->cli->call('container.link', ['project' => 'acme', 'space' => 'vault']);
    [$viewer, $data] = openTab($this, SPACES);
    Keys::press($viewer, KeyCode::End);
    expect(flat($viewer))->toContain('🔒')->toContain('Press Enter to unlock it: with its own password');

    Keys::press($viewer, KeyCode::Enter);
    expect($viewer->activeTab()->hint())->toBe('Enter unlocks (empty: security key). Esc cancels.');
    Keys::type($viewer, 'wrong');
    Keys::press($viewer, KeyCode::Enter);
    expect($data->message->text())->toBe('Could not unlock it: Wrong password or recovery key.')
        ->and($viewer->activeTab()->isEditing())->toBeTrue();

    Keys::type($viewer, 'vault password');
    Keys::press($viewer, KeyCode::Enter);
    expect($data->message->text())->toBe("Unlocked 'Vault'.")
        ->and($viewer->activeTab()->hint())->toStartWith('Esc back to the spaces.')
        ->and($data->space('vault')['locked'])->toBeFalse();

    // Locked from outside: back to the list.
    $this->cli->call('lock', ['kind' => 'space', 'slug' => 'vault']);
    $viewer->tick();
    expect(flat($viewer))->toContain('Linked spaces')->toContain('🔒');
});

it('lists what waits for review with where, why and which note, and what changed', function (): void {
    [$viewer, $data] = openTab($this, REVIEW);
    expect(flat($viewer))->toContain('Waiting for your review (0)')->toContain('Nothing waits for your review.');

    $data->act('notes.create', ['title' => 'Plan', 'folder' => 'ops', 'summary' => 'Old.', 'body' => "one\ntwo"]);
    $viewer->tick();
    $ai = aiOf($this, $data);
    $ai->call('notes.update', ['id' => $data->notes()[0]['id'], 'body' => "one\nthree"]);
    $ai->call('notes.create', ['space' => 'team', 'title' => 'Shared', 'summary' => 'x', 'body' => 'y']);
    $viewer->tick();

    $text = Render::text($viewer->build(), 140, 40);
    expect($text)->toContain('Review (2)')->toContain('Waiting for your review (2)')
        ->toContain('Project · changed · ops/Plan')->toContain('Space Team · new · Shared')
        ->toContain('What changed')->toContain('ops/Plan (Project)')->toContain('Changed by claude-code,')
        ->toContain('- two')->toContain('+ three');
});

it('scrolls what changed with PgDn', function (): void {
    [$viewer, $data] = openTab($this, REVIEW);
    aiOf($this, $data)->call('notes.create', ['title' => 'Long', 'summary' => 'x', 'body' => implode("\n", array_map(fn (int $n): string => "line {$n}", range(1, 80)))]);
    $viewer->tick();
    expect(Render::text($viewer->build(), 120, 30))->toContain('What changed · 1-')->not->toContain('line 80');
    Keys::press($viewer, KeyCode::PageDown, 6);
    expect(Render::text($viewer->build(), 120, 30))->toContain('line 80');
});

it('approves, reverts after asking, edits and so approves, and deletes after asking', function (): void {
    [$viewer, $data] = openTab($this, REVIEW);
    $ai = aiOf($this, $data);
    $write = function (string $title) use ($ai, $viewer): void {
        $ai->call('notes.create', ['title' => $title, 'summary' => 'x', 'body' => "from the AI: {$title}"]);
        $viewer->tick();
        looked($viewer);
    };
    $paths = fn (): array => array_column($data->notes(), 'path');

    $write('Approve');
    Keys::type($viewer, 'a');
    $viewer->tick();
    expect($data->review)->toBe([])->and($paths())->toBe(['Approve']);

    $write('Revert');
    Keys::type($viewer, 'r');
    expect(flat($viewer))->toContain("Revert the new note 'Revert'? It is deleted.");
    Keys::press($viewer, KeyCode::Enter);
    $viewer->tick();
    expect($data->review)->toHaveCount(1, 'Cancel is chosen first');
    Keys::type($viewer, 'r');
    Keys::press($viewer, KeyCode::Right);
    Keys::press($viewer, KeyCode::Enter);
    $viewer->tick();
    expect($paths())->toBe(['Approve']);

    $write('Edit');
    Keys::type($viewer, 'e');
    expect(flat($viewer))->toContain('Edit note in Project Acme: title')->toContain('Body (markdown)');
    Keys::press($viewer, KeyCode::Tab, 3);
    Keys::type($viewer, ', and me');
    ctrlS($viewer);
    expect($data->message->text())->toBe("Saved and approved 'Edit'.")->and($data->review)->toBe([]);

    $write('Zap');
    Keys::press($viewer, KeyCode::Delete);
    expect(flat($viewer))->toContain("Delete 'Zap'? This cannot be undone.");
    Keys::press($viewer, KeyCode::Right);
    Keys::press($viewer, KeyCode::Enter);
    $viewer->tick();
    expect($paths())->toBe(['Approve', 'Edit']);

    // A deletion an AI asked for: approving deletes the note.
    $ai->call('notes.delete', ['id' => $data->notes()[0]['id']]);
    $viewer->tick();
    expect(flat($viewer))->toContain('Project · delete requested · Approve')->toContain('Approving deletes this note');
    looked($viewer);
    Keys::type($viewer, 'a');
    $viewer->tick();
    expect($data->message->text())->toBe("Deleted 'Approve'.")->and($paths())->toBe(['Edit']);
});

it('keeps the form open when an AI changed the note meanwhile, instead of overwriting', function (): void {
    [$viewer, $data] = openTab($this, REVIEW);
    $ai = aiOf($this, $data);
    $note = $ai->call('notes.create', ['title' => 'Plan', 'summary' => 'x', 'body' => 'first'])['note'];
    $viewer->tick();
    Keys::type($viewer, 'e');
    $ai->call('notes.update', ['id' => $note['id'], 'body' => 'second']);
    ctrlS($viewer);

    expect($data->message->text())->toContain('This note was changed elsewhere')
        ->and($viewer->activeTab()->isEditing())->toBeTrue()
        ->and($data->backend->call('notes.get', ['id' => $note['id']])['note']['body'])->toBe('second');
});

it('fills in and empties every kind of project info field', function (): void {
    [$viewer, $data] = openTab($this, INFO);
    expect(flat($viewer))->toContain('Fields (Customer)')->toContain('Company · text')->toContain('Company ·')->toContain('(empty)');
    $value = fn (string $key): mixed => collect($data->info['fields'])->firstWhere('key', $key)['value'];

    Keys::press($viewer, KeyCode::Enter);
    Keys::type($viewer, 'Mattech');
    Keys::press($viewer, KeyCode::Enter);
    $viewer->tick();
    expect($value('company'))->toBe('Mattech')->and($data->message->text())->toBe("Saved 'Company'.")->and(flat($viewer))->toContain('✓ Company');

    Keys::press($viewer, KeyCode::Down);
    Keys::type($viewer, 'e');
    Keys::type($viewer, '**Bold**');
    ctrlS($viewer);
    expect($value('about'))->toBe('**Bold**')->and(flat($viewer))->toContain('About · long text')->not->toContain('**Bold**');

    Keys::press($viewer, KeyCode::Down);
    Keys::type($viewer, 'e');
    Keys::type($viewer, 'one');
    Keys::press($viewer, KeyCode::Enter);
    Keys::type($viewer, 'two');
    ctrlS($viewer);
    expect($value('folders'))->toBe(['one', 'two']);

    Keys::type($viewer, 'd');
    expect(flat($viewer))->toContain("Empty 'Folders'?");
    Keys::press($viewer, KeyCode::Right);
    Keys::press($viewer, KeyCode::Enter);
    $viewer->tick();
    expect($value('folders'))->toBe([]);
    Keys::press($viewer, KeyCode::Delete);
    expect($viewer->activeTab()->isEditing())->toBeFalse('nothing to empty');
});

it('edits a table field: rows and cells, with the columns the template gave it', function (): void {
    [$viewer, $data] = openTab($this, INFO);
    Keys::press($viewer, KeyCode::Down, 3);
    Keys::press($viewer, KeyCode::Enter);
    expect(flat($viewer))->toContain('Project info: Contacts (0 rows)');
    $rows = fn (): array => collect($data->backend->call('project_info.get')['fields'])->firstWhere('key', 'contacts')['value']['rows'];

    Keys::type($viewer, 'a');
    Keys::press($viewer, KeyCode::Enter);
    Keys::type($viewer, 'Ada');
    Keys::press($viewer, KeyCode::Enter);
    Keys::press($viewer, KeyCode::Right);
    Keys::press($viewer, KeyCode::Enter);
    Keys::type($viewer, '42');
    Keys::press($viewer, KeyCode::Enter);
    Keys::type($viewer, 'a');
    expect($rows())->toBe([['Name' => 'Ada', 'id' => '42'], ['Name' => '', 'id' => '']]);

    Keys::type($viewer, 'c');
    expect($data->message->text())->toContain("The columns come from the project's template")->and($rows())->toHaveCount(2);

    Keys::press($viewer, KeyCode::Delete);
    Keys::press($viewer, KeyCode::Right);
    Keys::press($viewer, KeyCode::Enter);
    expect($rows())->toBe([['Name' => 'Ada', 'id' => '42']]);

    Keys::press($viewer, KeyCode::Esc);
    $viewer->tick();
    expect($viewer->showsLockScreen())->toBeFalse()->and(flat($viewer))->toContain('Contacts · table')->toContain('Name id')->toContain('Ada 42');
});

it('reads a table field again when the info changed elsewhere, instead of overwriting it', function (): void {
    [$viewer, $data] = openTab($this, INFO);
    Keys::press($viewer, KeyCode::Down, 3);
    Keys::press($viewer, KeyCode::Enter);
    $values = ['company' => 'Else'];
    $preview = $this->cli->call('project_info.update', ['kind' => 'project', 'slug' => 'acme', 'values' => $values]);
    $this->svc->now += 5;
    $this->cli->call('project_info.update', ['kind' => 'project', 'slug' => 'acme', 'values' => $values, 'confirmation' => $preview['confirmation']]);
    Keys::type($viewer, 'a');

    expect($data->message->text())->toContain('This table was changed elsewhere');
    Keys::type($viewer, 'a');
    expect(flat($viewer))->toContain('(1 row)');
});

it('edits a table note from the review: cells, rows, columns and its title, all in the service', function (): void {
    [$viewer, $data] = openTab($this, REVIEW);
    $ai = aiOf($this, $data);
    $ai->call('notes.create', ['format' => 'table', 'title' => 'Systems', 'summary' => 'x', 'columns' => ['Name', 'id'], 'rows' => [['Name' => 'ERP', 'id' => 'e-1']]]);
    $viewer->tick();
    Keys::type($viewer, 'e');
    expect(flat($viewer))->toContain('Table: Systems (1 row) · Name')->toContain('ERP')->toContain('e-1');
    $table = fn (): array => $data->backend->call('notes.get', ['id' => $data->notes()[0]['id']])['note']['table'];

    Keys::press($viewer, KeyCode::Enter);
    Keys::type($viewer, ' 9');
    Keys::press($viewer, KeyCode::Enter);
    Keys::type($viewer, 'c');
    Keys::type($viewer, 'Owner');
    Keys::press($viewer, KeyCode::Enter);
    Keys::type($viewer, 'r');
    Keys::type($viewer, 's');
    Keys::press($viewer, KeyCode::Enter);
    expect($table()['columns'])->toBe(['Name', 'id', 'Owners'])->and($table()['rows'][0]['cells'])->toBe(['ERP 9', 'e-1', '']);

    Keys::type($viewer, 'x');
    Keys::press($viewer, KeyCode::Right);
    Keys::press($viewer, KeyCode::Enter);
    Keys::type($viewer, 'a');
    expect($table()['columns'])->toBe(['Name', 'id'])->and($table()['rows'])->toHaveCount(2);

    Keys::type($viewer, 'e');
    Keys::press($viewer, KeyCode::End);
    Keys::type($viewer, ' list');
    ctrlS($viewer);
    expect($data->notes()[0]['path'])->toBe('Systems list')->and($data->review)->toBe([]);

    // Another change while the editor is open: it is picked up, or refused once.
    $ai->call('notes.rows.add', ['id' => $data->notes()[0]['id'], 'rows' => [['Name' => 'CRM', 'id' => 'c-1']]]);
    Keys::press($viewer, KeyCode::Enter);
    Keys::press($viewer, KeyCode::Enter);
    expect($data->message->text())->toContain('This table was changed elsewhere')->and(flat($viewer))->toContain('CRM');
});

it('picks up an AI\'s change while the table editor is open', function (): void {
    [$viewer, $data] = openTab($this, REVIEW);
    $ai = aiOf($this, $data);
    $note = $ai->call('notes.create', ['format' => 'table', 'title' => 'Systems', 'summary' => 'x', 'columns' => ['Name'], 'rows' => [['Name' => 'ERP']]])['note'];
    $viewer->tick();
    Keys::type($viewer, 'e');
    $ai->call('notes.rows.add', ['id' => $note['id'], 'rows' => [['Name' => 'CRM']]]);
    $editor = (fn (): ?TableEditor => $this->tableEditor)->bindTo($viewer->activeTab()->tab, get_parent_class($viewer->activeTab()->tab))();
    (new ReflectionProperty(TableEditor::class, 'checkedAt'))->setValue($editor, 0.0);
    $viewer->tick();

    expect(flat($viewer))->toContain('CRM')->toContain('(2 rows)');
});

it('keeps the full-screen view of an AI\'s request on the Project info tab', function (): void {
    [$viewer, $data] = openTab($this, INFO);
    $ai = aiOf($this, $data);
    $values = ['company' => 'Mattech', 'contacts' => [['Name' => 'Ada', 'id' => '42']]];
    $preview = $ai->call('project_info.update', ['values' => $values]);
    $ai->call('project_info.update', ['values' => $values, 'confirmation' => $preview['confirmation']]);
    $viewer->tick();
    expect(flat($viewer))->toContain('Project info (1)')->toContain('AI requests (v reads the first in full, to approve or deny it):');

    Keys::type($viewer, 'v');
    expect(flat($viewer))->toContain('claude-code (says so itself) asks')->toContain('Would become:')->toContain('Ada | 42');
    Keys::type($viewer, 'r');
    $viewer->tick();
    expect($data->infoRequests)->toBe([])->and(collect($data->info['fields'])->firstWhere('key', 'company')['value'] ?? '')->toBe('');
});

it('keeps the selected note in Review when an AI adds one above it', function (): void {
    [$viewer, $data] = openTab($this, REVIEW);
    $ai = aiOf($this, $data);
    $seen = $ai->call('notes.create', ['title' => 'M seen', 'summary' => 'x', 'body' => 'seen text'])['note'];
    $viewer->tick();
    $other = $ai->call('notes.create', ['title' => 'A unseen', 'summary' => 'x', 'body' => 'other text'])['note'];
    $viewer->tick();
    expect($data->review[0]['id'])->toBe($other['id'])->and(flat($viewer))->toContain('seen text')->not->toContain('other text');

    Keys::type($viewer, 'a');
    $viewer->tick();
    expect(array_column($data->review, 'id'))->toBe([$other['id']])->and($data->notes())->toHaveCount(2)->and($seen['id'])->not->toBe($other['id']);
});

it('does not approve or revert a version that was not on screen', function (string $key): void {
    [$viewer, $data] = openTab($this, REVIEW);
    $ai = aiOf($this, $data);
    $note = $ai->call('notes.create', ['title' => 'Keep', 'summary' => 'x', 'body' => 'first'])['note'];
    $viewer->tick();
    $confirm = function () use ($viewer, $key): void {
        Keys::type($viewer, $key);
        if ($key === 'r') {
            Keys::press($viewer, KeyCode::Right);
            Keys::press($viewer, KeyCode::Enter);
        }
    };

    // Changed after this screen loaded it: the service refuses.
    $ai->call('notes.update', ['id' => $note['id'], 'body' => 'second']);
    $confirm();
    expect($data->message->text())->toContain('was changed after it was shown');
    $viewer->tick();
    expect(array_column($data->review, 'id'))->toBe([$note['id']])->and(flat($viewer))->toContain('second');

    // Only just on screen: the key is not taken yet.
    Keys::type($viewer, $key);
    expect($data->message->text())->toContain('This only just came on screen: look at it first')->and($viewer->activeTab()->isEditing())->toBeFalse();
    looked($viewer);
    $confirm();
    $viewer->tick();
    expect($data->review)->toBe([]);
})->with(['a', 'r']);

it('does not delete a note that an AI asks to delete just before the user approves its change', function (): void {
    $this->cli->call('container.create', ['name' => 'Plain', 'kind' => 'project', 'protection' => 'none']);
    $note = $this->cli->call('notes.create', ['kind' => 'project', 'slug' => 'plain', 'title' => 'Keep', 'summary' => 'x', 'body' => 'mine'])['note'];
    [$viewer, $data] = openTab($this, REVIEW, 'project', 'plain');
    $ai = aiOf($this, $data);
    $ai->call('notes.update', ['id' => $note['id'], 'body' => 'changed']);
    $viewer->tick();
    $ai->call('notes.delete', ['id' => $note['id']]);
    Keys::type($viewer, 'a');
    $viewer->tick();

    expect($data->notes())->toHaveCount(1)->and(flat($viewer))->toContain('Deletion requested');
});

it('goes on to the next note at once after the user decided', function (): void {
    [$viewer, $data] = openTab($this, REVIEW);
    $ai = aiOf($this, $data);
    foreach (['One', 'Two', 'Three'] as $title) {
        $ai->call('notes.create', ['title' => $title, 'summary' => 'x', 'body' => $title.' text']);
    }
    $viewer->tick();
    looked($viewer);
    Keys::type($viewer, 'a');
    $viewer->tick();
    expect($data->review)->toHaveCount(2);

    // A second press at once is not for the note that only just came up; r and d ask first, so they are taken.
    Keys::type($viewer, 'a');
    $viewer->tick();
    expect($data->review)->toHaveCount(2)->and($data->message->text())->toContain('only just came on screen');
    Keys::type($viewer, 'r');
    expect($viewer->activeTab()->isEditing())->toBeTrue();
    Keys::press($viewer, KeyCode::Esc);
    foreach (range(1, 2) as $time) {
        looked($viewer);
        Keys::type($viewer, 'a');
        $viewer->tick();
    }
    expect($data->review)->toBe([]);
});

it('does not approve the first note of an empty list the moment it arrives', function (): void {
    [$viewer, $data] = openTab($this, REVIEW);
    $viewer->tick();
    aiOf($this, $data)->call('notes.create', ['title' => 'One', 'summary' => 'x', 'body' => 'y']);
    $viewer->tick();
    Keys::type($viewer, 'a');
    $viewer->tick();
    expect($data->review)->toHaveCount(1);
});

it('keeps the cursor in its row after the user\'s own change, also between rows that are the same', function (): void {
    [$viewer, $data] = openTab($this, INFO);
    Keys::press($viewer, KeyCode::Down, 3);
    Keys::type($viewer, 'e');
    Keys::type($viewer, 'aa');
    Keys::press($viewer, KeyCode::Up);
    foreach (['Ada', '42'] as $text) {
        Keys::press($viewer, KeyCode::Enter);
        Keys::type($viewer, $text);
        Keys::press($viewer, KeyCode::Enter);
        $viewer->tick();
        Keys::press($viewer, KeyCode::Right);
    }
    expect(collect($data->info['fields'])->firstWhere('key', 'contacts')['value']['rows'])->toBe([['Name' => 'Ada', 'id' => '42'], ['Name' => '', 'id' => '']]);
});

it('closes the table editor when its note is deleted', function (): void {
    [$viewer, $data] = openTab($this, REVIEW);
    $ai = aiOf($this, $data);
    $note = $ai->call('notes.create', ['format' => 'table', 'title' => 'Systems', 'summary' => 'x', 'columns' => ['Name'], 'rows' => [['Name' => 'one']]])['note'];
    $viewer->tick();
    looked($viewer);
    Keys::type($viewer, 'e');
    expect($viewer->activeTab()->isEditing())->toBeTrue();
    $ai->call('notes.delete', ['id' => $note['id']]);
    $editor = (fn (): ?TableEditor => $this->tableEditor)->bindTo($viewer->activeTab()->tab, get_parent_class($viewer->activeTab()->tab))();
    (new ReflectionProperty(TableEditor::class, 'checkedAt'))->setValue($editor, 0.0);
    $viewer->tick();
    expect($viewer->activeTab()->isEditing())->toBeFalse()->and($data->message->text())->toContain('The note is no longer there.');
});

it('selects another AI session when the selected last one leaves', function (): void {
    [$viewer, $data] = openTab($this, OVERVIEW);
    $ais = array_map(fn (int $number): RecordingCaller => aiOf($this, $data), range(1, 12));
    $viewer->tick();
    Keys::press($viewer, KeyCode::Down, 11);
    $before = substr_count(Render::text($viewer->build(), 80, 24), 'claude-code ');
    end($ais)->client->disconnect();
    $viewer->tick();
    $text = Render::text($viewer->build(), 80, 24);
    expect($data->sessions)->toHaveCount(11)->and($text)->toContain('▸ claude-code')->and(substr_count($text, 'claude-code '))->toBe($before);
});

it('counts the access tokens on a small Overview when they do not fit', function (): void {
    [$viewer, $data] = openTab($this, OVERVIEW);
    foreach (range(1, 8) as $number) {
        aiOf($this, $data);
    }
    $viewer->tick();
    $data->tokens = [['client' => 'codex', 'until' => '2026-12-28T10:00:00Z'], ['client' => 'codex', 'until' => '2026-12-28T11:00:00Z']];
    expect(Render::text($viewer->build(), 80, 24))->toContain('8 AI sessions · 2 access tokens')->toContain('▸ claude-code');
});

it('draws no control characters from what an AI wrote, on any tab', function (): void {
    $evil = "x\e]0;PWNED\x07y\u{9B}31m\u{202E}z";
    [$viewer, $data] = openTab($this, OVERVIEW);
    $ai = aiOf($this, $data, "bad\e[2Jname");
    $ai->call('notes.create', ['title' => "Title {$evil}", 'summary' => $evil, 'body' => $evil]);
    $ai->call('notes.create', ['format' => 'table', 'title' => 'Table', 'summary' => 'x', 'columns' => ['Name'], 'rows' => [['Name' => $evil]]]);
    $values = ['company' => $evil, 'about' => $evil, 'contacts' => [['Name' => $evil, 'id' => '1']]];
    $preview = $ai->call('project_info.update', ['values' => $values]);
    $ai->call('project_info.update', ['values' => $values, 'confirmation' => $preview['confirmation']]);
    $viewer->tick();
    $check = function () use ($viewer): string {
        $text = Render::text($viewer->build(), 140, 40);
        expect(preg_match('/[\x00-\x09\x0B-\x1F\x7F\x{80}-\x{9F}\x{202E}]/u', $text))->toBe(0);

        return $text;
    };
    expect($check())->toContain('bad');
    foreach (range(1, 6) as $tab) {
        Keys::press($viewer, KeyCode::Tab);
        $check();
        foreach (range(1, 2) as $row) {
            Keys::press($viewer, KeyCode::Down);
            $check();
        }
    }
    Keys::press($viewer, KeyCode::BackTab);
    Keys::type($viewer, 'v');
    expect($check())->toContain('Would become:')->toContain('PWNED');
    Keys::type($viewer, 'a');
    $viewer->tick();
    Keys::press($viewer, KeyCode::Home);
    expect($check())->toContain('PWNED');

    // The status line names the note.
    Keys::press($viewer, KeyCode::BackTab, 2);
    foreach (range(1, 2) as $note) {
        Keys::type($viewer, 'a');
        $said[] = $check();
        $viewer->tick();
    }
    expect(implode($said))->toContain("Approved 'Title x");
});

it('shows every AI session on the Overview of a small terminal, also with many spaces', function (): void {
    foreach (range(1, 6) as $number) {
        $this->cli->call('container.create', ['name' => "A space with quite a long name {$number}", 'kind' => 'space', 'protection' => 'none']);
        $this->cli->call('container.link', ['project' => 'acme', 'space' => "a-space-with-quite-a-long-name-{$number}"]);
    }
    [$viewer, $data] = openTab($this, OVERVIEW);
    foreach (range(1, 3) as $number) {
        aiOf($this, $data);
    }
    $viewer->tick();
    $text = Render::text($viewer->build(), 80, 24);
    expect(substr_count($text, 'claude-code '))->toBeGreaterThanOrEqual(3)->and($text)->toContain('▸ claude-code')->toContain('AI access')->toContain('AI activity');

    // More than fit: the selected one stays in sight.
    foreach (range(1, 12) as $number) {
        aiOf($this, $data);
    }
    $viewer->tick();
    Keys::press($viewer, KeyCode::Down, 14);
    expect(Render::text($viewer->build(), 80, 24))->toContain('▸ claude-code')->toContain('(self-named): 15');
});

it('keeps refusing a table\'s title and summary after an AI changed them', function (): void {
    [$viewer, $data] = openTab($this, REVIEW);
    $ai = aiOf($this, $data);
    $note = $ai->call('notes.create', ['format' => 'table', 'title' => 'Systems', 'summary' => 'old', 'columns' => ['Name'], 'rows' => [['Name' => 'ERP']]])['note'];
    $viewer->tick();
    Keys::type($viewer, 'e');
    Keys::type($viewer, 'e');
    $ai->call('notes.update', ['id' => $note['id'], 'summary' => 'from the AI']);
    foreach (range(1, 2) as $time) {
        ctrlS($viewer);
        expect($data->message->text())->toContain('after you opened this form');
    }
    expect($ai->call('notes.get', ['id' => $note['id']])['note']['summary'])->toBe('from the AI');
});

it('keeps the table cursor on its row and names the row it deletes', function (): void {
    [$viewer, $data] = openTab($this, REVIEW);
    $ai = aiOf($this, $data);
    $note = $ai->call('notes.create', ['format' => 'table', 'title' => 'Systems', 'summary' => 'x', 'columns' => ['Name'], 'rows' => [['Name' => 'one'], ['Name' => 'two'], ['Name' => 'three'], ['Name' => 'four']]])['note'];
    $viewer->tick();
    Keys::type($viewer, 'e');
    Keys::press($viewer, KeyCode::Down, 2);
    $ai->call('notes.rows.delete', ['id' => $note['id'], 'row_ids' => [$ai->call('notes.get', ['id' => $note['id']])['note']['table']['rows'][0]['id']]]);
    $editor = (fn (): ?TableEditor => $this->tableEditor)->bindTo($viewer->activeTab()->tab, get_parent_class($viewer->activeTab()->tab))();
    (new ReflectionProperty(TableEditor::class, 'checkedAt'))->setValue($editor, 0.0);
    $viewer->tick();
    Keys::press($viewer, KeyCode::Delete);

    expect($editor->cursor())->toBe([1, 0])->and(flat($viewer))->toContain('Delete row 2 (three)?');
});

it('closes the table editor when its field is gone, and says so', function (): void {
    [$viewer, $data] = openTab($this, INFO);
    Keys::press($viewer, KeyCode::Down, 3);
    Keys::type($viewer, 'e');
    expect($viewer->activeTab()->isEditing())->toBeTrue();
    $template = collect($this->dashboard->call('template.list')['templates'])->firstWhere('slug', 'customer');
    $template['fields'] = array_values(array_filter($template['fields'], fn (array $field): bool => $field['key'] !== 'contacts'));
    $this->dashboard->call('template.save', ['template' => $template]);
    $data->saveInfo(['company' => 'Mattech']);
    $editor = (fn (): ?TableEditor => $this->tableEditor)->bindTo($viewer->activeTab()->tab, get_parent_class($viewer->activeTab()->tab))();
    (new ReflectionProperty(TableEditor::class, 'checkedAt'))->setValue($editor, 0.0);
    $viewer->tick();

    expect($viewer->activeTab()->isEditing())->toBeFalse()->and($data->message->text())->toContain('The table was closed: The project no longer has this field.');
});

it('says why a space\'s notes close, and that what was typed is not saved', function (Closure $close, string $why): void {
    [$viewer, $data] = openTab($this, SPACES);
    Keys::press($viewer, KeyCode::Down);
    Keys::press($viewer, KeyCode::Enter);
    Keys::type($viewer, 'n');
    Keys::type($viewer, 'Half a title');
    expect($viewer->activeTab()->isEditing())->toBeTrue();
    $close($this);
    $viewer->tick();

    expect($viewer->activeTab()->isEditing())->toBeFalse()
        ->and($data->message->text())->toContain($why)->toContain('What you were typing was not saved.');
})->with([
    'unlinked' => [fn (object $test) => $test->cli->call('container.unlink', ['project' => 'acme', 'space' => 'team']), 'no longer linked'],
    'locked' => [fn (object $test) => $test->cli->call('lock', ['kind' => 'space', 'slug' => 'team']), 'was locked'],
]);

it('saves an info field not over a change made meanwhile, and takes an unchanged one as it is', function (): void {
    [$viewer, $data] = openTab($this, INFO);
    $data->saveInfo(['about' => 'first', 'company' => 'Mattech']);
    $viewer->tick();
    Keys::press($viewer, KeyCode::Enter);
    Keys::press($viewer, KeyCode::Enter);
    expect($viewer->activeTab()->isEditing())->toBeFalse()->and($data->message->text())->toBe("'Company' stays as it is.");

    Keys::press($viewer, KeyCode::Down);
    Keys::type($viewer, 'e');
    Keys::type($viewer, ' mine');
    $data->saveInfo(['about' => 'from elsewhere']);
    foreach (range(1, 2) as $time) {
        ctrlS($viewer);
        expect($data->message->text())->toContain('was changed elsewhere after you opened it')->and($viewer->activeTab()->isEditing())->toBeTrue();
    }
    expect(collect($data->info['fields'])->firstWhere('key', 'about')['value'])->toBe('from elsewhere');
});
