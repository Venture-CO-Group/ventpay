<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Platform\Domain\Contracts\CurrentActor;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Webhooks\Domain\Contracts\WebhookEndpoints;
use App\Modules\Webhooks\Domain\EndpointSecret;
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
    protected $signature = 'ventpay:webhook-key
        {tenant : The tenant id}
        {endpoint : The endpoint id}
        {--actor= : Who is asking, for the trail}';

    protected $description = 'Print an endpoint signing key, and record that it was read.';

    public function handle(
        TenantContext $context,
        WebhookEndpoints $endpoints,
        EndpointSecret $secrets,
        AuditLog $audit,
        CurrentActor $actors,
    ): int {
        $endpointId = (string) $this->argument('endpoint');
        $actor = trim((string) $this->option('actor'));

        if ($actor === '') {
            $this->error('--actor is required: the trail has to name who read the key.');

            return self::FAILURE;
        }

        $context->runFor((string) $this->argument('tenant'), function () use (
            $endpoints, $secrets, $audit, $actors, $endpointId, $actor
        ): void {
            $endpoint = $endpoints->find($endpointId);

            // The trail records that somebody read it, never the key itself.
            // A secret in an append-only table is a secret for ever.
            $audit->record(
                action: 'webhook_endpoint.key_read',
                resourceType: 'webhook_endpoint',
                resourceId: $endpointId,
                actor: $actors->actor(),
                changes: ['secret_version' => $endpoint->secretVersion, 'read_by' => $actor],
            );

            $this->line('Endpoint: '.$endpoint->url);
            $this->line('Key version: '.$endpoint->secretVersion);
            // Hex, and said so: a consumer that hex-decodes it first will
            // compute a different HMAC and blame us.
            $this->line('Signing key (hex, use as-is): '.$secrets->for($endpointId, $endpoint->secretVersion));
        });

        return self::SUCCESS;
    }
}
