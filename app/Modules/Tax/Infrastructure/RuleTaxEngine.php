<?php

declare(strict_types=1);

namespace App\Modules\Tax\Infrastructure;

use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Money\Rounding;
use App\Modules\Tax\Domain\Contracts\RemembersViesChecks;
use App\Modules\Tax\Domain\Contracts\TaxEngine;
use App\Modules\Tax\Domain\Contracts\TaxRates;
use App\Modules\Tax\Domain\Contracts\Vies;
use App\Modules\Tax\Domain\CountryCode;
use App\Modules\Tax\Domain\DecisionGrounds;
use App\Modules\Tax\Domain\Evidence;
use App\Modules\Tax\Domain\EvidenceKind;
use App\Modules\Tax\Domain\InclusiveTax;
use App\Modules\Tax\Domain\ReviewReason;
use App\Modules\Tax\Domain\TaxContext;
use App\Modules\Tax\Domain\TaxDecision;
use App\Modules\Tax\Domain\TaxTreatment;
use App\Modules\Tax\Domain\TraderName;
use App\Modules\Tax\Domain\UndeterminableTax;
use App\Modules\Tax\Domain\VatNumber;
use App\Modules\Tax\Domain\ViesOutcome;
use App\Modules\Tax\Domain\ViesUnavailable;
use Illuminate\Support\Facades\Config;
use RuntimeException;

/**
 * The decision tree of specifikáció 11.1, evaluated from configuration.
 *
 * The chapter opens by saying it is an engineering frame and not tax advice,
 * and that its rules need a tax adviser's confirmation before anything goes
 * live (HUMAN-QUEUE #4). That warning is only honoured if a correction is a
 * configuration change: written as nested conditions, every correction becomes
 * a release, and the first correction made under time pressure gets a special
 * case bolted onto the side of the tree instead of into it.
 *
 * So the tree is data and this class is only its interpreter. It knows how to
 * establish four facts about a customer and how to walk an ordered list. It
 * does not know that Hungary charges 27%, that Austria is in the Union, or that
 * a business with a bad VAT number is treated as a consumer — the first two
 * live in the rate table and in configuration, and the third falls out of the
 * tree's order rather than out of a condition here.
 *
 * What does live in this file, and should be read as part of the rule rather
 * than as plumbing: what counts as support for a country (a confirmed VAT
 * number, or enough independent indications agreeing with it), and that two
 * indications of the same kind are one indication written twice. Those are
 * judgements about specifikáció 11.2, not mechanics, and moving them into
 * configuration would make them look adjustable when what they need is a tax
 * adviser (HUMAN-QUEUE #45).
 *
 * Two things this will not do, both from the specification and both the reason
 * the class exists rather than a few ifs at the call site.
 *
 * It never invents a rate. A country the tree says to charge, with no rate on
 * file, is a refusal — not "the usual one". An invoice states a figure to a tax
 * authority; a guessed figure is a false statement, and the fourteen
 * prohibitions name hardcoded rates for exactly this reason.
 *
 * And it never picks between contradicting evidence. Two pieces pointing at
 * different countries is the case where a machine would be most useful and most
 * dangerous: the likelier one is still a guess, and the difference between AT
 * and DE is the difference between two tax authorities. That goes to a person.
 */
final readonly class RuleTaxEngine implements TaxEngine
{
    public function __construct(
        private TaxRates $rates,
        private Vies $vies,
    ) {}

    public function determine(TaxContext $context): TaxDecision
    {
        // The verification first, because whether the evidence rule applies
        // depends on its answer. A confirmed VAT number establishes the
        // customer's country on its own; an unconfirmed one establishes
        // nothing, and specifikáció 11.1 then treats the customer as a
        // consumer — which is to say, under 11.2's two-evidence rule.
        $check = $this->viesOutcome($context);

        // The evidence first, and before the outage branch — which used to
        // return straight from here and skip this entirely. Under an outage
        // configured to fall through to OSS, that meant contradicting evidence
        // charged the customer's own claimed country instead of going to a
        // person: the weakest signal winning, on the branch where the stronger
        // one is missing. It also produced decisions with no evidence at all,
        // which the recorder then refused, so the failure only appeared once
        // the service was already down.
        $problem = $this->evidenceProblem($context, $check);

        if ($problem !== null) {
            // With the verification, when one was actually made. A review over
            // contradicting evidence still rests on a check that happened, and
            // the consultation number is what a tax authority accepts as
            // evidence that it did.
            return $this->undecided($context, $problem, $check instanceof ViesOutcome ? $check->checkId : null);
        }

        if ($check === self::UNAVAILABLE && $this->crossBorderUnion($context)) {
            // The service is down and nothing usable is cached, for a customer
            // whose treatment turns on the answer. What to do here is the
            // owner's call (HUMAN-QUEUE #44), because both readings of the
            // specification cost something real: charging OSS VAT to a business
            // that was reverse-charge-eligible, or the reverse.
            //
            // Cross-border Union only, and that condition arrived late. The
            // fallback bypasses the decision tree, so without it a Swiss
            // business under an outage took the OSS branch: EU VAT on a supply
            // outside the scope of EU VAT, or — with no Swiss rate on file, and
            // there should not be one — a refusal telling the operator to load
            // one. Nowhere else does the answer turn on a verification, so
            // nowhere else should the fallback reach.
            return $this->unavailableTreatment($context);
        }

        $grounds = $this->grounds($context, $check);
        $treatment = $this->walk($context, $check);

        return match ($treatment) {
            TaxTreatment::ReverseCharge => $this->zeroRated($context, $treatment, $context->customerCountry, $check, $grounds),
            TaxTreatment::OutsideScope => $this->zeroRated($context, $treatment, null, $check, $grounds),
            TaxTreatment::Domestic => $this->charged($context, $treatment, $this->homeCountry(), $check, $grounds),
            TaxTreatment::Oss => $this->charged($context, $treatment, $context->customerCountry, $check, $grounds),
            TaxTreatment::ManualReview => $this->undecided($context, ReviewReason::NoRule),
        };
    }

    /**
     * A sentinel distinct from null: "not checked" and "could not be checked"
     * lead to different treatments, and a single null would merge them.
     */
    private const UNAVAILABLE = 'unavailable';

    /**
     * Walks the configured tree. The first rule whose every condition holds
     * decides; a fact a rule does not mention is not consulted.
     */
    private function walk(TaxContext $context, ViesOutcome|string|null $check): TaxTreatment
    {
        $facts = [
            'in_eu' => $this->inUnion($context->customerCountry),
            'domestic' => $context->customerCountry === $this->homeCountry(),
            'business' => $context->isBusiness,
            // Confirmed FOR THIS COUNTRY. The service answering "valid" says
            // nothing about whose country it is, and the tree's reverse-charge
            // rule reads this fact directly: a German VAT number on a customer
            // billing from Austria would otherwise buy zero-rated treatment on
            // an Austrian supply, with the determination citing a check whose
            // own country column says DE. A German company with an Austrian
            // branch address is an ordinary state of affairs, not an attack.
            'vies_valid' => $this->confirmedFor($context, $check),
        ];

        // Typed loosely on purpose: this comes from a file somebody edits, and
        // the shape is checked here rather than asserted. A tree with a typo
        // that PHPStan was told to believe is a tree that fails at runtime on
        // an invoice.
        /** @var list<mixed> $tree */
        $tree = Config::get('ventpay.tax.decision_tree', []);

        foreach ($tree as $index => $rule) {
            if (! is_array($rule) || ! isset($rule['then']) || ! is_string($rule['then'])) {
                throw new RuntimeException("The tax decision tree's rule {$index} has no treatment.");
            }

            $conditions = $rule['when'] ?? [];

            if (! is_array($conditions)) {
                throw new RuntimeException("The tax decision tree's rule {$index} has a malformed condition set.");
            }

            foreach ($conditions as $fact => $expected) {
                if (! array_key_exists($fact, $facts)) {
                    // A typo in the tree would otherwise silently never match,
                    // and the rule below it would quietly take over.
                    throw new RuntimeException(
                        "The tax decision tree's rule {$index} tests '{$fact}', which is not a fact this "
                        .'engine establishes. Known facts: '.implode(', ', array_keys($facts)).'.'
                    );
                }

                if (! is_bool($expected)) {
                    // Every fact is a boolean and the comparison is strict, so
                    // 'true' or 1 in the file would never match — the rule would
                    // be silently switched off and the one below it would take
                    // over. If that happened to the reverse-charge rule, every
                    // cross-border business customer would be charged VAT until
                    // somebody noticed.
                    throw new RuntimeException(
                        "The tax decision tree's rule {$index} expects '{$fact}' to be ".get_debug_type($expected)
                        .'; every fact this engine establishes is a boolean.'
                    );
                }

                if ($facts[$fact] !== $expected) {
                    continue 2;
                }
            }

            $treatment = TaxTreatment::tryFrom($rule['then']);

            if ($treatment === null) {
                throw new RuntimeException(
                    "The tax decision tree's rule {$index} names the treatment '{$rule['then']}', which does "
                    .'not exist. Known treatments: '
                    .implode(', ', array_map(fn (TaxTreatment $case): string => $case->value, TaxTreatment::cases()))
                    .'.'
                );
            }

            return $treatment;
        }

        // No default. A treatment chosen because nothing else fitted is the
        // invented answer this whole module exists to prevent.
        throw UndeterminableTax::noRuleMatched($context->customerCountry);
    }

    /**
     * Why the evidence cannot support the country the decision would act on,
     * or null when it can.
     *
     * Two separate questions, and the earlier version answered only half of
     * one. The first is whether the evidence agrees with the country being
     * acted on — not merely with itself. Evidence saying DE while the decision
     * charges Austrian VAT is worse than no evidence: the contradiction is
     * recorded next to the conclusion, in the row an audit reads.
     *
     * The second is whether there is enough of it. A VAT number the service
     * confirmed carries its own country, as does a domestic one (see
     * establishedByVatNumber for why the domestic case does not need the
     * service); an unconfirmed cross-border number carries nothing, and the
     * specification's answer to that is to treat the customer as a consumer —
     * which brings the two-evidence rule with it, not leaves it behind.
     */
    private function evidenceProblem(TaxContext $context, ViesOutcome|string|null $check): ?ReviewReason
    {
        $confirmed = $this->establishedByVatNumber($context, $check);

        // A valid number is not yet THIS buyer's number (#75, 282/2011/EU
        // vhr. 18. cikk (1) a)): where the service names the trader, the name
        // has to be the buyer's too. Not disclosed is not a mismatch.
        if ($confirmed
            && $check instanceof ViesOutcome
            && $check->traderName !== null
            && $context->buyerName !== null
            && ! TraderName::matches($check->traderName, $context->buyerName)
        ) {
            return ReviewReason::ViesNameMismatch;
        }

        $evidence = $this->weighedEvidence($context);

        $agreeing = array_filter(
            $evidence,
            fn (Evidence $evidence): bool => $evidence->country === $context->customerCountry,
        );

        if ($confirmed) {
            // The number establishes the country, so a card issued abroad or a
            // VPN does not overrule it — but SOMETHING has to agree when there
            // is anything to agree. A customer whose every indication points at
            // another country, holding a VAT number of the country they claim,
            // is the case where the number is the thing most likely to be
            // wrong. The indications are recorded either way.
            return $evidence !== [] && $agreeing === [] ? ReviewReason::ContradictingEvidence : null;
        }

        if (count($agreeing) !== count($evidence)) {
            return ReviewReason::ContradictingEvidence;
        }

        // The TWO-evidence count rule binds cross-border Union sales only —
        // the owner's decision of 2026-09-15 (HUMAN-QUEUE #46), and it is the
        // case the specification's two-evidence rule is actually about: which
        // member state's rate applies. Domestically the answer is the home
        // rate either way, so a second indication there would stop a sale
        // without changing a figure.
        //
        // The CONSISTENCY check above still applies everywhere, and that is the
        // half that matters here: evidence pointing into the Union while the
        // customer claims to be outside it is exactly the case where accepting
        // the claim would mean charging nothing on a Union sale, and it goes to
        // a person regardless of how many indications there are.
        if (! $this->crossBorderUnion($context)) {
            if ($this->inUnion($context->customerCountry)) {
                // Domestic: the home rate applies regardless of evidence,
                // either way.
                return null;
            }

            if ($context->isBusiness && $context->businessIdentityVerified) {
                // A business customer outside the Union, whose identity
                // someone has actually confirmed for that country: its own
                // rules — a VAT ID, or none at all — untouched by a gate the
                // owner named for a CONSUMER (HUMAN-QUEUE #46).
                return null;
            }

            // A non-Union CONSUMER — or a business customer the gate does not
            // yet recognise as one, because nobody has confirmed its tax
            // identity. The owner's decision of 2026-10-01 (HUMAN-QUEUE #46,
            // reopened, finding B1) widens the 2026-09-15 ruling: `isBusiness`
            // used to be enough on its own to skip this gate, and `isBusiness`
            // is nothing more than "a tax identity was recorded" — which
            // `setTaxIdentity()` accepts unvalidated, by design (specifikáció
            // 11.3). A customer could claim any EIN, or any EU-shaped VAT
            // number for a country that is not even where they say they are
            // billed from (a live VIES check on that number proves the number
            // is real, never that it is THEIRS or that it is this customer's
            // country — RuleTaxEngine::confirmedFor() already guards that
            // mismatch for the reverse-charge branch; this is the same gap,
            // one branch over, where nothing guarded it at all) — and walk
            // straight through to a decided `outside_scope` with no evidence
            // at all. An unverified business identity is also a self
            // declaration, and the owner's decision says a bare declaration
            // alone no longer earns the zero rate for anyone.
            //
            // No EU VAT is charged outside the Union either way, so the
            // requirement here is ONE piece of evidence INDEPENDENT of the
            // customer's own statement — the billing address IS that
            // statement, so it does not count — agreeing with the declared
            // country. Independent means a source the customer does not
            // control merely by typing: the issuing country of the payment
            // instrument, or the country recorded when they accepted a mandate
            // (`EvidenceKind::IpCountry`/`PaymentMethodCountry`). A phone
            // country — or any future kind — does NOT count until a decision
            // says it does; the list is deliberately an ALLOWLIST, not
            // "anything but the address", so a new evidence source is inert
            // here until someone decides it belongs. The 282/2011/EU
            // implementing regulation (articles 24b-24f) asks for evidence of
            // the customer's location even for a "third country" claim; a bare
            // declaration — business or consumer — is not that.
            //
            // This reads `isBusiness` and `businessIdentityVerified` as the
            // caller stated them: the gate trusts the caller to have told it
            // the truth about which the customer is and whether its identity
            // was actually confirmed. It cannot detect a caller that marks a
            // consumer as a verified business, or a business whose identity a
            // human only glanced at — those are a wiring mistake upstream of
            // this engine, not a fact this engine can establish for itself.
            $independentKinds = [EvidenceKind::IpCountry, EvidenceKind::PaymentMethodCountry];

            $independent = array_filter(
                $evidence,
                fn (Evidence $evidence): bool => in_array($evidence->kind, $independentKinds, true),
            );

            return $independent === [] ? ReviewReason::InsufficientEvidence : null;
        }

        $required = Config::get('ventpay.tax.require_two_evidences') === true ? 2 : 1;

        if (count($context->evidence) < $required) {
            return ReviewReason::InsufficientEvidence;
        }

        // Two of the same kind are one indication written twice. The
        // specification asks for evidence that does not contradict itself,
        // which presupposes independent sources — a billing address confirming
        // a billing address confirms nothing.
        $kinds = array_unique(array_map(
            fn (Evidence $evidence): string => $evidence->kind->value,
            $context->evidence,
        ));

        return count($kinds) < $required ? ReviewReason::InsufficientEvidence : null;
    }

    /**
     * The evidence the decision weighs: all of it, except a card issued in
     * another country than the customer's, domestically and outside the Union.
     *
     * The owner's decision of 2026-10-15: there the card's country only
     * CORROBORATES — it counts where it agrees and is silent where it does not.
     * A Hungarian paying with a Lithuanian-issued Revolut card is the everyday
     * case, not a contradiction, and the billing address is what decides
     * (B4 #107). Across a Union border the card still contradicts: that is the
     * case where the two indications pick between two member states' rates.
     * Silent here means not weighed — the indication is still recorded with
     * the decision, in the row an audit reads.
     *
     * Except a card issued INSIDE the Union for a customer claiming to be
     * outside it (A12 security review): that is the one case where accepting
     * the claim means charging nothing on what may be a Union sale, and where
     * the card may be the only true signal behind a VPN and a typed address.
     * It still goes to a person. At home no silenced card can lower the tax —
     * the home rate applies whatever it says.
     *
     * @return list<Evidence>
     */
    private function weighedEvidence(TaxContext $context): array
    {
        if ($this->crossBorderUnion($context)) {
            return $context->evidence;
        }

        $claimsOutside = ! $this->inUnion($context->customerCountry);

        return array_values(array_filter(
            $context->evidence,
            fn (Evidence $evidence): bool => $evidence->kind !== EvidenceKind::PaymentMethodCountry
                || $evidence->country === $context->customerCountry
                || ($claimsOutside && $this->inUnion($evidence->country)),
        ));
    }

    /**
     * What established the country, said rather than left to be inferred.
     */
    private function grounds(TaxContext $context, ViesOutcome|string|null $check): DecisionGrounds
    {
        if (! $this->establishedByVatNumber($context, $check)) {
            // With no indications at all, the country is the customer's own
            // word — which the evidence rule permits domestically and outside
            // the Union, and which the row should say rather than claiming
            // evidence it does not have.
            return $this->weighedEvidence($context) === []
                ? DecisionGrounds::CustomerDeclaration
                : DecisionGrounds::Evidence;
        }

        return $this->confirmedFor($context, $check)
            ? DecisionGrounds::VerifiedVatNumber
            : DecisionGrounds::DomesticVatNumber;
    }

    /**
     * Whether the verification service confirmed this number FOR THIS COUNTRY.
     *
     * The country half is not a detail: it is what makes the fact mean what the
     * tree reads it as. Through VatNumber rather than by comparing the prefix,
     * because Greece is GR in ISO and EL on a VAT number.
     */
    private function confirmedFor(TaxContext $context, ViesOutcome|string|null $check): bool
    {
        return $check instanceof ViesOutcome
            && $check->valid
            && $context->vatNumber !== null
            && VatNumber::parse($context->vatNumber)->country() === $context->customerCountry;
    }

    /**
     * Whether the customer's country rests on their VAT number rather than on
     * indications.
     *
     * Cross-border, that needs the service's confirmation — an unconfirmed
     * number establishes nothing, and specifikáció 11.1 makes such a customer a
     * consumer, which brings 11.2's evidence rule with them.
     *
     * Domestically it does not, and the reason is that nothing turns on it: the
     * treatment is the home rate either way. Demanding a confirmation here
     * would send every ordinary domestic business to a person the moment their
     * card was issued abroad, which for a Revolut or Wise card is LT or BE and
     * entirely unremarkable.
     *
     * The shortcut rests on an assumption that does NOT follow from this code:
     * that inventing a domestic VAT number gets you charged more tax rather
     * than less. That is true while the home country's rate is the highest of
     * those loaded, and the home country comes from an environment variable.
     * tests/Contract/TaxHomeRateTest.php states the assumption and fails the
     * day it stops holding — because the alternative is a silent shortfall.
     *
     * The evidence still has to agree somewhere: a customer every one of whose
     * indications points elsewhere, holding a number of the country they claim,
     * goes to a person. That is the case where the number is the likeliest
     * thing to be wrong.
     */
    private function establishedByVatNumber(TaxContext $context, ViesOutcome|string|null $check): bool
    {
        if ($context->vatNumber === null || ! $context->isBusiness) {
            return false;
        }

        if (VatNumber::parse($context->vatNumber)->country() !== $context->customerCountry) {
            return false;
        }

        return $context->customerCountry === $this->homeCountry()
            || $this->confirmedFor($context, $check);
    }

    /**
     * A Union sale to another member state — the only place the TWO-evidence
     * rule binds (HUMAN-QUEUE #46). A non-Union consumer has its own,
     * one-independent-evidence gate instead (see evidenceProblem);
     * domestically and for a non-Union business there is none.
     */
    private function crossBorderUnion(TaxContext $context): bool
    {
        return $this->inUnion($context->customerCountry)
            && $context->customerCountry !== $this->homeCountry();
    }

    private function viesOutcome(TaxContext $context): ViesOutcome|string|null
    {
        if (! $context->isBusiness || $context->vatNumber === null) {
            return null;
        }

        if ($context->customerCountry === $this->homeCountry()) {
            // Domestic: the treatment does not turn on the answer, so asking
            // would be a network call whose result is discarded — and an outage
            // that blocks a domestic invoice for nothing.
            return null;
        }

        if ($context->withoutNetwork && $this->vies instanceof RemembersViesChecks) {
            // A preview: what the service already said, or no treatment at all.
            // Never the outage branch — that one may charge OSS, and a preview
            // stating a figure the real run would not charge is the
            // disagreement the shared calculator exists to prevent.
            return $this->vies->lastValidCheck($context->vatNumber)
                ?? throw UndeterminableTax::viesNotChecked();
        }

        try {
            return $this->vies->check($context->vatNumber);
        } catch (ViesUnavailable) {
            return self::UNAVAILABLE;
        }
    }

    private function unavailableTreatment(TaxContext $context): TaxDecision
    {
        $setting = (string) Config::get('ventpay.tax.vies_unavailable_treatment');
        $configured = TaxTreatment::tryFrom($setting);

        // Two values mean anything here, and everything else was being turned
        // into OSS in silence. Set to reverse_charge — the other reading the
        // specification allows, and the one the configuration's own comment
        // names — the system did the opposite of what was asked: it charged the
        // customer's member state VAT on every cross-border business invoice
        // for the length of the outage, marked as a deliberate decision. The
        // tree's three guards exist so a silently disabled rule cannot charge
        // VAT unnoticed; this is the same failure one level up, and it had no
        // guard at all.
        if (! in_array($configured, [TaxTreatment::ManualReview, TaxTreatment::Oss], true)) {
            throw new RuntimeException(
                "ventpay.tax.vies_unavailable_treatment is '{$setting}'. It decides what happens to every "
                .'cross-border business invoice during a verification outage (HUMAN-QUEUE #44), and only '
                ."'manual_review' and 'oss' say anything this engine can act on."
            );
        }

        if ($configured === TaxTreatment::ManualReview) {
            return $this->undecided($context, ReviewReason::VerificationUnavailable);
        }

        // The only other sensible setting is "treat as a consumer", which is
        // the OSS branch — reached through the same path as a number that came
        // back invalid, so the two cannot drift apart.
        //
        // Marked, though. Without it the recorded row is indistinguishable from
        // an ordinary OSS decision, and HUMAN-QUEUE #44 turns on exactly that
        // distinction: if the owner ever flips this switch, the invoices issued
        // during an outage are the ones that may need correcting afterwards,
        // and nobody could tell afterwards which those were.
        return $this->charged(
            $context,
            TaxTreatment::Oss,
            $context->customerCountry,
            null,
            DecisionGrounds::Evidence,
            ReviewReason::VerificationUnavailable,
        );
    }

    private function charged(
        TaxContext $context,
        TaxTreatment $treatment,
        string $country,
        ViesOutcome|string|null $check,
        DecisionGrounds $grounds,
        ?ReviewReason $note = null,
    ): TaxDecision {
        $rate = $this->rates->inForce($country, $context->rateKind, $context->suppliedOn);

        if ($rate === null) {
            throw UndeterminableTax::noRate($country, $context->rateKind, $context->suppliedOn);
        }

        $inclusive = $context->grossAmount === null
            ? null
            : InclusiveTax::within($context->grossAmount->amountMinor, $rate->rateBps);

        return new TaxDecision(
            treatment: $treatment,
            placeOfSupply: $country,
            taxRateId: $rate->id,
            rateBps: $rate->rateBps,
            // One rounding per amount, on integers: basis points out of ten
            // thousand. A net amount gets the tax added; a gross one (M7.4) has
            // it extracted — each rounded once, never one after the other.
            taxAmount: Money::of(
                Rounding::halfUp($context->amount->amountMinor, $rate->rateBps, 10_000)
                    + ($inclusive ?? 0),
                $context->amount->currency,
            ),
            evidence: $context->evidence,
            viesCheckId: $check instanceof ViesOutcome ? $check->checkId : null,
            reviewReason: $note,
            grounds: $grounds,
            inclusiveTax: $inclusive === null ? null : Money::of($inclusive, $context->amount->currency),
        );
    }

    private function zeroRated(
        TaxContext $context,
        TaxTreatment $treatment,
        ?string $country,
        ViesOutcome|string|null $check,
        ?DecisionGrounds $grounds,
    ): TaxDecision {
        return new TaxDecision(
            treatment: $treatment,
            placeOfSupply: $country,
            // No rate row, because nothing was charged from one. A citation
            // here would name a rate this decision did not apply.
            //
            // The grounds are carried even where there is no place of supply.
            // "Outside the scope of EU VAT" is a conclusion about where the
            // customer is, and charging nothing rests on it exactly as much as
            // charging something rests on a rate — "why did you charge nothing
            // here" is the question an audit opens with.
            taxRateId: null,
            rateBps: 0,
            taxAmount: Money::of(0, $context->amount->currency),
            evidence: $context->evidence,
            viesCheckId: $check instanceof ViesOutcome ? $check->checkId : null,
            grounds: $grounds,
        );
    }

    private function undecided(TaxContext $context, ReviewReason $reason, ?string $viesCheckId = null): TaxDecision
    {
        return new TaxDecision(
            treatment: TaxTreatment::ManualReview,
            placeOfSupply: null,
            taxRateId: null,
            rateBps: 0,
            taxAmount: Money::of(0, $context->amount->currency),
            evidence: $context->evidence,
            viesCheckId: $viesCheckId,
            // Carried, because it was computed and then thrown away. Whoever
            // works the review queue would otherwise re-derive for every item
            // why it is there, and "contradicting" and "not enough" need
            // different things done about them.
            reviewReason: $reason,
        );
    }

    private function inUnion(string $country): bool
    {
        /** @var list<string> $states */
        $states = Config::get('ventpay.tax.eu_member_states', []);

        return in_array($country, $states, true);
    }

    private function homeCountry(): string
    {
        // Through the type, so a lowercase 'hu' says what is actually wrong
        // instead of "not on the member state list", which is true and
        // misleading.
        $home = CountryCode::parse((string) Config::get('ventpay.tax.home_country'))->value;

        if (! $this->inUnion($home)) {
            // The tree tests `in_eu` before `domestic`, so a home country that
            // is not on the member state list sends every domestic sale down
            // the outside-scope branch: zero per cent, "outside scope", with no
            // error anywhere. One mistyped environment variable, or a second
            // establishment added without updating the list.
            throw new RuntimeException(
                "ventpay.tax.home_country is '{$home}', which is not in ventpay.tax.eu_member_states. "
                .'Every domestic sale would be treated as outside the scope of EU VAT.'
            );
        }

        return $home;
    }
}
