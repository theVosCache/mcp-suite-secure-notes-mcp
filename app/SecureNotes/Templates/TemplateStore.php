<?php

declare(strict_types=1);

namespace App\SecureNotes\Templates;

use App\SecureNotes\Containers\ContainerPaths;
use App\SecureNotes\Containers\ContainerStore;
use App\SecureNotes\Data\ContainerConfig;
use App\SecureNotes\Data\ProjectTemplate;
use App\SecureNotes\Enums\FieldType;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use InvalidArgumentException;
use JsonException;
use TheVosCache\McpSuite\Common\Support\AtomicFile;

/**
 * Project templates as plain JSON files in `<home>/templates/<slug>.json`. The first time templates are read and
 * the folder does not exist yet, the defaults are written; after that the folder is the user's, so a deleted default
 * does not come back.
 */
final readonly class TemplateStore
{
    public function __construct(
        private ContainerPaths $paths,
        private ContainerStore $containers,
    ) {}

    /**
     * @return list<ProjectTemplate> by name; files that do not read as a template are skipped
     */
    public function all(): array
    {
        $this->ensureDefaults();

        $templates = [];
        foreach (glob($this->paths->templates().DIRECTORY_SEPARATOR.'*.json') ?: [] as $file) {
            $template = $this->read($file);
            if ($template !== null) {
                $templates[] = $template;
            }
        }

        usort($templates, fn (ProjectTemplate $a, ProjectTemplate $b): int => strcasecmp($a->name, $b->name));

        return $templates;
    }

    public function find(string $slug): ?ProjectTemplate
    {
        if (preg_match('/^[a-z0-9][a-z0-9-]{0,59}$/', $slug) !== 1) {
            return null;
        }

        $this->ensureDefaults();

        return $this->read($this->file($slug));
    }

    /**
     * A new, empty template with a slug made from its name.
     */
    public function create(string $name, string $description = ''): ProjectTemplate
    {
        $this->ensureDefaults();
        $template = new ProjectTemplate($this->freeSlug($name), trim($name), trim($description));
        $this->save($template);

        return $template;
    }

    /**
     * A copy of a template under a new name, for a type that starts like another one.
     */
    public function copy(ProjectTemplate $template, string $name): ProjectTemplate
    {
        $this->ensureDefaults();
        $copy = $template->withSlug($this->freeSlug($name), trim($name));
        $this->save($copy);

        return $copy;
    }

    public function save(ProjectTemplate $template): void
    {
        $this->ensureDefaults();
        $this->checkName($template);
        AtomicFile::write($this->file($template->slug), json_encode($template->toArray(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n", 0644);
    }

    /**
     * @throws InvalidArgumentException while projects use it: they were made with it and still refer to it
     */
    public function delete(ProjectTemplate $template): void
    {
        $users = $this->usedBy($template);
        if ($users !== []) {
            throw new InvalidArgumentException("'{$template->name}' is used by ".implode(', ', array_map(fn (ContainerConfig $config): string => $config->name, $users)).'. It cannot be deleted while projects use it.');
        }

        File::delete($this->file($template->slug));
    }

    /**
     * @return list<ContainerConfig> the projects made with this template
     */
    public function usedBy(ProjectTemplate $template): array
    {
        return array_values(array_filter($this->containers->all(), fn (ContainerConfig $config): bool => $config->template() === $template->slug));
    }

    /**
     * The templates that ship with securenotes, written the first time templates are read.
     *
     * @return list<ProjectTemplate>
     */
    public static function defaults(): array
    {
        return [
            (new ProjectTemplate('conneqt', 'Conneqt work', 'A Conneqt customer: its tenants, contacts, what it runs and where to book hours.', noteFolders: ['workflows', 'incidents', 'decisions'], links: ['conneqt']))
                ->withFieldAdded('Folders', FieldType::List)
                ->withFieldAdded('Conneqt tenants', FieldType::List)
                ->withFieldAdded('Company name', FieldType::Text)
                ->withFieldAdded('Contacts', FieldType::Table, ['Name', 'Role', 'Email', 'Phone'])
                ->withFieldAdded('What they run', FieldType::LongText)
                ->withFieldAdded('Toggl bookings', FieldType::Table, ['Kind', 'Toggl project', 'Toggl task', 'Task ID']),
            (new ProjectTemplate('coding', 'Personal coding', 'A personal coding project.', noteFolders: ['decisions', 'how-tos']))
                ->withFieldAdded('Folders', FieldType::List)
                ->withFieldAdded('Repository', FieldType::Text)
                ->withFieldAdded('Stack', FieldType::LongText),
            (new ProjectTemplate('dnd', 'D&D campaign', 'A D&D campaign: its world, the party and the sessions.', noteFolders: ['sessions', 'npcs', 'locations', 'factions', 'lore']))
                ->withFieldAdded('System', FieldType::Text)
                ->withFieldAdded('Setting', FieldType::LongText)
                ->withFieldAdded('Schedule', FieldType::Text)
                ->withFieldAdded('Party', FieldType::Table, ['Player', 'Character', 'Class', 'Notes']),
        ];
    }

    private function ensureDefaults(): void
    {
        if (is_dir($this->paths->templates())) {
            return;
        }

        AtomicFile::ensureDirectory($this->paths->templates(), 0755);
        foreach (self::defaults() as $template) {
            $this->save($template);
        }
    }

    private function checkName(ProjectTemplate $template): void
    {
        foreach (glob($this->paths->templates().DIRECTORY_SEPARATOR.'*.json') ?: [] as $file) {
            $other = $this->read($file);
            if ($other !== null && $other->slug !== $template->slug && strcasecmp($other->name, $template->name) === 0) {
                throw new InvalidArgumentException("There is already a template named '{$other->name}'.");
            }
        }
    }

    private function freeSlug(string $name): string
    {
        $base = Str::limit(Str::slug($name), 50, '') ?: 'template';
        $slug = $base;
        for ($n = 2; is_file($this->file($slug)); $n++) {
            $slug = $base.'-'.$n;
        }

        return $slug;
    }

    private function read(string $file): ?ProjectTemplate
    {
        if (! is_file($file)) {
            return null;
        }

        try {
            $data = json_decode((string) file_get_contents($file), true, 64, JSON_THROW_ON_ERROR);

            // The file name is the slug, also when the file was edited by hand.
            return is_array($data) ? ProjectTemplate::fromArray(['slug' => basename($file, '.json')] + $data) : null;
        } catch (JsonException|InvalidArgumentException) {
            return null;
        }
    }

    private function file(string $slug): string
    {
        return $this->paths->templates().DIRECTORY_SEPARATOR.$slug.'.json';
    }
}
