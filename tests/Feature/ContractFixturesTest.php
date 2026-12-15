<?php

declare(strict_types=1);

use GuzzleHttp\Psr7\Response as PsrResponse;
use Illuminate\Http\Client\Response;
use Illuminate\Redis\Connections\Connection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Schema;
use RoundlyConsulting\HttpClientRateLimits\Events\RateLimitReset;
use RoundlyConsulting\HttpClientRateLimits\Events\RequestAllowed;
use RoundlyConsulting\HttpClientRateLimits\Events\RequestDeferred;
use RoundlyConsulting\HttpClientRateLimits\Exceptions\InvalidLimitException;
use RoundlyConsulting\HttpClientRateLimits\Exceptions\InvalidTimespanException;
use RoundlyConsulting\HttpClientRateLimits\Exceptions\JobReleasedException;
use RoundlyConsulting\HttpClientRateLimits\Exceptions\RateLimitExceededException;
use RoundlyConsulting\HttpClientRateLimits\Exceptions\UnknownLimiterProfileException;
use RoundlyConsulting\HttpClientRateLimits\Limit;
use RoundlyConsulting\HttpClientRateLimits\Limiter;
use RoundlyConsulting\HttpClientRateLimits\RetryAfter;
use RoundlyConsulting\HttpClientRateLimits\Store\CacheStore;
use RoundlyConsulting\HttpClientRateLimits\Store\DatabaseStore;
use RoundlyConsulting\HttpClientRateLimits\Store\InMemoryStore;
use RoundlyConsulting\HttpClientRateLimits\Store\RedisStore;
use RoundlyConsulting\HttpClientRateLimits\Support\Windows;
use RoundlyConsulting\HttpClientRateLimits\Tests\FixedRandomizer;
use RoundlyConsulting\HttpClientRateLimits\Tests\TestDeferrer;

/*
 * The contract fixtures the Rust twin (http-client-rate-limits-for-rust-laravel) copies
 * byte-identical: the SQLite schema of the two DatabaseStore tables, the sliding-window and
 * limiter arithmetic of fixed scenarios, the Retry-After and adaptive backoff readings, the
 * RedisStore's Lua scripts and keys, the DatabaseStore's owner column and every exception
 * message. Run with HTTP_CLIENT_RATE_LIMITS_WRITE_CONTRACT=1 to rewrite them.
 */

function rateLimitsContract(string $name, string $actual): void
{
    $path = __DIR__.'/../Fixtures/contract/'.$name;

    if (getenv('HTTP_CLIENT_RATE_LIMITS_WRITE_CONTRACT') === '1') {
        @mkdir(dirname($path), 0777, true);
        file_put_contents($path, $actual);
    }

    expect($actual)->toBe((string) file_get_contents($path), "contract fixture [{$name}]");
}

/** @param array<mixed> $value */
function rateLimitsContractJson(array $value): string
{
    return json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n";
}

/**
 * @param  array{key: string, max: int, per: string, trim?: bool, max_wait?: int, jitter?: int, adaptive?: bool}  $spec
 */
function rateLimitsContractLimit(array $spec): Limit
{
    $limit = new Limit(key: $spec['key'], maxAttempts: $spec['max'], timespan: $spec['per'], trim: $spec['trim'] ?? false);

    if (isset($spec['max_wait'])) {
        $limit->maxWait($spec['max_wait']);
    }

    if (isset($spec['jitter'])) {
        $limit->jitter($spec['jitter']);
    }

    if ($spec['adaptive'] ?? false) {
        $limit->adaptive();
    }

    return $limit;
}

/**
 * @param  list<array<string, mixed>>  $specs
 * @return list<Limit>
 */
function rateLimitsContractLimits(array $specs): array
{
    return array_map(rateLimitsContractLimit(...), $specs);
}

/**
 * @param  list<array<string, mixed>>  $specs
 */
function rateLimitsContractLimiter(array $specs, InMemoryStore $store, TestDeferrer $deferrer, int $jitter = 0): Limiter
{
    $limits = rateLimitsContractLimits($specs);
    $limiter = new Limiter(array_shift($limits), $store, $deferrer, new FixedRandomizer($jitter));

    foreach ($limits as $limit) {
        $limiter->addLimit($limit);
    }

    return $limiter;
}

/**
 * One step of a sliding-window scenario, run on the store (or the limiter for its reads).
 *
 * @param  array<string, mixed>  $operation
 * @param  list<Limit>  $limits
 */
function rateLimitsContractWindowStep(array $operation, InMemoryStore $store, array $limits, Limiter $limiter): mixed
{
    $at = is_int($operation['at'] ?? null) ? $operation['at'] : 0;
    $owner = is_string($operation['owner'] ?? null) ? $operation['owner'] : '';
    $key = is_string($operation['key'] ?? null) ? $operation['key'] : '';

    switch ($operation['op']) {
        case 'attempt':
            $result = $store->attempt($limits, $at);

            return [
                'allowed' => $result->allowed,
                'delay_ms' => $result->delayMs,
                'window' => $result->limit?->storeKey(),
                'hits_in_window' => $result->hitsInWindow,
            ];
        case 'hit':
            $store->hit($owner, $at);

            return null;
        case 'penalize':
            $store->penalizeUntil($key, is_int($operation['until'] ?? null) ? $operation['until'] : 0);

            return null;
        case 'penalized_until':
            return $store->penalizedUntil($key);
        case 'remaining':
            return $limiter->remaining();
        case 'available_in':
            return $limiter->availableIn();
        case 'reset':
            $limiter->reset();

            return null;
        case 'clear':
            $store->clear($owner, $at);

            return null;
        case 'hits':
            return $store->hits($owner);
        default:
            return $store->hitsSince($owner, $at);
    }
}

/**
 * One step of a limiter scenario.
 *
 * @param  array<string, mixed>  $operation
 */
function rateLimitsContractLimiterStep(array $operation, InMemoryStore $store, TestDeferrer $deferrer, Limiter $limiter): mixed
{
    switch ($operation['op']) {
        case 'handle':
            return $limiter->handle(static fn (): string => 'sent');
        case 'penalize':
            $store->penalizeUntil(is_string($operation['key'] ?? null) ? $operation['key'] : '', is_int($operation['until'] ?? null) ? $operation['until'] : 0);

            return null;
        case 'remaining':
            return $limiter->remaining();
        case 'available_in':
            return $limiter->availableIn();
        case 'reset':
            $limiter->reset();

            return null;
        default:
            $deferrer->defer(is_int($operation['ms'] ?? null) ? $operation['ms'] : 0, 'clock');

            return null;
    }
}

it('matches the schema contract fixture', function (): void {
    if (Schema::getConnection()->getDriverName() !== 'sqlite') {
        $this->markTestSkipped('The schema fixture comes from SQLite.');
    }

    $tables = [];

    foreach (['http_client_rate_limits', 'http_client_rate_limit_owners'] as $table) {
        $indexes = array_map(static fn (array $index): array => [
            'name' => $index['name'],
            'columns' => $index['columns'],
            'unique' => (bool) $index['unique'],
            'primary' => (bool) $index['primary'],
        ], Schema::getIndexes($table));
        usort($indexes, static fn (array $a, array $b): int => strcmp($a['name'], $b['name']));

        $tables[$table] = [
            'columns' => array_map(static fn (array $column): array => [
                'name' => $column['name'],
                'type' => strtolower((string) $column['type']),
                'nullable' => (bool) $column['nullable'],
                'default' => $column['default'],
                'auto_increment' => (bool) $column['auto_increment'],
            ], Schema::getColumns($table)),
            'indexes' => $indexes,
            'foreign_keys' => [],
        ];
    }

    rateLimitsContract('schema.sqlite.json', rateLimitsContractJson($tables));
});

it('matches the sliding window contract fixture', function (): void {
    $scenarios = [
        [
            'name' => 'one window frees one slot at a time',
            'limits' => [['key' => 'api', 'max' => 3, 'per' => 'second']],
            'steps' => [
                ['op' => 'attempt', 'at' => 1_000],
                ['op' => 'attempt', 'at' => 1_100],
                ['op' => 'remaining', 'at' => 1_150],
                ['op' => 'attempt', 'at' => 1_200],
                ['op' => 'attempt', 'at' => 1_300],
                ['op' => 'available_in', 'at' => 1_300],
                ['op' => 'attempt', 'at' => 1_999],
                ['op' => 'attempt', 'at' => 2_000],
                ['op' => 'attempt', 'at' => 2_050],
                ['op' => 'remaining', 'at' => 2_050],
                ['op' => 'hits', 'owner' => 'api:second'],
            ],
        ],
        [
            'name' => 'the strictest of two windows wins',
            'limits' => [
                ['key' => 'api', 'max' => 2, 'per' => 'second'],
                ['key' => 'api', 'max' => 3, 'per' => 'minute'],
            ],
            'steps' => [
                ['op' => 'attempt', 'at' => 10_000],
                ['op' => 'attempt', 'at' => 10_500],
                ['op' => 'attempt', 'at' => 10_600],
                ['op' => 'attempt', 'at' => 11_000],
                ['op' => 'attempt', 'at' => 11_600],
                ['op' => 'attempt', 'at' => 69_999],
                ['op' => 'attempt', 'at' => 70_000],
                ['op' => 'hits', 'owner' => 'api:second'],
                ['op' => 'hits', 'owner' => 'api:minute'],
            ],
        ],
        [
            'name' => 'two limits on one key and window count each request once',
            'limits' => [
                ['key' => 'shared', 'max' => 5, 'per' => 'second'],
                ['key' => 'shared', 'max' => 2, 'per' => 'second'],
            ],
            'steps' => [
                ['op' => 'attempt', 'at' => 5_000],
                ['op' => 'attempt', 'at' => 5_001],
                ['op' => 'attempt', 'at' => 5_002],
                ['op' => 'hits', 'owner' => 'shared:second'],
            ],
        ],
        [
            'name' => 'windows on different keys',
            'limits' => [
                ['key' => 'tenant-a', 'max' => 1, 'per' => 'second'],
                ['key' => 'global', 'max' => 2, 'per' => 'second'],
            ],
            'steps' => [
                ['op' => 'attempt', 'at' => 1_000],
                ['op' => 'attempt', 'at' => 1_400],
                ['op' => 'hits', 'owner' => 'tenant-a:second'],
                ['op' => 'hits', 'owner' => 'global:second'],
            ],
        ],
        [
            'name' => 'a trimming window keeps only its live hits and spares the longer one',
            'limits' => [
                ['key' => 'trim', 'max' => 2, 'per' => 'second', 'trim' => true],
                ['key' => 'trim', 'max' => 10, 'per' => 'minute'],
            ],
            'steps' => [
                ['op' => 'attempt', 'at' => 1_000],
                ['op' => 'attempt', 'at' => 1_500],
                ['op' => 'attempt', 'at' => 2_600],
                ['op' => 'attempt', 'at' => 3_700],
                ['op' => 'hits', 'owner' => 'trim:second'],
                ['op' => 'hits', 'owner' => 'trim:minute'],
            ],
        ],
        [
            'name' => 'an over-full window waits until it is back within budget',
            'limits' => [['key' => 'full', 'max' => 2, 'per' => 'second']],
            'steps' => [
                ['op' => 'hit', 'owner' => 'full:second', 'at' => 1_000],
                ['op' => 'hit', 'owner' => 'full:second', 'at' => 1_100],
                ['op' => 'hit', 'owner' => 'full:second', 'at' => 1_200],
                ['op' => 'hit', 'owner' => 'full:second', 'at' => 1_300],
                ['op' => 'attempt', 'at' => 1_400],
                ['op' => 'available_in', 'at' => 1_400],
                ['op' => 'remaining', 'at' => 1_400],
                ['op' => 'attempt', 'at' => 2_300],
            ],
        ],
        [
            'name' => 'a server penalty holds every window and survives a reset',
            'limits' => [
                ['key' => 'pen', 'max' => 5, 'per' => 'second'],
                ['key' => 'other', 'max' => 5, 'per' => 'second'],
            ],
            'steps' => [
                ['op' => 'attempt', 'at' => 1_000],
                ['op' => 'penalize', 'key' => 'pen', 'until' => 9_000],
                ['op' => 'penalize', 'key' => 'pen', 'until' => 4_000],
                ['op' => 'penalized_until', 'key' => 'pen'],
                ['op' => 'attempt', 'at' => 1_500],
                ['op' => 'remaining', 'at' => 1_500],
                ['op' => 'available_in', 'at' => 1_500],
                ['op' => 'reset'],
                ['op' => 'hits', 'owner' => 'pen:second'],
                ['op' => 'attempt', 'at' => 8_999],
                ['op' => 'attempt', 'at' => 9_000],
            ],
        ],
        [
            'name' => 'hits and clears are inclusive and exclusive as the store contract says',
            'limits' => [['key' => 'edge', 'max' => 3, 'per' => 'hour']],
            'steps' => [
                ['op' => 'attempt', 'at' => 100],
                ['op' => 'attempt', 'at' => 200],
                ['op' => 'attempt', 'at' => 300],
                ['op' => 'clear', 'owner' => 'edge:hour', 'at' => 200],
                ['op' => 'hits', 'owner' => 'edge:hour'],
                ['op' => 'hits_since', 'owner' => 'edge:hour', 'at' => 300],
                ['op' => 'attempt', 'at' => 3_600_299],
                ['op' => 'attempt', 'at' => 3_600_300],
                ['op' => 'remaining', 'at' => 3_600_300],
            ],
        ],
    ];

    foreach ($scenarios as $index => $scenario) {
        $store = new InMemoryStore;
        $limits = rateLimitsContractLimits($scenario['limits']);

        foreach ($scenario['steps'] as $step => $operation) {
            $at = $operation['at'] ?? 0;
            $limiter = rateLimitsContractLimiter($scenario['limits'], $store, new TestDeferrer($at));

            $scenarios[$index]['steps'][$step]['result'] = rateLimitsContractWindowStep($operation, $store, $limits, $limiter);
        }
    }

    rateLimitsContract('windows.json', rateLimitsContractJson(['scenarios' => $scenarios]));
});

it('matches the limiter contract fixture', function (): void {
    $scenarios = [
        [
            'name' => 'defers the third request of two per second',
            'start' => 1_000,
            'limits' => [['key' => 'api', 'max' => 2, 'per' => 'second']],
            'steps' => [['op' => 'handle'], ['op' => 'handle'], ['op' => 'handle'], ['op' => 'handle']],
        ],
        [
            'name' => 'a compound window is the bottleneck under the primary max wait',
            'start' => 50_000,
            'limits' => [
                ['key' => 'api', 'max' => 10, 'per' => 'second', 'max_wait' => 500],
                ['key' => 'api', 'max' => 2, 'per' => 'minute'],
            ],
            'steps' => [['op' => 'handle'], ['op' => 'handle'], ['op' => 'handle'], ['op' => 'remaining']],
        ],
        [
            'name' => 'the tightest max wait of any window caps the whole wait',
            'start' => 0,
            'limits' => [
                ['key' => 'slow', 'max' => 1, 'per' => 'second', 'max_wait' => 5_000],
                ['key' => 'slow', 'max' => 100, 'per' => 'minute', 'max_wait' => 999],
            ],
            'steps' => [['op' => 'handle'], ['op' => 'handle']],
        ],
        [
            'name' => 'jitter lengthens the wait',
            'start' => 7_000,
            'jitter' => 20,
            'limits' => [['key' => 'jit', 'max' => 1, 'per' => 'second', 'jitter' => 50]],
            'steps' => [['op' => 'handle'], ['op' => 'handle']],
        ],
        [
            'name' => 'jitter never shortens the wait',
            'start' => 7_000,
            'jitter' => -30,
            'limits' => [['key' => 'jit', 'max' => 1, 'per' => 'second', 'jitter' => 50]],
            'steps' => [['op' => 'handle'], ['op' => 'handle']],
        ],
        [
            'name' => 'a server penalty alone forces a wait on an empty window',
            'start' => 1_000,
            'limits' => [['key' => 'pen', 'max' => 5, 'per' => 'minute']],
            'steps' => [
                ['op' => 'penalize', 'key' => 'pen', 'until' => 4_500],
                ['op' => 'handle'],
                ['op' => 'remaining'],
            ],
        ],
        [
            'name' => 'a reset frees the window at once',
            'start' => 1_000,
            'limits' => [
                ['key' => 'res', 'max' => 1, 'per' => 'hour'],
                ['key' => 'res', 'max' => 1, 'per' => 'day'],
            ],
            'steps' => [['op' => 'handle'], ['op' => 'reset'], ['op' => 'handle'], ['op' => 'advance', 'ms' => 10], ['op' => 'available_in']],
        ],
    ];

    foreach ($scenarios as $index => $scenario) {
        $store = new InMemoryStore;
        $deferrer = new TestDeferrer($scenario['start']);
        $limiter = rateLimitsContractLimiter($scenario['limits'], $store, $deferrer, $scenario['jitter'] ?? 0);

        foreach ($scenario['steps'] as $step => $operation) {
            $events = [];
            $limiter->setRecorder(static function (RequestDeferred|RequestAllowed|RateLimitReset $event) use (&$events): void {
                $events[] = match (true) {
                    $event instanceof RequestDeferred => ['event' => 'request_deferred', 'key' => $event->key, 'delay_ms' => $event->delayMs, 'hits_in_window' => $event->hitsInWindow, 'timespan' => $event->timespan->value],
                    $event instanceof RequestAllowed => ['event' => 'request_allowed', 'key' => $event->key, 'hits_in_window' => $event->hitsInWindow, 'timespan' => $event->timespan->value],
                    $event instanceof RateLimitReset => ['event' => 'rate_limit_reset', 'key' => $event->key],
                };
            });

            $result = null;
            $error = null;

            try {
                $result = rateLimitsContractLimiterStep($operation, $store, $deferrer, $limiter);
            } catch (RateLimitExceededException $exception) {
                $error = [
                    'message' => $exception->getMessage(),
                    'key' => $exception->key,
                    'delay_ms' => $exception->delayMs,
                    'max_wait_ms' => $exception->maxWaitMs,
                ];
            }

            $scenarios[$index]['steps'][$step] += [
                'result' => $result,
                'error' => $error,
                'events' => $events,
                'clock' => $deferrer->timestamp(),
            ];
        }
    }

    rateLimitsContract('limiter.json', rateLimitsContractJson(['scenarios' => $scenarios]));
});

it('matches the backoff contract fixture', function (): void {
    $now = Carbon::parse('2026-06-24 12:00:00', 'UTC');
    Carbon::setTestNow($now);

    try {
        $retryAfter = [];

        foreach ([
            null,
            '',
            '30',
            '0',
            '86400',
            '86401',
            '99999999999999999999',
            'not-a-date',
            '30, 40',
            'Wed, 24 Jun 2026 12:00:45 GMT',
            'Wed, 24 Jun 2026 11:59:00 GMT',
            'Wed, 24 Jun 2026 12:00:00 GMT',
            'Fri, 31 Dec 9999 23:59:59 GMT',
            'Wednesday, 24-Jun-26 12:00:45 GMT',
            'Wed Jun 24 12:00:45 2026',
        ] as $header) {
            $response = new Response(new PsrResponse(429, $header === null ? [] : ['Retry-After' => $header]));

            $retryAfter[] = ['header' => $header, 'seconds' => RetryAfter::seconds($response)];
        }

        $nowMs = $now->getTimestampMs();
        $adaptive = [];

        foreach ([
            ['Retry-After' => '30'],
            ['Retry-After' => '0', 'X-RateLimit-Remaining' => '0', 'X-RateLimit-Reset' => '30'],
            ['Retry-After' => 'junk', 'X-RateLimit-Remaining' => '0', 'X-RateLimit-Reset' => '30'],
            ['Retry-After' => '99999999999999999999'],
            ['Retry-After' => 'Wed, 24 Jun 2026 12:01:00 GMT'],
            ['X-RateLimit-Remaining' => '0', 'X-RateLimit-Reset' => '30'],
            ['X-RateLimit-Remaining' => '5', 'X-RateLimit-Reset' => '30'],
            ['X-RateLimit-Remaining' => '0'],
            ['X-RateLimit-Reset' => '30'],
            ['X-RateLimit-Remaining' => 'abc', 'X-RateLimit-Reset' => '12'],
            ['X-RateLimit-Remaining' => '0.5', 'X-RateLimit-Reset' => '12'],
            ['X-RateLimit-Remaining' => ' 1', 'X-RateLimit-Reset' => '12'],
            ['X-RateLimit-Remaining' => '-1', 'X-RateLimit-Reset' => '12'],
            ['X-RateLimit-Remaining' => '1e3', 'X-RateLimit-Reset' => '12'],
            ['X-RateLimit-Remaining' => '0e5', 'X-RateLimit-Reset' => '12'],
            ['X-RateLimit-Remaining' => '5abc', 'X-RateLimit-Reset' => '12'],
            ['X-RateLimit-Remaining' => '0x1A', 'X-RateLimit-Reset' => '12'],
            ['X-RateLimit-Remaining' => '0', 'X-RateLimit-Reset' => '-5'],
            ['X-RateLimit-Remaining' => '0', 'X-RateLimit-Reset' => 'soon'],
            ['X-RateLimit-Remaining' => '0', 'X-RateLimit-Reset' => '1.0'],
            ['X-RateLimit-Remaining' => '0', 'X-RateLimit-Reset' => '1.000001'],
            ['X-RateLimit-Remaining' => '0', 'X-RateLimit-Reset' => '0'],
            ['X-RateLimit-Remaining' => '0', 'X-RateLimit-Reset' => ' 12'],
            ['X-RateLimit-Remaining' => '0', 'X-RateLimit-Reset' => '99999999999999999999'],
            ['X-RateLimit-Remaining' => '0', 'X-RateLimit-Reset' => '999999999'],
            ['X-RateLimit-Remaining' => '0', 'X-RateLimit-Reset' => (string) ($now->getTimestamp() + 45)],
            ['X-RateLimit-Remaining' => '0', 'X-RateLimit-Reset' => $now->getTimestamp().'.250'],
            ['X-RateLimit-Remaining' => '0', 'X-RateLimit-Reset' => (string) ($now->getTimestamp() - 10)],
            ['X-RateLimit-Remaining' => '0', 'X-RateLimit-Reset' => (string) $now->getTimestamp()],
        ] as $headers) {
            $store = new InMemoryStore;
            $limiter = new Limiter(
                (new Limit(key: 'adapt', maxAttempts: 100, timespan: 'minute'))->adaptive(),
                $store,
                new TestDeferrer($nowMs),
            );
            $limiter->handle(static fn (): Response => new Response(new PsrResponse(429, $headers)));

            $until = $store->penalizedUntil('adapt');

            $adaptive[] = ['headers' => $headers, 'penalty_ms' => $until === null ? null : $until - $nowMs];
        }
    } finally {
        Carbon::setTestNow();
    }

    rateLimitsContract('backoff.json', rateLimitsContractJson([
        'now' => $now->toRfc7231String(),
        'now_ms' => $nowMs,
        'max_seconds' => 86_400,
        'retry_after' => $retryAfter,
        'adaptive' => $adaptive,
    ]));
});

it('matches the redis contract fixture', function (): void {
    $connection = new class extends Connection
    {
        /** @var list<array<int, mixed>> */
        public array $evaluated = [];

        public function createSubscription($channels, Closure $callback, $method = 'subscribe'): void {}

        public function command($method, array $parameters = [])
        {
            $this->evaluated[] = $parameters;

            return [1, 0, 0, 0];
        }
    };

    Redis::swap(new class($connection)
    {
        public function __construct(private readonly Connection $connection) {}

        public function connection(?string $name = null): Connection
        {
            return $this->connection;
        }
    });

    $store = new RedisStore;
    $store->attempt([
        new Limit(key: 'acct-1', maxAttempts: 5, timespan: 'second', trim: true),
        new Limit(key: 'acct-1', maxAttempts: 100, timespan: 'minute'),
        new Limit(key: 'global', maxAttempts: 1000, timespan: 'hour'),
    ], 1_790_000_000_123);
    $store->penalizeUntil('acct-1', 1_790_000_030_000);

    $attempt = $connection->evaluated[0];
    $penalize = $connection->evaluated[1];

    // The member's suffix is random: keep its shape, not its letters.
    $keyCount = (int) $attempt[1];
    $arguments = array_slice($attempt, 2 + $keyCount);
    expect($arguments[1])->toMatch('/\A1790000000123:[A-Za-z0-9]{12}\z/');
    $arguments[1] = '1790000000123:{12 random letters and digits}';

    $owners = [];

    foreach (['acct-1:second', 'acct-1:minute', 'global:hour', 'plain', ':second', 'a:b:day', '{tag}:hour', 'x:weekly'] as $owner) {
        $owners[] = ['owner' => $owner, 'key' => $store->key($owner)];
    }

    rateLimitsContract('redis.json', rateLimitsContractJson([
        'attempt_script' => (new ReflectionClassConstant(RedisStore::class, 'ATTEMPT_SCRIPT'))->getValue(),
        'penalize_script' => (new ReflectionClassConstant(RedisStore::class, 'PENALIZE_SCRIPT'))->getValue(),
        'attempt' => [
            'keys' => array_slice($attempt, 2, $keyCount),
            'arguments' => $arguments,
        ],
        'penalize' => [
            'keys' => [$penalize[2]],
            'arguments' => array_slice($penalize, 3),
        ],
        'keys' => $owners,
        'penalty_key' => $store->penaltyKey('acct-1'),
    ]));
});

it('matches the keys contract fixture', function (): void {
    $column = new ReflectionMethod(DatabaseStore::class, 'column');
    $database = new DatabaseStore;

    $owners = [];

    foreach ([
        'github:minute',
        str_repeat('a', 255),
        str_repeat('a', 256),
        'sha256:short',
        'sha256:'.str_repeat('0', 64),
        'ünïcödé:second',
        str_repeat('é', 128),
    ] as $owner) {
        $owners[] = ['owner' => $owner, 'column' => $column->invoke($database, $owner)];
    }

    $cache = new CacheStore(prefix: 'http-client-rate-limits');
    $sortLimits = array_map(
        static fn (string $key): Limit => new Limit(key: $key, maxAttempts: 1, timespan: 'second'),
        ['9', 'api', '10', 'API', 'é'],
    );

    rateLimitsContract('keys.json', rateLimitsContractJson([
        'database_owner_columns' => $owners,
        'cache' => [
            'key' => $cache->key('github:minute'),
            'penalty_key' => $cache->penaltyKey('github'),
            'lock' => $cache->key('github:minute').':lock',
        ],
        'retention_ms' => (86_400 + 3_600) * 1_000,
        // Lock order: byte order, numeric-looking keys included, so PHP and Rust lock alike.
        'sorted' => [
            'keys' => ['9', 'api', '10', 'API', 'é'],
            'owner_keys' => Windows::ownerKeys($sortLimits),
            'store_keys' => Windows::storeKeys($sortLimits),
        ],
    ]));
});

it('matches the errors contract fixture', function (): void {
    // The messages Rust reproduces word for word (the config and macro errors name PHP classes).
    $messages = [
        'invalid_limit' => InvalidLimitException::maxAttempts(0)->getMessage(),
        'invalid_limit_negative' => InvalidLimitException::maxAttempts(-3)->getMessage(),
        'invalid_timespan' => InvalidTimespanException::for('week')->getMessage(),
        'unknown_profile' => UnknownLimiterProfileException::for('github')->getMessage(),
        'rate_limit_exceeded' => RateLimitExceededException::for('api', 1_200, 500)->getMessage(),
        'job_released' => (new JobReleasedException(3, 'api'))->getMessage(),
    ];

    rateLimitsContract('errors.json', rateLimitsContractJson($messages));
});
