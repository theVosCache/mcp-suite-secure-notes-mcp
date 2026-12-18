<?php

declare(strict_types=1);

namespace App\Commands;

use App\SecureNotes\Client\KeyringEditor;
use App\SecureNotes\Crypto\Unlock\UnlockCredentials;
use App\SecureNotes\Exceptions\HardwareKeyUnavailable;
use App\SecureNotes\Exceptions\InvalidCredentials;
use App\SecureNotes\Exceptions\KeyringUnavailable;
use InvalidArgumentException;
use RuntimeException;
use TheVosCache\McpSuite\Service\Server\ServiceError;

final class KeyringPasswordCommand extends ToolCommand
{
    protected $signature = 'keyring:password';

    protected $description = 'Change the keyring password (no project or space is touched)';

    public function handle(): int
    {
        $current = (string) $this->secret('Current password or recovery key');
        $new = $this->askNewPassword();
        if ($new === null) {
            return self::FAILURE;
        }
        try {
            (new KeyringEditor($this->caller()))->changePassword(UnlockCredentials::typed($current), $new);
        } catch (InvalidCredentials|KeyringUnavailable|HardwareKeyUnavailable|InvalidArgumentException|RuntimeException|ServiceError $problem) {
            $this->sayError($problem->getMessage());

            return self::FAILURE;
        } finally {
            sodium_memzero($current);
            sodium_memzero($new);
        }

        $this->info('The keyring password is changed.');

        return self::SUCCESS;
    }
}
