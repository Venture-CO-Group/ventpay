<?php

declare(strict_types=1);

namespace Tests;

use App\Modules\Platform\Domain\Contracts\Outbox;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Http;
use Tests\Doubles\RefusesUnrecordedPublishedFields;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // No test ever reaches an external provider. A stray call is a failure,
        // not a slow test — see .claude/rules/testing.md.
        Http::preventStrayRequests();

        // The provider-side customer every Stripe charge now hangs from
        // (HUMAN-QUEUE #119): created once per customer on its first charge.
        // Answered here, first in line, so the tests that fake one Stripe
        // endpoint for the whole conversation keep faking what they mean to.
        Http::fake(['api.stripe.com/v1/customers' => Http::response(
            json_decode((string) file_get_contents(__DIR__.'/Fixtures/stripe/customer_created.json'), true),
        )]);

        // Every publishable event any test records is held to its recorded
        // field list, so a list and its producer cannot drift apart unseen.
        $this->app->extend(Outbox::class, fn (Outbox $outbox): Outbox => new RefusesUnrecordedPublishedFields($outbox));
    }
}
