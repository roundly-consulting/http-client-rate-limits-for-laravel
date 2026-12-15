<?php

declare(strict_types=1);

use GuzzleHttp\Psr7\Response as PsrResponse;
use Illuminate\Http\Client\Response;
use RoundlyConsulting\HttpClientRateLimits\Limit;
use RoundlyConsulting\HttpClientRateLimits\Limiter;
use RoundlyConsulting\HttpClientRateLimits\Tests\TestDeferrer;
use RoundlyConsulting\HttpClientRateLimits\Tests\TestStore;

it('keeps a sent response when the backoff cannot be recorded', function () {
    $store = new class extends TestStore
    {
        public function penalizeUntil(string $owner, int $timestamp): void
        {
            throw new RuntimeException('store down');
        }
    };

    $limiter = new Limiter(
        limit: (new Limit(key: 'api', maxAttempts: 100, timespan: 'second'))->adaptive(),
        store: $store,
        deferrer: new TestDeferrer(100_000_000),
    );

    $response = new Response(new PsrResponse(201, [
        'X-RateLimit-Remaining' => '0',
        'X-RateLimit-Reset' => '30',
    ]));

    expect($limiter->handle(fn () => $response))->toBe($response);
});
