<?php

return [
    /*
    * Enable or disable logging.
    */
    'enabled' => env('HTTPLENS_ENABLED', true),

    /*
    * Enable or disable Guzzle injection.
    */
    'guzzle' => [
        'enabled' => env('HTTPLENS_GUZZLE_ENABLED', true),
    ],

    /*
    * The database table name for storing HTTP logs.
    */
    'table_name' => env('HTTPLENS_TABLE_NAME', 'http_logs'),

    /*
    * The database connection to use.
    */
    'db_connection' => env('HTTPLENS_DB_CONNECTION', null),

    /*
    * Domains to log, as a comma-separated list. '*' logs every request.
    * '*.example.com' matches its subdomains. An empty value logs nothing.
    */
    // Example: 'api.example.com,*.example.org'
    'domains' => httplens_csv('HTTPLENS_DOMAINS', '*'),

    /*
    * URLs to exclude from logging, as a comma-separated list.
    * They are left out even when their domain is logged.
    */
    'exclude_urls' => httplens_csv('HTTPLENS_EXCLUDE_URLS'),

    /*
    * Classes that choose what is saved from a domain's request and response bodies.
    * Each class extends Afsunday\HttpLens\Extractor. The first matching domain is used.
    */
    'extractors' => [
        // 'api.example.com' => App\HttpLens\ExampleExtractor::class,
    ],

    /*
    * Fields to hide in headers, URLs, bodies and errors, for all domains ('*') or for one.
    * Setting HTTPLENS_OBFUSCATES replaces this list, so include the fields you still want to hide.
    */
    // Example: '*:password,token|domain1.com:api_key|domain2.com:secret'
    'obfuscates' => httplens_rule_map('HTTPLENS_OBFUSCATES', '*:' . implode(',', [
        'authorization', 'proxy-authorization', 'cookie', 'set-cookie',
        'x-api-key', 'x-auth-token', 'api-key', 'api_key', 'apikey',
        'password', 'passwd', 'passcode', 'passphrase', 'pin', 'otp', 'cvv',
        'secret', 'secret_key', 'secretkey', 'client_secret', 'clientsecret', 'private_key', 'privatekey',
        'token', 'access_token', 'accesstoken', 'refresh_token', 'refreshtoken', 'id_token', 'auth_token',
    ])),

    /*
    * A mask string used to obfuscate fields in the logs.
    */
    'obfuscation_mask' => env('HTTPLENS_OBFUSCATION_MASK', '***'),

    /*
    * Number of days to retain logs before cleaning.
    */
    'clean_days' => (int) env('HTTPLENS_CLEAN_DAYS', 30),

    /*
    * Content types to exclude from request body logging.
    * Can be set via the HTTPLENS_REQUEST_BODY_EXCLUDE_CONTENT_TYPES env variable (comma-separated).
    */
    // Example: 'video/,audio/,application/pdf,application/zip,application/x-zip-compressed,application/octet-stream,multipart/form-data'
    'request_body_exclude_content_types' => httplens_csv('HTTPLENS_REQUEST_BODY_EXCLUDE_CONTENT_TYPES', ''),

    /*
    * Content types to exclude from response body logging.
    * Can be set via the HTTPLENS_RESPONSE_BODY_EXCLUDE_CONTENT_TYPES env variable (comma-separated).
    */
    // Example: 'video/,audio/,application/pdf,application/zip,application/x-zip-compressed,application/octet-stream'
    'response_body_exclude_content_types' => httplens_csv('HTTPLENS_RESPONSE_BODY_EXCLUDE_CONTENT_TYPES', ''),

    /*
    * Largest request or response body to read, in bytes. Larger bodies are not saved.
    */
    'max_body_size' => (int) env('HTTPLENS_MAX_BODY_SIZE', 1048576),

    /*
    * Maximum length (in characters) for field values in logs.
    * Values exceeding this limit will be truncated.
    */
    'field_max_length' => (int) env('HTTPLENS_FIELD_MAX_LENGTH', 10000),

    /*
    * Maximum number of rows to log for array/collection fields.
    * Arrays exceeding this limit will be truncated.
    */
    'field_max_rows' => (int) env('HTTPLENS_FIELD_MAX_ROWS', 10000),

    /*
    * Dashboard settings.
    */
    'dashboard' => [
        // Enable or disable the dashboard.
        'enabled' => env('HTTPLENS_DASHBOARD_ENABLED', false),

        // Route prefix for the dashboard.
        'prefix' => env('HTTPLENS_DASHBOARD_PREFIX', 'httplens'),

        // Middleware(s) to apply to the dashboard routes, as a comma-separated list.
        'middleware' => httplens_csv('HTTPLENS_DASHBOARD_MIDDLEWARE', 'auth'),
    ],
];
