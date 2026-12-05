<?php

return [
    // Optional absolute CLI paths. Leave empty for automatic discovery.
    'php_binary' => env('UPDATE_PHP_BINARY'),
    'composer_binary' => env('UPDATE_COMPOSER_BINARY'),
    'mysqldump_binary' => env('UPDATE_MYSQLDUMP_BINARY'),
    'mysql_binary' => env('BACKUP_MYSQL_BINARY'),
    'pg_dump_binary' => env('UPDATE_PG_DUMP_BINARY'),
];
