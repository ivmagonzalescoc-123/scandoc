<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Prices
    |--------------------------------------------------------------------------
    |
    | Recorded as revenue when someone buys Premium. Keep these in step with
    | the prices shown in the app until real in-app purchases report them.
    |
    */

    'currency' => 'USD',

    'price_cents' => [
        'monthly' => 499,
        'yearly' => 3999,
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

];
