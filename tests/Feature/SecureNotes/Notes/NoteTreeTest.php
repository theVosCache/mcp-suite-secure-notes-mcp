<?php

declare(strict_types=1);

use App\SecureNotes\Data\Note;
use App\SecureNotes\Notes\NoteTree;
use App\SecureNotes\Notes\TreeRow;

function treeNote(string $title, ?string $folder = null): Note
{
    return new Note(bin2hex(random_bytes(16)), $title, $folder, '', '2026-01-01T00:00:00+00:00', '2026-01-01T00:00:00+00:00');
}

/**
 * @param  list<TreeRow>  $rows
 * @return list<string>
 */
function describeRows(array $rows): array
{
    return array_map(fn (TreeRow $row): string => str_repeat('-', $row->depth).($row->isFolder() ? $row->label.'/' : $row->label), $rows);
}

it('builds nested folders with folders first and everything sorted ignoring case', function () {
    $rows = (new NoteTree)->rows([
        treeNote('zeta'),
        treeNote('Alpha'),
        treeNote('Budget', 'work'),
        treeNote('Plan', 'work/2026'),
        treeNote('Retro', 'work/2026'),
        treeNote('Ideas', 'Personal'),
    ]);

    expect(describeRows($rows))->toBe([
        'Personal/',
        '-Ideas',
        'work/',
        '-2026/',
        '--Plan',
        '--Retro',
        '-Budget',
        'Alpha',
        'zeta',
    ]);
});

it('counts the notes and subfolders of every folder', function () {
    $rows = (new NoteTree)->rows([
        treeNote('One', 'a'),
        treeNote('Two', 'a/b'),
        treeNote('Three', 'a/b'),
        treeNote('Four', 'a/c'),
    ]);

    $folders = collect($rows)->filter(fn (TreeRow $row) => $row->isFolder())->keyBy('folderPath');

    expect($folders['a']->noteCount)->toBe(4)->and($folders['a']->folderCount)->toBe(2)
        ->and($folders['a/b']->noteCount)->toBe(2)->and($folders['a/b']->folderCount)->toBe(0)
        ->and($folders['a/c']->noteCount)->toBe(1);
});

it('hides the contents of collapsed folders but keeps the folder row', function () {
    $notes = [treeNote('One', 'a'), treeNote('Two', 'a/b'), treeNote('Root')];

    $rows = (new NoteTree)->rows($notes, ['a' => true]);

    expect(describeRows($rows))->toBe(['a/', 'Root'])
        ->and($rows[0]->expanded)->toBeFalse()
        ->and($rows[0]->noteCount)->toBe(2);

    $inner = (new NoteTree)->rows($notes, ['a/b' => true]);

    expect(describeRows($inner))->toBe(['a/', '-b/', '-One', 'Root']);
});

it('uses stable keys so a selection survives rebuilding', function () {
    $note = treeNote('One', 'a');

    $first = (new NoteTree)->rows([$note]);
    $second = (new NoteTree)->rows([$note, treeNote('Two')]);

    expect($first[0]->key)->toBe(TreeRow::folderKey('a'))
        ->and($first[1]->key)->toBe(TreeRow::noteKey($note->id))
        ->and(collect($second)->pluck('key'))->toContain(TreeRow::noteKey($note->id));
});

it('keeps folders that differ only in case apart and handles no notes', function () {
    $rows = (new NoteTree)->rows([treeNote('One', 'Work'), treeNote('Two', 'work')]);

    expect(describeRows($rows))->toBe(['Work/', '-One', 'work/', '-Two'])
        ->and((new NoteTree)->rows([]))->toBe([]);
});
