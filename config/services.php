<?php

return [

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    'fonnte' => [
        'endpoint' => env('FONNTE_API_URL', 'https://api.fonnte.com/send'),
    ],

    'ai' => [
        'enabled' => filter_var(env('AI_ENABLED', true), FILTER_VALIDATE_BOOL),
        'provider' => env('AI_PROVIDER', 'deepseek'),
        'api_key' => env('AI_API_KEY'),
        'model' => env('AI_MODEL', 'deepseek-chat'),
        'base_url' => env('AI_BASE_URL'),
        'timeout' => (int) env('AI_TIMEOUT', 15),
    ],

    'serper' => [
        'key' => env('SERPER_API_KEY'),
        'endpoint' => env('SERPER_ENDPOINT', 'https://google.serper.dev/search'),
    ],

    'serpapi' => [
        'key' => env('SERPAPI_KEY'),
        'endpoint' => env('SERPAPI_ENDPOINT', 'https://serpapi.com/search.json'),
    ],

    'pagespeed' => [
        'key' => env('PAGESPEED_API_KEY'),
        'endpoint' => env('PAGESPEED_ENDPOINT', 'https://www.googleapis.com/pagespeedonline/v5/runPagespeed'),
    ],

    'cron' => [
        'secret' => env('CRON_SECRET'),
    ],

];
