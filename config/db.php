<?php
/** Product storage has no database-server credentials or fallback drivers. */
return [
    'default_frame' => 'medoo',
    'default' => 'sqlite',
    'driver' => [
        'sqlite' => [
            'database' => RC\Config::get('gateway', 'database_file'),
            'prefix' => '',
            'options' => [
                'option' => [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
                // SQLite starts every connection with its own automatic checkpoint hook.
                // Apply the policy even if this worker is waiting for schema initialization.
                'command' => [
                    'PRAGMA wal_autocheckpoint=0',
                    // Limit retained allocation after a safe SQLite WAL reset.
                    'PRAGMA journal_size_limit=16777216',
                ],
            ],
        ],
    ],
];
