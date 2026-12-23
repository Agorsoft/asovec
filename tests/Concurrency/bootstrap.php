<?php

declare(strict_types=1);

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use Illuminate\Support\Facades\DB;

ini_set('zend.exception_ignore_args', '1');

$root = dirname(__DIR__, 2);

$password = getenv('ASOVEC_CONCURRENCY_PASSWORD');

if ($password === false || $password === '') {
    throw new RuntimeException(
        'Falta la contraseña del usuario de concurrencia.'
    );
}

if (is_file($root.'/bootstrap/cache/config.php')) {
    throw new RuntimeException(
        'Configuración cacheada. Ejecuta php artisan config:clear.'
    );
}

$environment = [
    'APP_ENV' => 'testing',
    'APP_DEBUG' => 'false',
    'APP_INSTALLED' => 'true',
    'APP_KEY' => 'base64:'.base64_encode(random_bytes(32)),
    'APP_CONFIG_CACHE' => __DIR__.'/config-cache.php',

    'DB_CONNECTION' => 'mysql',
    'DB_HOST' => '127.0.0.1',
    'DB_PORT' => '3306',
    'DB_DATABASE' => 'asovec4_concurrency_test',
    'DB_USERNAME' => 'asovec_concurrency',
    'DB_PASSWORD' => $password,
    'DB_URL' => '',
    'DB_SOCKET' => '',
    'DB_CHARSET' => 'utf8mb4',
    'DB_COLLATION' => 'utf8mb4_unicode_ci',
    'MYSQL_ATTR_SSL_CA' => '',

    'APP_MAINTENANCE_DRIVER' => 'file',
    'BCRYPT_ROUNDS' => '4',
    'CACHE_STORE' => 'array',
    'SESSION_DRIVER' => 'array',
    'QUEUE_CONNECTION' => 'sync',
    'MAIL_MAILER' => 'array',
    'BROADCAST_CONNECTION' => 'null',
    'LOG_CHANNEL' => 'stderr',

    'PULSE_ENABLED' => 'false',
    'TELESCOPE_ENABLED' => 'false',
    'NIGHTWATCH_ENABLED' => 'false',
];

foreach ($environment as $key => $value) {
    putenv($key.'='.$value);

    $_ENV[$key] = $value;
    $_SERVER[$key] = $value;
}

require_once $root.'/vendor/autoload.php';

$app = require $root.'/bootstrap/app.php';

// Impedir la carga del .env habitual de ASOVEC.
$app->useEnvironmentPath(__DIR__);
$app->loadEnvironmentFrom('.env.concurrency-isolated');

foreach ([
    '.env.concurrency-isolated',
    '.env.concurrency-isolated.testing',
    'config-cache.php',
] as $file) {
    if (file_exists(__DIR__.'/'.$file)) {
        throw new RuntimeException(
            'Archivo de configuración inesperado: '.$file
        );
    }
}

// Validar la configuración antes de iniciar los proveedores.
$app->afterBootstrapping(
    LoadConfiguration::class,
    function ($app): void {
        $config = $app->make('config');

        $mysql = $config->get(
            'database.connections.mysql'
        );

        if (
            ! $app->environment('testing')
            || $config->get('database.default') !== 'mysql'
            || ($mysql['driver'] ?? null) !== 'mysql'
            || ($mysql['database'] ?? null) !== 'asovec4_concurrency_test'
            || ($mysql['username'] ?? null) !== 'asovec_concurrency'
            || ($mysql['host'] ?? null) !== '127.0.0.1'
            || (string) ($mysql['port'] ?? '') !== '3306'
            || ! empty($mysql['url'])
            || ! empty($mysql['unix_socket'])
        ) {
            throw new RuntimeException(
                'Configuración de concurrencia insegura.'
            );
        }

        // Impedir el uso accidental de otras conexiones.
        $config->set('database.connections', [
            'mysql' => $mysql,
        ]);
    }
);

$app->make(Kernel::class)->bootstrap();

// Comprobar la conexión real, no solo su configuración.
$identity = DB::selectOne('
    SELECT
        DATABASE() AS db_name,
        CURRENT_USER() AS account_name,
        CURRENT_ROLE() AS active_roles,
        CONNECTION_ID() AS connection_id,
        VERSION() AS mysql_version,
        @@session.transaction_isolation AS isolation_level
');

if (
    $identity->db_name !== 'asovec4_concurrency_test'
    || $identity->account_name !== 'asovec_concurrency@127.0.0.1'
    || $identity->active_roles !== 'NONE'
    || $identity->isolation_level !== 'REPEATABLE-READ'
) {
    throw new RuntimeException(
        'La conexión real no cumple las condiciones de seguridad.'
    );
}

$visibleDatabases = array_map(
    static fn ($row): string => (string) array_values((array) $row)[0],
    DB::select('SHOW DATABASES')
);

$allowedDatabases = [
    'asovec4_concurrency_test',
    'information_schema',
    'performance_schema',
];

if (array_diff($visibleDatabases, $allowedDatabases)) {
    throw new RuntimeException(
        'El usuario de pruebas tiene acceso a bases inesperadas.'
    );
}

// Evitar esperas excesivas en las pruebas simultáneas.
// Solo afecta a esta conexión.
DB::statement(
    'SET SESSION innodb_lock_wait_timeout = 10'
);

return $app;
