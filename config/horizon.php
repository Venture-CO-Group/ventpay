<?php

declare(strict_types=1);

use Illuminate\Support\Str;

/*
 * Which supervisors THIS Horizon instance runs (HORIZON_SUPERVISORS, a comma
 * list; empty = all). The trust box runs two worker containers of 512 MB each
 * (deploy/compose.prod.yml): one for the money path (gateway events,
 * invoicing, dunning) and one for the rest. One Horizon running every
 * supervisor measured ~430 MB idle — thirteen PHP processes at ~33 MB — so a
 * single 512 MB container had no room to scale. Each queue keeps its own
 * supervisor, timeout and tries; only where it runs changes.
 */
$only = array_values(array_filter(array_map('trim', explode(',', (string) env('HORIZON_SUPERVISORS', '')))));
$supervisors = static fn (array $all): array => $only === []
    ? $all
    : array_intersect_key($all, array_flip($only));

return [

    /*
    |--------------------------------------------------------------------------
    | Horizon Name
    |--------------------------------------------------------------------------
    |
    | This name appears in notifications and in the Horizon UI. Unique names
    | can be useful while running multiple instances of Horizon within an
    | application, allowing you to identify the Horizon you're viewing.
    |
    */

    'name' => env('HORIZON_NAME'),

    /*
    |--------------------------------------------------------------------------
    | Horizon Domain
    |--------------------------------------------------------------------------
    |
    | This is the subdomain where Horizon will be accessible from. If this
    | setting is null, Horizon will reside under the same domain as the
    | application. Otherwise, this value will serve as the subdomain.
    |
    */

    'domain' => env('HORIZON_DOMAIN'),

    /*
    |--------------------------------------------------------------------------
    | Horizon Path
    |--------------------------------------------------------------------------
    |
    | This is the URI path where Horizon will be accessible from. Feel free
    | to change this path to anything you like. Note that the URI will not
    | affect the paths of its internal API that aren't exposed to users.
    |
    */

    'path' => env('HORIZON_PATH', 'horizon'),

    /*
    |--------------------------------------------------------------------------
    | Horizon Redis Connection
    |--------------------------------------------------------------------------
    |
    | This is the name of the Redis connection where Horizon will store the
    | meta information required for it to function. It includes the list
    | of supervisors, failed jobs, job metrics, and other information.
    |
    */

    'use' => 'default',

    /*
    |--------------------------------------------------------------------------
    | Horizon Redis Prefix
    |--------------------------------------------------------------------------
    |
    | This prefix will be used when storing all Horizon data in Redis. You
    | may modify the prefix when you are running multiple installations
    | of Horizon on the same server so that they don't have problems.
    |
    */

    'prefix' => env(
        'HORIZON_PREFIX',
        Str::slug(env('APP_NAME', 'laravel'), '_').'_horizon:'
    ),

    /*
    |--------------------------------------------------------------------------
    | Horizon Route Middleware
    |--------------------------------------------------------------------------
    |
    | These middleware will get attached onto each Horizon route, giving you
    | the chance to add your own middleware to this list or change any of
    | the existing middleware. Or, you can simply stick with this list.
    |
    */

    'middleware' => ['web'],

    /*
    |--------------------------------------------------------------------------
    | Queue Wait Time Thresholds
    |--------------------------------------------------------------------------
    |
    | This option allows you to configure when the LongWaitDetected event
    | will be fired. Every connection / queue combination may have its
    | own, unique threshold (in seconds) before this event is fired.
    |
    */

    'waits' => [
        'redis:default' => 60,
    ],

    /*
    |--------------------------------------------------------------------------
    | Job Trimming Times
    |--------------------------------------------------------------------------
    |
    | Here you can configure for how long (in minutes) you desire Horizon to
    | persist the recent and failed jobs. Typically, recent jobs are kept
    | for one hour while all failed jobs are stored for an entire week.
    |
    */

    'trim' => [
        'recent' => 60,
        'pending' => 60,
        'completed' => 60,
        'recent_failed' => 10080,
        'failed' => 10080,
        'monitored' => 10080,
    ],

    /*
    |--------------------------------------------------------------------------
    | Silenced Jobs
    |--------------------------------------------------------------------------
    |
    | Silencing a job will instruct Horizon to not place the job in the list
    | of completed jobs within the Horizon dashboard. This setting may be
    | used to fully remove any noisy jobs from the completed jobs list.
    |
    */

    'silenced' => [
        // App\Jobs\ExampleJob::class,
    ],

    'silenced_tags' => [
        // 'notifications',
    ],

    /*
    |--------------------------------------------------------------------------
    | Metrics
    |--------------------------------------------------------------------------
    |
    | Here you can configure how many snapshots should be kept to display in
    | the metrics graph. This will get used in combination with Horizon's
    | `horizon:snapshot` schedule to define how long to retain metrics.
    |
    */

    'metrics' => [
        'trim_snapshots' => [
            'job' => 24,
            'queue' => 24,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Fast Termination
    |--------------------------------------------------------------------------
    |
    | When this option is enabled, Horizon's "terminate" command will not
    | wait on all of the workers to terminate unless the --wait option
    | is provided. Fast termination can shorten deployment delay by
    | allowing a new instance of Horizon to start while the last
    | instance will continue to terminate each of its workers.
    |
    */

    'fast_termination' => false,

    /*
    |--------------------------------------------------------------------------
    | Memory Limit (MB)
    |--------------------------------------------------------------------------
    |
    | This value describes the maximum amount of memory the Horizon master
    | supervisor may consume before it is terminated and restarted. For
    | configuring these limits on your workers, see the next section.
    |
    */

    'memory_limit' => 64,

    /*
    |--------------------------------------------------------------------------
    | Queue Worker Configuration
    |--------------------------------------------------------------------------
    |
    | Here you may define the queue worker settings used by your application
    | in all environments. These supervisors and settings handle all your
    | queued jobs and will be provisioned by Horizon during deployment.
    |
    */

    'defaults' => $supervisors([
        /*
         * Inbound provider events, on their own workers (specifikáció 12.5).
         *
         * Separate from everything else on purpose. These jobs are how a
         * settled payment, a finished 3DS challenge and a completed refund
         * reach the system, and a monthly report or a mail send must never sit
         * in front of them. `tries` is left to the job, which asks for five
         * with a growing backoff — the commonest failure here is a
         * notification overtaking our own commit, and that resolves by
         * waiting.
         */
        /*
         * Outbound webhooks, on their own workers.
         *
         * Separate because a consumer's slow server is somebody else's
         * problem until it sits in front of a payment notification, and then
         * it is ours. Specifikáció 22 names this queue and puts it below the
         * money path, which is what the process count says.
         */
        'ventpay-webhooks-out' => [
            'connection' => 'redis',
            'queue' => ['webhooks-out'],
            'balance' => 'auto',
            'autoScalingStrategy' => 'time',
            'maxProcesses' => 2,
            'maxTime' => 0,
            'maxJobs' => 0,
            'memory' => 128,
            // One. The ladder lives in the delivery row, where it survives a
            // restart and a person can read it; a queue-level retry would be a
            // second, invisible ladder with different timings.
            'tries' => 1,
            // A batch of deliveries, each bounded by the HTTP timeout.
            'timeout' => 120,
            'nice' => 0,
        ],

        'ventpay-gateway-events' => [
            'connection' => 'redis',
            'queue' => ['gateway-events'],
            'balance' => 'auto',
            'autoScalingStrategy' => 'time',
            'maxProcesses' => 2,
            'maxTime' => 0,
            'maxJobs' => 0,
            'memory' => 128,
            // The job's own tries win; this is the floor for anything that
            // reaches the queue without asking.
            'tries' => 5,
            // A query-back plus the writes it causes. Beyond this the worker
            // is stuck rather than slow.
            'timeout' => 60,
            'nice' => 0,
        ],

        /*
         * Fiscal issuance, on its own workers (specifikáció 13.2).
         *
         * Separate from the gateway events for the same reason those are
         * separate from everything else, pointing the other way: a provider
         * outage here may hold up invoices, and it must not hold up a settled
         * payment or a finished 3DS challenge. Fewer processes than the
         * gateway queue — an invoice that arrives a minute later is an
         * inconvenience, a payment that does is money.
         *
         * `timeout` is above the adapter's own 30 seconds, so a slow provider
         * is the adapter's refusal — with an attempt row written and the
         * idempotency key kept — rather than a worker killed mid-call, which
         * leaves a request whose answer nobody ever saw.
         */
        'ventpay-invoicing' => [
            'connection' => 'redis',
            'queue' => ['invoicing'],
            'balance' => 'auto',
            'autoScalingStrategy' => 'time',
            'maxProcesses' => 2,
            'maxTime' => 0,
            'maxJobs' => 0,
            'memory' => 128,
            // The job asks for its own, from ventpay.invoicing.max_attempts.
            'tries' => 8,
            'timeout' => 45,
            'nice' => 0,
        ],

        /*
         * ventMail sends, on their own workers.
         *
         * Separate for the same reason invoicing is: a slow or unreachable
         * ventMail must not sit in front of a payment notification or a
         * fiscal document, and a monthly report must not sit in front of a
         * mail either — a dunning notice is the reason this queue exists.
         */
        'ventpay-mail' => [
            'connection' => 'redis',
            'queue' => ['mail'],
            'balance' => 'auto',
            'autoScalingStrategy' => 'time',
            'maxProcesses' => 2,
            'maxTime' => 0,
            'maxJobs' => 0,
            'memory' => 128,
            // The job's own tries win; this is the floor for anything that
            // reaches the queue without asking.
            'tries' => 5,
            'timeout' => 30,
            'nice' => 0,
        ],

        /*
         * `ApplyDisputeLost`'s retry, on its own workers (HUMAN-QUEUE #96 b,
         * PR #102 review, round 3).
         *
         * A lost dispute's subscription consequence must not wait behind a
         * fiscal issuance or a ventMail send — and, pointing the other way,
         * nothing else must wait behind a job whose whole reason to exist is
         * waiting on the hourly trial sweep. One process is plenty: the work
         * is a subscription read-and-transition, not a third-party call.
         */
        'ventpay-dunning' => [
            'connection' => 'redis',
            'queue' => ['dunning'],
            'balance' => 'auto',
            'autoScalingStrategy' => 'time',
            'maxProcesses' => 1,
            'maxTime' => 0,
            'maxJobs' => 0,
            'memory' => 128,
            // The job's own tries win; this is the floor for anything that
            // reaches the queue without asking.
            'tries' => 7,
            'timeout' => 30,
            'nice' => 0,
        ],

        /*
         * The Meilisearch customer index (M7.1, ADR 0013), on its own worker.
         *
         * Never the `payments` queue and never behind one: a slow or absent
         * index must not delay a settlement, and a settlement burst must not
         * leave a forgotten customer in the index. One process is plenty — a
         * document sync is one read and one HTTP call. The job's own tries
         * and backoff win; with `SEARCH_DRIVER=postgres` nothing is queued.
         */
        'ventpay-search' => [
            'connection' => 'redis',
            'queue' => ['search'],
            'balance' => 'auto',
            'autoScalingStrategy' => 'time',
            'maxProcesses' => 1,
            'maxTime' => 0,
            'maxJobs' => 0,
            'memory' => 128,
            'tries' => 6,
            'timeout' => 30,
            'nice' => 0,
        ],

        'ventpay-default' => [
            'connection' => 'redis',
            'queue' => ['default'],
            'balance' => 'auto',
            'autoScalingStrategy' => 'time',
            'maxProcesses' => 1,
            'maxTime' => 0,
            'maxJobs' => 0,
            'memory' => 128,
            'tries' => 1,
            'timeout' => 60,
            'nice' => 0,
        ],
    ]),

    'environments' => [
        // Sized for the 2 vCPU / 8 GB trust box (512 MB per worker container);
        // raise with the resize to 4/16 that comes before PAYMENTS_LIVE.
        'production' => $supervisors([
            'ventpay-gateway-events' => [
                'maxProcesses' => (int) env('HORIZON_MAX_GATEWAY_EVENTS', 3),
                'balanceMaxShift' => 1,
                'balanceCooldown' => 3,
            ],

            'ventpay-invoicing' => [
                'maxProcesses' => (int) env('HORIZON_MAX_INVOICING', 2),
                'balanceMaxShift' => 1,
                'balanceCooldown' => 3,
            ],

            'ventpay-default' => [
                'maxProcesses' => (int) env('HORIZON_MAX_DEFAULT', 3),
                'balanceMaxShift' => 1,
                'balanceCooldown' => 3,
            ],
        ]),

        // Filtered too: Horizon provisions every environment's plan, and a
        // supervisor named here but filtered out of `defaults` has no options.
        'local' => $supervisors([
            'ventpay-gateway-events' => [
                'maxProcesses' => 2,
            ],

            'ventpay-default' => [
                'maxProcesses' => 3,
            ],
        ]),
    ],

    /*
    |--------------------------------------------------------------------------
    | File Watcher Configuration
    |--------------------------------------------------------------------------
    |
    | The following list of directories and files will be watched when using
    | the `horizon:listen` command. Whenever any directories or files are
    | changed, Horizon will automatically restart to apply all changes.
    |
    */

    'watch' => [
        'app',
        'bootstrap',
        'config/**/*.php',
        'database/**/*.php',
        'public/**/*.php',
        'resources/**/*.php',
        'routes',
        'composer.lock',
        'composer.json',
        '.env',
    ],
];
