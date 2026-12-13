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

    /* Copies of remote-config.json kept before each save, in remote-config-backups/ on the server. */
    'backups_kept' => (int) env('PHASMO_BACKUPS_KEPT', 20),
];
