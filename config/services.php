<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'mailgun' => [
        'domain' => env('MAILGUN_DOMAIN'),
        'secret' => env('MAILGUN_SECRET'),
        'endpoint' => env('MAILGUN_ENDPOINT', 'api.mailgun.net'),
        'scheme' => 'https',
    ],

    'postmark' => [
        'token' => env('POSTMARK_TOKEN'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'rag' => [
        'base_url' => env('RAG_API_BASE_URL', 'http://127.0.0.1:9059/api/v1'),
        'default_token' => env('RAG_API_DEFAULT_TOKEN', ''),
    ],

    'ocr' => [
        'base_url' => env('OCR_SERVICE_BASE_URL', 'http://127.0.0.1:9060'),
        'token' => env('OCR_SERVICE_TOKEN', ''),
        'timeout' => (int) env('OCR_SERVICE_TIMEOUT', 60),
        'connect_timeout' => (int) env('OCR_SERVICE_CONNECT_TIMEOUT', 5),
        'queue_connection' => env('OCR_QUEUE_CONNECTION', 'database'),
        'queue_name' => env('OCR_QUEUE_NAME', 'ocr'),
        'cross_review' => env('OCR_CROSS_REVIEW', false),
        'collab_url' => env('OCR_COLLAB_URL'),
        'allow_online_models' => filter_var(env('OCR_ALLOW_ONLINE_MODELS', false), FILTER_VALIDATE_BOOLEAN),
        'block_pii_online' => filter_var(env('OCR_BLOCK_PII_ONLINE', false), FILTER_VALIDATE_BOOLEAN),
        'low_conf_threshold' => (float) env('OCR_LOW_CONF_THRESHOLD', 0.8),
        'llama_cloud_api_key' => env('LLAMA_CLOUD_API_KEY', ''),
    ],

];
