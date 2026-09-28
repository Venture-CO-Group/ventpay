<?php

declare(strict_types=1);

namespace Tests\Doubles;

use App\Modules\Platform\Domain\Contracts\Outbox;
use App\Modules\Platform\Domain\Outbox\OutboxEvent;
use App\Modules\Webhooks\Domain\PublishedPayload;
use LogicException;

/**
 * The outbox, with one check in front of it, for every test (HUMAN-QUEUE #64).
 *
 * The publisher sends exactly the recorded fields of an event. That makes a
 * field a producer adds — or one it always had and the list forgot — vanish
 * from the webhook without a word: green tests, a consumer that stopped
 * receiving `from`/`to`. The first allow-list did exactly that to nineteen
 * events, because nothing compared a list with what its producer writes.
 *
 * So every publishable event recorded anywhere in the suite is compared here:
 * each field is either recorded as published or named internal, or the test
 * fails. Deciding which is a `/v1` decision, and this makes it one somebody
 * has to take.
 *
 * IT MEASURES ONLY THE BRANCHES THAT RUN. A producer branch no test executes
 * is not compared — a new producer of a publishable event needs a test that
 * records it, not only a line in the list.
 */
final readonly class RefusesUnrecordedPublishedFields implements Outbox
{
    public function __construct(private Outbox $inner) {}

    public function record(OutboxEvent $event): void
    {
        $this->check($event);
        $this->inner->record($event);
    }

    public function recordOnce(OutboxEvent $event, string $dedupeKey): bool
    {
        $this->check($event);

        return $this->inner->recordOnce($event, $dedupeKey);
    }

    private function check(OutboxEvent $event): void
    {
        $listed = PublishedPayload::fieldsFor($event->name);

        if ($listed === []) {
            return;
        }

        foreach ($event->payload as $field => $value) {
            if (in_array($field, $listed, true) && is_array($value)) {
                // The publisher drops it (nothing nested has been decided on),
                // so a listed field would vanish exactly as an unlisted one.
                throw new LogicException(sprintf(
                    'The %s event carries `%s` as an array; a published field is a scalar, and this one would not be published.',
                    $event->name,
                    $field,
                ));
            }

            if (! in_array($field, $listed, true) && ! PublishedPayload::isInternal((string) $field)) {
                throw new LogicException(sprintf(
                    'The %s event carries `%s`, which is neither in ventpay.webhooks.published_fields nor internal to PublishedPayload. Decide which.',
                    $event->name,
                    $field,
                ));
            }
        }
    }
}
