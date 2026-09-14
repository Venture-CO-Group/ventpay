<?php

declare(strict_types=1);

namespace App\Modules\Fx\Infrastructure;

use App\Modules\Fx\Domain\Contracts\FxProvider;
use App\Modules\Fx\Domain\FxQuote;
use App\Modules\Fx\Domain\FxSourceUnavailable;
use App\Modules\Fx\Domain\FxSourceUnreadable;
use App\Modules\Fx\Domain\UnknownFxCurrency;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as Http;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Date;
use InvalidArgumentException;
use SimpleXMLElement;
use Throwable;

/**
 * The Hungarian central bank's published daily rates (specifikáció 7).
 *
 * A SOAP service that answers with XML inside XML: the envelope carries a
 * string, and that string is the rate document. Both layers are parsed here
 * and nowhere else, which is the whole reason this class exists — the rest of
 * the system sees an FxQuote with a decimal string on it.
 *
 * The service's exact call shape has to be confirmed against the live endpoint
 * before FX_LIVE is flipped (HUMAN-QUEUE #5). What is written here follows the
 * published description; the fixtures under tests/Fixtures/mnb are therefore
 * *not* recordings, and the same caveat applies as to the Stripe ones (#21).
 *
 * Two things are deliberate and worth saying out loud.
 *
 * The rate is read as a *string* and the decimal comma is turned into a point.
 * The service publishes `402,37`, and `(float) '402,37'` is 402.0 in PHP — a
 * silent loss of the fraction on every quotation, in the direction nobody
 * notices because the number still looks like a rate.
 *
 * And `unit` is read, never assumed. Some currencies are quoted per hundred;
 * assuming one makes an invoice a hundred times wrong and looks like nothing.
 */
final class MnbRateProvider implements FxProvider
{
    private const SOAP_ACTION = 'http://www.mnb.hu/webservices/GetExchangeRates';

    private const TIMEOUT_SECONDS = 10;

    private const CONNECT_TIMEOUT_SECONDS = 5;

    /** A day of quotations is a few kilobytes; this is two orders of margin. */
    private const MAX_BODY_BYTES = 262_144;

    public function __construct(private readonly Http $http) {}

    public function quote(string $currency, string $quoteDate): FxQuote
    {
        // Before the call, not after: this is the moment the source was asked,
        // and it is what decides which of two overlapping loads has the newer
        // reading of a day.
        $observedAt = Date::now();

        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $quoteDate) !== 1) {
            throw new InvalidArgumentException("'{$quoteDate}' is not a Y-m-d date.");
        }

        $currency = strtoupper($currency);

        if (preg_match('/^[A-Z]{3}$/', $currency) !== 1) {
            // It goes into the request body. A currency code is three letters
            // and nothing else.
            throw new InvalidArgumentException("'{$currency}' is not a currency code.");
        }

        $rates = $this->fetch($currency, $quoteDate);

        foreach ($rates->Day ?? [] as $day) {
            if ((string) $day['date'] !== $quoteDate) {
                // Only the day asked for. The service answers a range, and
                // silently taking a neighbouring day here would be the
                // estimation the specification forbids — done one layer too
                // deep for anybody to see.
                continue;
            }

            foreach ($day->Rate ?? [] as $rate) {
                if ((string) $rate['curr'] !== $currency) {
                    continue;
                }

                return new FxQuote(
                    currency: $currency,
                    unit: $this->unit($rate),
                    rate: $this->rate($rate),
                    quoteDate: $quoteDate,
                    source: 'mnb',
                    observedAt: $observedAt,
                );
            }
        }

        // No quotation for that currency on that day. Not an error and not a
        // guess: a weekend has none, and the staleness rule above this decides
        // what to do about it.
        throw UnknownFxCurrency::of($currency);
    }

    private function fetch(string $currency, string $quoteDate): SimpleXMLElement
    {
        $envelope = $this->envelope($currency, $quoteDate);

        try {
            $response = $this->http
                ->withHeaders(['Content-Type' => 'text/xml; charset=utf-8', 'SOAPAction' => self::SOAP_ACTION])
                ->withBody($envelope, 'text/xml')
                // Explicit, because this runs on a schedule: the framework's
                // default would let one hung connection hold the job for half a
                // minute per currency, and the job holds a lock while it does.
                ->timeout(self::TIMEOUT_SECONDS)
                ->connectTimeout(self::CONNECT_TIMEOUT_SECONDS)
                ->post((string) Config::get('ventpay.fx.mnb.endpoint'));
        } catch (ConnectionException $e) {
            throw FxSourceUnavailable::because('the service did not answer', $e);
        }

        if ($response->failed()) {
            throw FxSourceUnavailable::because('the service answered '.$response->status());
        }

        if (strlen($response->body()) > self::MAX_BODY_BYTES) {
            // A day's quotations are a few kilobytes. Anything past this is not
            // the document we asked for, and parsing it twice — envelope, then
            // the document inside it — is work done on somebody else's terms.
            throw FxSourceUnavailable::because('the answer was larger than a day of quotations can be');
        }

        return $this->parseRates($this->unwrap($response->body()));
    }

    /**
     * The rate document, out of the SOAP envelope that carries it as text.
     */
    private function unwrap(string $body): string
    {
        $envelope = $this->parse($body, 'the SOAP envelope');
        $result = (string) ($envelope->xpath('//*[local-name()="GetExchangeRatesResult"]')[0] ?? '');

        if (trim($result) === '') {
            throw FxSourceUnavailable::because('the envelope carried no rate document');
        }

        return $result;
    }

    private function parseRates(string $document): SimpleXMLElement
    {
        return $this->parse($document, 'the rate document');
    }

    private function parse(string $xml, string $what): SimpleXMLElement
    {
        $previous = libxml_use_internal_errors(true);

        try {
            // LIBXML_NONET so a document that names an external entity cannot
            // make this process fetch it. The service is trusted; the bytes on
            // the wire are not the service.
            $parsed = simplexml_load_string($xml, options: LIBXML_NONET | LIBXML_NOCDATA);
        } catch (Throwable) {
            $parsed = false;
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }

        if ($parsed === false) {
            // Unavailable, not unreadable: an answer that is not the document
            // we asked for is the same answer for every currency, and asking
            // again per currency is a fan-out for nothing. Only the fields
            // *inside* a quotation are that quotation's own problem.
            throw FxSourceUnavailable::because("{$what} is not XML this adapter can read");
        }

        return $parsed;
    }

    private function unit(SimpleXMLElement $rate): int
    {
        $unit = (string) $rate['unit'];

        if (preg_match('/^\d+$/', $unit) !== 1 || (int) $unit < 1) {
            // Never defaulted to one. Some currencies are quoted per hundred,
            // and a missing unit read as one is an amount a hundred times off.
            throw FxSourceUnreadable::because(
                "a quotation carries no usable unit ('".FxSourceUnreadable::excerpt($unit)."')"
            );
        }

        return (int) $unit;
    }

    private function rate(SimpleXMLElement $rate): string
    {
        // The published form uses a decimal comma. Cast to float it loses the
        // fraction silently — `(float) '402,37'` is 402.0 — so the value stays
        // a string from here to the database.
        $value = str_replace(',', '.', trim((string) $rate));

        // The "is it zero" check is on the string, not on `(float) $value`:
        // casting to compare would be the very thing the line above exists to
        // avoid, and it reads to anybody scanning for floats as one.
        if (preg_match('/^\d+(\.\d+)?$/', $value) !== 1 || preg_match('/^0+(\.0+)?$/', $value) === 1) {
            throw FxSourceUnreadable::because(
                "a quotation carries no usable rate ('".FxSourceUnreadable::excerpt($value)."')"
            );
        }

        return $value;
    }

    private function envelope(string $currency, string $quoteDate): string
    {
        return <<<XML
            <?xml version="1.0" encoding="utf-8"?>
            <soap:Envelope xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/">
              <soap:Body>
                <GetExchangeRates xmlns="http://www.mnb.hu/webservices/">
                  <startDate>{$quoteDate}</startDate>
                  <endDate>{$quoteDate}</endDate>
                  <currencyNames>{$currency}</currencyNames>
                </GetExchangeRates>
              </soap:Body>
            </soap:Envelope>
            XML;
    }
}
