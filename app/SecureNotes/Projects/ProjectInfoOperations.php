<?php

declare(strict_types=1);

namespace App\SecureNotes\Projects;

use App\SecureNotes\Containers\ContainerSession;
use App\SecureNotes\Containers\ContainerStore;
use App\SecureNotes\Data\ContainerConfig;
use App\SecureNotes\Data\ProjectInfo;
use App\SecureNotes\Data\Table;
use App\SecureNotes\Data\TemplateField;
use App\SecureNotes\Enums\FieldType;
use App\SecureNotes\Exceptions\SessionLocked;
use App\SecureNotes\Notes\ChangeConfirmations;
use App\SecureNotes\Templates\TemplateStore;
use InvalidArgumentException;

/**
 * The project info operations, run in the service on an unlocked project (ported from mdvrc's ProjectTools).
 * project_info reads the project info; project_info_update changes it in two calls: without `confirmation` it only
 * answers with a preview and a token, with the token (and the same values) it saves exactly that change, once the
 * user has agreed. From an AI the confirmed change is only a request (security review F7): the user approves it in the
 * project's viewer, where it is saved if the info did not change in between.
 */
final readonly class ProjectInfoOperations
{
    public const array READS = ['project_info'];

    public const array WRITES = ['project_info_update'];

    public function __construct(
        private TemplateStore $templates,
        private ContainerStore $store,
        private ChangeConfirmations $confirmations,
        private InfoRequests $requests,
    ) {}

    public function changes(string $tool): bool
    {
        return in_array($tool, self::WRITES, true);
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    public function call(string $tool, array $arguments, ContainerSession $session, string $client, bool $byAi = false): array
    {
        if ($session->isLocked()) {
            throw SessionLocked::make();
        }

        throw_if($session->config()->isSpace(), InvalidArgumentException::class, "{$tool} works on a project, not a space.");

        $service = new ProjectInfoService($session, $this->templates);

        return match ($tool) {
            'project_info' => $this->read($service, $session->config()),
            'project_info_update' => $this->update($service, $session->config(), $arguments, $client, $byAi),
            default => throw new InvalidArgumentException("Unknown tool {$tool}."),
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function read(ProjectInfoService $service, ContainerConfig $config): array
    {
        $info = $service->load();
        $template = $service->template();

        return [
            'project' => ['name' => $config->name, 'slug' => $config->slug],
            'template' => $template === null ? null : ['slug' => $template->slug, 'name' => $template->name],
            'updated_at' => $info->updatedAt === '' ? null : $info->updatedAt,
            'fields' => array_map(fn (TemplateField $field): array => array_filter([
                'key' => $field->key,
                'label' => $field->label,
                'type' => $field->type->value,
                'value' => $this->shown($info->value($field)),
                'no_longer_in_template' => $info->isLeftOver($field, $template) ?: null,
            ], fn (mixed $value): bool => $value !== null), $info->fields),
            'linked_spaces' => array_values(array_map(fn (ContainerConfig $space): array => [
                'name' => $space->name,
                'slug' => $space->slug,
                'mode' => $space->linkFor($config->id)?->mode->value,
            ], array_filter($this->store->spaces(), fn (ContainerConfig $space): bool => $space->linkFor($config->id) !== null))),
        ];
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function update(ProjectInfoService $service, ContainerConfig $config, array $arguments, string $client, bool $byAi): array
    {
        $before = $service->load();
        [$change, $after] = $this->plan($before, $arguments['values'] ?? null);
        $base = ChangeConfirmations::hash($before->toStored());
        $token = $arguments['confirmation'] ?? null;

        if ($token === null || $token === '') {
            return [
                'summary' => 'Would change '.count($change)." field(s) of project '{$config->name}': ".implode(', ', array_map(fn (string $key): string => $this->fieldOf($before, $key)->label, array_keys($change))).'.',
                'changes' => array_map(fn (string $key): array => [
                    'key' => $key,
                    'label' => $this->fieldOf($before, $key)->label,
                    'before' => $this->shown($before->value($this->fieldOf($before, $key))),
                    'after' => $this->shown($after->value($this->fieldOf($after, $key))),
                ], array_keys($change)),
                'confirmation' => $this->confirmations->issue('project_info_update', $client.'|'.$config->id, $change, $base),
                'expires_in_seconds' => ChangeConfirmations::TTL_SECONDS,
                'next_step' => $byAi
                    ? 'Nothing has changed yet. Show this preview to the user. Only after they agree, call project_info_update again with the same values plus this `confirmation`: that sends the change to the project viewer, where the user approves it.'
                    : 'Nothing has changed yet. Show this preview to the user. Only after they agree, call project_info_update again with the same values plus this `confirmation`.',
            ];
        }

        throw_unless(is_string($token), InvalidArgumentException::class, "Argument 'confirmation' must be the string from the preview.");

        throw_if($this->confirmations->consume($token, 'project_info_update', $client.'|'.$config->id, $change) !== $base, InvalidArgumentException::class, 'The project info changed since the preview. Ask for a new preview.');
        if ($byAi) {
            $labels = array_map(fn (string $key): string => $this->fieldOf($before, $key)->label, array_keys($change));
            $summary = 'Change '.implode(', ', array_map(fn (string $key): string => $this->fieldOf($before, $key)->label.' to '.$this->describe($after->value($this->fieldOf($after, $key))), array_keys($change)));
            // The summary is for scanning; the viewer shows every value in full before the user approves.
            $changes = array_map(fn (string $key): array => [
                'label' => $this->fieldOf($before, $key)->label,
                'type' => $this->fieldOf($before, $key)->type->value,
                'before' => $this->shown($before->value($this->fieldOf($before, $key))),
                'after' => $this->shown($after->value($this->fieldOf($after, $key))),
            ], array_keys($change));
            $this->requests->add($config->id, explode('#', $client, 2)[0], (array) $arguments['values'], $base, $summary, $changes);

            return [
                'requested' => true,
                'changed' => $labels,
                'next_step' => 'Nothing has changed yet: the user approves this change in the project viewer (Info tab). Tell them so.',
            ];
        }

        $saved = $service->save($after);

        return [
            'applied' => true,
            'changed' => array_map(fn (string $key): string => $this->fieldOf($before, $key)->label, array_keys($change)),
            'updated_at' => $saved->updatedAt,
        ];
    }

    /**
     * The user approves an AI's request in the viewer: saved when the info did not change since the AI's preview.
     *
     * @return array<string, mixed>
     */
    public function approve(ContainerSession $session, string $id): array
    {
        $request = $this->requests->take($session->config()->id, $id) ?? throw new InvalidArgumentException('That request is gone (approved, denied, or the service restarted).');
        $service = new ProjectInfoService($session, $this->templates);
        $before = $service->load();
        throw_if(ChangeConfirmations::hash($before->toStored()) !== $request['base'], InvalidArgumentException::class, 'The project info changed since the AI asked; the request was dropped. The AI can ask again.');
        [$change, $after] = $this->plan($before, $request['values']);
        $saved = $service->save($after);

        return ['applied' => true, 'changed' => array_map(fn (string $key): string => $this->fieldOf($before, $key)->label, array_keys($change)), 'updated_at' => $saved->updatedAt];
    }

    public function deny(ContainerSession $session, string $id): bool
    {
        return $this->requests->take($session->config()->id, $id) !== null;
    }

    /**
     * @return list<array{id: string, client: string, summary: string, changes: list<array<string, mixed>>}>
     */
    public function requests(ContainerSession $session): array
    {
        return $this->requests->of($session->config()->id);
    }

    /**
     * A value as one short line, for a request's summary.
     *
     * @param  string|list<string>|Table  $value
     */
    private function describe(string|array|Table $value): string
    {
        $shown = $this->shown($value);
        $text = is_string($shown) ? $shown : (string) json_encode($shown, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return '"'.mb_strimwidth($text, 0, 60, '…').'"';
    }

    /**
     * The change from the `values` argument: by field key, normalised (so the same values always give the same
     * change), leaving out values that are already so; and the info as it would be.
     *
     * @return array{0: array<string, string|list<string>|list<list<string>>>, 1: ProjectInfo}
     */
    private function plan(ProjectInfo $info, mixed $values): array
    {
        throw_if(! is_array($values) || $values === [] || array_is_list($values), InvalidArgumentException::class, "Argument 'values' must be an object of field key to value, such as {\"company_name\": \"Mattech\"}. project_info lists the fields.");

        $change = [];
        $after = $info;
        $timestamp = now()->format('Y-m-d\TH:i:s.uP');

        foreach ($values as $name => $value) {
            $field = $this->field($info, (string) $name);
            $current = $info->value($field);
            $new = $this->value($field, $value, $current);

            $after = $after->withValue($field->key, $new, $timestamp);
            $normalised = $this->normalised($after->value($field));
            if ($normalised !== $this->normalised($current)) {
                $change[$field->key] = $normalised;
            }
        }

        throw_if($change === [], InvalidArgumentException::class, 'Nothing would change: the fields already hold these values.');

        return [$change, $after];
    }

    private function fieldOf(ProjectInfo $info, string $key): TemplateField
    {
        return $info->field($key) ?? throw new InvalidArgumentException("There is no field '{$key}'.");
    }

    private function field(ProjectInfo $info, string $name): TemplateField
    {
        foreach ($info->fields as $field) {
            if ($field->key === $name || mb_strtolower($field->label) === mb_strtolower(trim($name))) {
                return $field;
            }
        }

        throw new InvalidArgumentException("There is no field '{$name}'. The fields are: ".implode(', ', array_map(fn (TemplateField $field): string => $field->key, $info->fields)).'.');
    }

    /**
     * The value as the field takes it. Null empties a field; a table takes its rows as objects of column to value
     * and they replace all of its rows.
     *
     * @param  string|list<string>|Table  $current
     * @return string|list<string>|Table
     */
    private function value(TemplateField $field, mixed $value, string|array|Table $current): string|array|Table
    {
        return match ($field->type) {
            FieldType::Text, FieldType::LongText => match (true) {
                $value === null => '',
                is_string($value) => $value,
                default => throw new InvalidArgumentException("'{$field->label}' takes text."),
            },
            FieldType::List => match (true) {
                $value === null => [],
                is_array($value) && array_is_list($value) && array_filter($value, fn (mixed $item): bool => ! is_scalar($item)) === [] => array_map(strval(...), $value),
                default => throw new InvalidArgumentException("'{$field->label}' takes a list of strings."),
            },
            FieldType::Table => $this->table($field, $value, $current),
        };
    }

    /**
     * @param  string|list<string>|Table  $current
     */
    private function table(TemplateField $field, mixed $value, string|array|Table $current): Table
    {
        $table = $current instanceof Table ? $current : Table::withColumns($field->columns);
        $empty = $table->withoutRows(array_column($table->rows, 'id'));
        if ($value === null) {
            return $empty;
        }

        if (! is_array($value) || ! array_is_list($value)) {
            throw new InvalidArgumentException("'{$field->label}' takes a list of rows, each an object of column to value. The columns are: ".implode(', ', $table->columns).'.');
        }

        $rows = [];
        foreach ($value as $row) {
            if (! is_array($row) || ($row !== [] && array_is_list($row))) {
                throw new InvalidArgumentException("Every row of '{$field->label}' must be an object of column to value.");
            }

            $cells = [];
            foreach ($row as $column => $cell) {
                // The id project_info shows is not a column.
                if (mb_strtolower((string) $column) === 'id' && ! in_array('id', array_map(mb_strtolower(...), $table->columns), true)) {
                    continue;
                }

                if (! is_scalar($cell) && $cell !== null) {
                    throw new InvalidArgumentException("The cells of '{$field->label}' hold text only.");
                }

                $cells[$table->columns[$table->column((string) $column)]] = (string) $cell;
            }

            $rows[] = $cells;
        }

        return $empty->withRows($rows)[0];
    }

    /**
     * A value without the parts that differ for the same content (row ids), for comparing and hashing.
     *
     * @param  string|list<string>|Table  $value
     * @return string|list<string>|list<list<string>>
     */
    private function normalised(string|array|Table $value): string|array
    {
        return $value instanceof Table ? array_map(fn (array $row): array => $row['cells'], $value->rows) : $value;
    }

    /**
     * A value as an AI reads it: a table as its columns and rows of column to value.
     *
     * @param  string|list<string>|Table  $value
     * @return string|list<string>|array{columns: list<string>, rows: list<array<string, string>>}
     */
    private function shown(string|array|Table $value): string|array
    {
        if (! $value instanceof Table) {
            return $value;
        }

        return [
            'columns' => $value->columns,
            'rows' => array_map(fn (array $row): array => array_combine($value->columns, $row['cells']), $value->rows),
        ];
    }
}
