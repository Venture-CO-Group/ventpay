<?php

declare(strict_types=1);

namespace App\Modules\Payments\Http\Controllers;

use App\Http\Problem\Problem;
use App\Modules\Payments\Domain\Contracts\HostedOnboardings;
use App\Modules\Payments\Domain\Gateway\EmbeddedComponentSources;
use App\Modules\Payments\Domain\Gateway\GatewayCallFailed;
use App\Modules\Payments\Domain\Merchant\HostedOnboardingGone;
use App\Modules\Payments\Domain\Merchant\OnboardingComponent;
use App\Modules\Platform\Domain\Problem\Conflict;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response as BaseResponse;

/**
 * `/m/onboarding/{token}` (Connect V5a; ADR 0012 4., 7., 14. (c)(h); ADR
 * 0007): ventPay's own onboarding page, opened by the merchant's app in the
 * system browser. Outside every middleware group — no session, no cookie, no
 * CSRF token: the token, then the page's nonce, are the only credentials.
 *
 * - GET shows the merchant's name and a button, with no script at all; a
 *   link preview or a prefetch spends nothing. In an embedded web view it
 *   asks for the system browser instead (the provider's components refuse to
 *   run there, and its sign-in needs a real browser).
 * - POST spends the single-use token and answers the page that loads the
 *   provider's component — the one CSP exception (ADR 0012 7.), listing
 *   exactly the origins the adapter names.
 * - POST `/m/onboarding/session` trades the page's nonce for a fresh
 *   `client_bootstrap`, as the component asks.
 */
final class HostedOnboardingPageController
{
    /**
     * In-app web views: Android's `wv` marker; an iOS WebKit view without
     * the Safari token (Safari, SFSafariViewController and
     * ASWebAuthenticationSession all carry it); the common in-app browsers.
     */
    private const WEBVIEW = '/;\s?wv\)|FBAN|FBAV|Instagram|Line\/|(iPhone|iPad|iPod)(?!.*Safari\/)/';

    public function __construct(
        private readonly HostedOnboardings $onboardings,
        private readonly Repository $config,
    ) {}

    public function show(Request $request, string $token): BaseResponse
    {
        if (! $this->canonical($request, $token)) {
            return $this->message($request, null, 'not_found', 404);
        }

        try {
            $page = $this->onboardings->landing($token);
        } catch (HostedOnboardingGone) {
            return $this->message($request, null, 'gone', 410);
        } catch (Conflict) {
            return $this->message($request, null, 'unavailable', 409);
        }

        if ($page === null) {
            return $this->message($request, null, 'not_found', 404);
        }

        $locale = $this->locale($request, $page->locale);

        return response()->view('onboarding.landing', [
            'locale' => $locale,
            'merchantName' => $page->merchantName,
            'returnUrl' => $page->returnUrl,
            'webView' => $this->inWebView($request),
            'testMode' => ! $page->livemode,
        ])->withHeaders($this->headers($locale, null));
    }

    public function start(Request $request, string $token): BaseResponse
    {
        if (! $this->canonical($request, $token)) {
            return $this->message($request, null, 'not_found', 404);
        }

        if ($this->inWebView($request)) {
            // Not spent: the merchant opens the same link in the browser.
            return $this->message($request, null, 'webview', 400);
        }

        try {
            $page = $this->onboardings->start($token);
        } catch (HostedOnboardingGone) {
            return $this->message($request, null, 'gone', 410);
        } catch (Conflict) {
            return $this->message($request, null, 'unavailable', 409);
        }

        if ($page === null || $page->nonce === null) {
            return $this->message($request, null, 'not_found', 404);
        }

        $locale = $this->locale($request, $page->locale);

        return response()->view('onboarding.page', [
            'locale' => $locale,
            'page' => $page,
            'components' => array_map(fn (OnboardingComponent $c): string => $c->value, $page->components),
            'loaderUrl' => $page->sources?->loaderUrl,
            'labels' => $this->labels($locale),
            'testMode' => ! $page->livemode,
        ])->withHeaders($this->headers($locale, $page->sources ?? EmbeddedComponentSources::none()));
    }

    public function refresh(Request $request): JsonResponse
    {
        $nonce = $request->input('nonce');

        try {
            $bootstrap = is_string($nonce) ? $this->onboardings->refresh($nonce) : null;
        } catch (HostedOnboardingGone) {
            return $this->problem(Problem::response(410, 'onboarding-link-gone', 'Onboarding link gone.', 'Start the onboarding again from the app.'));
        } catch (Conflict $conflict) {
            return $this->problem(Problem::response(409, 'onboarding-unavailable', 'Onboarding unavailable.', $conflict->getMessage()));
        } catch (GatewayCallFailed $failed) {
            Log::warning('A hosted onboarding refresh failed at the provider.', ['reason' => $failed->failure->name]);

            return $this->problem(Problem::response(503, 'provider-unavailable', 'Provider unavailable.', 'Try again in a moment.'));
        }

        if ($bootstrap === null) {
            return $this->problem(Problem::response(404, 'not-found', 'Not found.', 'No such onboarding page.'));
        }

        return response()->json(['client_bootstrap' => $bootstrap])->withHeaders($this->jsonHeaders());
    }

    private function message(Request $request, ?string $preferred, string $state, int $status): Response
    {
        $locale = $this->locale($request, $preferred);

        return response()->view('onboarding.message', ['locale' => $locale, 'state' => $state], $status)
            ->withHeaders($this->headers($locale, null));
    }

    private function problem(JsonResponse $response): JsonResponse
    {
        return $response->withHeaders($this->jsonHeaders());
    }

    private function canonical(Request $request, string $token): bool
    {
        return strtok($request->getRequestUri(), '?') === '/m/onboarding/'.$token;
    }

    private function inWebView(Request $request): bool
    {
        return preg_match(self::WEBVIEW, (string) $request->userAgent()) === 1;
    }

    /** The session's language when the app named one, the browser's otherwise. */
    private function locale(Request $request, ?string $preferred): string
    {
        /** @var list<string> $supported */
        $supported = $this->config->get('ventpay.locales.supported', ['en']);

        if ($preferred !== null && in_array($preferred, $supported, true)) {
            return $preferred;
        }

        return (string) ($request->getPreferredLanguage($supported) ?? $supported[0]);
    }

    /**
     * The page's words, from the server: the script carries no dictionary.
     *
     * @return array<string, string>
     */
    private function labels(string $locale): array
    {
        $labels = [];

        foreach (['loading', 'failed', 'gone', 'retry', 'back', 'done', 'test_mode', 'no_component'] as $key) {
            $labels[$key] = (string) __('onboarding.page.'.$key, [], $locale);
        }

        return $labels;
    }

    /**
     * ADR 0007 and 0012 14. (h): never framed, never indexed, never cached,
     * no referrer. With `$sources` (the spent token's page): the one CSP
     * exception — the page's own script and exactly the provider's origins.
     * Without (every other page here): no script at all.
     *
     * The opener policy is the browser default on the component's page: the
     * provider's sign-in opens a window that must be able to report back
     * (`same-origin` breaks it); the edge sets `same-origin` only where the
     * application has not said.
     *
     * @return array<string, string>
     */
    private function headers(string $locale, ?EmbeddedComponentSources $sources): array
    {
        $join = fn (array $values): string => $values === [] ? '' : ' '.implode(' ', $values);

        $csp = $sources === null
            ? "default-src 'none'; style-src 'self'; font-src 'self'; img-src 'self'; base-uri 'none'; form-action 'self'; frame-ancestors 'none'"
            : "default-src 'none'; script-src 'self'".$join($sources->scripts)
                .'; style-src \'self\''.$join(array_map(fn (string $h): string => "'{$h}'", $sources->styleHashes))
                ."; font-src 'self'; img-src 'self'".$join($sources->images)
                .($sources->frames === [] ? '' : '; frame-src'.$join($sources->frames))
                ."; connect-src 'self'; base-uri 'none'; form-action 'none'; frame-ancestors 'none'";

        return [
            'Content-Security-Policy' => $csp,
            'Referrer-Policy' => 'no-referrer',
            'X-Robots-Tag' => 'noindex, nofollow',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'no-store',
            'Content-Language' => $locale,
        ] + ($sources === null ? [] : ['Cross-Origin-Opener-Policy' => 'unsafe-none']);
    }

    /** @return array<string, string> */
    private function jsonHeaders(): array
    {
        return [
            'Cache-Control' => 'no-store',
            'Referrer-Policy' => 'no-referrer',
            'X-Robots-Tag' => 'noindex, nofollow',
            'X-Content-Type-Options' => 'nosniff',
        ];
    }
}
