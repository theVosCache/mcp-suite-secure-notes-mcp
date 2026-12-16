<?php

declare(strict_types=1);

namespace App\Actions\Containers;

use App\Containers\ContainerStore;
use App\Containers\Keypairs;
use App\Crypto\CryptoService;
use App\Data\ContainerConfig;
use App\Enums\ContainerKind;
use App\Enums\Protection;
use App\Exceptions\KeyringUnavailable;
use App\Keyring\Keyring;
use App\Unlock\Credentials;
use InvalidArgumentException;

final readonly class CreateContainer
{
    public function __construct(
        private ContainerStore $store,
        private Keyring $keyring,
        private Credentials $credentials,
        private Keypairs $keypairs,
        private CryptoService $crypto,
    ) {}

    /**
     * Create a project or space. A keyring container needs no unlock: its new master key is sealed to the keyring's
     * public key. A container with its own password gets a recovery key, shown to the user once.
     *
     * @return array{config: ContainerConfig, recovery_key: string|null}
     *
     * @throws InvalidArgumentException
     * @throws KeyringUnavailable when it should use the keyring and there is none
     */
    public function execute(string $name, ContainerKind $kind, Protection $protection, ?string $password = null): array
    {
        $config = $this->store->prepare($name, $kind);
        $recoveryKey = null;

        if ($protection === Protection::Keyring) {
            $masterKey = $this->crypto->randomKey();
            $config = $config->withProtection(Protection::Keyring, $this->keyring->seal($masterKey), null, $this->keypairs->generate($masterKey));
            $this->crypto->wipe($masterKey);
        }

        if ($protection === Protection::Own) {
            $enrolled = $this->credentials->enroll($password ?? throw new InvalidArgumentException('A password is required.'));
            $config = $config->withProtection(Protection::Own, null, $enrolled['encryption'], $this->keypairs->generate($enrolled['master_key']));
            $this->crypto->wipe($enrolled['master_key']);
            $recoveryKey = $enrolled['recovery_key'];
        }

        $this->store->create($config);

        return ['config' => $config, 'recovery_key' => $recoveryKey];
    }
}
