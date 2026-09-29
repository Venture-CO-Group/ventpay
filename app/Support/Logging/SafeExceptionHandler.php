<?php

declare(strict_types=1);

namespace App\Support\Logging;

use Illuminate\Foundation\Exceptions\Handler;
use Throwable;

/**
 * Laravel's own exception handler, with the console render path closed
 * (HUMAN-QUEUE #81 b).
 *
 * `Handler::renderForConsole()` hands the throwable straight to Symfony's
 * `ConsoleApplication::renderThrowable()`, which prints `getMessage()` and
 * every exception in the `getPrevious()` chain to STDOUT — a database
 * exception's message carries the bound values, exactly what
 * `bootstrap/app.php`'s own `$exceptions->report()` closure and `SafeReason`
 * exist to keep out of a log line, reached here through a door neither of
 * those covers: a queue worker's own STDOUT, captured by whatever supervises
 * it (systemd, Docker's log driver, Horizon), is not a Monolog channel at
 * all.
 *
 * Rewriting the real exception's message in place and handing Symfony THAT
 * was the first attempt, and PHP has no way to do it: `PDOException` — the
 * exception a raw driver failure actually throws — refuses `clone`, and
 * `trace` and `previous` are not reflectable properties on ANY exception in
 * this PHP version (they are internal engine state, not declared PHP
 * properties) — there is no API that sets either one after construction.
 *
 * So for a database exception this prints its OWN summary — the same shape
 * `bootstrap/app.php`'s report closure already logs — instead of asking
 * Symfony to render the real object.
 *
 * The NON-database path used to hand the real exception to
 * `parent::renderForConsole()` unguarded (PR #91 review S3) — Symfony's own
 * renderer, with none of `SafeReason`'s URL-credential/query removal or Luhn
 * PAN masking, and a raw trace that prints a frame's own arguments whenever
 * `zend.exception_ignore_args` is off. A business-logic exception's message
 * is not guaranteed free of either: a webhook delivery failure's message
 * carries the destination URL, complete with any token in its query string.
 * `SafeReason::fullText()` is the same reduction the database branch already
 * gets, applied here too.
 */
final class SafeExceptionHandler extends Handler
{
    public function renderForConsole($output, Throwable $e): void
    {
        $database = SafeReason::databaseCause($e);

        if ($database === null) {
            $output->writeln('<error>'.SafeReason::fullText($e).'</error>');

            return;
        }

        $output->writeln('<error>'.SafeReason::of($e).'</error>');
        $output->writeln('at '.$e->getFile().':'.$e->getLine());

        // Frames as file:line only, matching the report closure: with
        // `zend.exception_ignore_args` off (a development machine, a worker
        // started outside the shipped image) a frame's own arguments would
        // carry the same bound value the message does.
        foreach (array_slice($e->getTrace(), 0, 20) as $frame) {
            $output->writeln('  '.($frame['file'] ?? '?').':'.($frame['line'] ?? '?'));
        }
    }
}
