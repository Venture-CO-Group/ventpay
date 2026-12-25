<?php

declare(strict_types=1);

namespace App\Modules\Customers\Domain\Search;

use RuntimeException;

/**
 * The index did not answer (down, refused, timed out, bad key). The search
 * falls back to Postgres; the indexing job retries. The message never carries
 * the query or a document.
 */
final class SearchIndexUnavailable extends RuntimeException {}
