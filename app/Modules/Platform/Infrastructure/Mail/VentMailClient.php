<?php

declare(strict_types=1);

namespace App\Modules\Platform\Infrastructure\Mail;

use App\Modules\Platform\Domain\Contracts\MailTransport;
use App\Modules\Platform\Domain\Mail\MailMisconfigured;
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
final class VentMailClient implements MailTransport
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
     *                                         `v:*` variables, and `t:variables`
     *                                         (a JSON object of the link-valued
     *                                         variables — never logged)
     * @return array{id: ?string, status: ?string}
     *
     * @throws MailRefused a 4xx that is ventMail declining the request
     * @throws MailMisconfigured 401/403 (a credential problem) or a 3xx (a
     *                           deployment/URL problem — `withoutRedirecting()`
     *                           means this is the redirect itself), neither
     *                           a problem with the request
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

        $this->assertUsableUrl($baseUrl);

        try {
            $response = $this->http
                ->baseUrl($baseUrl)
                ->withToken($apiKey)
                ->withHeaders(['Idempotency-Key' => $idempotencyKey])
                ->timeout((int) Config::get('ventpay.mail.ventmail.timeout', 5))
                ->connectTimeout((int) Config::get('ventpay.mail.ventmail.connect_timeout', 3))
                // The first hop's https and the request's own bearer token
                // are not a guarantee about the second: a redirect can point
                // anywhere, carrying the same Authorization header with it.
                ->withoutRedirecting()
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

        if ($response->status() === 401 || $response->status() === 403) {
            // The credential, not the request — see MailMisconfigured.
            throw MailMisconfigured::withCode($code);
        }

        if ($response->redirect()) {
            // `withoutRedirecting()` means this is the 3xx itself, never
            // followed — ventMail does not answer a correct `VENTMAIL_URL`
            // this way. A wrong URL, a load balancer sending https traffic
            // back to http, a `www.` a person forgot: a human has to fix the
            // deployment, the same as a wrong API key, and treating it as a
            // final refusal (`MailRefused`) would say the REQUEST was wrong
            // and stop retrying a mail that a corrected URL could still send.
            throw MailMisconfigured::withCode($code ?? ('http_'.$response->status()));
        }

        if ($response->serverError() || in_array($response->status(), self::TRANSIENT_STATUSES, true)) {
            throw MailTemporarilyUnavailable::because($code ?? ('http_'.$response->status()));
        }

        throw MailRefused::withCode($code);
    }

    /**
     * `VENTMAIL_URL` over plain http is a local-dev-only convenience (the
     * default points at a loopback ventMail instance) — never once the
     * decision to go live has been made. Checked here rather than in config,
     * because "once VENTMAIL_ENABLED is true" is a fact about a moment, not
     * about the file, and a deploy can flip the switch without editing a
     * PHP file to notice it.
     */
    private function assertUsableUrl(string $baseUrl): void
    {
        if (parse_url($baseUrl, PHP_URL_SCHEME) === 'https') {
            return;
        }

        if (app()->environment('production') || (bool) Config::get('ventpay.family.ventmail_enabled')) {
            throw new RuntimeException(
                "VENTMAIL_URL must be https in production, and once VENTMAIL_ENABLED is true (got '{$baseUrl}')."
            );
        }
    }

    private function errorCode(mixed $body): ?string
    {
        if (! is_array($body) || ! is_array($body['error'] ?? null)) {
            return null;
        }

        return is_string($body['error']['code'] ?? null) ? $body['error']['code'] : null;
    }
}
