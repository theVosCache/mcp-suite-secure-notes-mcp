<?php

declare(strict_types=1);

namespace App\SecureNotes\Data;

use App\SecureNotes\Enums\FieldType;
use InvalidArgumentException;

/**
 * One field of a project template: what the project's info holds under $key. The key is made from the label when
 * the field is added and stays when the label changes, so the info of existing projects keeps lining up.
 */
final readonly class TemplateField
{
    public const int MAX_LABEL = 60;

    /**
     * @param  list<string>  $columns  only for a table: its column names
     */
    public function __construct(
        public string $key,
        public string $label,
        public FieldType $type,
        public array $columns = [],
    ) {
        throw_if(preg_match('/^[a-z0-9_]{1,60}$/', $key) !== 1, InvalidArgumentException::class, "Field key '{$key}' must be lowercase letters, digits and underscores.");

        throw_if(trim($label) === '' || mb_strlen($label) > self::MAX_LABEL, InvalidArgumentException::class, 'A field needs a name of at most '.self::MAX_LABEL.' characters.');

        if ($type === FieldType::Table) {
            // The same rules as a table note's columns.
            throw_if(Table::withColumns($columns)->columns !== $columns, InvalidArgumentException::class, 'Column names must not be empty or start or end with a space.');
        } elseif ($columns !== []) {
            throw new InvalidArgumentException('Only a table field has columns.');
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            key: (string) ($data['key'] ?? ''),
            label: (string) ($data['label'] ?? ''),
            type: FieldType::tryFrom((string) ($data['type'] ?? '')) ?? throw new InvalidArgumentException('Unknown field type.'),
            columns: array_values(array_map(strval(...), (array) ($data['columns'] ?? []))),
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return ['key' => $this->key, 'label' => $this->label, 'type' => $this->type->value]
            + ($this->type === FieldType::Table ? ['columns' => $this->columns] : []);
    }

    /**
     * @param  list<string>  $columns
     */
    public function with(string $label, FieldType $type, array $columns): self
    {
        return new self($this->key, trim($label), $type, $type === FieldType::Table ? $columns : []);
    }
}
