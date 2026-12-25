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
 * hand, and the reason is on the line as a comment.
 *
 * PINNED BY TEXT AND COUNT (general review, PR #105 follow-up), not by
 * membership alone: an earlier version allowed ANY number of occurrences of
 * an allowlisted line, so a NEW call site whose line happens to read
 * identically to an already-vetted one — `'reason' => $reason,` is a common
 * enough shape — would slip in unseen, counted as "the same, already-looked-
 * at line" when it is a different method entirely. Each entry below is the
 * EXACT number of times that exact trimmed line exists in that file today; a
 * new one (or a deleted one) changes the count and fails the test, which is
 * the point — the allowlist is a census, not a set.
 *
 * THE COMPARISON IS `!==`, NOT `>` (general review, PR #105 follow-up #2):
 * a ceiling alone only ever caught growth. `free_text_reason_violations()`
 * walks the UNION of the lines actually found and the lines allowlisted for
 * that file, so a call site that disappeared — leaving the allowlist larger
 * than reality — fails the test exactly as loudly as one that appeared. The
 * allowlist shrinking is not a courtesy; it is what keeps a future, unrelated
 * line of identical text from being read as "already vetted".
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
 * @var array<string, array<string, int>>
 */
$allowlist = [
    // cancel(): the only production caller (`RunDunning`) passes a fixed
    // string, 'dunning:unpaid_token_package'. CODED. A second caller passing
    // a customer- or admin-supplied reason would need this routed through
    // `Reasons`, the same way the three fixed call sites now are.
    // detachPaymentMethod(): its only caller (`DatabaseDunningProcesses`)
    // passes a gateway failure code. CODED.
    'app/Modules/Payments/Infrastructure/DatabasePayments.php' => [
        "changes: ['reason' => \$reason, 'from' => \$payment->state->value]," => 1,
        "'reason' => \$reason," => 1,
        "changes: ['reason' => \$reason]," => 1,
    ],
    // A card update link's withdrawal (M7.6): a fixed code — 'superseded'
    // (a new link), 'customer_forgotten' (`ForgetCustomer`) — the column
    // `revoke_reason` is varchar(32). CODED.
    'app/Modules/Payments/Infrastructure/DatabaseCardUpdateLinks.php' => [
        "changes: ['reason' => \$reason]," => 1,
    ],
    // A document link's withdrawal (M7.7): a fixed code — 'superseded',
    // 'revoked_by_admin', 'customer_forgotten', 'tenant_offboarded' — the column
    // `revoke_reason` is varchar(32). CODED.
    'app/Modules/Billing/Infrastructure/DatabaseDocumentLinks.php' => [
        "changes: ['reason' => \$reason]," => 1,
    ],
    // `ventpay:reopen-period` (accounting_periods.reopen_reason): OPERATOR
    // RECORD, the precedent the config file itself documents.
    'app/Modules/Ledger/Infrastructure/DatabaseReconciliation.php' => [
        "changes: ['reopened_by' => \$reopenedBy, 'reason' => \$reason]," => 1,
    ],
    // One request's Inertia prop, never written to a table. NOT PERSISTED.
    'app/Modules/Admin/Http/Middleware/RequireAdminSession.php' => [
        "\$props = ['reason' => \$reason];" => 1,
    ],
    // The sign-in refusal: a fixed i18n key ('noSso' | 'signInFailed') as an
    // Inertia prop of one response. NOT PERSISTED.
    'app/Modules/Admin/Http/Controllers/SignInController.php' => [
        "return Inertia::render('Unavailable', ['reason' => \$reason, 'signInUrl' => '/auth/login'])" => 1,
    ],
    // `transition()`'s only production callers (`MoveSubscriptionForLostDispute`,
    // `RunDunning`) pass fixed strings built from enum values and ids, never
    // free text. CODED. Three lines: its own outbox event, the
    // `subscription.reanchored` audit, and the `subscription_events` table
    // insert (the coded `reason` column, kept apart from the free-text
    // `note` column beside it, HUMAN-QUEUE #10).
    'app/Modules/Subscriptions/Infrastructure/DatabaseSubscriptions.php' => [
        "'reason' => \$reason," => 3,
    ],
    // `end()`'s callers all pass fixed strings ('admin_override',
    // 'schedule_spent', 'document_'.$codedStatus, …) — CODED. (The admin
    // override's OWN free text is a separate, already-fixed audit line with
    // `reason_ref`, written right after this one.)
    'app/Modules/Dunning/Infrastructure/DatabaseDunningProcesses.php' => [
        "['reason' => \$reason, 'attempts' => \$process->attempts]," => 1,
    ],
    // `SafeReason::of($e)` — an exception classifier, never a person's own
    // words — into `Log::error`, never `AuditLog`. CODED, and not audit at
    // all. Two lines: `failed()`'s own log entry and `alarmIfDispute()`'s.
    'app/Modules/Webhooks/Application/ProcessGatewayEvent.php' => [
        "'reason' => \$reason," => 2,
    ],
    // `ventpay:reopen-fiscal-document`: OPERATOR RECORD, the same family as
    // the accounting period reopen above.
    'app/Modules/Invoicing/Infrastructure/DatabaseFiscalIssuance.php' => [
        "'reason' => \$reason," => 1,
    ],
    // `Log::warning`, not `AuditLog` — and `$reason` here is a probe outcome
    // code (`WebhookProbe`'s own `ProbeResult`), not a person's words. CODED,
    // not audit.
    'app/Modules/Webhooks/Infrastructure/HttpWebhookProbe.php' => [
        "Log::warning('A webhook probe failed.', ['endpoint_id' => \$endpointId, 'reason' => \$reason]);" => 1,
    ],
    // The outbox payload builder for `void()` below — same `$reason`, same
    // verdict.
    'app/Modules/Billing/Domain/Documents/VoidEvent.php' => [
        "'reason' => \$reason," => 1,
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
    // Seven occurrences of the plain `'reason' => $reason,` line: void()'s
    // audit (377, inline with 'was'), abandonDraft()'s audit (457),
    // writeOff()'s outbox (564), credit()'s own table insert (906) and audit
    // (933), its outbox (955) — and reverseVat()'s audit (1084) and outbox
    // (1098) use the other two lines below instead.
    'app/Modules/Billing/Infrastructure/DatabaseBillingDocuments.php' => [
        "'reason' => \$reason," => 7,
        "changes: ['reason' => \$reason, 'was' => \$status->value]," => 1,
        "changes: ['reason' => \$reason]," => 1,
    ],
];

/**
 * @param  array<string, array<string, int>>  $allowlist
 * @return list<string>
 */
function free_text_reason_violations(array $allowlist, string $relativePath, string $contents): array
{
    $pattern = "/'(?:reason|read_by|requested_by)'\s*=>\s*\\\$[A-Za-z_][A-Za-z0-9_]*\s*(?:,|\\])/";
    $found = [];

    foreach (explode("\n", $contents) as $line) {
        if (preg_match($pattern, $line) === 1) {
            $found[] = trim($line);
        }
    }

    $foundCounts = array_count_values($found);
    $allowedCounts = $allowlist[$relativePath] ?? [];
    $violations = [];

    // EXACT match (`!==`), not a ceiling (general review, PR #105 follow-up):
    // a ceiling only ever caught a NEW or GROWN call site. A REMOVED one left
    // the allowlist oversized and silent — the found count never carried the
    // key at all, so a loop over `$foundCounts` alone never visited it. The
    // union of both key sets is what makes a shrink visible, and shrinking
    // the allowlist is exactly what a removed call site requires.
    foreach (array_unique([...array_keys($foundCounts), ...array_keys($allowedCounts)]) as $line) {
        $count = $foundCounts[$line] ?? 0;
        $allowed = $allowedCounts[$line] ?? 0;

        if ($count !== $allowed) {
            $violations[] = sprintf('%s: found %dx, allowlisted %dx: %s', $relativePath, $count, $allowed, $line);
        }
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
        ->toBe(["app/Modules/Example/Infrastructure/NewThing.php: found 1x, allowlisted 0x: changes: ['reason' => \$freeText],"]);
});

it('az őr megszólal, ha egy allowlistezett sor ELTŰNIK a hívó helyről — a lista nem maradhat nagyobb a valóságnál', function () {
    // A pontos egyezés (!==) próbája a másik irányban: egy eltávolított
    // hívóhely az allowlistet túlméretezetten hagyná, és egy UGYANOLYAN
    // alakú, de MÁS jelentésű jövőbeli sor (más fájlban, más metódusban)
    // átcsúszhatna rajta, mert a számláló sosem ellenőrizte lefelé. A
    // tartalom egyszer sem hordozza az allowlistezett sort.
    $localAllowlist = ['app/Modules/Example/Infrastructure/Shrunk.php' => ["'reason' => \$reason," => 1]];
    $contents = "        'other_field' => \$value,\n";

    expect(free_text_reason_violations($localAllowlist, 'app/Modules/Example/Infrastructure/Shrunk.php', $contents))
        ->toBe(["app/Modules/Example/Infrastructure/Shrunk.php: found 0x, allowlisted 1x: 'reason' => \$reason,"]);
});

it('az őr egy MÁR allowlistezett fájlban is megszólal, ha a sor EGGYEL TÖBBSZÖR fordul elő, mint amennyi allowlistezve van', function () {
    // A tartalom két TELJESEN AZONOS sort ad — a fájl maga egyszer sincs az
    // allowlistben (szintetikus), tehát a hívás saját egyedi kulcsot kap: a
    // lényeg, hogy a számlálás a SORSZÖVEGEN történik, nem a fájl nevén.
    $localAllowlist = ['app/Modules/Example/Infrastructure/Existing.php' => ["'reason' => \$reason," => 1]];
    $contents = "        'reason' => \$reason,\n        'reason' => \$reason,\n";

    expect(free_text_reason_violations($localAllowlist, 'app/Modules/Example/Infrastructure/Existing.php', $contents))
        ->toBe(["app/Modules/Example/Infrastructure/Existing.php: found 2x, allowlisted 1x: 'reason' => \$reason,"]);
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
