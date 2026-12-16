<?php

declare(strict_types=1);

namespace App\Commands;

use App\Client\OwnRecords;
use InvalidArgumentException;

/**
 * project:create and space:create. A keyring or plain container is made by the service; one with its own password
 * gets its records made here, so the password never leaves this process.
 */
abstract class ContainerCreateCommand extends ToolCommand
{
    abstract protected function kind(): string;

    /**
     * @return array<string, string> more container.create parameters of this kind
     */
    protected function extraParams(): array
    {
        return [];
    }

    public function handle(): int
    {
        $protection = (string) $this->option('protection');
        if (! in_array($protection, ['keyring', 'own', 'none'], true)) {
            $this->sayError('--protection is keyring, own or none.');

            return self::FAILURE;
        }
        $params = ['name' => (string) $this->argument('name'), 'kind' => $this->kind(), 'protection' => $protection];
        $params += $this->extraParams();
        $recovery = null;
        if ($protection === 'own') {
            $password = $this->askNewPassword('Its own password (at least 8 characters)');
            if ($password === null) {
                return self::FAILURE;
            }
            try {
                $records = OwnRecords::make($password);
            } catch (InvalidArgumentException $problem) {
                $this->sayError($problem->getMessage());

                return self::FAILURE;
            } finally {
                sodium_memzero($password);
            }
            $params += ['encryption' => $records['encryption'], 'keypair' => $records['keypair']];
            $recovery = $records['recovery_key'];
        }

        $result = $this->callService('container.create', $params);
        if ($result === null) {
            return self::FAILURE;
        }
        $this->info("Made {$this->kind()} {$result['container']['slug']}.");
        if ($result['linked'] !== []) {
            $this->line('Linked (read): '.implode(', ', $result['linked']).'.');
        }
        if ($result['missing'] !== []) {
            $this->warn('The template links spaces that do not exist: '.implode(', ', $result['missing']).'.');
        }
        if ($recovery !== null) {
            $this->line('Its recovery key, shown once. Write it down:');
            $this->line("  {$recovery}");
        }

        return self::SUCCESS;
    }
}
