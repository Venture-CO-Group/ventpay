<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Controllers;

use App\Modules\Admin\Http\Support\DecimalAmount;
use App\Modules\Catalog\Domain\Contracts\TokenPackages;
use App\Modules\Catalog\Domain\TokenPackageRejected;
use App\Modules\Platform\Domain\Contracts\Currencies;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;

/**
 * The token package wizard (UI v2, U7): which product and what it is called,
 * how many tokens and at what tax rate KIND, the price — then a draft, and
 * optionally on sale at once.
 *
 * `TokenPackages::create` and `publish`, the contract's own calls. The
 * currency is one of the contract's `CURRENCIES`, and the price arrives as
 * decimal text parsed with that currency's exponent. A product's first package
 * fixes the tax rate kind of every later one — a refusal comes back as a
 * code the screen translates.
 */
final class TokenPackageWizardController
{
    public function __construct(
        private readonly TokenPackages $packages,
        private readonly Currencies $currencies,
    ) {}

    public function create(): Response
    {
        return Inertia::render('TokenPackageWizard', [
            'currencies' => TokenPackages::CURRENCIES,
            'rateKinds' => TokenPackages::RATE_KINDS,
        ]);
    }

    /** One step's rules, nothing written. */
    public function validateStep(Request $request): RedirectResponse
    {
        $step = $request->input('step');

        abort_unless(is_string($step) && in_array($step, ['identity', 'tokens', 'price'], true), 422);

        $request->validateWithBag('package', $this->rules($step, $request));

        return back();
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validateWithBag('package', $this->rules('all', $request) + ['publish' => ['sometimes', 'boolean']]);

        $currency = $this->currency($request);

        try {
            $package = $this->packages->create(
                productKey: $data['product_key'],
                key: $data['package_key'],
                name: $data['name'],
                tokenCount: (int) $data['token_count'],
                expiresAfterDays: isset($data['expires_after_days']) ? (int) $data['expires_after_days'] : null,
                taxRateKind: $data['tax_rate_kind'],
                price: Money::of((int) DecimalAmount::toMinor($data['amount'], $currency), $currency),
            );

            if ((bool) ($data['publish'] ?? false)) {
                $this->packages->publish($package->id);
            }
        } catch (TokenPackageRejected $e) {
            return back()->withErrors(['wizard' => $e->reason], 'package');
        } catch (InvalidArgumentException) {
            return back()->withErrors(['wizard' => 'invalid'], 'package');
        }

        return redirect('/admin/catalog/token-packages');
    }

    /** Takes a draft on sale. From here only taking it off sale is allowed. */
    public function publish(string $package): RedirectResponse
    {
        try {
            $this->packages->publish($package);
        } catch (TokenPackageRejected $e) {
            return back()->withErrors(['wizard' => $e->reason], 'package');
        } catch (InvalidArgumentException) {
            abort(404);
        }

        return redirect('/admin/catalog/token-packages');
    }

    /**
     * @return array<string, list<mixed>>
     */
    private function rules(string $step, Request $request): array
    {
        $currency = $this->currency($request);

        $all = [
            'identity' => [
                'product_key' => ['required', 'string', 'max:64', 'regex:/^[a-z0-9_-]+$/'],
                'package_key' => ['required', 'string', 'max:64', 'regex:/^[a-z0-9_-]+$/'],
                'name' => ['required', 'string', 'max:200'],
            ],
            'tokens' => [
                'token_count' => ['required', 'integer', 'min:1', 'max:1000000000'],
                'expires_after_days' => ['nullable', 'integer', 'min:1', 'max:36500'],
                'tax_rate_kind' => ['required', 'string', Rule::in(TokenPackages::RATE_KINDS)],
            ],
            'price' => [
                'currency' => ['sometimes', 'required', 'string', Rule::in(TokenPackages::CURRENCIES)],
                'amount' => ['required', 'string', function (string $a, mixed $v, Closure $fail) use ($currency): void {
                    $minor = DecimalAmount::toMinor($v, $currency);

                    if ($minor === null || $minor < 1) {
                        $fail('invalid_amount');
                    }
                }],
            ],
        ];

        return $step === 'all' ? array_merge(...array_values($all)) : $all[$step];
    }

    /**
     * The chosen currency. Absent means forint — a page loaded before the
     * choice existed offered nothing else. Anything not sold falls back too,
     * only so that the amount has an exponent to be read with: the `currency`
     * rule refuses the request.
     */
    private function currency(Request $request): Currency
    {
        $code = $request->input('currency');

        return $this->currencies->get(in_array($code, TokenPackages::CURRENCIES, true) ? $code : TokenPackages::CURRENCIES[0]);
    }
}
