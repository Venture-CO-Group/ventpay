<?php

declare(strict_types=1);

use Symfony\Component\Finder\Finder;

/**
 * A free-text reason, or a "who read it"/"who asked" name, reaching
 * `AuditLog` (or the same shape sitting beside it: an outbox event payload, a
 * `Log::` call) is the exact defect HUMAN-QUEUE #72 and #95 (c) close: the
 * text ends up in a table — or a log pipeline — with no deletion path. Three
 * call sites of that shape were found and fixed in this packet
 * (`DatabaseDunningProcesses`, `DatabaseGatewayAccountSwitch`,
 * `DatabaseInvoicerAccountSwitch`), and the coordinator's own sweep found
 * three more (`DatabaseWebhookEndpoints`'s `requested_by`/`read_by`,
 * `DatabaseUsageRecords::void()`). This is what stops the next one from
 * going unnoticed.
 *
 * THE PATTERN, not the call site: `'reason' => $x`, `'read_by' => $x`,
 * `'requested_by' => $x`, where `$x` is a BARE variable immediately followed
 * by `,` or `]`. `$x->value`, `$x?->value`, `$x->reason` and the like never
 * match — a value read off a closed enum, or a property access, is
 * categorically not free text, whatever the array key is called, and
 * matching it would make the allowlist below mostly noise about things that
 * were never at risk.
 *
 * AN EXPLICIT ALLOWLIST, not a smarter pattern: telling apart "this `$reason`
 * is typed `string` but every production caller today passes a fixed system
 * code" from "this `$reason` is quite literally whatever a person typed" is
 * not answerable by looking at the line alone — it needs reading the
 * enclosing method AND every one of its current callers, which this test
 * cannot do and should not pretend to. Each line below was read that way, by
 * hand, and the reason is on the line as a comment. A change that makes one
 * of these lines newly reachable by free text is exactly the change this
 * allowlist cannot see coming — which is what the second sentence of each
 * entry's comment is for: the next person who adds a caller has to walk past
 * it.
 *
 * FOUR SHAPES recur in the entries below:
 * - CODED: every production caller passes a fixed string literal (a system
 *   code, never user input) — verified by reading every call site of the
 *   method that writes this line, not assumed from the variable's name.
 * - OPERATOR RECORD (the reopen/reverse-vat family, HUMAN-QUEUE #10's
 *   `reopen_reason` precedent): a console command's `--reason`/`--operator`,
 *   where the text IS the record by deliberate owner decision — the same
 *   reasoning `config/ventpay.php`'s own note on `reopen_reason` gives, and
 *   explicitly NOT routed through `Reasons` (see that config file).
 * - PRINTED: text that goes out on an actual fiscal document the customer
 *   receives (a credit note's `--reason`) — already disclosed outside
 *   ventPay, so audit permanence adds no new exposure.
 * - NOT PERSISTED: an Inertia prop for one response, never written anywhere.
 *
 * @var array<string, list<string>>
 */
$allowlist = [
    // cancel(): the only production caller (`RunDunning`) passes a fixed
    // string, 'dunning:unpaid_token_package'. CODED. A second caller passing
    // a customer- or admin-supplied reason would need this routed through
    // `Reasons`, the same way the three fixed call sites now are.
    'app/Modules/Payments/Infrastructure/DatabasePayments.php' => [
        "changes: ['reason' => \$reason, 'from' => \$payment->state->value],",
        "'reason' => \$reason,",
        "changes: ['reason' => \$reason]),",
        "changes: ['reason' => \$reason],",
    ],
    // `ventpay:reopen-period` (accounting_periods.reopen_reason): OPERATOR
    // RECORD, the precedent the config file itself documents.
    'app/Modules/Ledger/Infrastructure/DatabaseReconciliation.php' => [
        "changes: ['reopened_by' => \$reopenedBy, 'reason' => \$reason],",
    ],
    // One request's Inertia prop, never written to a table. NOT PERSISTED.
    'app/Modules/Admin/Http/Middleware/RequireAdminSession.php' => [
        "return Inertia::render('Unavailable', ['reason' => \$reason])",
    ],
    // `transition()`'s only production callers (`MoveSubscriptionForLostDispute`,
    // `RunDunning`) pass fixed strings built from enum values and ids, never
    // free text. CODED. Lines 702 (its own outbox event) and 773
    // (`subscription.reanchored` audit) are the SAME `$reason`.
    'app/Modules/Subscriptions/Infrastructure/DatabaseSubscriptions.php' => [
        "'reason' => \$reason,",
    ],
    // `end()`'s callers all pass fixed strings ('admin_override',
    // 'schedule_spent', 'document_'.$codedStatus, …) — CODED. (The admin
    // override's OWN free text is a separate, already-fixed audit line with
    // `reason_ref`, written right after this one.)
    'app/Modules/Dunning/Infrastructure/DatabaseDunningProcesses.php' => [
        "['reason' => \$reason, 'attempts' => \$process->attempts],",
    ],
    // `SafeReason::of($e)` — an exception classifier, never a person's own
    // words — into `Log::error`, never `AuditLog`. CODED, and not audit at
    // all.
    'app/Modules/Webhooks/Application/ProcessGatewayEvent.php' => [
        "'reason' => \$reason,",
    ],
    // `ventpay:reopen-fiscal-document`: OPERATOR RECORD, the same family as
    // the accounting period reopen above.
    'app/Modules/Invoicing/Infrastructure/DatabaseFiscalIssuance.php' => [
        "'reason' => \$reason,",
    ],
    // `Log::warning`, not `AuditLog` — and `$reason` here is a probe outcome
    // code (`WebhookProbe`'s own `ProbeResult`), not a person's words. CODED,
    // not audit.
    'app/Modules/Webhooks/Infrastructure/HttpWebhookProbe.php' => [
        "Log::warning('A webhook probe failed.', ['endpoint_id' => \$endpointId, 'reason' => \$reason]);",
    ],
    // The outbox payload builder for `void()` below — same `$reason`, same
    // verdict.
    'app/Modules/Billing/Domain/Documents/VoidEvent.php' => [
        "'reason' => \$reason,",
    ],
    // `void()`, `abandonDraft()`, `writeOff()`: every production caller
    // (`RunDunning`, `RunBillingCycle`, `TokenPackageOrders`) passes a fixed
    // string ('dunning:unpaid_token_package', 'supply_day_passed',
    // 'no_payment_method', 'dunning:uncollectible'). CODED.
    // `credit()`: PRINTED — `VentpayCreditDocumentCommand`/
    // `VentpayCreditTokenOrderCommand`'s own `--reason` goes out on the
    // fiscal credit note the customer receives; already disclosed outside
    // ventPay.
    // `reverseVat()`: OPERATOR RECORD, `ventpay:reverse-vat`'s own family.
    'app/Modules/Billing/Infrastructure/DatabaseBillingDocuments.php' => [
        "changes: ['reason' => \$reason, 'was' => \$status->value],",
        "'reason' => \$reason,",
        "changes: ['reason' => \$reason],",
    ],
];

/**
 * @param  array<string, list<string>>  $allowlist
 * @return list<string>
 */
function free_text_reason_violations(array $allowlist, string $relativePath, string $contents): array
{
    $pattern = "/'(?:reason|read_by|requested_by)'\s*=>\s*\\\$[A-Za-z_][A-Za-z0-9_]*\s*(?:,|\\])/";
    $violations = [];

    foreach (explode("\n", $contents) as $i => $line) {
        if (preg_match($pattern, $line) !== 1) {
            continue;
        }

        $trimmed = trim($line);

        if (in_array($trimmed, $allowlist[$relativePath] ?? [], true)) {
            continue;
        }

        $violations[] = sprintf('%s:%d: %s', $relativePath, $i + 1, $trimmed);
    }

    return $violations;
}

it('egy modul sem tesz allowlistezetlen szabad szöveget reason/read_by/requested_by kulcs alá', function () use ($allowlist) {
    $violations = [];
    $finder = (new Finder)->files()->in([base_path('app/Modules'), base_path('app/Console/Commands')])->name('*.php');

    foreach ($finder as $file) {
        $relative = str_replace(base_path().'/', '', $file->getRealPath());

        $violations = [
            ...$violations,
            ...free_text_reason_violations($allowlist, $relative, $file->getContents()),
        ];
    }

    expect($violations)->toBe([]);
});

it('az őr tényleg megszólal egy ÚJ, nem allowlistezett előfordulásra', function () use ($allowlist) {
    // Ugyanaz a predikátum, szintetikus bemeneten — és egy fájlnévre, ami
    // nincs az allowlistben, tehát önmagában is megbukna, ha a minta nem
    // találna semmit.
    expect(free_text_reason_violations($allowlist, 'app/Modules/Example/Infrastructure/NewThing.php', "        changes: ['reason' => \$freeText],\n"))
        ->toBe(["app/Modules/Example/Infrastructure/NewThing.php:1: changes: ['reason' => \$freeText],"]);
});

it('a minta nem fog a kódolt — enum .value vagy property-elérésű — értékeken', function () use ($allowlist) {
    $contents = <<<'PHP'
        changes: ['reason' => $reason->value],
        changes: ['reason' => $reason?->value],
        changes: ['reason' => $request->reason],
    PHP;

    expect(free_text_reason_violations($allowlist, 'app/Modules/Example/Infrastructure/NewThing.php', $contents))
        ->toBe([]);
});

it('van mit őriznie ennek a tesztnek — az allowlist nem üres', function () use ($allowlist) {
    expect($allowlist)->not->toBe([]);
});
