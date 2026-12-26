<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/**
 * A Meilisearch server that lives in memory, behind `Http::fake()` (M7.1).
 *
 * The adapter under test is the REAL one: it builds real requests, and this
 * answers them the way Meilisearch does for the handful of calls ventPay
 * makes. So what is proved is what the adapter sends — which index, which
 * mandatory filter, which document fields — not what a hand-written stub
 * returns.
 *
 * `leakAcrossIndexes()` is the negative control the isolation proof needs: a
 * server that ignores both the index and the filter, which is what a broken
 * index would look like. A search that is isolated only because the index
 * behaved would fail with it on.
 */
final class FakeMeilisearch
{
    public const HOST = 'http://meili.test:7700';

    /** The restricted key the application holds. */
    public const KEY = 'test-scoped-key-not-a-secret';

    /** The master key: only the one-off key command ever sends it. */
    public const MASTER = 'test-master-key-not-a-secret';

    /** @var list<array<string, mixed>> keys the server holds, as GET /keys lists them */
    public array $keys = [];

    private ?\Closure $afterAdd = null;

    private ?\Throwable $transportFailure = null;

    /** @var array<string, array<string, array<string, mixed>>> index uid => id => document */
    public array $indexes = [];

    /** @var array<string, array<string, mixed>> index uid => settings */
    public array $settings = [];

    /** @var list<array{method: string, path: string, body: array<string, mixed>, auth: string}> */
    public array $requests = [];

    private bool $leak = false;

    private bool $down = false;

    /** @var int|null polls a task needs before it is applied; null = writes apply at once (the default) */
    private ?int $asyncPolls = null;

    private bool $tasksFail = false;

    private bool $tasksStall = false;

    private int $lastTask = 0;

    /** @var array<int, array{status: string, polls: int, apply: \Closure|null}> */
    private array $tasks = [];

    public static function install(): self
    {
        $fake = new self;

        Http::fake([self::HOST.'/*' => fn (Request $request) => $fake->answer($request)]);

        return $fake;
    }

    public function leakAcrossIndexes(): self
    {
        $this->leak = true;

        return $this;
    }

    /**
     * Runs once, right after the first documents write: a customer forgotten
     * WHILE a reindex is in flight.
     */
    public function afterTheFirstWrite(\Closure $then): self
    {
        $this->afterAdd = $then;

        return $this;
    }

    /** The transport itself fails: a refused connection, a timeout. */
    public function failTransport(\Throwable $e): self
    {
        $this->transportFailure = $e;

        return $this;
    }

    /**
     * The real server's way: a write is answered 202 with a task, and applies
     * later — here, once the task has been polled `$afterPolls` times. Until
     * then a read does not see it. Tasks apply in order, as on the server.
     */
    public function async(int $afterPolls = 1): self
    {
        $this->asyncPolls = $afterPolls;

        return $this;
    }

    /** In async mode, a polled task ends as `failed` and its write never applies. */
    public function failTasks(): self
    {
        $this->tasksFail = true;

        return $this;
    }

    /** In async mode, a polled task never leaves `processing`: the wait has to give up. */
    public function stallTasks(): self
    {
        $this->tasksStall = true;

        return $this;
    }

    /** Applies every task still waiting, as the server eventually would. */
    public function settle(): self
    {
        $this->applyUpTo(PHP_INT_MAX);

        return $this;
    }

    /**
     * @return list<array{method: string, path: string, body: array<string, mixed>, auth: string}>
     */
    public function taskPolls(): array
    {
        return array_values(array_filter($this->requests, fn (array $r): bool => str_starts_with($r['path'], '/tasks/')));
    }

    public function goDown(): self
    {
        $this->down = true;

        return $this;
    }

    /**
     * @return list<string>
     */
    public function idsIn(string $uid): array
    {
        return array_keys($this->indexes[$uid] ?? []);
    }

    /**
     * @return list<array{method: string, path: string, body: array<string, mixed>, auth: string}>
     */
    public function searches(): array
    {
        return array_values(array_filter($this->requests, fn (array $r): bool => str_ends_with($r['path'], '/search')));
    }

    public function answer(Request $request): mixed
    {
        $path = (string) parse_url($request->url(), PHP_URL_PATH);
        $body = $request->data();

        $this->requests[] = [
            'method' => $request->method(),
            'path' => $path,
            'body' => is_array($body) ? $body : [],
            'auth' => $request->header('Authorization')[0] ?? '',
        ];

        if ($this->transportFailure !== null) {
            throw $this->transportFailure;
        }

        if ($this->down) {
            return Http::response(['message' => 'unavailable'], 503);
        }

        $segments = array_values(array_filter(explode('/', $path), fn (string $s): bool => $s !== ''));
        $bearer = $request->header('Authorization')[0] ?? '';

        // Key management is the master key's alone: the application's scoped key is refused there.
        if (($segments[0] ?? '') === 'keys') {
            return $bearer === 'Bearer '.self::MASTER ? $this->keyManagement($request, $segments, $body) : Http::response(['code' => 'invalid_api_key'], 403);
        }

        // Everything else is the scoped key's. The master key is not accepted: a
        // deployment that handed the master key to the app would fail here.
        if ($bearer !== 'Bearer '.self::KEY) {
            return Http::response(['code' => 'invalid_api_key'], 403);
        }

        if (count($segments) === 2 && $segments[0] === 'tasks' && $request->method() === 'GET') {
            return $this->pollTask((int) $segments[1]);
        }

        if ($segments === ['indexes'] && $request->method() === 'POST') {
            $this->indexes[(string) $body['uid']] ??= [];

            return $this->enqueue(null);
        }

        $uid = $segments[1] ?? '';
        $rest = array_slice($segments, 2);

        if ($rest === ['settings'] && $request->method() === 'PATCH') {
            $this->settings[$uid] = is_array($body) ? $body : [];

            return $this->enqueue(null);
        }

        if ($rest === ['documents'] && $request->method() === 'POST') {
            $documents = (array) $body;
            $this->indexes[$uid] ??= [];
            $response = $this->enqueue(function () use ($uid, $documents): void {
                foreach ($documents as $document) {
                    $this->indexes[$uid][(string) $document['id']] = $document;
                }
            });

            if ($this->afterAdd !== null) {
                $hook = $this->afterAdd;
                $this->afterAdd = null;
                $hook();
            }

            return $response;
        }

        if ($rest === ['documents', 'fetch'] && $request->method() === 'POST') {
            if (! isset($this->indexes[$uid])) {
                return Http::response(['code' => 'index_not_found'], 404);
            }

            $ids = array_keys($this->indexes[$uid]);
            $slice = array_slice($ids, (int) ($body['offset'] ?? 0), (int) ($body['limit'] ?? 20));

            return Http::response([
                'results' => array_map(fn (string $id): array => ['id' => $id], $slice),
                'offset' => (int) ($body['offset'] ?? 0),
                'limit' => (int) ($body['limit'] ?? 20),
                'total' => count($ids),
            ]);
        }

        if (count($rest) === 2 && $rest[0] === 'documents' && $request->method() === 'DELETE') {
            $id = $rest[1];

            return $this->enqueue(function () use ($uid, $id): void {
                unset($this->indexes[$uid][$id]);
            });
        }

        if ($rest === ['search'] && $request->method() === 'POST') {
            return $this->search($uid, $body);
        }

        return Http::response(['code' => 'unhandled_by_the_fake', 'path' => $path], 500);
    }

    /**
     * A write is a task: applied now, or queued when the server is `async()`.
     */
    private function enqueue(?\Closure $apply): mixed
    {
        $uid = ++$this->lastTask;

        if ($apply === null || $this->asyncPolls === null) {
            $apply?->__invoke();
            $this->tasks[$uid] = ['status' => 'succeeded', 'polls' => 0, 'apply' => null];
        } else {
            $this->tasks[$uid] = ['status' => 'enqueued', 'polls' => 0, 'apply' => $apply];
        }

        return Http::response(['taskUid' => $uid, 'status' => 'enqueued', 'type' => 'documentAdditionOrUpdate'], 202);
    }

    private function pollTask(int $uid): mixed
    {
        if (! isset($this->tasks[$uid])) {
            return Http::response(['code' => 'task_not_found'], 404);
        }

        $task = &$this->tasks[$uid];

        if ($task['status'] === 'enqueued' || $task['status'] === 'processing') {
            $task['polls']++;

            if ($this->tasksStall) {
                $task['status'] = 'processing';
            } elseif ($task['polls'] >= ($this->asyncPolls ?? 1)) {
                if ($this->tasksFail) {
                    $task['status'] = 'failed';
                    $task['apply'] = null;
                } else {
                    $this->applyUpTo($uid);
                }
            } else {
                $task['status'] = 'processing';
            }
        }

        return Http::response(['uid' => $uid, 'status' => $task['status']]);
    }

    private function applyUpTo(int $uid): void
    {
        foreach ($this->tasks as $id => $task) {
            if ($id <= $uid && $task['apply'] !== null) {
                $task['apply']();
                $this->tasks[$id] = ['status' => 'succeeded', 'polls' => $task['polls'], 'apply' => null];
            }
        }
    }

    /**
     * @param  list<string>  $segments
     * @param  array<string, mixed>  $body
     */
    private function keyManagement(Request $request, array $segments, array $body): mixed
    {
        if ($request->method() === 'GET') {
            return Http::response(['results' => $this->keys, 'total' => count($this->keys)]);
        }

        if ($request->method() === 'POST') {
            $key = $body + ['uid' => 'uid-'.(count($this->keys) + 1), 'key' => 'generated-scoped-key-'.(count($this->keys) + 1)];
            $this->keys[] = $key;

            return Http::response($key, 201);
        }

        if ($request->method() === 'DELETE') {
            $this->keys = array_values(array_filter($this->keys, fn (array $k): bool => $k['uid'] !== ($segments[1] ?? '')));

            return Http::response(null, 204);
        }

        return Http::response(['code' => 'unhandled_by_the_fake'], 500);
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function search(string $uid, array $body): mixed
    {
        if (! $this->leak && ! isset($this->indexes[$uid])) {
            return Http::response(['code' => 'index_not_found'], 404);
        }

        $pool = $this->leak ? array_merge(...array_values($this->indexes ?: [[]])) : $this->indexes[$uid];
        $filters = $this->leak ? [] : (array) ($body['filter'] ?? []);
        $q = mb_strtolower(trim((string) ($body['q'] ?? '')));
        $hits = [];

        foreach ($pool as $document) {
            if (! $this->passes($document, $filters) || ! $this->matches($document, $q)) {
                continue;
            }

            $hits[] = $document;
        }

        return Http::response([
            'hits' => array_slice($hits, 0, (int) ($body['limit'] ?? 20)),
            'query' => $body['q'] ?? '',
            'estimatedTotalHits' => count($hits),
        ]);
    }

    /**
     * @param  array<string, mixed>  $document
     * @param  list<string>  $filters  each `attribute = value`, all of them required
     */
    private function passes(array $document, array $filters): bool
    {
        foreach ($filters as $clause) {
            if (preg_match('/^(\w+) = (?:"([^"]*)"|(true|false))$/', (string) $clause, $m) !== 1) {
                return false;
            }

            $wanted = ($m[3] ?? '') !== '' ? $m[3] === 'true' : $m[2];
            $have = $document[$m[1]] ?? null;

            if (is_array($have) ? ! in_array($wanted, $have, true) : $have !== $wanted) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  array<string, mixed>  $document
     */
    private function matches(array $document, string $q): bool
    {
        if ($q === '') {
            return true;
        }

        foreach (['name', 'email', 'external_ref'] as $field) {
            $value = mb_strtolower((string) ($document[$field] ?? ''));

            if ($value !== '' && (str_starts_with($value, $q) || in_array(true, array_map(fn (string $w): bool => str_starts_with($w, $q), preg_split('/\s+/', $value) ?: []), true))) {
                return true;
            }
        }

        return false;
    }
}
