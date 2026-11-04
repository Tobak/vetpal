<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Application Name
    |--------------------------------------------------------------------------
    |
    | This value is the name of your application, which will be used when the
    | framework needs to place the application's name in a notification or
    | other UI elements where an application name needs to be displayed.
    |
    */

    'name' => env('APP_NAME', 'Laravel'),

    /*
    |--------------------------------------------------------------------------
    | Application Environment
    |--------------------------------------------------------------------------
    |
    | This value determines the "environment" your application is currently
    | running in. This may determine how you prefer to configure various
    | services the application utilizes. Set this in your ".env" file.
    |
    */

    'env' => env('APP_ENV', 'production'),

    /*
    |--------------------------------------------------------------------------
    | Application Debug Mode
    |--------------------------------------------------------------------------
    |
    | When your application is in debug mode, detailed error messages with
    | stack traces will be shown on every error that occurs within your
    | application. If disabled, a simple generic error page is shown.
    |
    */

    'debug' => (bool) env('APP_DEBUG', false),

    /*
    |--------------------------------------------------------------------------
    | Application URL
    |--------------------------------------------------------------------------
    |
    | This URL is used by the console to properly generate URLs when using
    | the Artisan command line tool. You should set this to the root of
    | the application so that it's available within Artisan commands.
    |
    */

    'url' => env('APP_URL', 'http://localhost'),

    /*
    |--------------------------------------------------------------------------
    | Angular App Base Path
    |--------------------------------------------------------------------------
    |
    | Where the Angular app is served, matching its <base href>: "/vetpal/"
    | under XAMPP, "/" at vetpal.net (set APP_BASE=/ there).
    | A guest who opens an app URL directly is sent here to log in.
    |
    */

    'base' => env('APP_BASE', '/vetpal/'),

    /*
    |--------------------------------------------------------------------------
    | The Owners' Portal
    |--------------------------------------------------------------------------
    |
    | Where the animals' owners read their own pets, for the links they are
    | emailed (App\Support\AppUrl::portal): "https://portal.vetpal.net", the
    | portal's own name, which serves the portal at its root (the clinics' name
    | serves it below /portal, and that address is as good: either opens).
    | It is the one address that cannot be read off the request — the owner is
    | written to by whichever clinic saved their row, and one working on the
    | developer's XAMPP would otherwise send them a localhost link.
    | Left empty, it is the "portal" page below the app's own base.
    |
    */

    'portal_url' => env('PORTAL_URL', ''),

    /*
    |--------------------------------------------------------------------------
    | Application Timezone
    |--------------------------------------------------------------------------
    |
    | Here you may specify the default timezone for your application, which
    | will be used by the PHP date and date-time functions. The timezone
    | is set to "UTC" by default as it is suitable for most use cases.
    |
    */

    // The clinic's local time: appointment times are stored as local clock times, and
    // "today" (dashboard, calendar) must be the clinic's day, not UTC's.
    // The first login, created by the database seeder (DatabaseSeeder).
    'admin_email' => env('ADMIN_EMAIL', 'admin@vetpal.local'),
    'admin_password' => env('ADMIN_PASSWORD'),

    'timezone' => env('APP_TIMEZONE', 'Europe/Athens'),

    /*
    |--------------------------------------------------------------------------
    | Application Locale Configuration
    |--------------------------------------------------------------------------
    |
    | The application locale determines the default locale that will be used
    | by Laravel's translation / localization methods. This option can be
    | set to any locale for which you plan to have translation strings.
    |
    */

    'locale' => env('APP_LOCALE', 'en'),

    'fallback_locale' => env('APP_FALLBACK_LOCALE', 'en'),

    'faker_locale' => env('APP_FAKER_LOCALE', 'en_US'),

    /*
    |--------------------------------------------------------------------------
    | Encryption Key
    |--------------------------------------------------------------------------
    |
    | This key is utilized by Laravel's encryption services and should be set
    | to a random, 32 character string to ensure that all encrypted values
    | are secure. You should do this prior to deploying the application.
    |
    */

    'cipher' => 'AES-256-CBC',

    'key' => env('APP_KEY'),

    'previous_keys' => [
        ...array_filter(
            explode(',', env('APP_PREVIOUS_KEYS', ''))
        ),
    ],

    /*
    |--------------------------------------------------------------------------
    | Maintenance Mode Driver
    |--------------------------------------------------------------------------
    |
    | These configuration options determine the driver used to determine and
    | manage Laravel's "maintenance mode" status. The "cache" driver will
    | allow maintenance mode to be controlled across multiple machines.
    |
    | Supported drivers: "file", "cache"
    |
    */

    'maintenance' => [
        'driver' => env('APP_MAINTENANCE_DRIVER', 'file'),
        'store' => env('APP_MAINTENANCE_STORE', 'database'),
    ],

];
