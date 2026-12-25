<?php

declare(strict_types=1);

namespace App\Modules\Customers\Domain\Search;

/**
 * The index for this tenant and world does not exist (a 404 on a search). The
 * Postgres search answers, with a warning — an empty list would read as "no such
 * customer" — but the service is up, so this does not open the circuit breaker.
 */
final class SearchIndexMissing extends SearchIndexUnavailable {}
