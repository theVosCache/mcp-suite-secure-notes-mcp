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

#[Name('access_status')]
#[Description('Your access in this session: a request still waiting for the user (with its code), and the project you have access to and until when.')]
#[IsReadOnly]
final class AccessStatus extends Tool
{
    public function schema(JsonSchema $schema): array
    {
        return [];
    }

    public function handle(Request $request, McpSession $session): Response
    {
        try {
            return Response::text((string) json_encode($session->accessStatus(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        } catch (ServiceError $error) {
            return Response::error($error->getMessage());
        } catch (RuntimeException $exception) {
            return Response::error('The securenotes service could not be reached: '.$exception->getMessage().' Tell the user.');
        }
    }
}
