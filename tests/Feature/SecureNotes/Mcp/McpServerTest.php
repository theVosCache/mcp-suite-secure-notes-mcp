<?php

declare(strict_types=1);

use App\Commands\SkillShowCommand;
use App\SecureNotes\Client\ServiceCaller;
use App\SecureNotes\Client\Unlocker;
use App\SecureNotes\Crypto\Unlock\UnlockCredentials;
use App\SecureNotes\Mcp\NotesMcpServer;
use App\SecureNotes\Tui\ApiBackend;
use App\SecureNotes\Tui\Dashboard\DashboardData;
use App\SecureNotes\Tui\Dashboard\DashboardScreen;
use App\SecureNotes\Tui\Launch\Launcher;
use App\SecureNotes\Tui\Launch\LaunchRunner;
use Laravel\Mcp\Server\Attributes\Name;
use PhpTui\Term\Event\CharKeyEvent;
use PhpTui\Term\KeyCode;
use PhpTui\Term\KeyModifiers;
use Tests\Support\McpSession;
use Tests\Support\Processes as Tool;
use TheVosCache\McpSuite\Tui\Testing\Keys;
use TheVosCache\McpSuite\Tui\Testing\Render;

const PICK_TOOLS = ['access_request', 'access_status', 'securenotes_info', 'target_use', 'targets_list'];
const NOTE_TOOLS = ['notes_create', 'notes_delete', 'notes_get', 'notes_index', 'notes_list', 'notes_row_update', 'notes_rows_add', 'notes_rows_delete', 'notes_update', 'project_info', 'project_info_update'];

beforeEach(function (): void {
    Tool::serve($this->home);
    Tool::cli($this->home, ['keyring:create'], [], "keyring password\nkeyring password\n");
    Tool::cli($this->home, ['project:create', 'Acme']);
    Tool::cli($this->home, ['space:create', 'Team', '--protection=none']);
    Tool::cli($this->home, ['link', 'acme', 'team', '--write']);
});

/** @return list<string> */
function mcpToolNames(McpSession $session): array
{
    $names = array_column($session->tools(), 'name');
    sort($names);

    return $names;
}

/**
 * @param  list<string>  $names
 * @return list<string>
 */
function sortedTools(array $names): array
{
    sort($names);

    return $names;
}

function openAcme(string $home): Unlocker
{
    $unlocker = new Unlocker(new ServiceCaller(Tool::client($home, 'viewer')));
    $unlocker->open('project', 'acme');
    $unlocker->unlock(UnlockCredentials::typed('keyring password'));

    return $unlocker;
}

it('starts with only the pick tools; the two that pick always load', function (): void {
    $session = new McpSession($this->home);
    $init = $session->initialize();

    expect($init['capabilities']['tools']['listChanged'])->toBeTrue()
        ->and(mcpToolNames($session))->toBe(PICK_TOOLS)
        ->and(collect($session->tools())->whereIn('name', ['targets_list', 'target_use'])->pluck('_meta.anthropic/alwaysLoad')->all())->toBe([true, true]);
});

it('refuses a notes tool before a pick, with what to pick from', function (): void {
    $session = new McpSession($this->home);
    $session->initialize();

    $answer = $session->call('notes_index');

    expect($answer['isError'])->toBeTrue()
        ->and($answer['content'][0]['text'])->toContain('target_use')->toContain('project acme')->toContain('space team');
});

it('lists the notes tools after target_use, and tells the client', function (): void {
    $this->tui = openAcme($this->home);
    $session = new McpSession($this->home);
    $session->initialize();

    $picked = $session->text('target_use', ['code' => $this->tui->code]);
    $notified = $session->notifications !== [] ? $session->notifications : [$session->receive(2.0)];

    expect($picked)->toContain('Picked project acme')->toContain('viewer\'s code')->toContain('team (write)')->not->toContain($this->tui->code)
        ->and(array_column($notified, 'method'))->toContain('notifications/tools/list_changed')
        ->and(mcpToolNames($session))->toBe(sortedTools([...NOTE_TOOLS, ...PICK_TOOLS]))
        ->and($session->request('tools/list')['result'])->not->toHaveKey('nextCursor');
});

it('reads and writes notes through the service once the user unlocked the project, unreviewed through a project', function (): void {
    $this->tui = openAcme($this->home); // kept: a TUI that goes away locks its project
    $session = new McpSession($this->home);
    $session->initialize('claude-code');
    $session->text('target_use', ['code' => $this->tui->code]);

    $created = json_decode($session->text('notes_create', ['title' => 'Deploy', 'summary' => 'How acme deploys.', 'body' => 'Run the pipeline.']), true);
    $inSpace = json_decode($session->text('notes_create', ['space' => 'team', 'title' => 'Standards', 'summary' => 'Team standards.', 'body' => 'Use Pint.']), true);
    $index = json_decode($session->text('notes_index'), true);

    expect($created['note']['title'])->toBe('Deploy')
        ->and($inSpace['note']['title'])->toBe('Standards')
        ->and($index['project']['notes'][0])->toMatchArray(['unreviewed' => true, 'written_by' => 'claude-code'])
        ->and(collect($index['spaces'])->firstWhere('slug', 'team')['notes'][0]['path'])->toBe('Standards');
});

it('asks for the viewer\'s code when a project is picked by slug without a token', function (): void {
    $session = new McpSession($this->home);
    $session->initialize();

    $answer = $session->call('target_use', ['kind' => 'project', 'slug' => 'acme']);

    expect($answer['isError'])->toBeTrue()
        ->and($answer['content'][0]['text'])->toContain('code its viewer shows');
});

it('says the code ended when the viewer locks, and works again with the new code', function (): void {
    $tui = openAcme($this->home);
    $session = new McpSession($this->home);
    $session->initialize();
    $session->text('target_use', ['code' => $tui->code]);

    $tui->lock();
    $answer = $session->call('notes_index');
    expect($answer['isError'])->toBeTrue()
        ->and($answer['content'][0]['text'])->toContain('locked')->toContain('new code');

    $tui->unlock(UnlockCredentials::typed('keyring password'));
    $session->text('target_use', ['code' => $tui->code]);
    expect($session->text('notes_index'))->toContain('"project"');
});

it('refuses a write through the project into a read-only space', function (): void {
    Tool::cli($this->home, ['link', 'acme', 'team']);
    $this->tui = openAcme($this->home); // kept: a TUI that goes away locks its project
    $session = new McpSession($this->home);
    $session->initialize();
    $session->text('target_use', ['code' => $this->tui->code]);

    $answer = $session->call('notes_create', ['space' => 'team', 'title' => 'X', 'summary' => 'x', 'body' => 'y']);

    expect($answer['isError'])->toBeTrue()->and($answer['content'][0]['text'])->toContain('may only read');
});

it('writes nothing but the protocol to stdout and logs AI calls without arguments', function (): void {
    $this->tui = openAcme($this->home); // kept: a TUI that goes away locks its project
    $session = new McpSession($this->home);
    $session->initialize('claude-code');
    $session->text('target_use', ['code' => $this->tui->code]);
    $session->text('notes_create', ['title' => 'Secret plan', 'summary' => 'Plan.', 'body' => 'Some private text.']);

    $log = (string) file_get_contents($this->home.'/log.jsonl');
    expect($session->lastLine)->toStartWith('{')
        ->and($log)->toContain('"method":"notes.create"')->toContain('"client":"claude-code"')
        ->and($log)->not->toContain('Some private text')->not->toContain('Secret plan');
});

it('names every tool in its skill and its instructions', function (): void {
    $skill = SkillShowCommand::text();
    foreach (NotesMcpServer::TOOLS as $class) {
        $name = (new ReflectionClass($class))->getAttributes(Name::class)[0]->newInstance()->value;
        expect($skill)->toContain("`{$name}`");
    }
});

it('says the code ended once after the service restarted, and does not pick by code again', function (): void {
    $this->tui = openAcme($this->home);
    $session = new McpSession($this->home);
    $session->initialize();
    $session->text('target_use', ['code' => $this->tui->code]);

    Tool::cli($this->home, ['stop']);
    Tool::waitFor(fn (): bool => ! file_exists(Tool::socket($this->home)), 5.0);

    $answer = $session->call('notes_index');
    expect($answer['isError'])->toBeTrue()
        ->and($answer['content'][0]['text'])->toContain('restarted')->toContain('new code');

    // Said once: then the session simply has no pick.
    $again = $session->call('notes_index');
    expect($again['isError'])->toBeTrue()
        ->and($again['content'][0]['text'])->toContain('target_use')->not->toContain('restarted');
});

it('says the code ended after a restart also when a tool without a pick met the restart first, and not after a new pick', function (): void {
    $this->tui = openAcme($this->home);
    $session = new McpSession($this->home);
    $session->initialize();
    $session->text('target_use', ['code' => $this->tui->code]);

    Tool::cli($this->home, ['stop']);
    Tool::waitFor(fn (): bool => ! file_exists(Tool::socket($this->home)), 5.0);
    expect($session->text('securenotes_info'))->toContain('pick: none');

    $answer = $session->call('notes_index');
    expect($answer['isError'])->toBeTrue()
        ->and($answer['content'][0]['text'])->toContain('restarted')->toContain('new code');

    // A new pick after a restart: nothing more is said about the old one.
    $this->tui = openAcme($this->home);
    $session->text('target_use', ['code' => $this->tui->code]);
    Tool::cli($this->home, ['stop']);
    Tool::waitFor(fn (): bool => ! file_exists(Tool::socket($this->home)), 5.0);
    $session->text('targets_list');
    $this->tui = openAcme($this->home);
    $session->text('target_use', ['code' => $this->tui->code]);
    expect($session->text('notes_index'))->toContain('"project"');
});

it('shows which viewers are unlocked and how to pick, and never puts the code in a tool result', function (): void {
    $this->tui = openAcme($this->home);
    $session = new McpSession($this->home);
    $session->initialize();

    $listed = json_decode($session->text('targets_list'), true);
    $noPick = $session->call('notes_index')['content'][0]['text'];
    $picked = $session->text('target_use', ['code' => $this->tui->code]);
    $info = $session->text('securenotes_info');
    $again = $session->text('targets_list');

    expect(collect($listed['containers'])->firstWhere('slug', 'acme'))->toMatchArray(['viewer_unlocked' => true, 'token' => false])
        ->and($listed['how_to_pick'])->toContain('code')->toContain('never guess')
        ->and($noPick)->toContain('code the viewer shows')->toContain('project acme (its viewer is unlocked)')
        ->and($info)->toContain("project acme, through its viewer's code");
    foreach ([$picked, $info, $again, $noPick] as $text) {
        expect($text)->not->toContain($this->tui->code)->not->toContain(str_replace('-', '', $this->tui->code));
    }
});

it('says why the code ended, each reason in its own words, and lists the pick tools again', function (string $how, string $words): void {
    $this->tui = openAcme($this->home);
    $session = new McpSession($this->home);
    $session->initialize();
    $session->text('target_use', ['code' => $this->tui->code]);

    if ($how === 'renew') {
        $this->tui->renewCode();
    } else {
        // Only the viewer's own connection lists and drops its sessions.
        $viewer = (fn () => $this->service)->call($this->tui);
        $viewer->call('tui.ai.drop', ['id' => $viewer->call('tui.ai.list')['sessions'][0]['id']]);
    }

    $answer = $session->call('notes_index');
    expect($answer['isError'])->toBeTrue()
        ->and($answer['content'][0]['text'])->toContain($words)
        ->and(mcpToolNames($session))->toBe(PICK_TOOLS);
})->with([
    'a new code' => ['renew', 'made a new code'],
    'dropped' => ['drop', 'dropped this session'],
]);

it('binds two MCP processes on their own, as the gateway starts one per session', function (): void {
    $this->tui = openAcme($this->home);
    $this->space = new Unlocker(new ServiceCaller(Tool::client($this->home, 'viewer')));
    $this->space->open('space', 'team');
    $first = new McpSession($this->home);
    $first->initialize('claude-code');
    $second = new McpSession($this->home);
    $second->initialize('codex');

    $first->text('target_use', ['code' => $this->tui->code]);
    $second->text('target_use', ['code' => $this->space->code]);
    $this->tui->lock();

    expect($first->call('notes_index')['content'][0]['text'])->toContain('locked')
        ->and($second->text('notes_index'))->toContain('"space"');
});

it('installs its skill for Claude Code', function (): void {
    $folder = $this->home.'/skills';

    expect(Tool::cli($this->home, ['skill:install', "--folder={$folder}"])->getExitCode())->toBe(0)
        ->and((string) file_get_contents("{$folder}/securenotes/SKILL.md"))->toBe(SkillShowCommand::text())
        ->and(Tool::cli($this->home, ['skill:show'])->getOutput())->toContain('name: securenotes');
});

it('passes an explicit empty folder on, so a note moves out of its folder, and lets the service refuse an empty title', function (): void {
    $this->tui = openAcme($this->home);
    $session = new McpSession($this->home);
    $session->initialize();
    $session->text('target_use', ['code' => $this->tui->code]);
    $note = json_decode($session->text('notes_create', ['folder' => 'how-to', 'title' => 'Deploy', 'summary' => 'How to deploy.', 'body' => 'Run it.']), true)['note'];

    $moved = json_decode($session->text('notes_update', ['id' => $note['id'], 'folder' => '']), true)['note'];
    $fetched = json_decode($session->text('notes_get', ['id' => $note['id']]), true)['note'];
    $emptyTitle = $session->call('notes_update', ['id' => $note['id'], 'title' => '']);

    expect($note['folder'])->toBe('how-to')
        ->and($moved['folder'] ?? null)->toBeNull()
        ->and($fetched['folder'] ?? null)->toBeNull()
        ->and($emptyTitle['isError'])->toBeTrue()
        ->and(json_decode($session->text('notes_get', ['id' => $note['id']]), true)['note']['title'])->toBe('Deploy');
});

it('asks for access, is approved in the dashboard, and then reads the locked project without its TUI', function (): void {
    $session = new McpSession($this->home);
    $session->initialize('claude-code');
    $asked = $session->text('access_request', ['project' => 'acme', 'duration' => '8h', 'reason' => 'Read the notes.']);
    preg_match('/code ([A-Z0-9]{3}-[A-Z0-9]{3})/', $asked, $code);
    expect($code)->not->toBe([]);

    $data = new DashboardData(new ApiBackend(Tool::client($this->home, 'dashboard')));
    $launcher = new Launcher(new class implements LaunchRunner
    {
        public function run(array $command): array
        {
            return ['exit' => 0, 'error' => ''];
        }

        public function runInTerminal(array $command): int
        {
            return 0;
        }
    }, $this->home);
    $viewer = DashboardScreen::viewer($data, $launcher, fn (Closure $work, ?string $notice = null): mixed => $work());
    Keys::type($viewer, 'keyring password');
    Keys::press($viewer, KeyCode::Enter);
    Keys::press($viewer, KeyCode::Tab);
    expect(Render::text($viewer->build(), 120))->toContain($code[1]);
    Keys::type($viewer, 'a');
    Keys::type($viewer, 'keyring password');
    $viewer->handle(CharKeyEvent::new('s', KeyModifiers::CONTROL));
    $viewer->tick();
    expect(Render::text($viewer->build(), 120))->toContain('token');

    $session->text('target_use', ['kind' => 'project', 'slug' => 'acme']);
    $index = $session->call('notes_index');
    $status = json_decode($session->text('access_status'), true);

    expect($index['isError'] ?? false)->toBeFalse()
        ->and($index['content'][0]['text'])->toContain('"project"')
        ->and($status['holding_keys_for'])->toBe('acme')
        ->and(collect(Tool::client($this->home)->call('container.list')['containers'])->firstWhere('slug', 'acme')['locked'])->toBeTrue();
});
