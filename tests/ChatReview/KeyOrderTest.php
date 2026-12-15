<?php

declare(strict_types=1);

use RoundlyConsulting\HttpClientRateLimits\Limit;
use RoundlyConsulting\HttpClientRateLimits\Support\Windows;

it('sorts limit keys as strings, as the Rust twin does', function () {
    $limits = [
        new Limit(key: '9', maxAttempts: 1, timespan: 'second'),
        new Limit(key: '10', maxAttempts: 1, timespan: 'second'),
        new Limit(key: 'api', maxAttempts: 1, timespan: 'second'),
    ];

    expect(Windows::ownerKeys($limits))->toBe(['10', '9', 'api'])
        ->and(Windows::storeKeys($limits))->toBe(['10:second', '9:second', 'api:second']);
});
