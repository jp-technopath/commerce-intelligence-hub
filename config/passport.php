<?php

$decodeKey = static function (?string $value): ?string {
    if ($value === null || trim($value) === '') {
        return null;
    }

    $trimmed = trim($value);

    if (str_starts_with($trimmed, 'base64:')) {
        $decoded = base64_decode(substr($trimmed, 7), true);

        return $decoded !== false && $decoded !== '' ? $decoded : null;
    }

    return str_replace('\\n', "\n", $trimmed);
};

return [

    /*
    |--------------------------------------------------------------------------
    | Passport Guard
    |--------------------------------------------------------------------------
    */
    'guard' => 'web',

    'middleware' => [
        \App\Http\Middleware\Mcp\EnsurePassportKeysConfiguredMiddleware::class,
        \App\Http\Middleware\Mcp\SyncMcpPassportScopesMiddleware::class,
    ],

    /*
    |--------------------------------------------------------------------------
    | Encryption Keys
    |--------------------------------------------------------------------------
    */
    'private_key' => $decodeKey(env('PASSPORT_PRIVATE_KEY')),

    'public_key' => $decodeKey(env('PASSPORT_PUBLIC_KEY')),

    /*
    |--------------------------------------------------------------------------
    | Passport Database Connection
    |--------------------------------------------------------------------------
    */
    'connection' => env('PASSPORT_CONNECTION'),

];
