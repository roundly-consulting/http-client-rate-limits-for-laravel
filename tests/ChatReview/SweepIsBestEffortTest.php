<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use RoundlyConsulting\HttpClientRateLimits\Limit;
use RoundlyConsulting\HttpClientRateLimits\Store\DatabaseStore;

uses(RefreshDatabase::class);

it('keeps an allowed attempt when the sweep after it fails', function () {
    if (DB::connection()->getDriverName() !== 'sqlite') {
        $this->markTestSkipped('The failing sweep is staged with an SQLite trigger.');
    }

    $store = new DatabaseStore;
    expect($store->attempt([new Limit(key: 'old', maxAttempts: 5, timespan: 'second')], 1_000)->allowed)->toBeTrue();

    DB::unprepared("CREATE TRIGGER no_sweep BEFORE DELETE ON http_client_rate_limits BEGIN SELECT RAISE(ABORT, 'locked'); END");

    $later = 1_000 + (86_400 + 3_600) * 1_000 + 1;
    expect($store->attempt([new Limit(key: 'new', maxAttempts: 5, timespan: 'second')], $later)->allowed)->toBeTrue()
        ->and($store->hits('new:second'))->toBe([$later]);

    $store->hit('plain', $later);
    expect($store->hits('plain'))->toBe([$later]);
});
