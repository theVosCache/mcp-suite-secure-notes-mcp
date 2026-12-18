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

#[Name('access_request')]
#[Description('Only call this when the user asked you to request access. Never on your own, also not when a project is locked. Asks the user for an access token to one project for a while, so you can read it (and write in its write-linked spaces) without its viewer open. Answers with a code: tell the user to approve that code in the dashboard (`securenotes dashboard`, Access tab). Pick the project with target_use by kind and slug to use the token.')]
#[IsReadOnly(false)]
final class AccessRequest extends Tool
{
    public function schema(JsonSchema $schema): array
    {
        return [
            'project' => $schema->string()->description('The project slug.')->required(),
            'duration' => $schema->string()->description('How long: 8h, 1d, or a value such as 90m, 3h, 2d or 1w, as the user said.')->required(),
            'reason' => $schema->string()->description('Why, in one line, for the user to read in the dashboard.'),
        ];
    }

    public function handle(Request $request, McpSession $session): Response
    {
        try {
            $answer = $session->requestAccess(trim((string) $request->get('project')), trim((string) $request->get('duration')), trim((string) $request->get('reason')));
        } catch (ServiceError $error) {
            return Response::error($error->getMessage());
        } catch (RuntimeException $exception) {
            return Response::error('The securenotes service could not be reached: '.$exception->getMessage().' Tell the user.');
        }

        return Response::text("Asked for access to project {$answer['project']} for {$answer['duration']}. Tell the user to approve code {$answer['code']} in the dashboard (securenotes dashboard, Access tab) within 15 minutes. Then pick the project with target_use and use the notes tools.");
    }
}
