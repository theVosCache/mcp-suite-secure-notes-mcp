<?php

declare(strict_types=1);

namespace App\SecureNotes\Data;

use App\SecureNotes\Enums\FieldType;
use InvalidArgumentException;

/**
 * A project's info: the fields its template gave it (the project keeps its own copy) and what is filled in. Stored as
 * one vault item, so it follows the project's protection. Values: a string for text and long text, a list of strings
 * for a list, a Table for a table.
 */
final readonly class ProjectInfo
{
    public const string TYPE = 'project_info';

    public const int MAX_TEXT = 1_000;

    public const int MAX_LONG_TEXT = 20_000;

    public const int MAX_LIST_ITEMS = 200;

    /**
     * @param  list<TemplateField>  $fields
     * @param  array<string, string|list<string>|Table>  $values  by field key; a field without a value is empty
     */
    public function __construct(
        public array $fields = [],
        public array $values = [],
        public string $updatedAt = '',
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromStored(array $data): self
    {
        $fields = [];
        foreach ((array) ($data['fields'] ?? []) as $field) {
            try {
                $fields[] = TemplateField::fromArray((array) $field);
            } catch (InvalidArgumentException) {
                // A field that no longer reads is left out rather than breaking the whole info.
            }
        }

        $values = [];
        $stored = (array) ($data['values'] ?? []);
        foreach ($fields as $field) {
            if (array_key_exists($field->key, $stored)) {
                $values[$field->key] = self::readValue($field, $stored[$field->key]);
            }
        }

        return new self($fields, $values, (string) ($data['updated_at'] ?? ''));
    }

    /**
     * @return array<string, mixed>
     */
    public function toStored(): array
    {
        $values = [];
        foreach ($this->values as $key => $value) {
            $values[$key] = $value instanceof Table ? $value->toStored() : $value;
        }

        return [
            'type' => self::TYPE,
            'fields' => array_map(fn (TemplateField $field): array => $field->toArray(), $this->fields),
            'values' => (object) $values,
            'updated_at' => $this->updatedAt,
        ];
    }

    public function field(string $key): ?TemplateField
    {
        foreach ($this->fields as $field) {
            if ($field->key === $key) {
                return $field;
            }
        }

        return null;
    }

    /**
     * @return string|list<string>|Table the value, or the field type's empty value
     */
    public function value(TemplateField $field): string|array|Table
    {
        return $this->values[$field->key] ?? match ($field->type) {
            FieldType::Text, FieldType::LongText => '',
            FieldType::List => [],
            FieldType::Table => Table::withColumns($field->columns),
        };
    }

    public function isEmpty(TemplateField $field): bool
    {
        $value = $this->value($field);

        return match (true) {
            $value instanceof Table => $value->rows === [],
            is_array($value) => $value === [],
            default => trim($value) === '',
        };
    }

    /**
     * @param  string|list<string>|Table  $value
     *
     * @throws InvalidArgumentException for a value that does not fit the field
     */
    public function withValue(string $key, string|array|Table $value, string $updatedAt): self
    {
        $field = $this->field($key) ?? throw new InvalidArgumentException("There is no field '{$key}'.");
        $values = $this->values;
        $values[$key] = self::validValue($field, $value);

        return new self($this->fields, $values, $updatedAt);
    }

    /**
     * Line the info up with the project's template as it is now. Additions only:
     * - a template field the info lacks is added (empty);
     * - a field in both takes the template's name, and a table gets the template's new columns (its own stay);
     *   when the type changed, an empty field takes the new type, a filled one keeps its own;
     * - a field the template no longer has stays while it holds something, in the order it had, after the template's.
     */
    public function merged(ProjectTemplate $template): self
    {
        $fields = [];
        $values = [];

        foreach ($template->fields as $wanted) {
            $own = $this->field($wanted->key);
            if ($own === null || ($own->type !== $wanted->type && $this->isEmpty($own))) {
                $fields[] = $wanted;

                continue;
            }

            if ($own->type !== $wanted->type) {
                $fields[] = $own;
                $values[$own->key] = $this->value($own);

                continue;
            }

            $columns = $own->columns;
            if ($wanted->type === FieldType::Table) {
                foreach ($wanted->columns as $column) {
                    if (! in_array(mb_strtolower($column), array_map(mb_strtolower(...), $columns), true)) {
                        $columns[] = $column;
                    }
                }
            }

            $fields[] = new TemplateField($own->key, $wanted->label, $own->type, $columns);
            if (isset($this->values[$own->key])) {
                $value = $this->values[$own->key];
                if ($value instanceof Table) {
                    foreach (array_slice($columns, count($value->columns)) as $column) {
                        $value = $value->withColumnAdded($column);
                    }
                }

                $values[$own->key] = $value;
            }
        }

        $keys = array_map(fn (TemplateField $field): string => $field->key, $fields);
        foreach ($this->fields as $own) {
            if (! in_array($own->key, $keys, true) && ! $this->isEmpty($own)) {
                $fields[] = $own;
                $values[$own->key] = $this->values[$own->key];
            }
        }

        return new self($fields, $values, $this->updatedAt);
    }

    /**
     * True when the template no longer has this field (it stays while it holds something).
     */
    public function isLeftOver(TemplateField $field, ?ProjectTemplate $template): bool
    {
        if ($template === null) {
            return false;
        }

        foreach ($template->fields as $wanted) {
            if ($wanted->key === $field->key) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return string|list<string>|Table
     */
    private static function readValue(TemplateField $field, mixed $stored): string|array|Table
    {
        try {
            return match ($field->type) {
                FieldType::Text, FieldType::LongText => is_string($stored) ? $stored : '',
                FieldType::List => array_values(array_map(strval(...), array_filter((array) $stored, is_scalar(...)))),
                FieldType::Table => is_array($stored) ? Table::fromStored($stored) : Table::withColumns($field->columns),
            };
        } catch (InvalidArgumentException) {
            return Table::withColumns($field->columns);
        }
    }

    /**
     * @param  string|list<string>|Table  $value
     * @return string|list<string>|Table
     */
    private static function validValue(TemplateField $field, string|array|Table $value): string|array|Table
    {
        return match ($field->type) {
            FieldType::Text => is_string($value) && mb_strlen($value) <= self::MAX_TEXT
                ? trim((string) preg_replace('/\s*\R\s*/u', ' ', $value))
                : throw new InvalidArgumentException("'{$field->label}' takes one line of at most ".self::MAX_TEXT.' characters.'),
            FieldType::LongText => is_string($value) && mb_strlen($value) <= self::MAX_LONG_TEXT
                ? rtrim($value)
                : throw new InvalidArgumentException("'{$field->label}' takes text of at most ".self::MAX_LONG_TEXT.' characters.'),
            FieldType::List => self::validList($field, $value),
            FieldType::Table => $value instanceof Table ? $value : throw new InvalidArgumentException("'{$field->label}' is a table."),
        };
    }

    /**
     * @param  string|list<string>|Table  $value
     * @return list<string>
     */
    private static function validList(TemplateField $field, string|array|Table $value): array
    {
        if (! is_array($value)) {
            throw new InvalidArgumentException("'{$field->label}' is a list.");
        }

        $items = array_values(array_filter(array_map(fn (mixed $item): string => trim((string) $item), $value), fn (string $item): bool => $item !== ''));
        if (count($items) > self::MAX_LIST_ITEMS) {
            throw new InvalidArgumentException("'{$field->label}' holds at most ".self::MAX_LIST_ITEMS.' items.');
        }

        return $items;
    }
}
