<?php

declare(strict_types=1);

namespace App\Modules\Admin\Application;

use Illuminate\Contracts\Config\Repository;

/**
 * The live switches (CLAUDE.md 6), for DISPLAY. Nothing here sets one: a
 * switch is flipped by a human in the environment, never from code (the ninth
 * prohibition), and this class has no method that could.
 */
final class LiveSwitches
{
    /**
     * Environment name => config key. The seven CLAUDE.md names, in their
     * order, plus the eighth ADR 0003 added (owner decision, 2026-10-01):
     * the wizard. CLAUDE.md §6 itself is updated in the wizard's screens
     * packet, alongside the spec.
     */
    private const SWITCHES = [
        'PAYMENTS_LIVE' => 'ventpay.live.payments',
        'INVOICING_LIVE' => 'ventpay.live.invoicing',
        'FX_LIVE' => 'ventpay.live.fx',
        'LEDGER_AUTHORITATIVE' => 'ventpay.live.ledger_authoritative',
        'VENTVAULT_ENABLED' => 'ventpay.family.ventvault_enabled',
        'VENTMAIL_ENABLED' => 'ventpay.family.ventmail_enabled',
        'FACILITATOR_LIVE' => 'ventpay.live.facilitator',
        // ADR 0012 10. (owner decisions, 2026-12-11): Connect.
        'CONNECT_LIVE' => 'ventpay.live.connect',
        // ADR 0012 8. (Connect V7a): the merchants' own invoicers.
        'INVOICING_MERCHANT_LIVE' => 'ventpay.live.invoicing_merchant',
        'WIZARD_ENABLED' => 'ventpay.live.wizard',
    ];

    public function __construct(private readonly Repository $config) {}

    /**
     * On only when the value is exactly `true` — the test `LiveSwitch`
     * applies before it builds a live adapter. The config casts every switch
     * with FILTER_VALIDATE_BOOLEAN, so the readers that use `(bool)` instead
     * see the same value.
     *
     * @return list<array{env: string, on: bool}>
     */
    public function all(): array
    {
        $out = [];

        foreach (self::SWITCHES as $env => $key) {
            $out[] = ['env' => $env, 'on' => $this->config->get($key) === true];
        }

        return $out;
    }

    public function isOn(string $env): bool
    {
        return array_key_exists($env, self::SWITCHES) && $this->config->get(self::SWITCHES[$env]) === true;
    }
}
