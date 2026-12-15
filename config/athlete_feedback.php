<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Athlete Comment UUID Namespace
    |--------------------------------------------------------------------------
    |
    | An athlete's feedback with text on a Prism workout is kept as one Prism
    | comment (#181). Its uuid is a UUID v5 of
    | "athlete-feedback:{device_id}:{date}:{track}" under this namespace, so the
    | same feedback always maps to the same comment. Fixed: changing it would
    | give every athlete comment a second copy.
    |
    */

    'comment_uuid_namespace' => '0e3b37c0-59e5-4722-bb34-85cfa7c5b236',

];
