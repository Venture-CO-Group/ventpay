<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Console\Commands\Concerns\ChoosesMode;
use App\Modules\Platform\Domain\Contracts\OutboxDeadLetters;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use Illuminate\Console\Command;

/**
 * The outbox's dead letters, and the way back (HUMAN-QUEUE #94 c).
 *
 * Without an event id: lists them, oldest first. With one: returns it to the
 * relay, attempts reset, payload unchanged — the next relay pass delivers it
 * in recorded order. Fix the cause first: a replay of an event whose listener
 * still fails dead-letters it again (and mails again).
 */
final class VentpayReplayOutboxCommand extends Command
{
    use ChoosesMode;

    /** @var string */
    protected $signature = 'ventpay:replay-outbox
        {tenant : The tenant id}
        {event? : The dead-lettered outbox event id; without it, the list}
        {--mode= : test or live (required once live payments are on)}';

    /** @var string */
    protected $description = 'List the dead-lettered outbox events of a tenant, or return one to the relay.';

    public function handle(TenantContext $context, OutboxDeadLetters $deadLetters): int
    {
        $mode = $this->chosenMode();
        $tenant = (string) $this->argument('tenant');
        $event = $this->argument('event');

        if (! is_string($event) || $event === '') {
            $rows = $context->runFor($tenant, fn (): array => $deadLetters->list(), $mode);

            if ($rows === []) {
                $this->line('No dead-lettered outbox event.');

                return self::SUCCESS;
            }

            $this->table(['id', 'event', 'attempts', 'last error', 'dead-lettered at'], array_map(
                fn (array $row): array => [$row['id'], $row['name'], $row['attempts'], $row['last_error_type'] ?? '-', $row['dead_lettered_at']],
                $rows,
            ));

            return self::SUCCESS;
        }

        if (! $context->runFor($tenant, fn (): bool => $deadLetters->replay($event), $mode)) {
            $this->error("Outbox event {$event} is not a dead letter of this tenant in this world.");

            return self::FAILURE;
        }

        $this->line("Outbox event {$event} is back with the relay.");

        return self::SUCCESS;
    }
}
