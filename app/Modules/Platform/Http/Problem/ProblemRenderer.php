<?php

declare(strict_types=1);

namespace App\Modules\Platform\Http\Problem;

use App\Modules\Platform\Domain\Money\CurrencyMismatch;
use App\Modules\Platform\Domain\Tenancy\TenantContextMissing;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/**
 * Turns an exception into RFC 7807, with the trace id the logs carry.
 *
 * One shape for every failure, and no internals in it: a class name or a SQL
 * fragment in an error body is how a schema gets mapped from the outside.
 */
final class ProblemRenderer
{
    public static function render(Throwable $e, Request $request): ?JsonResponse
    {
        if (! $request->expectsJson()) {
            return null;
        }

        return match (true) {
            $e instanceof ValidationException => Problem::response(
                422,
                'validation-failed',
                'Validation failed',
                'The request body did not pass validation.',
                ['errors' => $e->errors()],
            ),
            $e instanceof ModelNotFoundException => Problem::response(
                404,
                'not-found',
                'Not found',
                'No such resource exists for this tenant.',
            ),
            $e instanceof AuthorizationException => Problem::response(
                403,
                'forbidden',
                'Forbidden',
                'This caller may not perform that operation.',
            ),
            $e instanceof TenantContextMissing => Problem::response(
                400,
                'tenant-required',
                'Tenant required',
                'This operation runs inside a tenant, and none was bound.',
            ),
            $e instanceof CurrencyMismatch => Problem::response(
                422,
                'currency-mismatch',
                'Currency mismatch',
                'Two amounts in different currencies cannot be combined.',
            ),
            $e instanceof HttpExceptionInterface => Problem::response(
                $e->getStatusCode(),
                'http-error',
                self::titleFor($e->getStatusCode()),
                $e->getMessage() !== '' ? $e->getMessage() : self::titleFor($e->getStatusCode()),
            ),
            default => null,
        };
    }

    private static function titleFor(int $status): string
    {
        return match ($status) {
            400 => 'Bad request',
            401 => 'Unauthenticated',
            403 => 'Forbidden',
            404 => 'Not found',
            405 => 'Method not allowed',
            409 => 'Conflict',
            422 => 'Unprocessable entity',
            429 => 'Too many requests',
            default => 'Request failed',
        };
    }
}
