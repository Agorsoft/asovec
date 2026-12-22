<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

$mode = $argv[1] ?? 'check';

if (! in_array($mode, ['check', 'migrate'], true)) {
    fwrite(STDERR, "Modo no permitido.\n");

    exit(1);
}

try {
    require __DIR__.'/bootstrap.php';

    $identity = DB::selectOne("
        SELECT
            DATABASE() AS db_name,
            CURRENT_USER() AS account_name,
            CONNECTION_ID() AS connection_id,
            VERSION() AS mysql_version,
            @@session.transaction_isolation AS isolation_level,
            @@session.innodb_lock_wait_timeout AS lock_timeout
    ");

    echo "ENTORNO DE CONCURRENCIA\n";
    echo "======================\n";

    foreach ((array) $identity as $key => $value) {
        echo $key.': '.$value.PHP_EOL;
    }

    $tableCount = (int) DB::selectOne("
        SELECT COUNT(*) AS total
        FROM information_schema.TABLES
        WHERE TABLE_SCHEMA = DATABASE()
    ")->total;

    echo PHP_EOL;
    echo 'Tablas existentes: '.$tableCount.PHP_EOL;

    if ($mode === 'check') {
        echo "Conexión segura verificada.\n";

        exit(0);
    }

    // Solo se permite migrar una base completamente vacía.
    if ($tableCount !== 0) {
        throw new RuntimeException(
            'Migración bloqueada: la base de pruebas no está vacía.'
        );
    }

    echo PHP_EOL."Ejecutando migraciones...\n\n";

    $exitCode = Artisan::call('migrate', [
        '--no-interaction' => true,
    ]);

    echo Artisan::output();

    if ($exitCode !== 0) {
        throw new RuntimeException(
            'Las migraciones no han finalizado correctamente.'
        );
    }

    echo PHP_EOL."MIGRACIONES APLICADAS\n";

    echo DB::table('migrations')->count().PHP_EOL;

    echo PHP_EOL."RECUENTOS INICIALES\n";

    foreach ([
        'associations',
        'members',
        'quotas',
        'events',
        'registrations',
        'transactions',
    ] as $table) {
        echo $table.': '.
            DB::table($table)->count().
            PHP_EOL;
    }

    echo PHP_EOL."Preparación completada.\n";

    exit(0);
} catch (Throwable $e) {
    fwrite(
        STDERR,
        get_class($e).': '.$e->getMessage().PHP_EOL
    );

    exit(1);
}
