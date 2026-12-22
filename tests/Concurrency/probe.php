<?php

declare(strict_types=1);

use App\Models\Association;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\InputStream;
use Symfony\Component\Process\Process;

function probeCheck(bool $condition, string $message): void
{
    if (! $condition) {
        throw new RuntimeException($message);
    }
}

function probeConnectionId(): int
{
    return (int) DB::selectOne(
        'SELECT CONNECTION_ID() AS id'
    )->id;
}

function probeCounter(int $id, bool $lock = false): int
{
    $query = DB::table('associations')
        ->where('id', $id);

    if ($lock) {
        $query->lockForUpdate();
    }

    $row = $query->first(['last_member_number']);

    probeCheck(
        $row !== null,
        'No existe la asociación ficticia.'
    );

    return (int) $row->last_member_number;
}

function probeWorker(int $id): void
{
    $connectionId = probeConnectionId();

    // Reducir la espera únicamente en este proceso.
    DB::statement(
        'SET SESSION innodb_lock_wait_timeout = 1'
    );

    DB::beginTransaction();

    $errorCode = null;
    $startedAt = microtime(true);

    try {
        probeCounter($id, lock: true);
    } catch (QueryException $e) {
        $errorCode = (int) ($e->errorInfo[1] ?? 0);

        if ($errorCode !== 1205) {
            throw $e;
        }
    } finally {
        if (DB::transactionLevel() > 0) {
            DB::rollBack();
        }
    }

    $elapsed = round(
        microtime(true) - $startedAt,
        3
    );

    probeCheck(
        $errorCode === 1205,
        'No se ha producido la espera de bloqueo prevista.'
    );

    DB::statement(
        'SET SESSION innodb_lock_wait_timeout = 10'
    );

    DB::beginTransaction();

    try {
        // Establecer una instantánea antes del cambio.
        $before = probeCounter($id);

        echo "PROBE_READY\n";
        fflush(STDOUT);

        // Esperar confirmación explícita del proceso A.
        $signal = fgets(STDIN);

        probeCheck(
            $signal !== false
                && trim($signal) === 'continue',
            'No se ha recibido la señal de continuación.'
        );

        $ordinary = probeCounter($id);

        $locked = probeCounter($id, lock: true);

        DB::commit();

        echo 'PROBE_RESULT '.json_encode([
            'connection_id' => $connectionId,
            'lock_error' => $errorCode,
            'lock_wait_seconds' => $elapsed,
            'initial_read' => $before,
            'ordinary_read' => $ordinary,
            'locking_read' => $locked,
        ], JSON_THROW_ON_ERROR).PHP_EOL;

        fflush(STDOUT);
    } finally {
        if (DB::transactionLevel() > 0) {
            DB::rollBack();
        }
    }
}

function probeMain(): void
{
    // Esta primera prueba requiere una base sin datos.
    foreach ([
        'associations',
        'members',
        'quotas',
        'events',
        'registrations',
        'transactions',
    ] as $table) {
        probeCheck(
            DB::table($table)->count() === 0,
            "La tabla {$table} no está vacía."
        );
    }

    $association = Association::factory()->create([
        'name' => 'AUDITORIA CONCURRENCIA',
        'last_member_number' => 224,
        'last_receipt_number' => 64,
        'receipt_number_mask' => '{Y:2}-{N:4}',
    ]);

    $id = (int) $association->id;

    $connectionId = probeConnectionId();

    echo "PRUEBA DE CONCURRENCIA MYSQL\n";
    echo "===========================\n";
    echo "Proceso A: conexión {$connectionId}\n";
    echo "Asociación ficticia: {$id}\n";

    $input = new InputStream();

    $process = new Process([
        PHP_BINARY,
        __FILE__,
        'worker',
        (string) $id,
    ]);

    $process->setInput($input);
    $process->setTimeout(30);

    try {
        DB::beginTransaction();

        probeCheck(
            probeCounter($id, lock: true) === 224,
            'Contador inicial incorrecto.'
        );

        echo "Proceso A: bloqueo adquirido.\n";

        $process->start();

        $deadline = microtime(true) + 20;

        while (
            ! str_contains(
                $process->getOutput(),
                "PROBE_READY\n"
            )
        ) {
            $process->checkTimeout();

            probeCheck(
                $process->isRunning(),
                'El proceso B terminó prematuramente: '.
                    $process->getErrorOutput()
            );

            probeCheck(
                microtime(true) < $deadline,
                'Tiempo de espera de sincronización agotado.'
            );

            usleep(20000);
        }

        echo "Proceso B: bloqueo comprobado.\n";

        DB::table('associations')
            ->where('id', $id)
            ->update([
                'last_member_number' => 225,
            ]);

        DB::commit();

        echo "Proceso A: contador 225 confirmado.\n";

        $input->write("continue\n");
        $input->close();

        $exitCode = $process->wait();

        probeCheck(
            $exitCode === 0,
            'Error en el proceso B: '.
                $process->getErrorOutput()
        );

        probeCheck(
            preg_match(
                '/^PROBE_RESULT (.+)$/m',
                $process->getOutput(),
                $matches
            ) === 1,
            'No se ha recibido el resultado del proceso B.'
        );

        $result = json_decode(
            $matches[1],
            true,
            512,
            JSON_THROW_ON_ERROR
        );

        echo PHP_EOL."RESULTADOS\n";

        foreach ($result as $key => $value) {
            echo $key.': '.$value.PHP_EOL;
        }

        probeCheck(
            $result['connection_id'] !== $connectionId,
            'Los procesos comparten conexión.'
        );

        probeCheck(
            $result['lock_error'] === 1205,
            'Error de bloqueo inesperado.'
        );

        probeCheck(
            $result['initial_read'] === 224,
            'Lectura inicial incorrecta.'
        );

        probeCheck(
            $result['ordinary_read'] === 224,
            'La instantánea no conserva el valor esperado.'
        );

        probeCheck(
            $result['locking_read'] === 225,
            'La lectura con bloqueo no recupera el valor actual.'
        );

        $association->refresh();

        probeCheck(
            (int) $association->last_member_number === 225
                && (int) $association->last_receipt_number === 64,
            'Contadores finales incorrectos.'
        );

        echo PHP_EOL."PASS: conexiones independientes.\n";
        echo "PASS: bloqueo real demostrado.\n";
        echo "PASS: instantánea REPEATABLE READ.\n";
        echo "PASS: lectura actual mediante bloqueo.\n";
        echo "PASS: contadores finales correctos.\n";
    } finally {
        if (DB::transactionLevel() > 0) {
            DB::rollBack();
        }

        if ($process->isRunning()) {
            $process->stop(1);
        }
    }

    // Eliminar exclusivamente el registro ficticio creado.
    DB::table('associations')
        ->where('id', $id)
        ->delete();

    probeCheck(
        DB::table('associations')->count() === 0,
        'No se ha completado la limpieza de la prueba.'
    );

    echo "PASS: limpieza de datos ficticios.\n";

    echo PHP_EOL."RESULTADO: 6/6 comprobaciones superadas.\n";
}

try {
    require __DIR__.'/bootstrap.php';

    $mode = $argv[1] ?? 'run';

    if ($mode === 'worker') {
        $id = filter_var(
            $argv[2] ?? null,
            FILTER_VALIDATE_INT
        );

        probeCheck(
            $id !== false && $id > 0,
            'Identificador de prueba incorrecto.'
        );

        probeWorker($id);
    } elseif ($mode === 'run') {
        probeMain();
    } else {
        throw new RuntimeException(
            'Modo de ejecución no permitido.'
        );
    }

    exit(0);
} catch (Throwable $e) {
    fwrite(
        STDERR,
        get_class($e).': '.$e->getMessage().PHP_EOL
    );

    exit(1);
}
