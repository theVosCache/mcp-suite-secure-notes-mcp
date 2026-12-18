<?php

declare(strict_types=1);

namespace App\SecureNotes\Server\Methods;

use App\SecureNotes\Data\ContainerConfig;
use App\SecureNotes\Data\ProjectTemplate;
use App\SecureNotes\Server\ServiceState;
use App\SecureNotes\Templates\TemplateStore;
use InvalidArgumentException;
use TheVosCache\McpSuite\Service\Server\Call;
use TheVosCache\McpSuite\Service\Server\Handler;
use TheVosCache\McpSuite\Service\Server\ServiceError;
use Throwable;

/**
 * Project templates: plain JSON in `<home>/templates/`, structure only (no secrets), managed by the user from the CLI
 * and the dashboard. The three defaults are written the first time templates are read.
 */
final readonly class TemplateMethods implements Handler
{
    public function __construct(private ServiceState $state) {}

    public function methods(): array
    {
        return ['template.list', 'template.get', 'template.create', 'template.copy', 'template.save', 'template.delete'];
    }

    public function handle(Call $call): array
    {
        $templates = resolve(TemplateStore::class);
        try {
            $result = match ($call->method) {
                'template.list' => ['templates' => array_map(fn (ProjectTemplate $template): array => [
                    ...$template->toArray(),
                    'used_by' => array_map(fn (ContainerConfig $project): string => $project->slug, $templates->usedBy($template)),
                ], $templates->all())],
                'template.get' => ['template' => $this->find($templates, $call->string('slug'))->toArray()],
                'template.create' => ['template' => $templates->create($call->string('name'), (string) ($call->params['description'] ?? ''))->toArray()],
                'template.copy' => ['template' => $templates->copy($this->find($templates, $call->string('slug')), $call->string('name'))->toArray()],
                'template.save' => $this->save($templates, $call),
                'template.delete' => $this->delete($templates, $call),
                default => throw ServiceError::notFound("No method {$call->method}."),
            };
        } catch (InvalidArgumentException $problem) {
            throw ServiceError::invalid($problem->getMessage());
        }
        if ($call->method !== 'template.list' && $call->method !== 'template.get') {
            $this->state->log->write("{$call->method} by {$call->connection->kind}.");
        }

        return $result;
    }

    private function find(TemplateStore $templates, string $slug): ProjectTemplate
    {
        return $templates->find($slug) ?? throw ServiceError::notFound("There is no template '{$slug}'.");
    }

    /**
     * @return array<string, mixed>
     */
    private function save(TemplateStore $templates, Call $call): array
    {
        $data = $call->params['template'] ?? null;
        try {
            $template = is_array($data) ? ProjectTemplate::fromArray($data) : throw new InvalidArgumentException;
        } catch (Throwable) {
            throw ServiceError::invalid("'template' must be a whole template, as template.get gives it.");
        }
        $this->find($templates, $template->slug);
        $templates->save($template);

        return ['template' => $template->toArray()];
    }

    /**
     * @return array<string, mixed>
     */
    private function delete(TemplateStore $templates, Call $call): array
    {
        $template = $this->find($templates, $call->string('slug'));
        $used = $templates->usedBy($template);
        if ($used !== []) {
            throw ServiceError::refused("'{$template->name}' is used by: ".implode(', ', array_map(fn (ContainerConfig $project): string => $project->name, $used)).'.');
        }
        $templates->delete($template);

        return ['deleted' => true];
    }
}
