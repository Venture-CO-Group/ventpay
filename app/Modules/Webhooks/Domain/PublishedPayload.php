<?php

declare(strict_types=1);

namespace App\Modules\Webhooks\Domain;

/**
 * What of an event's payload may be published.
 *
 * The outbox payload is written for US — the ledger mapper, the entitlement
 * cache, the dunning listener — and some of it is prose a person typed:
 * `billing_document.voided` carries the operator's own words for why. Inside
 * the building that is useful. Published, it is somebody's free text crossing
 * a trust boundary into a consumer's logs, screenshots and support tickets,
 * with no retention rule on the other side and no way to take it back.
 *
 * The repository already refuses free text in durable places elsewhere — a
 * subscription event stores the CODE and not the note. This applies the same
 * rule at the edge.
 *
 * A deny-list, and the weakness is stated rather than hidden: a field nobody
 * listed goes out. It fails toward publishing, which is why a new event on the
 * deliverable list is a decision somebody makes on purpose, and why the names
 * below are the ones a person can type into.
 */
final readonly class PublishedPayload
{
    /**
     * Fields a human writes, which therefore do not leave.
     *
     * @var list<string>
     */
    private const PROSE = ['reason', 'note', 'notes', 'explanation', 'comment', 'description', 'detail'];

    public const REDACTED = '[not published]';

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function of(array $payload): array
    {
        $published = [];

        foreach ($payload as $key => $value) {
            if (in_array(strtolower((string) $key), self::PROSE, true)) {
                // Present, and marked. Dropping the key entirely would make a
                // consumer think the event never had one, and the next person
                // to read the contract would add it back.
                $published[$key] = self::REDACTED;

                continue;
            }

            $published[$key] = is_array($value) ? $this->of($value) : $value;
        }

        return $published;
    }
}
