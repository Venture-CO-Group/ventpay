<?php

declare(strict_types=1);

namespace App\Modules\Admin\Application;

use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Laravel\Horizon\Contracts\MasterSupervisorRepository;
use Throwable;

/**
 * The dependency verdict behind `/health`, in the family's health format
 * (application/health+json): `pass`, `warn` or `fail` per component, and the
 * worst of them overall — except that only the components ventPay cannot work
 * without (the database, Redis behind cache, sessions and queues) can make it
 * `fail`. The workers and the search engine have a fallback or a backlog that
 * waits, so their trouble is a `warn`.
 *
 * Each component says its verdict and its kind, nothing else: no error
 * message, no host, no driver, no version. The verdict is computed at most
 * once every ten seconds — when the cache itself is what is down, every call
 * computes it, with short timeouts.
 */
final class HealthReport
{
    public const CACHE_KEY = 'ventpay:health';

    private const TTL_SECONDS = 10;

    public function __construct(
        private readonly DatabaseManager $db,
        private readonly CacheFactory $cache,
        private readonly Config $config,
        private readonly Container $container,
    ) {}

    /**
     * @return array{status: 'pass'|'warn'|'fail', checks: array<string, list<array{status: 'pass'|'warn'|'fail', componentType: string}>>}
     */
    public function current(): array
    {
        try {
            $cached = $this->cache->store()->get(self::CACHE_KEY);
            if (is_array($cached) && isset($cached['status'], $cached['checks'])) {
                /** @var array{status: 'pass'|'warn'|'fail', checks: array<string, list<array{status: 'pass'|'warn'|'fail', componentType: string}>>} $cached */
                return $cached;
            }
        } catch (Throwable) {
            // The cache is a component like any other: its verdict comes below.
        }

        $report = $this->compute();

        try {
            $this->cache->store()->put(self::CACHE_KEY, $report, self::TTL_SECONDS);
        } catch (Throwable) {
            // Already reported as the cache component's `fail`.
        }

        return $report;
    }

    /**
     * @return array{status: 'pass'|'warn'|'fail', checks: array<string, list<array{status: 'pass'|'warn'|'fail', componentType: string}>>}
     */
    private function compute(): array
    {
        $checks = [];
        $critical = [];

        $checks['database'] = $this->component($critical[] = $this->database(), 'datastore');
        $checks['cache'] = $this->component($critical[] = $this->cacheStore(), 'datastore');

        $soft = [];
        $queue = $this->queue();
        if ($queue !== null) {
            $checks['queue'] = $this->component($soft[] = $queue, 'component');
        }
        $search = $this->search();
        if ($search !== null) {
            $checks['search'] = $this->component($soft[] = $search, 'datastore');
        }

        $status = match (true) {
            in_array('fail', $critical, true) => 'fail',
            in_array('warn', $soft, true) => 'warn',
            default => 'pass',
        };

        return ['status' => $status, 'checks' => $checks];
    }

    /**
     * @param  'pass'|'warn'|'fail'  $status
     * @return list<array{status: 'pass'|'warn'|'fail', componentType: string}>
     */
    private function component(string $status, string $type): array
    {
        return [['status' => $status, 'componentType' => $type]];
    }

    /** @return 'pass'|'fail' */
    private function database(): string
    {
        try {
            $this->db->connection()->select('select 1');

            return 'pass';
        } catch (Throwable) {
            return 'fail';
        }
    }

    /** @return 'pass'|'fail' */
    private function cacheStore(): string
    {
        try {
            $token = Str::random(16);
            $store = $this->cache->store();
            $store->put(self::CACHE_KEY.':probe', $token, self::TTL_SECONDS);

            return $store->get(self::CACHE_KEY.':probe') === $token ? 'pass' : 'fail';
        } catch (Throwable) {
            return 'fail';
        }
    }

    /**
     * Horizon's workers, when the queue runs on Redis: none running means jobs
     * (webhooks, notifications) wait — a backlog, not lost work.
     *
     * @return 'pass'|'warn'|null
     */
    private function queue(): ?string
    {
        $connection = (string) $this->config->get('queue.default');
        if ($this->config->get("queue.connections.{$connection}.driver") !== 'redis') {
            return null;
        }

        try {
            return $this->container->make(MasterSupervisorRepository::class)->all() !== [] ? 'pass' : 'warn';
        } catch (Throwable) {
            return 'warn';
        }
    }

    /**
     * Meilisearch, when it is the configured driver. Down or unreachable, the
     * Postgres search answers (ADR 0013), so this is never worse than `warn`.
     *
     * @return 'pass'|'warn'|null
     */
    private function search(): ?string
    {
        if ($this->config->get('ventpay.search.driver') !== 'meilisearch') {
            return null;
        }

        $host = $this->config->get('ventpay.search.meilisearch.host');
        if (! is_string($host) || $host === '') {
            return 'warn';
        }

        try {
            $response = Http::timeout(2)->connectTimeout(2)->get(rtrim($host, '/').'/health');

            return $response->successful() && $response->json('status') === 'available' ? 'pass' : 'warn';
        } catch (Throwable) {
            return 'warn';
        }
    }
}
