<?php

declare(strict_types=1);

namespace Tests;

use Illuminate\Support\Facades\Http;
use LaravelZero\Framework\Testing\TestCase as BaseTestCase;
use Tests\Support\Processes;
use Tests\Support\TemporaryHome;

abstract class TestCase extends BaseTestCase
{
    /** The test's home folder (SECURENOTES_HOME): a new temporary folder, removed after the test. */
    protected string $home;

    protected function setUp(): void
    {
        $this->home = TemporaryHome::use();

        parent::setUp();

        Http::preventStrayRequests();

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
