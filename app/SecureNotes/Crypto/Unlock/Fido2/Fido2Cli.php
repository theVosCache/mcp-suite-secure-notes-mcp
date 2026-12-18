<?php

declare(strict_types=1);

namespace App\SecureNotes\Crypto\Unlock\Fido2;

use App\SecureNotes\Exceptions\HardwareKeyUnavailable;
use Illuminate\Support\Sleep;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
use TheVosCache\McpSuite\Common\Support\AtomicFile;

/**
 * Uses the libfido2 command line tools (fido2-token, fido2-cred, fido2-assert).
 *
 * The tools ask for the PIN on the terminal and wait for a touch, so these calls must run in
 * the normal terminal, not inside the fullscreen viewer.
 */
final class Fido2Cli implements Fido2Runner
{
    private const array TOOLS = ['fido2-token', 'fido2-cred', 'fido2-assert'];

    private const int SECRET_BYTES = 32;

    private const int TRANSIENT_RETRIES = 2;

    /**
     * When the last tool run ended. Starting a tool right after another can fail with a read error,
     * so runs are spaced out, across every instance in this process.
     */
    private static float $lastRunEndedAt = 0.0;

    /**
     * @param  list<string>  $extraDirectories  searched besides PATH, because a GUI app often has no Homebrew in PATH
     */
    public function __construct(
        private readonly array $extraDirectories = ['/opt/homebrew/bin', '/usr/local/bin'],
        private readonly int $enrollTimeoutSeconds = 90,
        private readonly int $touchTimeoutSeconds = 40,
        private readonly int $minGapMilliseconds = 600,
    ) {}

    public function isAvailable(): bool
    {
        return $this->unavailableReason() === null;
    }

    public function unavailableReason(): ?string
    {
        $missing = array_filter(self::TOOLS, fn (string $tool): bool => $this->find($tool) === null);
        if ($missing !== []) {
            return HardwareKeyUnavailable::toolsMissing(implode(', ', $missing))->getMessage();
        }

        return $this->device() === null ? HardwareKeyUnavailable::noDevice()->getMessage() : null;
    }

    public function makeCredential(string $relyingParty, bool $userVerification): string
    {
        $device = $this->requireDevice();
        $directory = $this->temporaryDirectory();

        try {
            file_put_contents($directory.'/params', implode("\n", [
                $this->randomBase64(),
                $relyingParty,
                'securenotes',
                $this->randomBase64(),
            ])."\n");

            // credProtect level 3 makes the key refuse this credential without the PIN. The -v flag asks for
            // built-in verification (a fingerprint), which PIN-only keys do not have.
            $arguments = ['-M', '-h', ...($userVerification ? ['-c', '3'] : [])];
            try {
                $created = $this->runInteractive([$this->tool('fido2-cred'), ...$arguments, '-i', $directory.'/params', $device], false, $this->enrollTimeoutSeconds);
            } catch (HardwareKeyUnavailable $exception) {
                // Seen on a YubiKey 5: after creating one credential, it refuses another until it is replugged.
                throw str_contains($exception->getMessage(), 'see the message above')
                    ? new HardwareKeyUnavailable($exception->getMessage().' If it said UNSUPPORTED_OPTION, unplug the key, plug it in again and retry. Some keys refuse to create a second credential until they are replugged.')
                    : $exception;
            }

            file_put_contents($directory.'/created', $created);
            // Verifying must expect the same protection level that was requested, or the check fails.
            $verify = new Process([$this->tool('fido2-cred'), '-V', '-h', ...($userVerification ? ['-c', '3'] : []), '-i', $directory.'/created', '-o', $directory.'/credential']);
            $verify->run();
            if (! $verify->isSuccessful() || ! is_file($directory.'/credential')) {
                throw HardwareKeyUnavailable::failed('the new credential could not be read back'.($verify->getErrorOutput() === '' ? '' : ' ('.trim($verify->getErrorOutput()).')'));
            }

            $id = trim((string) strtok((string) file_get_contents($directory.'/credential'), "\n"));
            if ($id === '' || base64_decode($id, true) === false) {
                throw HardwareKeyUnavailable::failed('the key returned no credential id');
            }

            return $id;
        } finally {
            AtomicFile::deleteDirectory($directory);
        }
    }

    public function supportsPinEntry(): bool
    {
        return $this->detached(['x']) !== null;
    }

    public function hmacSecret(string $credentialId, string $salt, string $relyingParty, bool $userVerification, ?string $pin = null): string
    {
        $device = $this->requireDevice();
        $directory = $this->temporaryDirectory();

        try {
            file_put_contents($directory.'/params', implode("\n", [
                $this->randomBase64(),
                $relyingParty,
                $credentialId,
                base64_encode($salt),
            ])."\n");

            // -v makes the tool ask for the PIN first. Together with credProtect 3 at creation the key then
            // really enforces the PIN. Touch-only credentials use neither.
            $arguments = ['-G', '-h', ...($userVerification ? ['-v'] : [])];
            $command = [$this->tool('fido2-assert'), ...$arguments, '-i', $directory.'/params', $device];
            $timeout = $userVerification ? $this->enrollTimeoutSeconds : $this->touchTimeoutSeconds;

            // With a PIN in hand the tool runs without a terminal of its own, so it reads the PIN from its input
            // instead of opening /dev/tty, and its messages are captured instead of drawn over the caller's screen.
            $withPin = $userVerification && $pin !== null;
            if ($withPin) {
                $command = $this->detached($command) ?? throw HardwareKeyUnavailable::failed('this computer cannot hand over the PIN without the terminal');
            }

            // A read error right after another run is transient. Only retried when the output is captured,
            // so it never asks for the PIN a second time.
            for ($attempt = 0; ; $attempt++) {
                try {
                    $output = $this->runInteractive($command, ! $userVerification || $withPin, $timeout, $withPin ? $pin : null);

                    break;
                } catch (HardwareKeyUnavailable $exception) {
                    throw_if($userVerification || $attempt >= self::TRANSIENT_RETRIES || ! preg_match('/FIDO_ERR_(RX|TX)/', $exception->getMessage()), $exception);
                }
            }

            $lines = array_values(array_filter(array_map(trim(...), explode("\n", $output)), fn (string $line): bool => $line !== ''));
            $secret = $lines === [] ? false : base64_decode($lines[array_key_last($lines)], true);
            if ($secret === false || strlen($secret) !== self::SECRET_BYTES) {
                throw HardwareKeyUnavailable::failed('the key returned no secret');
            }

            return $secret;
        } finally {
            AtomicFile::deleteDirectory($directory);
        }
    }

    private function requireDevice(): string
    {
        $missing = array_filter(self::TOOLS, fn (string $tool): bool => $this->find($tool) === null);
        if ($missing !== []) {
            throw HardwareKeyUnavailable::toolsMissing(implode(', ', $missing));
        }

        return $this->device() ?? throw HardwareKeyUnavailable::noDevice();
    }

    private function device(): ?string
    {
        $process = new Process([$this->tool('fido2-token'), '-L']);
        $process->run();

        if (! $process->isSuccessful()) {
            return null;
        }

        $line = trim((string) strtok($process->getOutput(), "\n"));
        $separator = strpos($line, ': ');

        return $line === '' || $separator === false ? null : substr($line, 0, $separator);
    }

    /**
     * Run a tool with the real terminal for input (the PIN) and wait for it, but never forever.
     * Only the output is captured. The prompt goes to stderr, so stderr stays on the terminal
     * whenever a PIN may be needed.
     *
     * @param  list<string>  $command
     */
    private function runInteractive(array $command, bool $captureErrors, int $timeoutSeconds, ?string $pin = null): string
    {
        $this->waitForQuietDevice();

        try {
            return $this->execute($command, $captureErrors, $timeoutSeconds, $pin);
        } finally {
            self::$lastRunEndedAt = microtime(true);
        }
    }

    private function waitForQuietDevice(): void
    {
        $wait = ($this->minGapMilliseconds / 1000) - (microtime(true) - self::$lastRunEndedAt);
        if ($wait > 0) {
            Sleep::usleep((int) ($wait * 1_000_000));
        }
    }

    /**
     * @param  list<string>  $command
     */
    private function execute(array $command, bool $captureErrors, int $timeoutSeconds, ?string $pin = null): string
    {
        $descriptors = [0 => $pin === null ? STDIN : ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => $captureErrors ? ['pipe', 'w'] : STDERR];
        $process = @proc_open($command, $descriptors, $pipes);
        if (! is_resource($process)) {
            throw HardwareKeyUnavailable::failed('could not start '.basename($command[0]));
        }

        if ($pin !== null) {
            @fwrite($pipes[0], $pin."\n");
            fclose($pipes[0]);
        }

        stream_set_blocking($pipes[1], false);
        if ($captureErrors) {
            stream_set_blocking($pipes[2], false);
        }

        $output = '';
        $errors = '';
        $exitCode = null;
        $deadline = microtime(true) + $timeoutSeconds;

        while (true) {
            $output .= (string) stream_get_contents($pipes[1]);
            $errors .= $captureErrors ? (string) stream_get_contents($pipes[2]) : '';

            $status = proc_get_status($process);
            if (! $status['running']) {
                $exitCode = $status['exitcode'];

                break;
            }

            if (microtime(true) > $deadline) {
                proc_terminate($process, 9);
                proc_close($process);

                throw HardwareKeyUnavailable::timedOut();
            }

            Sleep::usleep(50_000);
        }

        $output .= (string) stream_get_contents($pipes[1]);
        $errors .= $captureErrors ? (string) stream_get_contents($pipes[2]) : '';
        fclose($pipes[1]);
        if ($captureErrors) {
            fclose($pipes[2]);
        }

        proc_close($process);

        if ($exitCode !== 0) {
            if (! $captureErrors) {
                // The tool already printed its own error on the terminal.
                throw HardwareKeyUnavailable::failed('the key refused the request, see the message above. A wrong PIN or the wrong key gives this too');
            }

            if (str_contains($errors, 'PIN_AUTH_BLOCKED') || str_contains($errors, 'PIN_BLOCKED')) {
                throw HardwareKeyUnavailable::pinBlocked();
            }

            if (str_contains($errors, 'PIN_INVALID')) {
                throw HardwareKeyUnavailable::wrongPin();
            }

            throw str_contains($errors, 'NO_CREDENTIALS') || str_contains($errors, 'PIN')
                ? HardwareKeyUnavailable::wrongKey()
                : HardwareKeyUnavailable::failed(trim($errors));
        }

        return $output;
    }

    /**
     * The command run in a session of its own, which has no controlling terminal: setsid where it exists, otherwise
     * perl (always on macOS). Null when neither is there.
     *
     * @param  list<string>  $command
     * @return list<string>|null
     */
    private function detached(array $command): ?array
    {
        if (($setsid = $this->find('setsid')) !== null) {
            return [$setsid, ...$command];
        }

        return ($perl = $this->find('perl')) === null
            ? null
            : [$perl, '-MPOSIX', '-e', 'POSIX::setsid(); exec @ARGV or die "exec: $!"', '--', ...$command];
    }

    private function find(string $tool): ?string
    {
        return (new ExecutableFinder)->find($tool, null, $this->extraDirectories);
    }

    private function tool(string $tool): string
    {
        return $this->find($tool) ?? $tool;
    }

    private function temporaryDirectory(): string
    {
        $directory = sys_get_temp_dir().DIRECTORY_SEPARATOR.'securenotes-fido2-'.bin2hex(random_bytes(6));
        AtomicFile::ensureDirectory($directory);

        return $directory;
    }

    private function randomBase64(): string
    {
        return base64_encode(random_bytes(32));
    }
}
