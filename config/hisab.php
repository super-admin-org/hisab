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

];
