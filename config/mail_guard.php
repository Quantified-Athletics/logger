<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Production Site Folders
    |--------------------------------------------------------------------------
    |
    | Mail leaves Logger only when the app runs from one of these folders AND
    | under the `production` environment (#189, G1). Literal values on purpose:
    | no `.env` key can add a folder, so a wrong `.env` on a development
    | machine can never send real email. Compared with `realpath(base_path())`,
    | without a trailing slash, so a symlinked release folder must be listed by
    | its resolved path.
    |
    */

    'production_base_paths' => [
        '/home/forge/squirby.ai',
    ],

];
