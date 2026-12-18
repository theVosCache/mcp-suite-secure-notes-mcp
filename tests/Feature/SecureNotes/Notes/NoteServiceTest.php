<?php

declare(strict_types=1);

use App\SecureNotes\Actions\Containers\ChangeProtection;
use App\SecureNotes\Actions\Containers\CreateContainer;
use App\SecureNotes\Actions\Containers\OpenContainer;
use App\SecureNotes\Actions\Keyring\CreateKeyring;
use App\SecureNotes\Containers\ContainerPaths;
use App\SecureNotes\Crypto\Vault\ItemId;
use App\SecureNotes\Enums\ContainerKind;
use App\SecureNotes\Enums\Protection;
use App\SecureNotes\Exceptions\NoteConflict;
use App\SecureNotes\Notes\NoteService;

beforeEach(function () {
    useTemporaryHome();
    $config = app(CreateContainer::class)->execute('Standards', ContainerKind::Space, Protection::None)['config'];
    $this->session = app(OpenContainer::class)->execute($config);
    $this->notes = new NoteService($this->session);
});

it('creates, reads, updates and deletes notes', function () {
    $note = $this->notes->create('  Release plan ', 'Ship on friday', ' /decisions//2026/ ', ' When we ship. ');

    expect($note->title)->toBe('Release plan')
        ->and($note->folder)->toBe('decisions/2026')
        ->and($note->path())->toBe('decisions/2026/Release plan')
        ->and($note->summary)->toBe('When we ship.')
        ->and($this->notes->get($note->id)?->body)->toBe('Ship on friday');

    $updated = $this->notes->update($note->id, body: 'Ship on monday');

    expect($updated->body)->toBe('Ship on monday')
        ->and($updated->title)->toBe('Release plan')
        ->and($updated->folder)->toBe('decisions/2026')
        ->and($updated->createdAt)->toBe($note->createdAt);

    $this->notes->delete($note->id);

    expect($this->notes->get($note->id))->toBeNull()->and($this->notes->all())->toBe([]);
});

it('moves a note out of its folder with an empty folder', function () {
    $note = $this->notes->create('Idea', 'x', 'ideas', 'An idea.');

    expect($this->notes->update($note->id, folder: '')->folder)->toBeNull();
});

it('refuses an update when the note changed after it was read', function () {
    $note = $this->notes->create('Idea', 'x', null, 'An idea.');
    $this->notes->update($note->id, body: 'y');

    expect(fn () => $this->notes->update($note->id, body: 'z', expectedUpdatedAt: $note->updatedAt))->toThrow(NoteConflict::class);
});

it('lists notes by folder and then by title, ignoring case', function () {
    $this->notes->create('beta', 'x', 'b', 's');
    $this->notes->create('Zed', 'x', null, 's');
    $this->notes->create('Alpha', 'x', 'b', 's');
    $this->notes->create('alpha', 'x', null, 's');

    expect(array_map(fn ($note) => $note->path(), $this->notes->all()))
        ->toBe(['alpha', 'Zed', 'b/Alpha', 'b/beta']);
});

it('validates titles, folders and bodies', function () {
    expect(fn () => $this->notes->create('  ', 'x', null, 's'))->toThrow(InvalidArgumentException::class, 'title is required')
        ->and(fn () => $this->notes->create(str_repeat('x', 121), 'x', null, 's'))->toThrow(InvalidArgumentException::class, '120')
        ->and(fn () => $this->notes->create('ok', 'x', str_repeat('f', 256), 's'))->toThrow(InvalidArgumentException::class, '255')
        ->and(fn () => $this->notes->create('ok', str_repeat('b', 200_001), null, 's'))->toThrow(InvalidArgumentException::class, 'body')
        ->and(fn () => $this->notes->create('ok', 'x', null, str_repeat('s', 301)))->toThrow(InvalidArgumentException::class, '300')
        ->and(fn () => $this->notes->update(ItemId::generate(), 'x'))->toThrow(InvalidArgumentException::class, 'not found')
        ->and(fn () => $this->notes->delete(ItemId::generate()))->toThrow(InvalidArgumentException::class, 'not found')
        ->and($this->notes->get('../../etc/passwd'))->toBeNull();
});

it('requires a body and a summary, also when changing a note', function () {
    expect(fn () => $this->notes->create('Empty', ' ', null, 'Summary'))->toThrow(InvalidArgumentException::class, 'Note body is required')
        ->and(fn () => $this->notes->create('Empty', 'Body', null, "  \n "))->toThrow(InvalidArgumentException::class, 'Note summary is required');

    $note = $this->notes->create('Full', 'Body', null, 'Summary');

    expect(fn () => $this->notes->update($note->id, body: ''))->toThrow(InvalidArgumentException::class, 'Note body is required')
        ->and(fn () => $this->notes->update($note->id, summary: ''))->toThrow(InvalidArgumentException::class, 'Note summary is required')
        ->and($this->notes->update($note->id, title: 'Renamed')->summary)->toBe('Summary')
        ->and($this->notes->all())->toHaveCount(1);
});

it('ignores vault items that are not notes', function () {
    $this->session->vault()->write(ItemId::generate(), '{"type":"memory","title":"Not a note"}');
    $this->session->vault()->write(ItemId::generate(), 'not json at all');
    $note = $this->notes->create('Real note', 'x', null, 's');

    expect(array_map(fn ($n) => $n->id, $this->notes->all()))->toBe([$note->id]);
});

it('keeps notes readable through the session and unreadable on disk in a keyring space', function () {
    app(CreateKeyring::class)->execute('correct horse');
    $note = $this->notes->create('Client budget', 'Budget is 50k', null, 'The budget.');

    app(ChangeProtection::class)->execute($this->session, Protection::Keyring);

    $file = app(ContainerPaths::class)->vault('standards', $this->session->config()->vaultGeneration, ContainerKind::Space).'/'.$note->id;

    expect($this->notes->get($note->id)?->body)->toBe('Budget is 50k')
        ->and(file_get_contents($file))->not->toContain('Budget')
        ->and(file_get_contents($file))->not->toContain('Client budget');
});

it('creates a table note and changes its rows and columns', function () {
    $table = $this->notes->createTable('Connectors', 'conneqt', 'Which systems we connect to.', ['Name', 'Type'], [['Name' => 'SAP', 'Type' => 'ERP']]);

    expect($table->isTable())->toBeTrue()
        ->and($table->format())->toBe('table')
        ->and($table->toArray()['table']['rows'][0])->toMatchArray(['Name' => 'SAP', 'Type' => 'ERP'])
        ->and($table->indexEntry())->toMatchArray(['format' => 'table', 'columns' => ['Name', 'Type'], 'row_count' => 1]);

    [$table, [$akeneo]] = $this->notes->addRows($table->id, [['Name' => 'Akeneo', 'Type' => 'PIM']]);
    $table = $this->notes->updateRow($table->id, $akeneo, ['Type' => 'PIM system']);
    $table = $this->notes->changeColumns($table->id, add: ['Status'], rename: ['Type' => 'Kind']);

    expect($this->notes->get($table->id)->table->columns)->toBe(['Name', 'Kind', 'Status'])
        ->and($this->notes->get($table->id)->table->rows[1]['cells'])->toBe(['Akeneo', 'PIM system', '']);

    $table = $this->notes->deleteRows($table->id, [$akeneo]);
    $table = $this->notes->removeColumn($table->id, 'Status');
    $table = $this->notes->update($table->id, title: 'Systems');

    expect($this->notes->get($table->id))->title->toBe('Systems')
        ->and($this->notes->get($table->id)->table->rows)->toHaveCount(1)
        ->and($this->notes->get($table->id)->table->columns)->toBe(['Name', 'Kind']);
});

it('needs a summary and columns for a table, and keeps markdown and table changes apart', function () {
    $markdown = $this->notes->create('Text', 'Body', null, 'Summary');
    $table = $this->notes->createTable('Grid', null, 'Summary', ['A']);

    expect(fn () => $this->notes->createTable('Grid', null, '', ['A']))->toThrow(InvalidArgumentException::class, 'summary is required')
        ->and(fn () => $this->notes->createTable('Grid', null, 'Summary', [' ']))->toThrow(InvalidArgumentException::class, 'at least one column')
        ->and(fn () => $this->notes->update($table->id, body: 'x'))->toThrow(InvalidArgumentException::class, 'table note; it has no body')
        ->and(fn () => $this->notes->addRows($markdown->id, [['A' => 'x']]))->toThrow(InvalidArgumentException::class, 'markdown note, not a table')
        ->and(fn () => $this->notes->addRows($table->id, []))->toThrow(InvalidArgumentException::class, 'at least one row');
});

it('refuses a table change when the table changed after it was read', function () {
    $table = $this->notes->createTable('Grid', null, 'Summary', ['A']);
    $this->notes->addRows($table->id, [['A' => 'x']]);

    expect(fn () => $this->notes->addRows($table->id, [['A' => 'y']], expectedUpdatedAt: $table->updatedAt))->toThrow(NoteConflict::class)
        ->and(fn () => $this->notes->addColumn($table->id, 'B', $table->updatedAt))->toThrow(NoteConflict::class)
        ->and($this->notes->get($table->id)->table->rows)->toHaveCount(1);
});

it('reads notes stored before formats existed as markdown', function () {
    $id = ItemId::generate();
    $this->session->vault()->write($id, json_encode(['type' => 'note', 'title' => 'Old', 'body' => 'Text', 'summary' => 'S', 'created_at' => 'x', 'updated_at' => 'x']));

    expect($this->notes->get($id))->format()->toBe('markdown')->body->toBe('Text');
});
