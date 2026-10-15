<?php

declare(strict_types=1);

namespace App\Modules\Webhooks\Domain\Contracts;

use InvalidArgumentException;

/**
 * Where we are willing to send, and where we are not.
 *
 * The URL comes from the tenant and we POST to it, which makes this the one
 * place in the system where somebody else chooses our outbound destination.
 * Left open, a webhook endpoint is a request forgery primitive with a reply
 * channel: the cloud metadata service, our own database port, anything on the
 * private network — and the failure snippet hands the response back to
 * whoever asked for it.
 */
interface OutboundAddresses
{
    /**
     * @throws InvalidArgumentException when the URL is unusable or points inward
     */
    public function assertDeliverable(string $url): void;

    /**
     * The same checks, and the address they passed — to connect to THAT one
     * (HUMAN-QUEUE #102). Checking a name and then letting the HTTP client
     * resolve it again is a DNS-rebinding window: the second answer can be
     * 127.0.0.1. Returns a cURL `RESOLVE` entry (`host:port:address`), or null
     * when the URL already names a literal address.
     *
     * @throws InvalidArgumentException when the URL is unusable or points inward
     */
    public function pinFor(string $url): ?string;
}
