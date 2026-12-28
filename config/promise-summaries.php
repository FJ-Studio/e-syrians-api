<?php

declare(strict_types=1);

return [
    'openai' => [
        'enabled' => env('PROMISE_SUMMARIES_OPENAI_ENABLED', false),
        'api_key' => env('OPENAI_API_KEY'),
        'model' => env('PROMISE_SUMMARIES_OPENAI_MODEL', 'gpt-4o-mini'),
    ],
];
