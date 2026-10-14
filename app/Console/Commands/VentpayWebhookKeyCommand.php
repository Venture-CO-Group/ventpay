<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Console\Commands\Concerns\ChoosesMode;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Webhooks\Domain\Contracts\WebhookEndpoints;
use Illuminate\Console\Command;

/**
 * Show an endpoint's signing key, once, to the person setting it up.
 *
 * Without a deliberate way to hand the key over, there is no way at all: the
 * key is derived and never stored, so nobody can look it up — and what people
 * improvise when a secret is unreachable is logging it, or writing it into the
 * audit trail, which is append-only. A command that prints it on purpose is
 * the smaller risk, and it leaves a trail saying who asked.
 *
 * The specification puts this on the admin screen. The screen is blocked on
 * packages that do not exist (HUMAN-QUEUE #56); the screen will call the same
 * contract.
 *
 * `--actor` is required, and that is not bureaucracy. From a console the
 * ambient actor resolves to "system", so without it the trail would record
 * that the SYSTEM read a live signing key — which answers nothing, and the
 * docblock would be promising a name it never wrote.
 */
final class VentpayWebhookKeyCommand extends Command
{
    use ChoosesMode;

    protected $signature = 'ventpay:webhook-key
        {tenant : The tenant id}
        {endpoint : The endpoint id}
        {--actor= : Who is asking, for the trail}
        {--mode= : test or live (required once live payments are on)}';

    protected $description = 'Print an endpoint signing key, and record that it was read.';

    public function handle(
        TenantContext $context,
        WebhookEndpoints $endpoints,
    ): int {
        $mode = $this->chosenMode();

        $endpointId = (string) $this->argument('endpoint');
        $actor = trim((string) $this->option('actor'));

        if ($actor === '') {
            $this->error('--actor is required: the trail has to name who read the key.');

            return self::FAILURE;
        }

        // The same limit `reasons.text` (varchar(500)) enforces, checked here
        // first — otherwise this fails as a raw `QueryException` from
        // `Reasons::store()`, mid-reveal, with the column's own name and
        // limit in a message meant for an operator, not a Postgres log
        // (coordinator NIT).
        if (mb_strlen($actor) > 500) {
            $this->error('--actor must be at most 500 characters.');

            return self::FAILURE;
        }

        $context->runFor((string) $this->argument('tenant'), function () use ($endpoints, $endpointId, $actor): void {
            $endpoint = $endpoints->find($endpointId);
            $key = $endpoints->revealSigningKey($endpointId, $actor);

            $this->line('Endpoint: '.$endpoint->url);
            $this->line('Key version: '.$endpoint->secretVersion);
            // Hex, and said so: a consumer that hex-decodes it first will
            // compute a different HMAC and blame us.
            $this->line('Signing key (hex, use as-is): '.$key);
        }, $mode);

        return self::SUCCESS;
    }
}
