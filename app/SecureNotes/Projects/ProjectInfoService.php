<?php

declare(strict_types=1);

namespace App\SecureNotes\Projects;

use App\SecureNotes\Containers\ContainerSession;
use App\SecureNotes\Crypto\Vault\ItemId;
use App\SecureNotes\Data\ProjectInfo;
use App\SecureNotes\Data\ProjectTemplate;
use App\SecureNotes\Data\Table;
use App\SecureNotes\Templates\TemplateStore;
use Closure;
use InvalidArgumentException;
use JsonException;

/**
 * The info of the open project: one vault item (type project_info), lined up with the project's template every time
 * it is read, so fields added to the template show up. The user changes it in the project's TUI; an AI only through
 * project_info_update, after the user agreed to its preview.
 */
final class ProjectInfoService
{
    private ?string $itemId = null;

    public function __construct(
        private readonly ContainerSession $session,
        private readonly TemplateStore $templates,
    ) {}

    public function template(): ?ProjectTemplate
    {
        $slug = $this->session->config()->template();

        return $slug === null ? null : $this->templates->find($slug);
    }

    public function load(): ProjectInfo
    {
        $info = $this->stored() ?? new ProjectInfo;
        $template = $this->template();

        return $template === null ? $info : $info->merged($template);
    }

    /**
     * @param  string|list<string>|Table  $value
     *
     * @throws InvalidArgumentException for a value that does not fit the field
     */
    public function set(string $key, string|array|Table $value): ProjectInfo
    {
        return $this->save($this->load()->withValue($key, $value, $this->timestamp()));
    }

    /**
     * Change a table field.
     *
     * @param  Closure(Table): Table  $change
     */
    public function changeTable(string $key, Closure $change): ProjectInfo
    {
        $info = $this->load();
        $field = $info->field($key) ?? throw new InvalidArgumentException("There is no field '{$key}'.");
        $table = $info->value($field);
        if (! $table instanceof Table) {
            throw new InvalidArgumentException("'{$field->label}' is not a table.");
        }

        return $this->save($info->withValue($key, $change($table), $this->timestamp()));
    }

    public function save(ProjectInfo $info): ProjectInfo
    {
        $this->itemId ??= $this->findItem() ?? ItemId::generate();
        $this->session->vault()->write($this->itemId, json_encode($info->toStored(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

        return $info;
    }

    private function stored(): ?ProjectInfo
    {
        $this->itemId ??= $this->findItem();
        if ($this->itemId === null) {
            return null;
        }

        $data = $this->decode($this->session->vault()->read($this->itemId));

        return $data === null ? null : ProjectInfo::fromStored($data);
    }

    /**
     * The id of the info item: the vault holds notes as well, so it is found by its type.
     */
    private function findItem(): ?string
    {
        foreach ($this->session->vault()->ids() as $id) {
            if (($this->decode($this->session->vault()->read($id))['type'] ?? null) === ProjectInfo::TYPE) {
                return $id;
            }
        }

        return null;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function decode(?string $content): ?array
    {
        if ($content === null) {
            return null;
        }

        try {
            $data = json_decode($content, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }

        return is_array($data) ? $data : null;
    }

    private function timestamp(): string
    {
        return now()->format('Y-m-d\TH:i:s.uP');
    }
}
