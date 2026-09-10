<?php

declare(strict_types=1);

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Http;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // No test ever reaches an external provider. A stray call is a failure,
        // not a slow test — see .claude/rules/testing.md.
        Http::preventStrayRequests();
    }
}
