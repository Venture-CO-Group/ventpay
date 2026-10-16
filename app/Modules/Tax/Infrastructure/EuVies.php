<?php

declare(strict_types=1);

namespace App\Modules\Tax\Infrastructure;

use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Tax\Domain\Contracts\RemembersViesChecks;
use App\Modules\Tax\Domain\Contracts\Vies;
use App\Modules\Tax\Domain\VatNumber;
use App\Modules\Tax\Domain\ViesOutcome;
use App\Modules\Tax\Domain\ViesUnavailable;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as Http;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Str;
use InvalidArgumentException;
use SimpleXMLElement;
use Throwable;

/**
 * The Commission's VAT number verification service (specifikáció 11.3).
 *
 * Two things shape this class, and both come from the service being unreliable
 * in a way that matters more than most.
 *
 * Every answer is written down, valid or not, with the consultation number the
 * service returns. That number — not our log — is what a tax authority accepts
 * as proof that the check happened on the day, and an invoice charging nothing
 * on the strength of a reverse charge has no other defence.
 *
 * And an outage is never read as "invalid". The service is down often enough
 * that the specification plans for it: a recent successful check stands in, and
 * past that window the answer is a refusal that the engine turns into a human
 * decision. Conflating the two would charge VAT to every reverse-charge
 * customer for the length of an outage, and each of those is a document
 * somebody has to correct afterwards.
 */
final readonly class EuVies implements RemembersViesChecks, Vies
{
    private const TIMEOUT_SECONDS = 10;

    private const CONNECT_TIMEOUT_SECONDS = 5;

    /** A verification answer is a few hundred bytes. */
    private const MAX_BODY_BYTES = 65_536;

    public function __construct(
        private Http $http,
        private DatabaseManager $database,
        private TenantContext $tenants,
    ) {}

    public function check(string $vatNumber): ViesOutcome
    {
        // The canonical form, used from here on and nowhere else the raw input.
        // A customer types 'de123456789 ' and the service happily answers it —
        // and then the insert fails a CHECK constraint, *after* the network
        // call, as a raw QueryException that the tax engine has no branch for.
        // The lookup below would miss for the same reason, so a cached check
        // written under the canonical form would sit there unread.
        $number = VatNumber::parse($vatNumber);

        try {
            $answer = $this->ask($number->prefix, $number->digits());
        } catch (ViesUnavailable $e) {
            // The cache is consulted only after the service has actually
            // failed, never instead of asking. A check that is on file is
            // evidence about the day it was made, and using it while the
            // service is up would silently age every verification.
            $cached = $this->recentCheck($number->value);

            if ($cached === null) {
                throw $e;
            }

            return $cached;
        }

        return $this->record($number, $answer);
    }

    public function lastValidCheck(string $vatNumber): ?ViesOutcome
    {
        // The same canonical form `check()` writes under, or the lookup misses.
        return $this->recentCheck(VatNumber::parse($vatNumber)->value);
    }

    /**
     * @return array{0: bool, 1: ?string, 2: ?string}
     */
    private function ask(string $country, string $number): array
    {
        try {
            $response = $this->http
                ->withHeaders(['Content-Type' => 'text/xml; charset=utf-8'])
                ->withBody($this->envelope($country, $number), 'text/xml')
                ->timeout(self::TIMEOUT_SECONDS)
                ->connectTimeout(self::CONNECT_TIMEOUT_SECONDS)
                ->post($this->endpoint());
        } catch (ConnectionException $e) {
            throw ViesUnavailable::because('the service did not answer', $e);
        }

        if ($response->failed()) {
            throw ViesUnavailable::because('the service answered '.$response->status());
        }

        // The parser's guard, not the socket's: by here the body has been read.
        // A real limit on what arrives belongs in the HTTP client, and this one
        // stops an oversized answer from being parsed twice rather than from
        // being received.
        if (strlen($response->body()) > self::MAX_BODY_BYTES) {
            throw ViesUnavailable::because('the answer was larger than a verification can be');
        }

        return $this->parse($response->body());
    }

    /**
     * @return array{0: bool, 1: ?string, 2: ?string}
     */
    private function parse(string $body): array
    {
        $previous = libxml_use_internal_errors(true);

        try {
            // LIBXML_NONET and no LIBXML_NOENT: entities are not substituted,
            // so neither an external entity nor an expansion has anything to
            // act on. The service is trusted; the bytes on the wire are not.
            $parsed = simplexml_load_string($body, options: LIBXML_NONET | LIBXML_NOCDATA);
        } catch (Throwable) {
            $parsed = false;
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }

        if (! $parsed instanceof SimpleXMLElement) {
            throw ViesUnavailable::because('the answer is not XML this adapter can read');
        }

        $valid = $parsed->xpath('//*[local-name()="valid"]')[0] ?? null;

        if ($valid === null) {
            // A SOAP fault, or a shape we do not know. Refusing is the only
            // safe reading: the absence of a "valid" element is not a "no".
            throw ViesUnavailable::because('the answer carried no verification result');
        }

        $consultation = $parsed->xpath('//*[local-name()="requestIdentifier"]')[0] ?? null;
        // The trader's name (#75). Several member states do not disclose it
        // and answer '---'; that is "not given", not a name.
        $name = trim((string) ($parsed->xpath('//*[local-name()="name"]')[0] ?? ''));

        return [
            trim((string) $valid) === 'true',
            $consultation === null ? null : Str::limit(trim((string) $consultation), 60, ''),
            $name === '' || trim($name, '- ') === '' ? null : Str::limit($name, 255, ''),
        ];
    }

    /**
     * @param  array{0: bool, 1: ?string, 2: ?string}  $answer
     */
    private function record(VatNumber $number, array $answer): ViesOutcome
    {
        [$valid, $consultation, $traderName] = $answer;

        $id = (string) Str::uuid();
        $requestedAt = Date::now();

        $this->table()->insert([
            'id' => $id,
            // Through the context, like every other writer in this system. Read
            // straight from the session variable it could be null, and the
            // failure would then be a not-null violation *after* the network
            // call — losing the service's answer — instead of the domain error
            // the caller can act on.
            'tenant_id' => $this->tenants->id(),
            'vat_number' => $number->value,
            // The ISO country, not the prefix: 'EL' is not a member state and a
            // reader comparing this column against the registry would find
            // nothing for every Greek customer.
            'country' => $number->country(),
            'requested_at' => $requestedAt,
            'valid' => $valid,
            'consultation_number' => $consultation,
            'trader_name' => $traderName,
            'created_at' => $requestedAt,
            'updated_at' => $requestedAt,
        ]);

        return new ViesOutcome(
            valid: $valid,
            checkedAt: $requestedAt,
            consultationNumber: $consultation,
            checkId: $id,
            traderName: $traderName,
        );
    }

    private function recentCheck(string $vatNumber): ?ViesOutcome
    {
        $days = (int) Config::get('ventpay.tax.vies_cache_days');

        $row = $this->table()
            ->where('vat_number', $vatNumber)
            // Only a *successful* check stands in. A row saying "invalid" is an
            // answer too, but standing in for an outage with it would keep
            // charging a customer whose number may have been corrected since.
            ->where('valid', true)
            ->where('requested_at', '>=', Date::now()->subDays($days))
            ->orderByDesc('requested_at')
            ->first();

        if ($row === null) {
            return null;
        }

        return new ViesOutcome(
            valid: true,
            checkedAt: Carbon::parse((string) $row->requested_at),
            consultationNumber: $row->consultation_number === null ? null : (string) $row->consultation_number,
            checkId: (string) $row->id,
            // Said out loud, because a document issued on this basis rests on a
            // check from another day, and the decision has to be able to say so.
            fromCache: true,
            traderName: $row->trader_name === null ? null : (string) $row->trader_name,
        );
    }

    /**
     * The configured endpoint, over TLS.
     *
     * Checked rather than assumed: the default is https, and M3.1 learned that
     * a default is not a guarantee — an env var is one line. What travels here
     * is a VAT number and what comes back decides whether an invoice charges
     * tax, so an unauthenticated channel lets anybody on the path choose both.
     */
    private function endpoint(): string
    {
        $endpoint = (string) Config::get('ventpay.tax.vies_endpoint');

        if (! str_starts_with($endpoint, 'https://')) {
            throw new InvalidArgumentException(
                'The VAT verification endpoint must be https. Over plain HTTP anybody on the path can '
                .'decide whether an invoice charges tax.'
            );
        }

        return $endpoint;
    }

    private function envelope(string $country, string $number): string
    {
        // Both halves have been through the shape check above, so nothing here
        // can carry markup into the body.
        return <<<XML
            <?xml version="1.0" encoding="UTF-8"?>
            <soap:Envelope xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/">
              <soap:Body>
                <checkVat xmlns="urn:ec.europa.eu:taxud:vies:services:checkVat:types">
                  <countryCode>{$country}</countryCode>
                  <vatNumber>{$number}</vatNumber>
                </checkVat>
              </soap:Body>
            </soap:Envelope>
            XML;
    }

    private function table(): Builder
    {
        return $this->database->connection()->table('vies_checks');
    }
}
