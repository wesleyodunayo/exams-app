<?php

return [

    /*
    | Encrypts every backup. Without it, a backup cannot be opened, so keep a copy somewhere safe
    | away from the server (a password manager, or written down and locked away). At least 12 characters.
    */
    'password' => env('BACKUP_PASSWORD'),

    /*
    | Lets the nightly GitHub Actions job fetch a backup. Leave empty to switch that off;
    | the super admin can still download one from System settings.
    */
    'token' => env('BACKUP_TOKEN'),

];
