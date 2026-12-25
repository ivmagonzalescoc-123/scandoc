<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Prices
    |--------------------------------------------------------------------------
    |
    | The full prices. A year is 12 months. Staff make discounts in the app, and
    | the app gets the result. It shows its own copy of these (PlanPrice in
    | lib/models.dart) until it has been online once, so change both.
    |
    */

    'currency' => 'PHP',

    'price_cents' => [
        'monthly' => 12900,
        'yearly' => 154800,
    ],

    /*
    |--------------------------------------------------------------------------
    | First admin
    |--------------------------------------------------------------------------
    |
    | Read by "php artisan app:create-first-admin", which runs when the server
    | starts and only acts while there is no admin.
    |
    */

    'first_admin' => [
        'email' => env('ADMIN_EMAIL'),
        'password' => env('ADMIN_PASSWORD'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Terms and Privacy Policy
    |--------------------------------------------------------------------------
    |
    | The version people agree to. The text is in the app, in lib/terms.dart. When
    | it changes, change the version in both places: everyone is then asked again.
    |
    */

    'terms_version' => '2026-12-24',

    /*
    |--------------------------------------------------------------------------
    | Signatures of the real app
    |--------------------------------------------------------------------------
    |
    | SHA-256 of the certificate the APK is signed with. Someone who changes the
    | app has to sign it with another key, which staff then see as unusual. After
    | changing the signing key, add the new one and keep the old one until
    | everyone has updated. "apksigner verify --print-certs" shows it.
    |
    */

    'app_signatures' => [
        '11736cf86587eeb70bd76afe12182a86288d6ac0d0c127797f77decdc4b5a731', // Debug key of the developer's PC
    ],

];
