<?php

declare(strict_types=1);

use App\SecureNotes\Actions\HardwareKeys\AddHardwareKey;
use App\SecureNotes\Client\KeyringEditor;
use App\SecureNotes\Containers\ContainerPaths;
use App\SecureNotes\Containers\ContainerStore;
use App\SecureNotes\Crypto\Keyring\Keyring;
use App\SecureNotes\Crypto\Unlock\Credentials;
use App\SecureNotes\Crypto\Unlock\Fido2\Fido2Runner;
use App\SecureNotes\Crypto\Unlock\UnlockCredentials;
use App\SecureNotes\Data\ContainerConfig;
use App\SecureNotes\Enums\Protection;
use App\SecureNotes\Server\Access\AccessToken;
use App\SecureNotes\Tui\ApiBackend;
use App\SecureNotes\Tui\Backend;
use App\SecureNotes\Tui\Viewer\ContainerLock;
use App\SecureNotes\Tui\Viewer\ViewerData;
use App\SecureNotes\Tui\Viewer\ViewerScreen;
use PhpTui\Term\Event\CharKeyEvent;
use PhpTui\Term\KeyCode;
use PhpTui\Term\KeyModifiers;
use Tests\Support\FailingBackend;
use Tests\Support\FakeFido2Runner;
use Tests\Support\InProcess;
use Tests\Support\InProcessBackend;
use Tests\Support\Processes as Tool;
use TheVosCache\McpSuite\Tui\Notifier;
use TheVosCache\McpSuite\Tui\TabbedViewer;
use TheVosCache\McpSuite\Tui\Testing\Keys;
use TheVosCache\McpSuite\Tui\Testing\Render;

const NAME = 0;
const TEMPLATE = 1;
const PROTECTION = 2;
const FIRST_SPACE = 3;

beforeEach(function (): void {
    $this->key = new FakeFido2Runner;
    app()->instance(Fido2Runner::class, $this->key);
    $this->svc = new InProcess;
    $this->cli = $this->svc->client('cli');
    (new KeyringEditor($this->cli))->create('keyring password');
    $this->cli->call('container.create', ['name' => 'Acme', 'kind' => 'project', 'protection' => 'keyring']);
    $this->cli->call('container.create', ['name' => 'Other', 'kind' => 'project', 'protection' => 'none']);
    $this->cli->call('container.create', ['name' => 'Team', 'kind' => 'space', 'protection' => 'none']);
    $this->cli->call('container.create', ['name' => 'Docs', 'kind' => 'space', 'protection' => 'none']);
    $this->cli->call('container.link', ['project' => 'acme', 'space' => 'team', 'mode' => 'read']);
    $this->terminal = [];
});

/** @return array{TabbedViewer, ViewerData, InProcessBackend} a viewer on this row of its Settings tab */
function settingsOf(object $test, int $row, string $slug = 'acme'): array
{
    $backend = new InProcessBackend($test->svc->client('viewer'));
    $data = new ViewerData($backend, 'project', $slug, notifier: new Notifier(fn (string $out) => null));
    $data->open();
    $viewer = ViewerScreen::viewer($data, function (Closure $work, ?string $notice = null) use ($test): mixed {
        $test->terminal[] = $notice;

        return $work();
    });
    if ($viewer->showsLockScreen()) {
        openScreen($viewer);
    }
    Keys::press($viewer, KeyCode::BackTab);
    Keys::press($viewer, KeyCode::Down, $row);

    return [$viewer, $data, $backend];
}

function storedProject(string $slug): ContainerConfig
{
    return app(ContainerStore::class)->find($slug);
}

function submitForm(TabbedViewer $viewer): void
{
    $viewer->handle(CharKeyEvent::new('s', KeyModifiers::CONTROL));
    $viewer->tick();
}

function shown(TabbedViewer $viewer): string
{
    return trim((string) preg_replace('/[\s│]+/u', ' ', Render::text($viewer->build(), 140, 40)));
}

/** Picks a protection in the first form, by how many times Right is pressed. */
function pickProtection(TabbedViewer $viewer, int $right): void
{
    Keys::press($viewer, KeyCode::Enter);
    Keys::press($viewer, KeyCode::Right, $right);
    submitForm($viewer);
}

it('lists every setting with its value, and explains the selected one', function (): void {
    [$viewer] = settingsOf($this, NAME);
    expect(shown($viewer))->toContain('Settings')->toContain('Name Acme')->toContain('Template none')->toContain('Protection keyring')
        ->toContain('Space: Team read')->toContain('Link a space')->toContain('About this setting')->toContain('Enter renames the project.');
    Keys::press($viewer, KeyCode::Down, FIRST_SPACE);
    expect(shown($viewer))->toContain('Enter switches between read and write');
});

it('renames the project, also in the title and for an AI', function (): void {
    [$viewer, $data] = settingsOf($this, NAME);
    Keys::press($viewer, KeyCode::Enter);
    Keys::type($viewer, ' Holding');
    Keys::press($viewer, KeyCode::Enter);
    $viewer->tick();

    expect(storedProject('acme')->name)->toBe('Acme Holding')
        ->and(explode("\n", Render::text($viewer->build(), 120))[0])->toContain('Project Acme Holding')
        ->and($data->index['project']['name'])->toBe('Acme Holding');
});

it('says why a name is refused and keeps the form', function (): void {
    [$viewer] = settingsOf($this, NAME);
    Keys::press($viewer, KeyCode::Enter);
    $viewer->handle(CharKeyEvent::new('u', KeyModifiers::CONTROL));
    Keys::press($viewer, KeyCode::Enter);
    $viewer->tick();

    expect($viewer->activeTab()->isEditing())->toBeTrue()->and(storedProject('acme')->name)->toBe('Acme')->and(shown($viewer))->toContain('Service');
});

it('changes the template: new fields appear, filled ones stay, no space is linked, and none takes it away', function (): void {
    foreach (['Customer' => 'company', 'Tool' => 'stack'] as $name => $key) {
        $template = $this->cli->call('template.create', ['name' => $name])['template'];
        $this->cli->call('template.save', ['template' => [...$template, 'links' => ['docs'], 'fields' => [['key' => $key, 'label' => ucfirst($key), 'type' => 'text']]]]);
    }
    [$viewer, $data] = settingsOf($this, TEMPLATE);
    $pick = function (string $slug) use ($viewer): void {
        Keys::press($viewer, KeyCode::Enter);
        expect(shown($viewer))->toContain('Templates: ')->toContain('customer')->toContain('tool');
        Keys::press($viewer, KeyCode::Backspace, 10);
        Keys::type($viewer, $slug);
        Keys::press($viewer, KeyCode::Enter);
        $viewer->tick();
    };
    $pick('customer');
    expect(array_column($data->info['fields'], 'key'))->toBe(['company'])->and($data->message->text())->toBe('The template is now: Customer.');
    $data->saveInfo(['company' => 'Mattech']);
    $viewer->tick();

    $pick('tool');
    expect(array_column($data->info['fields'], 'value', 'key'))->toBe(['stack' => '', 'company' => 'Mattech'])
        ->and(array_column($data->spaces(), 'slug'))->toBe(['team']);

    $pick('');
    expect($data->info['template'])->toBeNull()->and(storedProject('acme')->template())->toBeNull();
});

it('keeps a template whose slug is a number when the form is sent unchanged', function (): void {
    foreach (['2024', '2025'] as $name) {
        $this->cli->call('template.create', ['name' => $name]);
    }
    $this->cli->call('container.template', ['slug' => 'acme', 'template' => '2025']);
    [$viewer, $data] = settingsOf($this, TEMPLATE);
    Keys::press($viewer, KeyCode::Enter);
    submitForm($viewer);

    expect($data->info['template']['slug'])->toBe('2025');
});

it('switches a link, unlinks after asking, and links another space', function (): void {
    [$viewer, $data] = settingsOf($this, FIRST_SPACE);
    Keys::press($viewer, KeyCode::Enter);
    $viewer->tick();
    expect($data->spaces()[0]['mode'])->toBe('write')->and($data->message->text())->toBe("'Team' is now linked write.");

    Keys::type($viewer, 'd');
    Keys::press($viewer, KeyCode::Enter);
    $viewer->tick();
    expect($data->spaces())->toHaveCount(1, 'Cancel is chosen first');
    Keys::press($viewer, KeyCode::Delete);
    Keys::press($viewer, KeyCode::Right);
    Keys::press($viewer, KeyCode::Enter);
    $viewer->tick();
    expect($data->spaces())->toBe([]);

    // The row under it is now "Link a space".
    Keys::press($viewer, KeyCode::Enter);
    expect(shown($viewer))->toContain('Not linked yet: docs, team.');
    Keys::type($viewer, 'docs');
    Keys::press($viewer, KeyCode::Tab);
    Keys::press($viewer, KeyCode::Right);
    submitForm($viewer);
    expect($data->spaces())->toHaveCount(1)->and($data->spaces()[0])->toMatchArray(['slug' => 'docs', 'mode' => 'write'])
        ->and(shown($viewer))->toContain('Space: Docs write');
});

it('says so when there is nothing left to link', function (): void {
    $this->cli->call('container.link', ['project' => 'acme', 'space' => 'docs']);
    [$viewer, $data] = settingsOf($this, FIRST_SPACE + 2);
    Keys::press($viewer, KeyCode::Enter);
    expect($data->message->text())->toBe('There is no other space to link.')->and($viewer->activeTab()->isEditing())->toBeFalse();
});

it('gives the project its own password after the keyring\'s, and shows the recovery key once', function (): void {
    [$viewer, $data, $backend] = settingsOf($this, PROTECTION);
    $data->act('notes.create', ['title' => 'One', 'summary' => 'x', 'body' => 'y']);
    pickProtection($viewer, 0);
    expect(shown($viewer))->toContain('Protect it with: own password')->toContain('Keyring password or recovery key *')->toContain('The same password again');

    Keys::type($viewer, 'wrong password');
    Keys::press($viewer, KeyCode::Tab);
    Keys::type($viewer, 'own password');
    Keys::press($viewer, KeyCode::Tab);
    Keys::type($viewer, 'own password');
    submitForm($viewer);
    expect($data->message->text())->toBe('Wrong password or recovery key.')->and(storedProject('acme')->protection)->toBe(Protection::Keyring);

    Keys::type($viewer, 'keyring password');
    Keys::press($viewer, KeyCode::Tab);
    Keys::type($viewer, 'own password');
    Keys::press($viewer, KeyCode::Tab);
    Keys::type($viewer, 'another password');
    submitForm($viewer);
    expect($data->message->text())->toBe('The passwords do not match.')->and(storedProject('acme')->protection)->toBe(Protection::Keyring);

    foreach (['keyring password', 'own password', 'own password'] as $secret) {
        Keys::type($viewer, $secret);
        Keys::press($viewer, KeyCode::Tab);
    }
    submitForm($viewer);
    // The key first: nothing changes before the user typed its end, and Enter alone does not take it away.
    Keys::press($viewer, KeyCode::Enter);
    expect(storedProject('acme')->protection)->toBe(Protection::Keyring)->and(shown($viewer))->toContain('Recovery key: write it down now');
    $recovery = typeRecoveryKey($viewer);
    $viewer->tick();
    expect(storedProject('acme')->protection)->toBe(Protection::Own)
        ->and($viewer->showsLockScreen())->toBeFalse()
        ->and($data->notes())->toHaveCount(1)
        ->and($backend->caller->transcript())->not->toContain('own password')->not->toContain('keyring password')->not->toContain($recovery)
        ->and(shown($viewer))->not->toContain($recovery)->toContain('Protection own password');

    Keys::press($viewer, KeyCode::Esc);
    openScreen($viewer, 'own password');
    expect($viewer->showsLockScreen())->toBeFalse();
    Keys::press($viewer, KeyCode::Esc);
    openScreen($viewer, $recovery);
    expect($viewer->showsLockScreen())->toBeFalse()->and($data->notes())->toHaveCount(1);
});

/** Fills in the change to an own password, up to its recovery key. */
function askOwnPassword(TabbedViewer $viewer): void
{
    pickProtection($viewer, 0);
    foreach (['keyring password', 'own password', 'own password'] as $secret) {
        Keys::type($viewer, $secret);
        Keys::press($viewer, KeyCode::Tab);
    }
    submitForm($viewer);
}

it('changes nothing when the user stops at the recovery key, or a lock takes the screen away', function (Closure $stop): void {
    [$viewer] = settingsOf($this, PROTECTION);
    askOwnPassword($viewer);
    expect(shown($viewer))->toContain('Recovery key: write it down now');
    $stop($this, $viewer);
    $viewer->tick();

    expect(storedProject('acme')->protection)->toBe(Protection::Keyring);
    if ($viewer->showsLockScreen()) {
        openScreen($viewer);
    }
    expect($viewer->showsLockScreen())->toBeFalse()->and($viewer->activeTab()->isEditing())->toBeFalse();
})->with([
    'Esc' => [fn (object $test, TabbedViewer $viewer) => Keys::press($viewer, KeyCode::Esc)],
    'a lock' => [fn (object $test, TabbedViewer $viewer) => $test->cli->call('lock')],
]);

/**
 * A viewer on its Protection row whose service makes a protection change, but whose answer gets lost.
 *
 * @return array{TabbedViewer, ViewerData}
 */
function losingAnswers(object $test, bool $alsoAfter): array
{
    $backend = new class(new InProcessBackend($test->svc->client('viewer')), $alsoAfter) implements Backend
    {
        public bool $gone = false;

        public function __construct(private readonly InProcessBackend $backend, private readonly bool $alsoAfter) {}

        public function call(string $method, array $params = []): array
        {
            throw_if($this->gone && $this->alsoAfter, RuntimeException::class, 'The service did not answer.');
            $answer = $this->backend->call($method, $params);
            if ($method === 'container.protection') {
                $this->gone = true;

                throw new RuntimeException('The service did not answer.');
            }

            return $answer;
        }

        public function events(): array
        {
            return $this->backend->events();
        }
    };
    $data = new ViewerData($backend, 'project', 'acme', notifier: new Notifier(fn (string $out) => null));
    $data->open();
    $viewer = ViewerScreen::viewer($data, fn (Closure $work, ?string $notice = null): mixed => $work());
    openScreen($viewer);
    Keys::press($viewer, KeyCode::BackTab);
    Keys::press($viewer, KeyCode::Down, PROTECTION);

    return [$viewer, $data];
}

it('finds out that a change was made when its answer got lost', function (): void {
    [$viewer, $data] = losingAnswers($this, alsoAfter: false);
    askOwnPassword($viewer);
    $recovery = typeRecoveryKey($viewer);
    expect(storedProject('acme')->protection)->toBe(Protection::Own)
        ->and($data->message->text())->toBe('The project now uses: own password.')
        ->and(Render::text($viewer->build(), 80, 24))->not->toContain('Nothing is changed before that');
    Keys::press($viewer, KeyCode::Esc);
    openScreen($viewer, $recovery);
    expect($viewer->showsLockScreen())->toBeFalse();
});

it('says that a change may have been made when the service stays silent', function (int $right, string $label): void {
    [$viewer] = losingAnswers($this, alsoAfter: true);
    if ($right === 0) {
        askOwnPassword($viewer);
        typeRecoveryKey($viewer);
    } else {
        pickProtection($viewer, $right);
        Keys::type($viewer, 'keyring password');
        $viewer->handle(CharKeyEvent::new('s', KeyModifiers::CONTROL));
    }
    $text = trim((string) preg_replace('/[\s│]+/u', ' ', Render::text($viewer->build(), 80, 24)));
    expect($text)->toContain('No answer from the service')->toContain("may have been changed to {$label}")->not->toContain('Nothing is changed before that');
})->with([[0, 'own password'], [1, 'no password']]);

/**
 * A viewer on its Protection row whose connection is lost at the protection change: the service made it already, or it
 * never got there. As the client does, the change is then sent again on a new connection.
 *
 * @return array{TabbedViewer, ViewerData}
 */
function droppingConnection(object $test, bool $made, string $slug = 'acme'): array
{
    $connect = fn (): InProcessBackend => new InProcessBackend($test->svc->client('viewer'));
    $backend = new class($connect, $made) implements Backend
    {
        private InProcessBackend $now;

        private bool $dropped = false;

        /** Told twice, as the real one does: when the socket is gone, and when it has connected again. */
        private int $tell = 0;

        /** @param  Closure(): InProcessBackend  $connect */
        public function __construct(private readonly Closure $connect, private readonly bool $made)
        {
            $this->now = $connect();
        }

        public function call(string $method, array $params = []): array
        {
            if ($method === 'container.protection' && ! $this->dropped) {
                $this->dropped = true;
                $this->tell = 2;
                if ($this->made) {
                    $this->now->call($method, $params);
                }
                $this->now->caller->client->disconnect();
                $this->now = ($this->connect)();
            }

            return $this->now->call($method, $params);
        }

        public function events(): array
        {
            $lost = $this->tell-- > 0 ? [['event' => ApiBackend::CONNECTION_LOST, 'data' => []]] : [];

            return [...$lost, ...$this->now->events()];
        }
    };
    $data = new ViewerData($backend, 'project', $slug, notifier: new Notifier(fn (string $out) => null));
    $data->open();
    $viewer = ViewerScreen::viewer($data, fn (Closure $work, ?string $notice = null): mixed => $work());
    if ($viewer->showsLockScreen()) {
        openScreen($viewer);
    }
    Keys::press($viewer, KeyCode::BackTab);
    Keys::press($viewer, KeyCode::Down, PROTECTION);

    return [$viewer, $data];
}

it('says what became of a change when the service answers again', function (): void {
    [$viewer, $data] = losingAnswers($this, alsoAfter: true);
    askOwnPassword($viewer);
    typeRecoveryKey($viewer);
    $data->backend->gone = false;
    Tool::waitFor(function () use ($viewer, $data): bool {
        $viewer->tick();

        return $data->problem === null;
    }, 5.0);
    expect($data->message->text())->toBe('The protection was changed to: own password.')->and($data->unsureChange)->toBeNull();
});

it('never takes another own password for the one it sent', function (): void {
    [$viewer, $data] = losingAnswers($this, alsoAfter: false);
    askOwnPassword($viewer);
    // Another password got there first: the service refuses this one.
    $other = resolve(Credentials::class)->enroll('someone else');
    $path = app(ContainerPaths::class)->config('acme');
    $intercept = fn () => file_put_contents($path, json_encode(storedProject('acme')->withProtection(Protection::Own, null, $other['encryption'], storedProject('acme')->keypair)->toArray()));
    $intercept();
    $recovery = typeRecoveryKey($viewer);

    expect($data->message->text())->toContain('Nothing was changed: ')->not->toContain('now uses')
        ->and(shown($viewer))->toContain($recovery);
});

it('says on the lock screen what became of a change when the connection was lost', function (bool $made, string $says, string $opens): void {
    [$viewer, $data] = droppingConnection($this, $made);
    askOwnPassword($viewer);
    typeRecoveryKey($viewer);
    // Not made: sent again on the new connection, where the project is not open yet, it is refused.
    expect(storedProject('acme')->protection)->toBe($made ? Protection::Own : Protection::Keyring)
        ->and($viewer->showsLockScreen())->toBeTrue()
        ->and(trim((string) preg_replace('/[\s│]+/u', ' ', Render::text($viewer->build(), 80, 24))))->toContain($says);
    openScreen($viewer, $opens);
    expect($viewer->showsLockScreen())->toBeFalse()->and($data->unsureChange)->toBeNull();
})->with([
    'made' => [true, 'the protection was changed to own password. Enter the new password, or the recovery key you wrote down.', 'own password'],
    'not made' => [false, 'The protection was not changed to own password. It opens as before.', 'keyring password'],
]);

it('asks for no password while it is unsure of a change to "no password"', function (): void {
    [$viewer, $data] = settingsOf($this, PROTECTION);
    $data->unsureChange = ['target' => Protection::None, 'encryption' => null];
    $data->problem = 'The service did not answer.';
    expect((new ContainerLock($data, 1800))->reason())->toContain('it opens by itself if that was done')->not->toContain('try the keyring');
});

it('keeps a code for the AI when the answer to "no password" got lost with the connection', function (): void {
    [$viewer, $data] = droppingConnection($this, made: true);
    pickProtection($viewer, 1);
    Keys::type($viewer, 'keyring password');
    submitForm($viewer);

    expect(storedProject('acme')->protection)->toBe(Protection::None)->and($viewer->showsLockScreen())->toBeFalse()
        ->and($data->message->text())->toBe('The project now uses: no password.')
        ->and($data->unlocker->code)->not->toBeNull()->and($data->codeTitle())->toContain((string) $data->unlocker->code)
        ->and($this->svc->state()->codes->targetOf(999, (string) $data->unlocker->code, $this->svc->service))->toBe('project:acme');
});

it('says that the connection was lost when a change of a plain project never got there', function (): void {
    [$viewer, $data] = droppingConnection($this, made: false, slug: 'other');
    pickProtection($viewer, 1);
    foreach (['own password', 'own password'] as $secret) {
        Keys::type($viewer, $secret);
        Keys::press($viewer, KeyCode::Tab);
    }
    submitForm($viewer);
    $recovery = typeRecoveryKey($viewer);
    expect($data->message->text())->toBe('Nothing was changed: the connection to the service was lost. Try again.')
        ->and(shown($viewer))->toContain($recovery);
    submitForm($viewer);
    expect(storedProject('other')->protection)->toBe(Protection::Own);
});

it('says that nothing was changed when the service refuses it, and keeps the recovery key on screen', function (): void {
    $backend = new FailingBackend(new InProcessBackend($this->svc->client('viewer')));
    $data = new ViewerData($backend, 'project', 'acme', notifier: new Notifier(fn (string $out) => null));
    $data->open();
    $viewer = ViewerScreen::viewer($data, fn (Closure $work, ?string $notice = null): mixed => $work());
    openScreen($viewer);
    Keys::press($viewer, KeyCode::BackTab);
    Keys::press($viewer, KeyCode::Down, PROTECTION);
    askOwnPassword($viewer);
    $backend->fails = 'container.protection';
    $recovery = typeRecoveryKey($viewer);
    expect($data->message->text())->toBe('Nothing was changed: No container.protection today.')->and(shown($viewer))->toContain($recovery)
        ->and(storedProject('acme')->protection)->toBe(Protection::Keyring);

    $backend->fails = null;
    submitForm($viewer);
    expect(storedProject('acme')->protection)->toBe(Protection::Own);
});

it('ends the access tokens of the project with its protection, and says so', function (): void {
    [$viewer, $data] = settingsOf($this, PROTECTION);
    $token = fn (string $id, string $slug): AccessToken => new AccessToken($id, 99, 'codex', storedProject($slug)->id, $slug, $this->svc->now + 3600, [], [], []);
    $this->svc->state()->tokens = ['a' => $token('a', 'acme'), 'b' => $token('b', 'other')];
    $data->reload();
    $viewer->tick();
    expect($data->tokens)->toHaveCount(1);
    pickProtection($viewer, 1);
    Keys::type($viewer, 'keyring password');
    submitForm($viewer);

    expect($data->tokens)->toBe([])->and(array_keys($this->svc->state()->tokens))->toBe(['b'])
        ->and($data->message->text())->toContain('1 access token ended');
});

it('takes the password away after asking for it, and puts the project back on the keyring', function (): void {
    [$viewer, $data] = settingsOf($this, PROTECTION);
    pickProtection($viewer, 1);
    expect(shown($viewer))->toContain('Every note becomes a plain file');
    Keys::type($viewer, 'keyring password');
    submitForm($viewer);
    expect(storedProject('acme')->protection)->toBe(Protection::None)->and($data->message->text())->toBe('The project now uses: no password.')
        ->and($viewer->showsLockScreen())->toBeFalse();

    // The keyring was checked in this service run: nothing more to ask.
    pickProtection($viewer, 0);
    expect(storedProject('acme')->protection)->toBe(Protection::Keyring)->and($viewer->showsLockScreen())->toBeFalse()->and($data->unlocker->code)->not->toBeNull();
});

it('asks for the keyring password when the service has not seen the keyring checked', function (): void {
    [$viewer, $data] = settingsOf($this, PROTECTION, 'other');
    $this->svc->state()->verifiedKeyringKey = null;
    pickProtection($viewer, 0);
    expect(shown($viewer))->toContain('Protect it with: keyring')->toContain('Keyring password or recovery key');
    Keys::type($viewer, 'keyring password');
    submitForm($viewer);

    expect(storedProject('other')->protection)->toBe(Protection::Keyring)->and($data->isLocked())->toBeFalse();
});

it('takes a security key instead of the current password', function (): void {
    app(AddHardwareKey::class)->execute(app(Keyring::class)->records(UnlockCredentials::typed('keyring password')), 'Desk', true);
    [$viewer] = settingsOf($this, PROTECTION);
    pickProtection($viewer, 1);
    expect(shown($viewer))->toContain('(empty: a security key)');
    submitForm($viewer);

    expect(storedProject('acme')->protection)->toBe(Protection::None)
        ->and($this->terminal)->toBe(['Touch your security key when it blinks. Enter its PIN if asked.']);
});

it('lets a viewer change only the project it has open', function (): void {
    [, , $backend] = settingsOf($this, NAME);
    $refused = [
        ['container.rename', ['kind' => 'project', 'slug' => 'other', 'name' => 'Mine']],
        ['container.rename', ['kind' => 'space', 'slug' => 'team', 'name' => 'Mine']],
        ['container.template', ['slug' => 'other', 'template' => null]],
        ['container.link', ['project' => 'other', 'space' => 'docs', 'mode' => 'write']],
        ['container.link.mode', ['project' => 'other', 'space' => 'team', 'mode' => 'write']],
        ['container.unlink', ['project' => 'other', 'space' => 'team']],
        ['container.protection', ['kind' => 'project', 'slug' => 'other', 'protection' => 'keyring']],
        ['container.records.replace', ['kind' => 'project', 'slug' => 'other', 'encryption' => [], 'hash' => null]],
        ['container.create', ['name' => 'New', 'kind' => 'project', 'protection' => 'none']],
        ['container.delete', ['kind' => 'project', 'slug' => 'acme', 'confirm' => 'Acme']],
        ['template.delete', ['slug' => 'conneqt']],
    ];
    foreach ($refused as [$method, $params]) {
        expect($backend->caller->client->error($method, $params)['code'])->toBe('refused', $method);
    }

    $space = $this->svc->client('viewer');
    expect($space->client->error('container.rename', ['kind' => 'space', 'slug' => 'team', 'name' => 'Mine'])['code'])->toBe('refused', 'before tui.open');
    $space->call('tui.open', ['kind' => 'space', 'slug' => 'team']);
    expect($space->client->error('container.rename', ['kind' => 'space', 'slug' => 'team', 'name' => 'Mine'])['code'])->toBe('refused')
        ->and($space->client->error('container.link', ['project' => 'acme', 'space' => 'team', 'mode' => 'write'])['code'])->toBe('refused');

    foreach (['container.rename', 'container.template', 'container.link', 'template.list'] as $method) {
        expect($this->svc->client('mcp')->client->error($method)['code'])->toBe('refused', $method);
    }
});

it('refuses an unknown template, and one for a space', function (): void {
    expect($this->cli->client->error('container.template', ['slug' => 'acme', 'template' => 'nope'])['code'])->toBe('not_found')
        ->and($this->cli->client->error('container.template', ['slug' => 'team', 'template' => null])['code'])->toBe('not_found');
});
