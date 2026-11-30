<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Exercise Library Editors
    |--------------------------------------------------------------------------
    |
    | The e-mail addresses whose accounts may change the standard exercise
    | library through POST /api/sync/library/ops, read from the comma-separated
    | EXERCISE_LIBRARY_EDITORS variable and compared without case. An empty
    | list means nobody may.
    |
    */

    'editors' => array_values(array_filter(array_map(
        fn (string $address): string => strtolower(trim($address)),
        explode(',', (string) env('EXERCISE_LIBRARY_EDITORS', '')),
    ))),

];
