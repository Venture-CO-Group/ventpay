<?php

declare(strict_types=1);

namespace App\Modules\Platform\Infrastructure\Mail;

use App\Modules\Platform\Domain\Mail\MailRefused;
use App\Modules\Platform\Domain\Mail\MailTemporarilyUnavailable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Support\Facades\Config;
use RuntimeException;

/**
 * The HTTP half of the ventMail adapter — `POST /v1/messages`, the
 * Mailgun-compatible structured send (ventMail `docs/openapi/ventmail-v1.yaml`,
 * `SendMessageController`).
 *
 * Hand-written rather than a client library, the same reason `StripeClient`
 * is: what we need is one JSON POST, and a generated client's types would
 * spread past this one file the moment somebody returned one.
 */
final class VentMailClient
{
    /**
     * Client errors that are ventMail throttling or timing out, not refusing.
     * A 408 or 429 sent again is not the same request answered differently —
     * it is the same request asked to wait, which retrying with backoff does.
     *
     * @var list<int>
     */
    private const TRANSIENT_STATUSES = [408, 429];

    public function __construct(private readonly HttpFactory $http) {}

    /**
     * @param  array<string, string>  $fields  the request body — `from`, `to`,
     *                                         `subject`, `template` and any
     *                                         `v:*` variables
     * @return array{id: ?string, status: ?string}
     *
     * @throws MailRefused a 4xx that is ventMail declining the request
     * @throws MailTemporarilyUnavailable no answer, a timeout, or throttling
     */
    public function send(array $fields, string $idempotencyKey): array
    {
        $baseUrl = rtrim((string) Config::get('ventpay.mail.ventmail.url'), '/');
        $apiKey = (string) Config::get('ventpay.mail.ventmail.api_key');

        if ($baseUrl === '' || $apiKey === '') {
            throw new RuntimeException(
                'ventMail is not configured (VENTMAIL_URL / VENTMAIL_API_KEY). It comes from the '
                .'environment and nowhere else.'
            );
        }

        try {
            $response = $this->http
                ->baseUrl($baseUrl)
                ->withToken($apiKey)
                ->withHeaders(['Idempotency-Key' => $idempotencyKey])
                ->timeout((int) Config::get('ventpay.mail.ventmail.timeout', 5))
                ->connectTimeout((int) Config::get('ventpay.mail.ventmail.connect_timeout', 3))
                ->asJson()
                ->acceptJson()
                ->post('/messages', $fields);
        } catch (ConnectionException $e) {
            // No answer at all: a timeout, a reset connection, a DNS
            // failure. Whether the mail went out anyway is unknown, and the
            // same Idempotency-Key on the retry is what keeps a resend from
            // becoming a second one.
            throw MailTemporarilyUnavailable::because($e::class);
        }

        if ($response->successful()) {
            /** @var array<string, mixed> $body */
            $body = $response->json() ?? [];

            return [
                'id' => is_string($body['id'] ?? null) ? $body['id'] : null,
                'status' => is_string($body['status'] ?? null) ? $body['status'] : null,
            ];
        }

        $code = $this->errorCode($response->json());

        if ($response->serverError() || in_array($response->status(), self::TRANSIENT_STATUSES, true)) {
            throw MailTemporarilyUnavailable::because($code ?? ('http_'.$response->status()));
        }

        throw MailRefused::withCode($code);
    }

    private function errorCode(mixed $body): ?string
    {
        if (! is_array($body) || ! is_array($body['error'] ?? null)) {
            return null;
        }

        return is_string($body['error']['code'] ?? null) ? $body['error']['code'] : null;
    }
}
