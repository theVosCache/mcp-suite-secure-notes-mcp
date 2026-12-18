<?php

declare(strict_types=1);

namespace App\Commands;

use App\SecureNotes\Client\KeyringEditor;
use InvalidArgumentException;
use RuntimeException;
use TheVosCache\McpSuite\Service\Server\ServiceError;

final class KeyringCreateCommand extends ToolCommand
{
    protected $signature = 'keyring:create';

    protected $description = 'Create the keyring: one password (or later a security key) for every project and space on it';

    public function handle(): int
    {
        $password = $this->askNewPassword('Keyring password (at least 8 characters)');
        if ($password === null) {
            return self::FAILURE;
        }
        try {
            $recovery = (new KeyringEditor($this->caller()))->create($password);
        } catch (InvalidArgumentException|RuntimeException|ServiceError $problem) {
            $this->sayError($problem->getMessage());

            return self::FAILURE;
        } finally {
            sodium_memzero($password);
        }

        $this->info('The keyring is made.');
        $this->line('Your recovery key, shown once. Write it down and keep it apart from your password:');
        $this->line("  {$recovery}");

        return self::SUCCESS;
    }
}
