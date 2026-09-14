<?php

declare(strict_types=1);

namespace App\Modules\Tax\Infrastructure;

use App\Modules\Tax\Domain\Contracts\Vies;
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
final readonly class EuVies implements Vies
{
    private const TIMEOUT_SECONDS = 10;

    private const CONNECT_TIMEOUT_SECONDS = 5;

    /** A verification answer is a few hundred bytes. */
    private const MAX_BODY_BYTES = 65_536;

    public function __construct(
        private Http $http,
        private DatabaseManager $database,
    ) {}

    public function check(string $vatNumber): ViesOutcome
    {
        [$country, $number] = $this->split($vatNumber);

        try {
            $answer = $this->ask($country, $number);
        } catch (ViesUnavailable $e) {
            // The cache is consulted only after the service has actually
            // failed, never instead of asking. A check that is on file is
            // evidence about the day it was made, and using it while the
            // service is up would silently age every verification.
            $cached = $this->recentCheck($vatNumber);

            if ($cached === null) {
                throw $e;
            }

            return $cached;
        }

        return $this->record($vatNumber, $country, $answer);
    }

    /**
     * @return array{0: bool, 1: ?string}
     */
    private function ask(string $country, string $number): array
    {
        try {
            $response = $this->http
                ->withHeaders(['Content-Type' => 'text/xml; charset=utf-8'])
                ->withBody($this->envelope($country, $number), 'text/xml')
                ->timeout(self::TIMEOUT_SECONDS)
                ->connectTimeout(self::CONNECT_TIMEOUT_SECONDS)
                ->post((string) Config::get('ventpay.tax.vies_endpoint'));
        } catch (ConnectionException $e) {
            throw ViesUnavailable::because('the service did not answer', $e);
        }

        if ($response->failed()) {
            throw ViesUnavailable::because('the service answered '.$response->status());
        }

        if (strlen($response->body()) > self::MAX_BODY_BYTES) {
            throw ViesUnavailable::because('the answer was larger than a verification can be');
        }

        return $this->parse($response->body());
    }

    /**
     * @return array{0: bool, 1: ?string}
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

        return [
            trim((string) $valid) === 'true',
            $consultation === null ? null : Str::limit(trim((string) $consultation), 60, ''),
        ];
    }

    /**
     * @param  array{0: bool, 1: ?string}  $answer
     */
    private function record(string $vatNumber, string $country, array $answer): ViesOutcome
    {
        [$valid, $consultation] = $answer;

        $id = (string) Str::uuid();
        $requestedAt = Date::now();

        $this->table()->insert([
            'id' => $id,
            'tenant_id' => $this->database->connection()->selectOne(
                "select nullif(current_setting('".$this->sessionVariable()."', true), '')::uuid as id"
            )?->id,
            'vat_number' => $vatNumber,
            'country' => $country,
            'requested_at' => $requestedAt,
            'valid' => $valid,
            'consultation_number' => $consultation,
            'created_at' => $requestedAt,
            'updated_at' => $requestedAt,
        ]);

        return new ViesOutcome(
            valid: $valid,
            checkedAt: $requestedAt,
            consultationNumber: $consultation,
            checkId: $id,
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
        );
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function split(string $vatNumber): array
    {
        $vatNumber = strtoupper(trim($vatNumber));

        if (preg_match('/^([A-Z]{2})([0-9A-Z]{2,18})$/', $vatNumber, $matches) !== 1) {
            // It goes into the request body, and into a column with a CHECK on
            // it. Neither is a good place to find out the shape was wrong.
            throw new InvalidArgumentException("'{$vatNumber}' is not a community VAT number.");
        }

        return [$matches[1], $matches[2]];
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

    private function sessionVariable(): string
    {
        $variable = (string) Config::get('ventpay.tenancy.session_variable');

        if (preg_match('/^[a-z_][a-z0-9_.]*$/', $variable) !== 1) {
            throw new InvalidArgumentException("Refusing to use '{$variable}' as a session variable name.");
        }

        return $variable;
    }

    private function table(): Builder
    {
        return $this->database->connection()->table('vies_checks');
    }
}
