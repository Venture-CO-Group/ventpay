<?php

declare(strict_types=1);

namespace App\Modules\Billing\Http\Controllers;

use App\Modules\Billing\Domain\Contracts\DocumentLinks;
use App\Modules\Billing\Domain\DocumentLinks\DocumentPage;
use App\Modules\Billing\Domain\DocumentLinks\DocumentPageLine;
use App\Modules\Billing\Domain\DocumentLinks\DocumentPdfUnavailable;
use App\Modules\Platform\Domain\Money\MoneyDisplay;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\Response as BaseResponse;

/**
 * `/p/invoice/{token}` (M7.7, ADR 0007): the customer's public document page,
 * and `/p/invoice/{token}/pdf`, the issuer's own PDF. Outside every
 * middleware group — no session, no cookie, no CSRF token: the token is the
 * only credential. Server-rendered, no script (CSP `default-src 'none'`),
 * never framed, never indexed, never cached.
 *
 * Read-only: nothing here can change a document, and the page holds no form.
 * The page shows the minimum a document needs (see `DocumentPage`); the
 * buyer's details are the PDF's. An unknown, revoked or expired link is the
 * same 404 (D13).
 */
final class DocumentPageController
{
    public function __construct(
        private readonly DocumentLinks $links,
        private readonly Repository $config,
    ) {}

    public function show(Request $request, string $token): BaseResponse
    {
        if (! $this->canonical($request, '/p/invoice/'.$token)) {
            return $this->message($request, null, 'not_found', 404);
        }

        $page = $this->links->page($token);

        return $page === null ? $this->message($request, null, 'not_found', 404) : $this->render($request, $token, $page);
    }

    public function pdf(Request $request, string $token): BaseResponse
    {
        if (! $this->canonical($request, '/p/invoice/'.$token.'/pdf')) {
            return $this->message($request, null, 'not_found', 404);
        }

        try {
            $pdf = $this->links->pdf($token);
        } catch (DocumentPdfUnavailable) {
            // Not issued, or not archived yet: a state, not a failure — the
            // same link works once the invoicer's file is in.
            return $this->message($request, null, 'pdf_unavailable', 409);
        }

        if ($pdf === null) {
            return $this->message($request, null, 'not_found', 404);
        }

        // The invoicer's number, reduced to what is safe in a header: it is
        // the provider's string, and a quote or a newline in it must not
        // become a second header.
        $filename = preg_replace('/[^A-Za-z0-9._-]/', '_', $pdf->number) ?: 'invoice';

        return new Response($pdf->bytes, 200, [
            'Content-Type' => $pdf->contentType,
            'Content-Disposition' => 'attachment; filename="'.$filename.'.pdf"',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
            'Referrer-Policy' => 'no-referrer',
            'X-Robots-Tag' => 'noindex, nofollow',
            'X-Content-Type-Options' => 'nosniff',
            // A buyer's name and address: never kept by any cache.
            'Cache-Control' => 'no-store, private',
        ]);
    }

    private function render(Request $request, string $token, DocumentPage $page): Response
    {
        $locale = $this->locale($request, $page->locale);

        // Money and dates are formatted here, never computed in the page.
        $format = fn ($money): string => MoneyDisplay::format($money, $locale);
        $date = fn ($day): ?string => $day?->copy()->locale($locale)->isoFormat('L');

        return response()->view('invoice.page', [
            'locale' => $locale,
            'token' => $token,
            'issuer' => $page->issuerName,
            'number' => $page->number,
            'issuedOn' => $date($page->issuedOn),
            'dueOn' => $date($page->dueOn),
            'status' => $page->status->value,
            'pdf' => $page->pdf,
            'lines' => array_map(fn (DocumentPageLine $line): array => [
                'kind' => $line->kind->value,
                'quantity' => $line->quantity,
                'period' => $date($line->periodStart).' – '.$date($line->periodEnd),
                'net' => $format($line->net),
                'tax' => $format($line->tax),
                'gross' => $format($line->gross),
            ], $page->lines),
            'net' => $format($page->net),
            'tax' => $format($page->tax),
            'gross' => $format($page->gross),
            'testMode' => ! $page->livemode,
        ])->withHeaders($this->headers($locale));
    }

    private function message(Request $request, ?string $chosen, string $state, int $status): Response
    {
        $locale = $this->locale($request, $chosen);

        return response()->view('invoice.message', ['locale' => $locale, 'state' => $state], $status)
            ->withHeaders($this->headers($locale));
    }

    /** Only the address exactly as ventPay hands it out: no encoded form slips past the log redaction. */
    private function canonical(Request $request, string $path): bool
    {
        return strtok($request->getRequestUri(), '?') === $path;
    }

    /** The link's language when its issuer named one, else the browser's. */
    private function locale(Request $request, ?string $chosen): string
    {
        /** @var list<string> $supported */
        $supported = $this->config->get('ventpay.locales.supported', ['en']);

        if ($chosen !== null && in_array($chosen, $supported, true)) {
            return $chosen;
        }

        return (string) ($request->getPreferredLanguage($supported) ?? $supported[0]);
    }

    /**
     * ADR 0007: never framed, never indexed, never cached, no referrer to
     * carry the token; no form at all, so `form-action 'none'`.
     *
     * @return array<string, string>
     */
    private function headers(string $locale): array
    {
        return [
            'Content-Security-Policy' => "default-src 'none'; style-src 'self'; font-src 'self'; img-src 'self'; base-uri 'none'; form-action 'none'; frame-ancestors 'none'",
            'Referrer-Policy' => 'no-referrer',
            'X-Robots-Tag' => 'noindex, nofollow',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'no-store',
            'Content-Language' => $locale,
        ];
    }
}
