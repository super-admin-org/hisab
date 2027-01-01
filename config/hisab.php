<?php

return [

    // The database connection that holds the books. Null uses the default connection.
    'connection' => env('HISAB_DB_CONNECTION'),

    // The company the screens work in. Null uses the only company there is. For several companies, choose one per
    // request with CurrentCompany::resolveUsing().
    'company_id' => env('HISAB_COMPANY_ID'),

    // Show the screens inside super-admin when it is installed.
    'super_admin' => env('HISAB_SUPER_ADMIN', true),

    // The screens without super-admin. They are off until you turn them on, and then answer only users who pass
    // the "hisab" gate: define it with Gate::define('hisab', ...).
    'web' => [
        'enabled' => env('HISAB_WEB', false),
        'prefix' => '',
        'middleware' => ['web', 'auth', 'can:hisab'],
        // The user attribute written to vouchers and the audit log. It must be unique and never change.
        'actor' => 'id',
    ],

    // Pages that anyone may open with their secret address: the monthly statements you publish, and the check of a
    // receipt. They are off until you turn them on.
    'public' => [
        'enabled' => env('HISAB_PUBLIC', false),
        'middleware' => ['web', 'throttle:60,1'],
    ],

    // Where the files attached to entries are kept. Use a disk that the web server does not serve.
    'files' => [
        'disk' => env('HISAB_FILES_DISK', 'local'),
        // Largest file in kilobytes. PHP's own upload limits apply too.
        'max_kb' => 5120,
    ],

];
