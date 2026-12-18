<?php

declare(strict_types=1);

namespace App\SecureNotes\Mcp\Tools;

use App\SecureNotes\Mcp\McpSession;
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
#[Description('Pick the project or space this session works on, with the code its viewer shows at the top right (such as K7M-Q3P): ask the user for it, never guess one. By kind and slug only for a project this session holds an access token for. The notes tools then work on it (for a project also on its linked spaces) and only on it. A second call switches. Changes only this session, nothing of the user\'s.')]
#[IsReadOnly(false)]
final class TargetUse extends Tool
{
    /** @var array<string, mixed>|null */
    protected ?array $meta = ['anthropic/alwaysLoad' => true];

    public function schema(JsonSchema $schema): array
    {
        return [
            'code' => $schema->string()->description('The code the viewer shows at the top right, as the user gave it (XXX-YYY).'),
            'kind' => $schema->string()->enum(['project', 'space'])->description('With an access token instead of a code: project.'),
            'slug' => $schema->string()->description('With an access token instead of a code: the project\'s slug.'),
        ];
    }

    public function handle(Request $request, McpSession $session): Response
    {
        $code = trim((string) $request->get('code'));
        $params = $code !== '' ? ['code' => $code] : ['kind' => trim((string) $request->get('kind')), 'slug' => trim((string) $request->get('slug'))];
        try {
            $answer = $session->call('session.use', $params);
        } catch (ServiceError $error) {
            return Response::error($error->getMessage());
        } catch (RuntimeException $exception) {
            return Response::error('The securenotes service could not be reached: '.$exception->getMessage().' Tell the user.');
        }

        $first = $session->target === null;
        $picked = $answer['target'];
        // The code is not kept: only what was picked and how.
        $target = ['kind' => (string) $picked['kind'], 'slug' => (string) $picked['slug'], 'via' => (string) ($answer['via'] ?? 'code')];
        $session->picked($target);
        $session->listChanged = $first;
        $state = $target['via'] === 'token'
            ? (($answer['token_first'] ?? false) === true ? 'through your access token, which comes first while it lasts (the project read-only)' : 'through your access token (the project read-only)')
            : 'through its viewer\'s code, while that viewer stays unlocked';
        $spaces = $answer['spaces'] === [] ? '' : ' Linked spaces: '.implode(', ', array_map(
            fn (array $space): string => "{$space['slug']} ({$space['mode']}".($space['locked'] ? ', locked' : '').')',
            $answer['spaces'],
        )).'.';

        return Response::text("Picked {$target['kind']} {$target['slug']} ({$picked['name']}); {$state}.{$spaces}"
            .($first ? ' The notes tools are listed now (notes_index first).' : ''));
    }
}
