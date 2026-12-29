<?php

return [

    'fonnte' => [
        'endpoint' => env('FONNTE_API_URL', 'https://api.fonnte.com/send'),
        'error_recap_enabled' => filter_var(env('FONNTE_ERROR_RECAP_ENABLED', false), FILTER_VALIDATE_BOOL),
    ],

    'ai' => [
        'enabled' => filter_var(env('AI_ENABLED', true), FILTER_VALIDATE_BOOL),
        'provider' => env('AI_PROVIDER', 'deepseek'),
        'api_key' => env('AI_API_KEY'),
        'model' => env('AI_MODEL', 'deepseek-chat'),
        'base_url' => env('AI_BASE_URL'),
        'timeout' => (int) env('AI_TIMEOUT', 15),
    ],

    'pagespeed' => [
        'key' => env('PAGESPEED_API_KEY'),
        'endpoint' => env('PAGESPEED_ENDPOINT', 'https://www.googleapis.com/pagespeedonline/v5/runPagespeed'),
    ],

    'cron' => [
        'secret' => env('CRON_SECRET'),
    ],

    'gsc' => [
        'service_account_json' => env('GSC_DEFAULT_SERVICE_ACCOUNT_JSON'),
    ],

];
