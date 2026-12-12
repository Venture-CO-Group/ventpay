<?php

declare(strict_types=1);

namespace App\Modules\Payments\Http\Controllers;

use App\Http\Problem\Problem;
use App\Modules\Invoicing\Domain\Contracts\MerchantInvoicers;
use App\Modules\Invoicing\Domain\MerchantInvoicer\MerchantInvoicing;
use App\Modules\Payments\Domain\Contracts\Merchants;
use App\Modules\Payments\Domain\Merchant\BusinessCategory;
use App\Modules\Payments\Domain\Merchant\LegalForm;
use App\Modules\Payments\Domain\Merchant\Merchant;
use App\Modules\Payments\Domain\Merchant\MerchantContactChange;
use App\Modules\Payments\Domain\Merchant\MerchantDraft;
use App\Modules\Payments\Domain\Merchant\MerchantStatus;
use App\Modules\Payments\Domain\Merchant\OnboardingComponent;
use App\Modules\Payments\Domain\Merchant\RequirementCode;
use App\Modules\Payments\Http\Middleware\SeparateHostedOnboardingOrigin;
use App\Modules\Platform\Domain\Contracts\Currencies;
use App\Modules\Platform\Domain\Contracts\TenantReturnOrigins;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Money\MoneyDisplay;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * `/v1/merchants` (ADR 0012, Connect V2a): the tenant's merchants and their
 * embedded onboarding session.
 *
 * Nothing here names a provider: no provider field, no provider id, no
 * `client_secret` — the one thing that reaches the browser is the opaque
 * `client_bootstrap` (7th prohibition, owner decision #149 A).
 */
final class MerchantController
{
    /** `<app-prefix>:<opaque-id>`, the customer_ref rule (`ExternalRef`). */
    private const EXTERNAL_REF = '/^[a-z][a-z0-9-]*:[A-Za-z0-9._-]{1,128}\z/';

    public function __construct(
        private readonly Merchants $merchants,
        private readonly Repository $config,
        private readonly Currencies $currencies,
        private readonly TenantReturnOrigins $returnOrigins,
        private readonly MerchantInvoicers $invoicers,
    ) {}

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'external_ref' => ['required', 'string', 'max:140', 'regex:'.self::EXTERNAL_REF],
            'legal_form' => ['required', Rule::enum(LegalForm::class)],
            'legal_name' => ['required', 'string', 'max:200'],
            'display_name' => ['required', 'string', 'max:120'],
            'tax_number' => ['sometimes', 'nullable', 'string', 'max:32'],
            'eu_vat_number' => ['sometimes', 'nullable', 'string', 'max:20', 'regex:/^[A-Za-z]{2}[0-9A-Za-z+*.]{2,12}$/'],
            'registered_address' => ['sometimes', 'array'],
            'registered_address.line1' => ['required_with:registered_address', 'string', 'max:200'],
            'registered_address.line2' => ['sometimes', 'nullable', 'string', 'max:200'],
            'registered_address.city' => ['required_with:registered_address', 'string', 'max:100'],
            'registered_address.postal_code' => ['required_with:registered_address', 'string', 'max:20'],
            'registered_address.country' => ['required_with:registered_address', 'string', 'size:2'],
            'representative' => ['sometimes', 'nullable', 'array'],
            'representative.first_name' => ['sometimes', 'string', 'max:100'],
            'representative.last_name' => ['sometimes', 'string', 'max:100'],
            'representative.email' => ['sometimes', 'email', 'max:255'],
            'representative.phone' => ['sometimes', 'string', 'max:32'],
            'email' => ['required', 'email', 'max:255'],
            'phone' => ['sometimes', 'nullable', 'string', 'max:32'],
            'url' => ['sometimes', 'nullable', 'url', 'max:2048'],
            'business_category' => ['required', 'string', 'max:40'],
            'country' => ['required', 'string', 'size:2'],
            'currency' => ['required', 'string', 'size:3'],
        ]);

        $country = strtoupper($validated['country']);
        $currency = strtoupper($validated['currency']);

        if (! in_array($country, (array) $this->config->get('ventpay.connect.countries', []), true)) {
            return Problem::response(422, 'unsupported-country', 'Merchants in that country are not supported.', 'The country is not on the supported list for merchants.');
        }

        if (! in_array($currency, (array) $this->config->get('ventpay.connect.currencies', []), true)) {
            return Problem::response(422, 'unsupported-currency', 'Merchants in that currency are not supported.', 'The currency is not on the supported list for merchants.');
        }

        $category = BusinessCategory::tryFrom($validated['business_category']);

        if ($category === null) {
            return Problem::response(422, 'unknown-business-category', 'Unknown business category.', 'The business_category is not on the list this API accepts.');
        }

        $taxNumber = $validated['tax_number'] ?? null;

        if (is_string($taxNumber) && $country === 'HU' && preg_match('/^\d{8}-\d-\d{2}$/', trim($taxNumber)) !== 1) {
            return Problem::response(422, 'invalid-tax-number', 'The tax number is malformed.', 'A Hungarian tax number has the form 12345678-1-12.');
        }

        $merchant = $this->merchants->create(new MerchantDraft(
            externalRef: $validated['external_ref'],
            legalForm: LegalForm::from($validated['legal_form']),
            legalName: trim($validated['legal_name']),
            displayName: trim($validated['display_name']),
            email: $validated['email'],
            phone: $validated['phone'] ?? null,
            url: $validated['url'] ?? null,
            businessCategory: $category,
            country: $country,
            currency: $currency,
            taxNumber: is_string($taxNumber) ? trim($taxNumber) : null,
            euVatNumber: $validated['eu_vat_number'] ?? null,
            registeredAddress: $validated['registered_address'] ?? null,
            representative: $validated['representative'] ?? null,
        ));

        return response()->json(['data' => $this->shape($merchant)], 201);
    }

    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'external_ref' => ['sometimes', 'string', 'max:140'],
            'status' => ['sometimes', Rule::enum(MerchantStatus::class)],
            'limit' => ['sometimes', 'integer', 'min:1', 'max:200'],
            'cursor' => ['sometimes', 'string', 'max:256'],
        ]);

        $limit = (int) ($validated['limit'] ?? 50);

        try {
            $page = $this->merchants->page(
                externalRef: $validated['external_ref'] ?? null,
                status: isset($validated['status']) ? MerchantStatus::from($validated['status']) : null,
                cursor: $validated['cursor'] ?? null,
                limit: $limit,
            );
        } catch (InvalidArgumentException) {
            throw ValidationException::withMessages(['cursor' => 'The cursor is not usable.']);
        }

        // One query for the page's invoicers, not one per merchant.
        $invoicing = $this->invoicers->views(array_map(fn (Merchant $merchant): string => $merchant->id, $page->merchants));

        return response()->json([
            'data' => array_map(fn (Merchant $merchant): array => $this->shape($merchant, $invoicing[$merchant->id]), $page->merchants),
            'meta' => ['next_cursor' => $page->nextCursor, 'limit' => $limit],
        ]);
    }

    public function show(string $merchant): JsonResponse
    {
        $found = $this->merchants->find($merchant);

        return $found === null ? self::notFound() : response()->json(['data' => $this->shape($found)]);
    }

    public function update(Request $request, string $merchant): JsonResponse
    {
        $validated = $request->validate([
            'display_name' => ['sometimes', 'string', 'max:120'],
            'email' => ['sometimes', 'email', 'max:255'],
            'phone' => ['sometimes', 'string', 'max:32'],
            'url' => ['sometimes', 'nullable', 'url', 'max:2048'],
        ]);

        $change = new MerchantContactChange(
            displayName: isset($validated['display_name']) ? trim($validated['display_name']) : null,
            email: $validated['email'] ?? null,
            phone: $validated['phone'] ?? null,
            url: $validated['url'] ?? null,
            clearUrl: array_key_exists('url', $validated) && $validated['url'] === null,
        );

        if ($change->isEmpty()) {
            throw ValidationException::withMessages(['display_name' => 'Send at least one of display_name, email, phone, url.']);
        }

        $updated = $this->merchants->changeContact($merchant, $change, (string) $request->header('Idempotency-Key'));

        return $updated === null ? self::notFound() : response()->json(['data' => $this->shape($updated)]);
    }

    public function onboardingSession(Request $request, string $merchant): JsonResponse
    {
        $validated = $request->validate([
            'mode' => ['required', Rule::in(['embedded', 'hosted'])],
            'components' => ['required', 'array', 'min:1'],
            'components.*' => ['distinct', Rule::enum(OnboardingComponent::class)],
            // V5a (ADR 0012 4.): where the hosted page sends the merchant back —
            // an https address or the app's own deep link, from the tenant's
            // allowed return origins. The embedded component returns nowhere.
            'return_url' => ['required_if:mode,hosted', 'prohibited_unless:mode,hosted', 'nullable', 'string', 'max:2048'],
            'locale' => ['sometimes', 'nullable', 'string', Rule::in((array) $this->config->get('ventpay.locales.supported', ['en']))],
        ]);

        $returnUrl = $validated['mode'] === 'hosted' ? (string) $validated['return_url'] : null;

        // Before the merchant is looked up and before anything is written: an
        // empty list allows nothing, in either world (ADR 0012 7.).
        if ($returnUrl !== null && ! $this->returnOrigins->allows($returnUrl)) {
            throw ValidationException::withMessages(['return_url' => 'The address\'s origin is not on the tenant\'s allowed return origins.']);
        }

        // The hosted page's own origin is configured, or there is no hosted
        // page to send the merchant to (owner decision 2026-12-12): closed.
        if ($returnUrl !== null && SeparateHostedOnboardingOrigin::host((string) config('ventpay.connect.hosted_onboarding_url')) === null) {
            return Problem::response(409, 'hosted-onboarding-unavailable', 'Hosted onboarding is not available.', 'This deployment has no hosted onboarding origin configured.');
        }

        $components = array_map(fn (string $c): OnboardingComponent => OnboardingComponent::from($c), array_values($validated['components']));

        $session = $this->merchants->openOnboardingSession(
            $merchant,
            $components,
            // The idempotency middleware requires the key on every POST.
            (string) $request->header('Idempotency-Key'),
            $returnUrl,
            isset($validated['locale']) ? (string) $validated['locale'] : null,
        );

        if ($session === null) {
            return self::notFound();
        }

        return response()->json(['data' => [
            'mode' => $session->hosted ? 'hosted' : 'embedded',
            'components' => array_map(fn (OnboardingComponent $c): string => $c->value, $session->components),
            'client_bootstrap' => $session->clientBootstrap,
            'hosted_url' => $session->hostedUrl,
            'expires_at' => $session->expiresAt->toIso8601ZuluString(),
        ]], 201);
    }

    /**
     * @return array<string, mixed>
     */
    private function shape(Merchant $merchant, ?MerchantInvoicing $invoicing = null): array
    {
        $codes = fn (array $list): array => array_map(fn (RequirementCode $c): string => $c->value, $list);

        return [
            'id' => $merchant->id,
            'external_ref' => $merchant->externalRef,
            'display_name' => $merchant->displayName,
            'status' => $merchant->status->value,
            'charges_enabled' => $merchant->chargesEnabled,
            'payouts_enabled' => $merchant->payoutsEnabled,
            'requirements' => [
                'currently_due' => $codes($merchant->currentlyDue),
                'past_due' => $codes($merchant->pastDue),
                'eventually_due' => $codes($merchant->eventuallyDue),
                'pending_verification' => $codes($merchant->pendingVerification),
                'disabled_reason' => $merchant->disabledReason?->value,
                'current_deadline' => $merchant->currentDeadline?->toIso8601ZuluString(),
            ],
            'country' => $merchant->country,
            'currency' => $merchant->currency,
            // The tenant's setting, not the merchant's (ADR 0012 2., 6.): 0
            // until HUMAN-QUEUE #153 is decided and V4a reads it.
            'platform_fee' => [
                'percent_bps' => 0,
                'fixed' => Money::zero($this->currencies->get($merchant->currency))->toArrayLocalized(MoneyDisplay::requestLocale()),
            ],
            // The merchant's own invoicer (V7a, ADR 0012 8.): its state and the
            // key's last four characters — never the key.
            'invoicing' => ($invoicing ?? $this->invoicers->view($merchant->id))->toArray(),
            'created_at' => $merchant->createdAt->toIso8601ZuluString(),
            'updated_at' => $merchant->updatedAt->toIso8601ZuluString(),
        ];
    }

    private static function notFound(): JsonResponse
    {
        // A foreign tenant's, the other world's, another app's prefix, or no
        // such merchant: one answer — the existence is information too.
        return Problem::response(404, 'merchant-not-found', 'No such merchant.', 'No merchant with that id is visible to this caller.');
    }
}
