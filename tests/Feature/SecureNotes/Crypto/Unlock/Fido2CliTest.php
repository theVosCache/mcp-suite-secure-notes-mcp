<?php

declare(strict_types=1);

use App\SecureNotes\Crypto\Unlock\Fido2\Fido2Cli;
use App\SecureNotes\Exceptions\HardwareKeyUnavailable;
use Carbon\CarbonInterval;
use Illuminate\Support\Sleep;
use TheVosCache\McpSuite\Common\Support\AtomicFile;

/**
 * Stand-ins for the libfido2 tools, so the command line handling is tested without a key.
 *
 * @param  array<string, string>  $scripts  tool name => shell script body
 */
function stubTools(array $scripts): string
{
    $directory = sys_get_temp_dir().DIRECTORY_SEPARATOR.'securenotes-stubs-'.bin2hex(random_bytes(4));
    mkdir($directory, 0700, true);

    foreach ($scripts as $name => $body) {
        file_put_contents($directory.'/'.$name, "#!/bin/sh\n".$body."\n");
        chmod($directory.'/'.$name, 0700);
    }

    test()->stubDirectory = $directory;
    test()->originalPath = getenv('PATH');
    putenv('PATH='.$directory.':/bin:/usr/bin');

    return $directory;
}

function workingStubs(string $log): array
{
    return [
        'fido2-token' => 'echo "ioreg://4295184015: vendor=0x1050, product=0x0407 (Stub key)"',
        'fido2-cred' => <<<SH
echo "cred \$*" >> {$log}
case "\$1" in
  -M) printf 'hash\\nrp\\nformat\\nauth\\ncert\\nsig\\n' ;;
  -V) out=""; while [ \$# -gt 0 ]; do [ "\$1" = "-o" ] && out="\$2"; shift; done; printf 'Y3JlZC1pZA==\\nPUBKEY\\n' > "\$out" ;;
esac
SH,
        'fido2-assert' => <<<SH
echo "assert \$*" >> {$log}
printf 'hash\\nrp\\nauth\\nsig\\n\\n'
printf 'AAECAwQFBgcICQoLDA0ODxAREhMUFRYXGBkaGxwdHh8=\\n'
SH,
    ];
}

afterEach(function () {
    if (isset($this->originalPath)) {
        putenv('PATH='.$this->originalPath);
    }

    if (isset($this->stubDirectory)) {
        AtomicFile::deleteDirectory($this->stubDirectory);
    }
});

it('reports missing tools, a missing key and a ready key', function () {
    stubTools([]);
    $cli = new Fido2Cli([], minGapMilliseconds: 0);

    expect($cli->isAvailable())->toBeFalse()
        ->and($cli->unavailableReason())->toContain('fido2-token')->toContain('fido2-cred')->toContain('brew install libfido2');

    AtomicFile::deleteDirectory($this->stubDirectory);
    stubTools(['fido2-token' => 'exit 0', 'fido2-cred' => 'exit 0', 'fido2-assert' => 'exit 0']);

    expect($cli->unavailableReason())->toContain('No security key found');

    AtomicFile::deleteDirectory($this->stubDirectory);
    stubTools(workingStubs('/dev/null'));

    expect($cli->isAvailable())->toBeTrue()->and($cli->unavailableReason())->toBeNull();
});

it('does not blame the key when creating a credential fails for another reason', function () {
    $stubs = workingStubs('/dev/null');
    $stubs['fido2-cred'] = 'echo "fido2-cred: fido_dev_make_cred: FIDO_ERR_UNSUPPORTED_OPTION" >&2; exit 1';
    stubTools($stubs);

    expect(fn () => (new Fido2Cli([], minGapMilliseconds: 0))->makeCredential('securenotes.local', true))
        ->toThrow(HardwareKeyUnavailable::class, 'see the message above')
        ->and(fn () => (new Fido2Cli([], minGapMilliseconds: 0))->makeCredential('securenotes.local', true))
        ->toThrow(HardwareKeyUnavailable::class, 'unplug the key, plug it in again');
});

it('creates a credential and returns its id, protecting it with the PIN (credProtect 3) when told to', function () {
    $log = sys_get_temp_dir().'/securenotes-stub-log-'.bin2hex(random_bytes(4));
    stubTools(workingStubs($log));
    $cli = new Fido2Cli([], minGapMilliseconds: 0);

    expect($cli->makeCredential('securenotes.local', true))->toBe('Y3JlZC1pZA==')
        ->and($cli->makeCredential('securenotes.local', false))->toBe('Y3JlZC1pZA==');

    $lines = array_values(array_filter(explode("\n", (string) file_get_contents($log)), fn ($line) => str_starts_with($line, 'cred -M')));

    expect($lines[0])->toContain('-M -h -c 3 -i')->toContain('ioreg://4295184015')->not->toContain(' -v ')
        ->and($lines[1])->toContain('-M -h -i')->not->toContain(' -c ')->not->toContain(' -v ');

    $checks = array_values(array_filter(explode("\n", (string) file_get_contents($log)), fn ($line) => str_starts_with($line, 'cred -V')));
    unlink($log);

    // The credential is read back expecting the same protection level it was created with.
    expect($checks[0])->toContain('-V -h -c 3 -i')->and($checks[1])->toContain('-V -h -i')->not->toContain(' -c ');
});

it('reads the 32 byte secret from the last line of the assertion output, asking for the PIN only when told to', function () {
    $log = sys_get_temp_dir().'/securenotes-stub-log-'.bin2hex(random_bytes(4));
    stubTools(workingStubs($log));
    $cli = new Fido2Cli([], minGapMilliseconds: 0);

    $secret = $cli->hmacSecret('Y3JlZC1pZA==', random_bytes(32), 'securenotes.local', false);

    expect($secret)->toBe(implode('', array_map('chr', range(0, 31))));

    $cli->hmacSecret('Y3JlZC1pZA==', random_bytes(32), 'securenotes.local', true);
    $lines = array_values(array_filter(explode("\n", (string) file_get_contents($log)), fn ($line) => str_starts_with($line, 'assert')));
    unlink($log);

    expect($lines[0])->toContain('-G -h -i')->not->toContain(' -v ')
        ->and($lines[1])->toContain('-G -h -v -i');
});

it('passes the credential id, salt and relying party to the key and cleans up its files', function () {
    $log = sys_get_temp_dir().'/securenotes-stub-log-'.bin2hex(random_bytes(4));
    $params = sys_get_temp_dir().'/securenotes-stub-params-'.bin2hex(random_bytes(4));
    $stubs = workingStubs($log);
    $stubs['fido2-assert'] = 'for last; do :; done; while [ $# -gt 0 ]; do [ "$1" = "-i" ] && cat "$2" > '.$params.'; shift; done; printf "AAECAwQFBgcICQoLDA0ODxAREhMUFRYXGBkaGxwdHh8=\n"';
    stubTools($stubs);

    (new Fido2Cli([], minGapMilliseconds: 0))->hmacSecret('Y3JlZC1pZA==', 'sixteen byte sal', 'securenotes.local', false);
    $lines = explode("\n", trim((string) file_get_contents($params)));
    unlink($params);

    expect($lines)->toHaveCount(4)
        ->and($lines[1])->toBe('securenotes.local')
        ->and($lines[2])->toBe('Y3JlZC1pZA==')
        ->and(base64_decode($lines[3]))->toBe('sixteen byte sal')
        ->and(glob(sys_get_temp_dir().'/securenotes-fido2-*'))->toBe([]);
});

it('turns a failing tool into a clear error', function () {
    $stubs = workingStubs('/dev/null');
    $stubs['fido2-assert'] = 'echo "fido_dev_get_assert: FIDO_ERR_NO_CREDENTIALS" >&2; exit 1';
    stubTools($stubs);
    $cli = new Fido2Cli([], minGapMilliseconds: 0);

    // Touch only: the error output is captured and can tell a wrong key apart.
    expect(fn () => $cli->hmacSecret('Y3JlZC1pZA==', random_bytes(32), 'securenotes.local', false))->toThrow(HardwareKeyUnavailable::class, 'not the key');

    // With a PIN the tool talks to the terminal itself, so the message points there and does not guess.
    expect(fn () => $cli->hmacSecret('Y3JlZC1pZA==', random_bytes(32), 'securenotes.local', true))->toThrow(HardwareKeyUnavailable::class, 'see the message above');
});

it('rejects output that is not a 32 byte secret', function () {
    $stubs = workingStubs('/dev/null');
    $stubs['fido2-assert'] = 'printf "c2hvcnQ=\n"';
    stubTools($stubs);

    expect(fn () => (new Fido2Cli([], minGapMilliseconds: 0))->hmacSecret('Y3JlZC1pZA==', random_bytes(32), 'securenotes.local', false))
        ->toThrow(HardwareKeyUnavailable::class, 'no secret');
});

it('retries a transient read error once the tool is started right after another run', function () {
    $counter = sys_get_temp_dir().'/securenotes-stub-count-'.bin2hex(random_bytes(4));
    $stubs = workingStubs('/dev/null');
    $stubs['fido2-assert'] = 'n=$(cat '.$counter.' 2>/dev/null || echo 0); echo $((n+1)) > '.$counter.'; if [ "$n" -lt 2 ]; then echo "fido_dev_get_assert: FIDO_ERR_RX" >&2; exit 1; fi; printf "AAECAwQFBgcICQoLDA0ODxAREhMUFRYXGBkaGxwdHh8=\n"';
    stubTools($stubs);

    $secret = (new Fido2Cli([], minGapMilliseconds: 0))->hmacSecret('Y3JlZC1pZA==', random_bytes(32), 'securenotes.local', false);
    $attempts = (int) trim((string) file_get_contents($counter));
    unlink($counter);

    expect(strlen($secret))->toBe(32)->and($attempts)->toBe(3);
});

it('gives up on a read error that keeps coming back', function () {
    $stubs = workingStubs('/dev/null');
    $stubs['fido2-assert'] = 'echo "fido_dev_get_assert: FIDO_ERR_RX" >&2; exit 1';
    stubTools($stubs);

    expect(fn () => (new Fido2Cli([], minGapMilliseconds: 0))->hmacSecret('Y3JlZC1pZA==', random_bytes(32), 'securenotes.local', false))
        ->toThrow(HardwareKeyUnavailable::class, 'FIDO_ERR_RX');
});

it('spaces out tool runs so one does not start on top of the previous one', function () {
    $log = tempnam(sys_get_temp_dir(), 'securenotes-log-');
    stubTools(workingStubs($log));
    (new Fido2Cli([], minGapMilliseconds: 0))->hmacSecret('Y3JlZC1pZA==', random_bytes(32), 'securenotes.local', false);
    $runs = fn (): int => substr_count((string) file_get_contents($log), 'assert ');
    $first = $runs();

    // The wait is faked and an hour long: a slow machine cannot use it up between the two runs.
    $waits = [];
    Sleep::fake();
    Sleep::whenFakingSleep(function (CarbonInterval $wait) use (&$waits, $runs): void {
        if ($wait->totalSeconds > 1) { // the shorter ones only look whether the tool is done
            $waits[] = ['seconds' => $wait->totalSeconds, 'runs' => $runs()];
        }
    });
    try {
        (new Fido2Cli([], minGapMilliseconds: 3_600_000))->hmacSecret('Y3JlZC1pZA==', random_bytes(32), 'securenotes.local', false);
    } finally {
        Sleep::fake(false);
    }

    expect($first)->toBeGreaterThan(0)
        ->and($waits)->toHaveCount(1)
        ->and($waits[0]['seconds'])->toBeGreaterThan(3000)->toBeLessThanOrEqual(3600)
        ->and($waits[0]['runs'])->toBe($first) // it waited before the second run started
        ->and($runs())->toBe(2 * $first);
    unlink($log);
});

it('gives up when the key is never touched', function () {
    $stubs = workingStubs('/dev/null');
    $stubs['fido2-assert'] = 'exec sleep 30';
    stubTools($stubs);

    $started = microtime(true);

    expect(fn () => (new Fido2Cli([], touchTimeoutSeconds: 1, minGapMilliseconds: 0))->hmacSecret('Y3JlZC1pZA==', random_bytes(32), 'securenotes.local', false))
        ->toThrow(HardwareKeyUnavailable::class, 'not touched in time')
        ->and(microtime(true) - $started)->toBeLessThan(5.0);
});

it('fails clearly when no key is plugged in', function () {
    $stubs = workingStubs('/dev/null');
    $stubs['fido2-token'] = 'exit 0';
    stubTools($stubs);
    $cli = new Fido2Cli([], minGapMilliseconds: 0);

    expect(fn () => $cli->makeCredential('securenotes.local', true))->toThrow(HardwareKeyUnavailable::class, 'No security key found')
        ->and(fn () => $cli->hmacSecret('x', 'y', 'securenotes.local', false))->toThrow(HardwareKeyUnavailable::class, 'No security key found');
});
