<?php

declare(strict_types=1);

namespace Tests;

use App\SecureNotes\Crypto\Unlock\Fido2\Fido2Runner;
use Illuminate\Support\Facades\Http;
use LaravelZero\Framework\Testing\TestCase as BaseTestCase;
use Tests\Support\FakeFido2Runner;
use Tests\Support\Processes;
use Tests\Support\TemporaryHome;

abstract class TestCase extends BaseTestCase
{
    /** The test's home folder (SECURENOTES_HOME): a new temporary folder, removed after the test. */
    public string $home;

    protected function setUp(): void
    {
        $this->home = TemporaryHome::use();

        parent::setUp();

        Http::preventStrayRequests();

        // No test reaches a real security key: a fake one with no credentials unless a test sets one up.
        $this->app->instance(Fido2Runner::class, new FakeFido2Runner);

        // In-process commands write the test home's .env, never the checkout's.
        $this->app->instance('mcp-suite-common.env_file', $this->home.'/.env');
    }

    protected function tearDown(): void
    {
        Processes::stopAll();

        parent::tearDown();

        TemporaryHome::forget();
    }
}
