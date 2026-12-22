<?php

declare(strict_types=1);

use App\Models\Association;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;

function numberingCheck(
    bool $condition,
    string $message
): void {
    if (! $condition) {
        throw new RuntimeException($message);
    }
}

function numberingConnectionId(): int
{
    return (int) DB::selectOne(
        'SELECT CONNECTION_ID() AS id'
    )->id;
}

function numberingCounters(int $id): array
{
    $row = DB::table('associations')
        ->where('id', $id)
        ->first([
            'last_member_number',
            'last_receipt_number',
        ]);

    numberingCheck(
        $row !== null,
        'No existe la asociación ficticia.'
    );

    return [
        'member' => (int) $row->last_member_number,
        'receipt' => (int) $row->last_receipt_number,
    ];
}

function numberingSync(string $number): ?string
{
    Association::syncLastMemberNumber($number);

    return null;
}

function numberingOperation(string $operation): ?string
{
    return match ($operation) {
        'member' => (string) Association::nextMemberNumber(),
        'receipt' => (string) Association::nextReceiptNumber(),
        'sync-high' => numberingSync('270'),
        'sync-old' => numberingSync('220'),
        default => throw new RuntimeException(
            'Operación no permitida.'
        ),
    };
}

function numberingWorker(
    int $id,
    string $operation
): void {
    numberingCheck(
        DB::table('associations')
            ->where('id', $id)
            ->where('name', 'AUDITORIA NUMERACION')
            ->exists(),
        'Asociación de pruebas incorrecta.'
    );

    DB::beginTransaction();

    try {
        // Crear deliberadamente una instantánea anterior.
        $snapshot = numberingCounters($id);

        echo 'READY '.numberingConnectionId().PHP_EOL;

        fflush(STDOUT);

        // Ejecutar el método real de ASOVEC.
        $result = numberingOperation($operation);

        DB::commit();

        echo 'RESULT '.json_encode([
            'result' => $result,
            'snapshot' => $snapshot,
            'connection_id' => numberingConnectionId(),
        ], JSON_THROW_ON_ERROR).PHP_EOL;

        fflush(STDOUT);
    } finally {
        if (DB::transactionLevel() > 0) {
            DB::rollBack();
        }
    }
}

function numberingWaitForWorker(Process $process): int
{
    $deadline = microtime(true) + 10;

    do {
        $process->checkTimeout();

        if (preg_match(
            '/^READY ([0-9]+)$/m',
            $process->getOutput(),
            $matches
        )) {
            return (int) $matches[1];
        }

        numberingCheck(
            $process->isRunning(),
            'El proceso B terminó prematuramente: '.
                $process->getErrorOutput()
        );

        usleep(20000);
    } while (microtime(true) < $deadline);

    throw new RuntimeException(
        'El proceso B no ha iniciado su operación.'
    );
}

function numberingWaitForLock(
    Process $process,
    int $connectionId
): void {
    $deadline = microtime(true) + 5;

    $observations = 0;

    do {
        $process->checkTimeout();

        numberingCheck(
            $process->isRunning(),
            'El proceso B terminó antes de liberar el bloqueo: '.
                $process->getErrorOutput()
        );

        $rows = DB::connection()
            ->getPdo()
            ->query('SHOW FULL PROCESSLIST')
            ->fetchAll(PDO::FETCH_ASSOC);

        $found = false;

        foreach ($rows as $row) {
            $row = array_change_key_case($row);

            if ((int) $row['id'] !== $connectionId) {
                continue;
            }

            $sql = (string) ($row['info'] ?? '');

            if (
                stripos($sql, 'associations') !== false
                && preg_match('/\bfor\s+update\b/i', $sql)
            ) {
                $found = true;
            }
        }

        $observations = $found
            ? $observations + 1
            : 0;

        if ($observations >= 2) {
            echo "Proceso B: consulta FOR UPDATE observada.\n";

            return;
        }

        usleep(100000);
    } while (microtime(true) < $deadline);

    throw new RuntimeException(
        'No se ha podido demostrar el solapamiento de las operaciones.'
    );
}

function numberingPair(
    int $id,
    string $label,
    string $firstOperation,
    string $secondOperation,
    ?string $expectedFirst,
    ?string $expectedSecond,
    array $expectedCounters
): void {
    echo PHP_EOL.$label.PHP_EOL;
    echo str_repeat('-', 50).PHP_EOL;

    $before = numberingCounters($id);

    $connectionId = numberingConnectionId();

    $process = new Process([
        PHP_BINARY,
        __FILE__,
        'worker',
        (string) $id,
        $secondOperation,
    ]);

    $process->setTimeout(30);

    try {
        DB::beginTransaction();

        $first = numberingOperation($firstOperation);

        numberingCheck(
            $first === $expectedFirst,
            'Resultado incorrecto del proceso A.'
        );

        echo "Proceso A: conexión {$connectionId}\n";
        echo "Proceso A: operación realizada sin confirmar.\n";

        $process->start();

        $workerId = numberingWaitForWorker($process);

        numberingCheck(
            $workerId !== $connectionId,
            'Los procesos comparten conexión.'
        );

        echo "Proceso B: conexión {$workerId}\n";

        numberingWaitForLock(
            $process,
            $workerId
        );

        // Liberar el bloqueo únicamente después
        // de observar la consulta del proceso B.
        DB::commit();

        echo "Proceso A: transacción confirmada.\n";

        numberingCheck(
            $process->wait() === 0,
            'Error en el proceso B: '.
                $process->getErrorOutput()
        );

        numberingCheck(
            preg_match(
                '/^RESULT (.+)$/m',
                $process->getOutput(),
                $matches
            ) === 1,
            'Resultado del proceso B no recibido.'
        );

        $result = json_decode(
            $matches[1],
            true,
            512,
            JSON_THROW_ON_ERROR
        );

        numberingCheck(
            $result['connection_id'] === $workerId,
            'El proceso B ha cambiado de conexión.'
        );

        numberingCheck(
            $result['snapshot'] === $before,
            'La instantánea inicial no es la esperada.'
        );

        numberingCheck(
            $result['result'] === $expectedSecond,
            'Resultado incorrecto del proceso B.'
        );

        $after = numberingCounters($id);

        numberingCheck(
            $after === $expectedCounters,
            'Los contadores finales son incorrectos.'
        );

        echo 'Resultado A: '.
            ($first ?? 'Sincronización').
            PHP_EOL;

        echo 'Resultado B: '.
            ($result['result'] ?? 'Sincronización').
            PHP_EOL;

        echo 'Contador socios: '.
            $after['member'].PHP_EOL;

        echo 'Contador recibos: '.
            $after['receipt'].PHP_EOL;

        echo "PASS: operaciones simultáneas correctas.\n";
    } finally {
        if (DB::transactionLevel() > 0) {
            DB::rollBack();
        }

        if ($process->isRunning()) {
            $process->stop(1);
        }
    }
}

function numberingMain(): void
{
    foreach ([
        'associations',
        'members',
        'quotas',
        'events',
        'registrations',
        'transactions',
    ] as $table) {
        numberingCheck(
            DB::table($table)->count() === 0,
            "La tabla {$table} no está vacía."
        );
    }

    $association = Association::factory()->create([
        'name' => 'AUDITORIA NUMERACION',
        'last_member_number' => 224,
        'last_receipt_number' => 64,
        'receipt_number_mask' => '{Y:2}-{N:4}',
    ]);

    $id = (int) $association->id;

    $year = now()->format('y');

    echo "NUMERACION CONCURRENTE MYSQL\n";
    echo "============================\n";

    numberingPair(
        $id,
        '1. Numeración simultánea de socios',
        'member',
        'member',
        '225',
        '226',
        ['member' => 226, 'receipt' => 64]
    );

    numberingPair(
        $id,
        '2. Numeración simultánea de recibos',
        'receipt',
        'receipt',
        $year.'-0065',
        $year.'-0066',
        ['member' => 226, 'receipt' => 66]
    );

    numberingPair(
        $id,
        '3. Sincronización y generación de socio',
        'sync-high',
        'member',
        null,
        '271',
        ['member' => 271, 'receipt' => 66]
    );

    numberingPair(
        $id,
        '4. Generación y sincronización antigua',
        'member',
        'sync-old',
        '272',
        null,
        ['member' => 272, 'receipt' => 66]
    );

    // Limpiar exclusivamente la asociación ficticia.
    DB::table('associations')
        ->where('id', $id)
        ->where('name', 'AUDITORIA NUMERACION')
        ->delete();

    foreach ([
        'associations',
        'members',
        'quotas',
        'events',
        'registrations',
        'transactions',
    ] as $table) {
        numberingCheck(
            DB::table($table)->count() === 0,
            "Limpieza incorrecta de {$table}."
        );
    }

    echo PHP_EOL."PASS: limpieza de datos ficticios.\n";
    echo "RESULTADO: 4/4 pruebas de numeración superadas.\n";
}

try {
    require __DIR__.'/bootstrap.php';

    $mode = $argv[1] ?? 'run';

    if ($mode === 'worker') {
        $id = filter_var(
            $argv[2] ?? null,
            FILTER_VALIDATE_INT
        );

        numberingCheck(
            $id !== false && $id > 0,
            'Identificador incorrecto.'
        );

        numberingWorker(
            $id,
            $argv[3] ?? ''
        );
    } elseif ($mode === 'run') {
        numberingMain();
    } else {
        throw new RuntimeException(
            'Modo no permitido.'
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
