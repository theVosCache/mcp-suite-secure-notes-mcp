<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Mcp\McpSession;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use RuntimeException;
use TheVosCache\McpSuite\Service\Server\ServiceError;

#[Name('target_use')]
#[Description('Pick the project or space this session works on; the notes tools then work on it (for a project also on its linked spaces) and only on it. Ask the user which one when it is not clear. A second call switches. Changes only this session, nothing of the user\'s.')]
#[IsReadOnly(false)]
final class TargetUse extends Tool
{
    /** @var array<string, mixed>|null */
    protected ?array $meta = ['anthropic/alwaysLoad' => true];

    public function schema(JsonSchema $schema): array
    {
        return [
            'kind' => $schema->string()->enum(['project', 'space'])->description('project or space.')->required(),
            'slug' => $schema->string()->description('Its slug, from targets_list.')->required(),
        ];
    }

    public function handle(Request $request, McpSession $session): Response
    {
        $target = ['kind' => trim((string) $request->get('kind')), 'slug' => trim((string) $request->get('slug'))];
        try {
            $answer = $session->call('session.use', $target);
        } catch (ServiceError $error) {
            return Response::error($error->getMessage());
        } catch (RuntimeException $exception) {
            return Response::error('The securenotes service could not be reached: '.$exception->getMessage().' Tell the user.');
        }

        $first = $session->target === null;
        $session->target = $target;
        $session->listChanged = $first;
        $picked = $answer['target'];
        $state = $picked['protection'] === 'none' ? 'it has no password' : ($picked['locked'] ? 'it is locked: ask the user to open and unlock it in its TUI (securenotes '.$target['kind'].' '.$target['slug'].') before you read it' : 'it is unlocked');
        $spaces = $answer['spaces'] === [] ? '' : ' Linked spaces: '.implode(', ', array_map(
            fn (array $space): string => "{$space['slug']} ({$space['mode']}".($space['locked'] ? ', locked' : '').')',
            $answer['spaces'],
        )).'.';

        return Response::text("Picked {$target['kind']} {$target['slug']} ({$picked['name']}); {$state}.{$spaces}"
            .($first ? ' The notes tools are listed now (notes_index first).' : ''));
    }
}
