<?php

declare(strict_types=1);

use RoundlyConsulting\HttpClientRateLimits\Store\CacheStore;

it('holds each cache lock past every wait behind it', function () {
    $store = new CacheStore(lockSeconds: 2);
    $ttl = new ReflectionMethod(CacheStore::class, 'lockTtl');

    foreach ([1, 2, 3, 4] as $keys) {
        // Each later key may be waited for up to the lock seconds, then the callback runs.
        expect($ttl->invoke($store, $keys))->toBeGreaterThan(2 * $keys);
    }
});
