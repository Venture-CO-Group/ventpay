<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Domain\Query;

use InvalidArgumentException;

/**
 * A journal cursor this system did not issue.
 *
 * Its own type, so a reader can refuse THIS and nothing else. The admin
 * screen used to catch every InvalidArgumentException around `page()` — and
 * Carbon's format errors are InvalidArgumentExceptions too, so a data problem
 * on page two would have become a silent "start again". Still an
 * InvalidArgumentException, so callers that catch the parent see no change.
 */
final class InvalidJournalCursor extends InvalidArgumentException {}
