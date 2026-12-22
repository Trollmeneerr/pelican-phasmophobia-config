<?php

return [
    /*
     * Which servers get the Phasmophobia Config page. A server matches when its egg id is listed, or its startup
     * command or egg name contains one of the words below (case-insensitive). Each value can also be a
     * comma-separated list in .env.
     */
    'detect' => [
        'egg_ids' => env('PHASMO_EGG_IDS', ''),
        'startup_contains' => env('PHASMO_STARTUP_CONTAINS', 'phasmoserver'),
        'egg_name_contains' => env('PHASMO_EGG_NAME_CONTAINS', 'phasmophobia'),
    ],

    /*
     * Keep a copy of the settings files (encrypted, on the panel), so the page opens while a server's machine is offline
     * and changes are sent once it is back. Set it in Admin > Plugins, or as PHASMO_OFFLINE_COPY in .env.
     */
    'offline_copy' => (bool) env('PHASMO_OFFLINE_COPY', false),

    /* Copies of remote-config.json kept before each save, in remote-config-backups/ on the server. */
    'backups_kept' => (int) env('PHASMO_BACKUPS_KEPT', 20),
];
