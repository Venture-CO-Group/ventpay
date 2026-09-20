<?php

declare(strict_types=1);

namespace App\Modules\Platform\Http\Problem;

use App\Modules\Payments\Domain\Payment\PaymentExceedsOutstanding;
use App\Modules\Platform\Domain\Money\CurrencyMismatch;
use App\Modules\Platform\Domain\Problem\Conflict;
use App\Modules\Platform\Domain\Problem\Unprocessable;
use App\Modules\Platform\Domain\Tenancy\TenantContextMissing;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Throwable;

/**
 * Turns an exception into RFC 7807, with the trace id the logs carry.
 *
 * Nothing from the exception message reaches the body. Laravel's own messages
 * are written for a developer reading a stack trace: a ModelNotFoundException
 * says "No query results for model [App\Modules\Customers\...\Customer] 9f8e",
 * and an authorization failure explains which tenant the resource belongs to.
 * Both map a schema and a data model for whoever asked.
 *
 * Matching happens on the *prepared* exception types, because
 * Illuminate\Foundation\Exceptions\Handler runs prepareException() before the
 * render callbacks: a ModelNotFoundException never arrives as one here, it
 * arrives as a NotFoundHttpException. Matching the original types looked right
 * and was dead code.
 */
final class ProblemRenderer
{
    public static function render(Throwable $e, Request $request): ?JsonResponse
    {
        if (! self::wantsProblem($request)) {
            return null;
        }

        return match (true) {
            $e instanceof ValidationException => Problem::response(
                422,
                'validation-failed',
                'Validation failed',
                'The request body did not pass validation.',
                // The validator's messages are ours and name only fields.
                ['errors' => $e->errors()],
            ),
            $e instanceof NotFoundHttpException => Problem::response(
                404,
                'not-found',
                'Not found',
                'No such resource exists for this tenant.',
            ),
            $e instanceof AccessDeniedHttpException => Problem::response(
                403,
                'forbidden',
                'Forbidden',
                'This caller may not perform that operation.',
            ),
            // Marker interfaces, so the kernel stays ignorant of the modules
            // while still answering their refusals properly.
            $e instanceof Conflict => Problem::response(
                409,
                $e->problemType(),
                'Conflict',
                'The resource is not in a state that allows this operation.',
            ),
            $e instanceof Unprocessable => Problem::response(
                422,
                $e->problemType(),
                'Cannot be processed',
                'The request was understood and refused by a rule.',
                // The caller's own parameters, echoed; never the message.
                $e->problemParameters(),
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
            // A conflict, not a fault. The type exists so the dunning ladder
            // can tell "a person has to decide" from "we broke"; without this
            // line the HTTP edge would make exactly the opposite mistake one
            // layer up and answer 500 to something it can name.
            $e instanceof PaymentExceedsOutstanding => Problem::response(
                409,
                'payment-exceeds-outstanding',
                'Payment larger than the amount owed',
                'A payment is already in flight for more than this document still owes. '
                .'Cancel it before collecting again.',
            ),
            $e instanceof InvalidArgumentException => Problem::response(
                400,
                'invalid-request',
                'Bad request',
                'One of the request parameters is not usable.',
            ),
            $e instanceof HttpExceptionInterface => Problem::response(
                $e->getStatusCode(),
                'http-error',
                self::titleFor($e->getStatusCode()),
                self::detailFor($e->getStatusCode()),
                // The exception's own headers, because some of them are the
                // answer: a 429 without Retry-After tells the caller to guess.
                headers: self::safeHeaders($e->getHeaders()),
            ),
            // Everything else is a 500, and a 500 says nothing but its trace id.
            default => Problem::response(
                500,
                'internal-error',
                'Request failed',
                'Something went wrong on our side. Quote the trace id when reporting it.',
            ),
        };
    }

    /**
     * An API caller gets problem+json even when it accepts any content type,
     * because a JSON client handed an HTML error page has nothing to work with.
     */
    /**
     * Only headers that are part of the protocol answer. Anything an
     * exception carried for its own reasons stays out of the response.
     *
     * @param  array<string, string>  $headers
     * @return array<string, string>
     */
    private static function safeHeaders(array $headers): array
    {
        $allowed = ['retry-after', 'x-ratelimit-limit', 'x-ratelimit-remaining', 'allow', 'www-authenticate'];

        return array_filter(
            $headers,
            fn (string $name): bool => in_array(strtolower($name), $allowed, true),
            ARRAY_FILTER_USE_KEY,
        );
    }

    private static function wantsProblem(Request $request): bool
    {
        return $request->expectsJson()
            || $request->is('v1/*')
            || $request->acceptsAnyContentType();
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
            415 => 'Unsupported media type',
            422 => 'Unprocessable entity',
            429 => 'Too many requests',
            default => 'Request failed',
        };
    }

    private static function detailFor(int $status): string
    {
        return match ($status) {
            400 => 'The request could not be understood.',
            401 => 'This request carries no usable identity.',
            403 => 'This caller may not perform that operation.',
            404 => 'No such resource exists for this tenant.',
            405 => 'That method is not allowed on this resource.',
            409 => 'The resource is in a state that does not allow this operation.',
            415 => 'That media type is not accepted here.',
            422 => 'The request was understood but cannot be processed.',
            429 => 'Too many requests. Retry after the period given in the headers.',
            default => 'The request could not be completed.',
        };
    }
}
