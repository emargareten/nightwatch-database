<?php

return [

    /*
     * When disabled, Nightwatch goes back to sending its data to the regular agent.
     */
    'enabled' => env('NIGHTWATCH_DATABASE_ENABLED', true),

    /*
     * Where records wait on disk until they are imported. Must be a persistent,
     * local directory that is writable by your web, queue and scheduler processes.
     * Relative paths start from the root of your app. Never use a public directory.
     */
    'spool_path' => env('NIGHTWATCH_DATABASE_SPOOL_PATH') ?: storage_path('nightwatch-database'),

    /*
     * New records are dropped once the spool file reaches this size, so a
     * scheduler that stopped running can not fill up the disk. While imports
     * are failing there can be two files, so allow for twice this size.
     */
    'max_spool_megabytes' => env('NIGHTWATCH_DATABASE_MAX_SPOOL_MB') ?: 256,

    /*
     * The database connection to store the records in. The default is a dedicated
     * SQLite database at the path below, which the package sets up for you.
     */
    'connection' => env('NIGHTWATCH_DATABASE_CONNECTION') ?: 'nightwatch_database',

    'sqlite_path' => env('NIGHTWATCH_DATABASE_SQLITE_PATH') ?: storage_path('nightwatch-database/nightwatch.sqlite'),

    'table' => 'nightwatch_records',

    /*
     * How many days "nightwatch-database:prune" keeps each record type. Types that
     * are not listed use the default. Use null to keep records forever, or a
     * decimal such as 0.5 for 12 hours.
     */
    'retention_days' => [
        'default' => 7,
        'exception' => 30,
        'query' => 2,
        'cache-event' => 2,
    ],

];
