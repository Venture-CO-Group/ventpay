<?php

declare(strict_types=1);

namespace App\Modules\Payments\Infrastructure\SimplePay;

use App\Modules\Payments\Domain\Gateway\GatewayCallFailed;
use App\Modules\Platform\Domain\ReadsPayloadDepth;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Str;
use JsonException;
use RuntimeException;

/**
 * The HTTP half of the SimplePay adapter.
 *
 * Hand-written rather than the provider's SDK, for the reason a contract test
 * already enforces on Stripe: an SDK's types spread past the adapter the moment
 * somebody returns one, and then a third provider is a project rather than a
 * file. What is needed here is three signed JSON POSTs.
 *
 * BOTH DIRECTIONS ARE SIGNED, and both are checked. Signing our request proves
 * to the provider that it is ours; checking the response's signature is what
 * makes the answer evidence rather than whatever arrived on port 443. An
 * adapter that verifies inbound notifications and then believes an unsigned
 * reply has moved the hole rather than closed it — and this is the reply the
 * fourth prohibition sends us back to the provider for.
 *
 * The secret never leaves this class and never reaches a log: Laravel's HTTP
 * client puts request headers into its exception messages, so failures are
 * raised from the decoded body rather than by `throw()`.
 */
final class SimplePayClient
{
    use ReadsPayloadDepth;

    private const ALGORITHM = 'sha384';

    public function __construct(private readonly HttpFactory $http) {}

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function post(string $path, array $payload): array
    {
        $merchant = $this->merchant();

        // 32 alphanumeric characters from a CSPRNG, per request: it is what
        // makes two otherwise identical bodies produce two different
        // signatures, so a captured request cannot be replayed as a new one.
        $salt = Str::random(32);

        $body = json_encode(
            ['merchant' => $merchant, 'salt' => $salt] + $payload,
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
        );

        if ($body === false) {
            throw new RuntimeException('The SimplePay request could not be encoded.');
        }

        try {
            $response = $this->http
                ->withHeaders([
                    'Content-Type' => 'application/json',
                    'Signature' => $this->sign($body),
                ])
                ->withBody($body, 'application/json')
                ->timeout(20)
                ->post($this->endpoint().'/'.ltrim($path, '/'));
        } catch (ConnectionException) {
            // Never reached the provider, or never heard back. Not a refusal:
            // a create call that times out may have been carried out, and
            // treating it as a failure is how a second charge happens. The
            // `unanswered` shape carries the retryable failure for exactly
            // this reason.
            throw GatewayCallFailed::unanswered("what became of the {$path} call");
        }

        $raw = $response->body();

        // NOT OUR OWN REQUEST, REFLECTED. Both directions are signed with the
        // same key and the same construction, so a valid (body, signature)
        // pair in one direction is a valid one in the other — and whoever can
        // substitute the response is exactly whoever can see the request: a
        // broken TLS path, a diverted endpoint. Measured: replaying the
        // request as the reply made a refund that never reached the provider
        // come back as "accepted, in progress".
        //
        // The salt is what separates them: it is ours, per request, and the
        // provider answers with its own. A reply carrying our salt is either a
        // reflection or a provider echoing us, and neither is evidence.
        // The signature FIRST, before anything about the body is said — and
        // over the raw bytes, not over a re-encoding of the decoded value. The
        // reflection check below runs after it so a genuinely unsigned reply
        // is reported as unsigned, rather than as "our own request back".
        if (! $this->responseIsSigned($raw, $response->header('Signature'))) {
            throw GatewayCallFailed::unanswered(
                "whether the {$path} answer was its own — the response signature did not match"
            );
        }

        if (hash_equals($body, $raw)) {
            // EXACT, not a substring hunt — and ONE comparison, not two. The
            // signature check above has already established that the reply is
            // signed with our key, so a reply carrying the signature we sent
            // must carry the body we sent; the second disjunct that used to
            // stand here could not be true without this one. Measured: either
            // half could be deleted with every test still green, which is what
            // a dead branch looks like.
            //
            // Searching the raw reply for our salt was the tempting third
            // check and is the wrong one: providers echo the request's fields
            // routinely, and one that echoes the salt would make EVERY call
            // fail. A guard that takes the endpoint down when the provider
            // behaves normally is worse than the attack it prevents.
            throw GatewayCallFailed::unanswered(
                "whether the {$path} answer was its own — it carried our own request back"
            );
        }

        try {
            /** @var mixed $decoded */
            // The shared ceiling, not a literal: three readers have to agree
            // on how deep a payload may nest, and a contract test holds them
            // to one number.
            $decoded = json_decode($raw, true, self::maxPayloadDepth(), JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw GatewayCallFailed::unanswered("what the {$path} answer said — it was not readable JSON");
        }

        if (! is_array($decoded)) {
            // A bare `"ok"` is valid JSON and signs as happily as an object
            // does: the signature says who sent it, not what it is.
            throw GatewayCallFailed::unanswered("what the {$path} answer said — it was not an object");
        }

        /** @var array<string, mixed> $decoded */

        // The provider states its own errors inside a 200, so the status line
        // alone is not the answer.
        if (isset($decoded['errorCodes'])) {
            $codes = is_array($decoded['errorCodes']) ? $decoded['errorCodes'] : [$decoded['errorCodes']];

            // The codes and nothing else reach the message. The provider's
            // free text can carry the order reference and the customer's
            // e-mail address, and this reaches a log with no retention rule of
            // its own.
            throw GatewayCallFailed::because(
                $path.' ('.implode(', ', array_map(intval(...), $codes)).')',
                SimplePayErrors::map($codes),
            );
        }

        if ($response->failed()) {
            throw GatewayCallFailed::unanswered(
                "what the {$path} call did — status ".$response->status().' with no error code'
            );
        }

        return $decoded;
    }

    /**
     * Whether the reply is the provider's, checked in constant time.
     */
    private function responseIsSigned(string $raw, ?string $offered): bool
    {
        if ($offered === null || trim($offered) === '') {
            return false;
        }

        return hash_equals($this->sign($raw), trim($offered));
    }

    private function sign(string $body): string
    {
        return base64_encode(hash_hmac(self::ALGORITHM, $body, $this->secret(), true));
    }

    private function secret(): string
    {
        $secret = (string) Config::get('ventpay.payments.simplepay.secret');

        if ($secret === '') {
            // Loud, and before the network. An empty key would produce a
            // signature the provider rejects, and the operator would be
            // reading about a bad signature instead of a missing secret.
            throw new RuntimeException('No SimplePay secret is configured; no request can be signed.');
        }

        return $secret;
    }

    private function merchant(): string
    {
        $merchant = (string) Config::get('ventpay.payments.simplepay.merchant');

        if ($merchant === '') {
            throw new RuntimeException('No SimplePay merchant id is configured.');
        }

        return $merchant;
    }

    private function endpoint(): string
    {
        $endpoint = rtrim((string) Config::get('ventpay.payments.simplepay.endpoint'), '/');

        if (! str_starts_with($endpoint, 'https://')) {
            // A payment request over plain HTTP is the card details of
            // everybody who follows the link that comes back. Refused here
            // rather than trusted to a deployment checklist.
            throw new RuntimeException("The SimplePay endpoint '{$endpoint}' is not https.");
        }

        return $endpoint;
    }
}
