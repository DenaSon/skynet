<?php

declare(strict_types=1);

return [
    // Deployment opt-in. Never expose a live entry before a real Telegram smoke test.
    'enabled' => env('DENAGATE_LIVE_ENABLED', false),
    'revoke_enabled' => (bool) env('DENAGATE_LIVE_REVOKE_ENABLED', false),
    'host' => 'live.denagate.ir',
    'url' => 'https://live.denagate.ir',
    'init_data_max_age' => 300,
    'performance_enabled' => env('DENAGATE_LIVE_PERFORMANCE_ENABLED', false),
];
