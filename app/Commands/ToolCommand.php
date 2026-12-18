<?php

declare(strict_types=1);

namespace App\Commands;

use App\SecureNotes\Client\Caller;
use App\SecureNotes\Client\ServiceCaller;
use Illuminate\Console\Command;
use RuntimeException;
use TheVosCache\McpSuite\Service\Client\ServiceClient;
use TheVosCache\McpSuite\Service\Server\ServiceDefinition;
use TheVosCache\McpSuite\Service\Server\ServiceError;

/**
 * A CLI command that works through the service API, never on the files in the home. It starts the service when it
 * does not run. Errors go to stderr with exit code 1. Passwords are asked hidden and stay in this process.
 */
abstract class ToolCommand extends Command
{
    private ?ServiceClient $client = null;

    /**
     * Calls the service; null after an error (already said on stderr).
     *
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>|null
     */
    protected function callService(string $method, array $params = []): ?array
    {
        try {
            return $this->client()->call($method, $params);
        } catch (ServiceError $error) {
            $this->sayError($error->getMessage());
        } catch (RuntimeException $exception) {
            $this->sayError($exception->getMessage());
        }

        return null;
    }

    protected function caller(): Caller
    {
        return new ServiceCaller($this->client());
    }

    protected function sayError(string $message): void
    {
        $this->getOutput()->getErrorStyle()->writeln("<error>{$message}</error>");
    }

    /**
     * A new password, asked twice, hidden.
     */
    protected function askNewPassword(string $question = 'New password (at least 8 characters)'): ?string
    {
        $first = (string) $this->secret($question);
        $second = (string) $this->secret('Once more');
        if ($first !== $second) {
            $this->sayError('The two passwords differ.');

            return null;
        }

        return $first;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function json(array $data): void
    {
        $this->line((string) json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    private function client(): ServiceClient
    {
        return $this->client ??= $this->laravel->make(ServiceDefinition::class)
            ->client(['client' => 'cli', 'name' => 'securenotes '.$this->getName()]);
    }
}
