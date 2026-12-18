<?php

declare(strict_types=1);

namespace App\SecureNotes\Data;

use App\SecureNotes\Enums\FieldType;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * What a project of one type starts with: the fields of its project info, the note folders it starts with and the
 * spaces it links. Templates hold structure only, no secrets, so they are plain files in the securenotes home.
 */
final readonly class ProjectTemplate
{
    public const int VERSION = 1;

    public const int MAX_NAME = 60;

    public const int MAX_DESCRIPTION = 300;

    public const int MAX_FIELDS = 40;

    public const int MAX_NOTE_FOLDERS = 30;

    /**
     * @param  list<TemplateField>  $fields
     * @param  list<string>  $noteFolders  folders a new project's notes start with, such as 'sessions' or 'php/testing'
     * @param  list<string>  $links  slugs of the spaces a new project is linked to (read)
     */
    public function __construct(
        public string $slug,
        public string $name,
        public string $description = '',
        public array $fields = [],
        public array $noteFolders = [],
        public array $links = [],
    ) {
        throw_if(preg_match('/^[a-z0-9][a-z0-9-]{0,59}$/', $slug) !== 1, InvalidArgumentException::class, "Template slug '{$slug}' must be lowercase letters, digits and dashes.");

        throw_if(trim($name) === '' || mb_strlen($name) > self::MAX_NAME, InvalidArgumentException::class, 'A template needs a name of at most '.self::MAX_NAME.' characters.');

        throw_if(mb_strlen($description) > self::MAX_DESCRIPTION, InvalidArgumentException::class, 'The description must not exceed '.self::MAX_DESCRIPTION.' characters.');

        throw_if(count($fields) > self::MAX_FIELDS, InvalidArgumentException::class, 'A template has at most '.self::MAX_FIELDS.' fields.');

        $labels = array_map(fn (TemplateField $field): string => mb_strtolower($field->label), $fields);
        throw_if(count(array_unique($labels)) !== count($labels), InvalidArgumentException::class, 'Two fields cannot have the same name.');

        $keys = array_map(fn (TemplateField $field): string => $field->key, $fields);
        throw_if(count(array_unique($keys)) !== count($keys), InvalidArgumentException::class, 'Two fields cannot have the same key.');

        throw_if(count($noteFolders) > self::MAX_NOTE_FOLDERS, InvalidArgumentException::class, 'A template has at most '.self::MAX_NOTE_FOLDERS.' note folders.');
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            slug: (string) ($data['slug'] ?? ''),
            name: (string) ($data['name'] ?? ''),
            description: (string) ($data['description'] ?? ''),
            fields: array_map(fn (mixed $field): TemplateField => TemplateField::fromArray((array) $field), array_values((array) ($data['fields'] ?? []))),
            noteFolders: array_values(array_map(strval(...), (array) ($data['note_folders'] ?? []))),
            links: array_values(array_map(strval(...), (array) ($data['links'] ?? []))),
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'version' => self::VERSION,
            'slug' => $this->slug,
            'name' => $this->name,
            'description' => $this->description,
            'fields' => array_map(fn (TemplateField $field): array => $field->toArray(), $this->fields),
            'note_folders' => $this->noteFolders,
            'links' => $this->links,
        ];
    }

    /**
     * @param  list<string>  $noteFolders
     * @param  list<string>  $links
     */
    public function withInfo(string $name, string $description, array $noteFolders, array $links): self
    {
        return new self($this->slug, trim($name), trim($description), $this->fields, $noteFolders, $links);
    }

    /**
     * Add a field after $after (or at the end); its key is made from the label.
     *
     * @param  list<string>  $columns
     */
    public function withFieldAdded(string $label, FieldType $type, array $columns = [], ?int $after = null): self
    {
        $base = Str::limit(Str::slug($label, '_'), 50, '') ?: 'field';
        $key = $base;
        $keys = array_map(fn (TemplateField $field): string => $field->key, $this->fields);
        for ($n = 2; in_array($key, $keys, true); $n++) {
            $key = $base.'_'.$n;
        }

        $fields = $this->fields;
        array_splice($fields, $after === null ? count($fields) : $after + 1, 0, [new TemplateField($key, trim($label), $type, $type === FieldType::Table ? $columns : [])]);

        return $this->withFields($fields);
    }

    /**
     * @param  list<string>  $columns
     */
    public function withFieldChanged(int $index, string $label, FieldType $type, array $columns = []): self
    {
        $fields = $this->fields;
        $fields[$index] = $this->field($index)->with($label, $type, $columns);

        return $this->withFields($fields);
    }

    public function withoutField(int $index): self
    {
        $this->field($index);
        $fields = $this->fields;
        array_splice($fields, $index, 1);

        return $this->withFields($fields);
    }

    /**
     * Move a field up (-1) or down (1); at either end nothing changes.
     */
    public function withFieldMoved(int $index, int $direction): self
    {
        $this->field($index);
        $target = $index + $direction;
        if ($target < 0 || $target >= count($this->fields)) {
            return $this;
        }

        $fields = $this->fields;
        [$fields[$index], $fields[$target]] = [$fields[$target], $fields[$index]];

        return $this->withFields($fields);
    }

    public function withSlug(string $slug, string $name): self
    {
        return new self($slug, $name, $this->description, $this->fields, $this->noteFolders, $this->links);
    }

    private function field(int $index): TemplateField
    {
        return $this->fields[$index] ?? throw new InvalidArgumentException('That field does not exist.');
    }

    /**
     * @param  array<int, TemplateField>  $fields
     */
    private function withFields(array $fields): self
    {
        return new self($this->slug, $this->name, $this->description, array_values($fields), $this->noteFolders, $this->links);
    }
}
