<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Staff Domains
    |--------------------------------------------------------------------------
    |
    | The e-mail domains whose accounts are a gym's staff in Prism, each mapped
    | to the gym id it staffs (#150). An address matches on its lower-cased,
    | trimmed domain, exactly: no subdomains. Domains only: staff on any other
    | address get their role and gym as data.
    |
    */

    'staff_domains' => [
        'trainflagship.com' => 'flagship',
        'thecovefit.com' => 'the-cove',
    ],

];
