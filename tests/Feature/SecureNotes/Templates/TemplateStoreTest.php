<?php

declare(strict_types=1);

use App\SecureNotes\Actions\Containers\ApplyTemplate;
use App\SecureNotes\Actions\Containers\CreateContainer;
use App\SecureNotes\Containers\ContainerPaths;
use App\SecureNotes\Containers\ContainerStore;
use App\SecureNotes\Data\ProjectTemplate;
use App\SecureNotes\Enums\ContainerKind;
use App\SecureNotes\Enums\FieldType;
use App\SecureNotes\Enums\Protection;
use App\SecureNotes\Templates\TemplateStore;

beforeEach(function () {
    useTemporaryHome();
    $this->store = app(TemplateStore::class);
});

it('writes the three defaults the first time, and not again after one is deleted', function () {
    expect(array_map(fn (ProjectTemplate $t): string => $t->name, $this->store->all()))->toBe(['Conneqt work', 'D&D campaign', 'Personal coding']);

    $conneqt = $this->store->find('conneqt');
    expect($conneqt->links)->toBe(['conneqt'])
        ->and(collect($conneqt->fields)->firstWhere('key', 'toggl_bookings')->columns)->toBe(['Kind', 'Toggl project', 'Toggl task', 'Task ID']);

    $this->store->delete($this->store->find('dnd'));
    expect($this->store->find('dnd'))->toBeNull()->and($this->store->all())->toHaveCount(2);
});

it('creates, copies and saves templates with unique names', function () {
    $created = $this->store->create('Side gigs', 'Small jobs.');
    expect($created->slug)->toBe('side-gigs')->and($this->store->find('side-gigs'))->toEqual($created);

    $this->store->save($created->withFieldAdded('Client', FieldType::Text));
    expect($this->store->find('side-gigs')->fields)->toHaveCount(1);

    $copy = $this->store->copy($this->store->find('conneqt'), 'Conneqt support');
    expect($copy->slug)->toBe('conneqt-support')->and($copy->fields)->toEqual($this->store->find('conneqt')->fields);

    expect(fn () => $this->store->create('conneqt WORK'))->toThrow(InvalidArgumentException::class, "already a template named 'Conneqt work'")
        ->and(fn () => $this->store->save($copy->withInfo('D&D Campaign', '', [], [])))->toThrow(InvalidArgumentException::class, 'already a template');
});

it('skips a file that is not a template, and takes the slug from the file name', function () {
    $this->store->all();
    $folder = app(ContainerPaths::class)->templates();
    file_put_contents($folder.'/broken.json', '{not json');
    file_put_contents($folder.'/renamed.json', json_encode(['slug' => 'other', 'name' => 'Renamed', 'fields' => []]));

    expect($this->store->find('broken'))->toBeNull()
        ->and($this->store->find('renamed')->slug)->toBe('renamed')
        ->and($this->store->all())->toHaveCount(4);
});

it('records the template on a new project and links its spaces, but refuses to delete a template in use', function () {
    $space = app(CreateContainer::class)->execute('Conneqt', ContainerKind::Space, Protection::None)['config'];
    $project = app(CreateContainer::class)->execute('Mattech', ContainerKind::Project, Protection::None)['config'];

    $applied = app(ApplyTemplate::class)->execute($project, $this->store->find('conneqt'));
    $stored = app(ContainerStore::class);

    expect($applied['linked'])->toBe(['Conneqt'])
        ->and($applied['missing'])->toBe([])
        ->and($stored->find('mattech')->template())->toBe('conneqt')
        ->and($stored->find('conneqt', ContainerKind::Space)->linkFor($project->id)?->mode->value)->toBe('read')
        ->and(fn () => $this->store->delete($this->store->find('conneqt')))->toThrow(InvalidArgumentException::class, 'used by Mattech');
});

it('writes the defaults also when the first thing done is creating a template', function () {
    $this->store->create('Side gigs');

    expect($this->store->all())->toHaveCount(4);
});
