<?php

declare(strict_types=1);

namespace App\SecureNotes\Mcp\Tools;

use App\SecureNotes\Mcp\McpSession;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use RuntimeException;
use TheVosCache\McpSuite\Service\Server\ServiceError;

/**
 * A tool that is one service call. Before target_use a notes tool answers with the projects and spaces to pick from.
 * The service's plain sentences go to the AI as they are.
 */
trait CallsService
{
    /**
     * @param  array<string, mixed>  $params
     */
    protected function callService(McpSession $session, string $method, array $params, bool $needsTarget = true): Response
    {
        try {
            if ($needsTarget && $session->target === null) {
                // A tool that needs no pick may have met the restart first: the reason is still said once.
                return Response::error($session->takeRestartNotice() ?? $this->noTarget($session));
            }

            return Response::text((string) json_encode($session->call($method, $params), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        } catch (ServiceError $error) {
            return Response::error($error->getMessage());
        } catch (RuntimeException $exception) {
            return Response::error('The securenotes service could not be reached: '.$exception->getMessage().' Tell the user.');
        }
    }

    /**
     * The arguments the AI gave. Only those left out (or null) are dropped: an explicit empty string means something
     * (an empty folder moves a note out of its folder), and the service refuses empty values where they are wrong.
     *
     * @param  list<string>  $names
     * @return array<string, mixed>
     */
    protected function arguments(Request $request, array $names): array
    {
        $arguments = [];
        foreach ($names as $name) {
            $value = $request->get($name);
            if ($value !== null) {
                $arguments[$name] = $value;
            }
        }

        return $arguments;
    }

    private function noTarget(McpSession $session): string
    {
        try {
            $containers = $session->call('container.list')['containers'];
        } catch (RuntimeException) {
            $containers = [];
        }
        if ($containers === []) {
            return 'No project or space is picked in this session, and there are none yet: the user makes them.';
        }
        $names = array_map(fn (array $container): string => "{$container['kind']} {$container['slug']}"
            .(($container['viewer_unlocked'] ?? false) ? ' (its viewer is unlocked)' : '')
            .(($container['token'] ?? false) ? ' (you hold an access token)' : ''), $containers);

        return 'No project or space is picked in this session: call target_use with the code the viewer shows at its top right (ask the user for it; never guess one), or by slug for a project you hold an access token for. Projects and spaces: '.implode(', ', $names).'.';
    }
}
