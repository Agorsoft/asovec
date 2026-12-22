<?php

declare(strict_types=1);

use App\Enums\EventStatus;
use App\Enums\EventType;
use App\Enums\MemberType;
use App\Enums\RegistrationStatus;
use App\Enums\RegistrationType;
use App\Models\Association;
use App\Models\Event;
use App\Models\Member;
use App\Models\Registration;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;

function eventAuditCheck(
    bool $condition,
    string $message
): void {
    if (! $condition) {
        throw new RuntimeException($message);
    }
}

function eventAuditConnectionId(): int
{
    return (int) DB::selectOne(
        'SELECT CONNECTION_ID() AS id'
    )->id;
}

function eventAuditCreateEvent(?string $code = null): Event
{
    return Event::factory()->create([
        'event_code' => $code,
        'name' => 'AUDITORIA NUMERACION EVENTOS',
        'event_type' => EventType::Evento,
        'status' => EventStatus::Abierto,
        'start_date' => now()->addWeek(),
        'end_date' => now()->addWeek()->addHours(2),
        'registration_deadline' => now()->addDays(3),
        'base_price' => 25,
        'member_discount' => 0,
        'companion_discount' => 0,
        'companion_surcharge' => 0,
        'non_member_surcharge' => 0,
        'last_registration_sequence' => 0,
    ]);
}

function eventAuditRegister(
    int $eventId,
    int $memberId
): string {
    return (string) Registration::create([
        'event_id' => $eventId,
        'member_id' => $memberId,
        'registration_type' => RegistrationType::NoSocio,
        'status' => RegistrationStatus::Pendiente,
    ])->registration_number;
}

function eventAuditOperation(
    string $operation,
    int $eventId,
    int $memberId
): string {
    return match ($operation) {
        'registration' => eventAuditRegister(
            $eventId,
            $memberId
        ),
        'event' => (string) eventAuditCreateEvent()->event_code,
        default => throw new RuntimeException(
            'Operación no permitida.'
        ),
    };
}

function eventAuditSnapshot(): array
{
    return [
        'events' => DB::table('events')->count(),
        'registrations' => DB::table('registrations')->count(),
    ];
}

function eventAuditWorker(
    string $operation,
    int $eventId,
    int $memberId
): void {
    DB::beginTransaction();

    try {
        $snapshot = eventAuditSnapshot();

        $connectionId = eventAuditConnectionId();

        echo 'READY '.$connectionId.PHP_EOL;
        fflush(STDOUT);

        $number = null;
        $mysqlError = null;
        $errorMessage = null;

        try {
            $number = eventAuditOperation(
                $operation,
                $eventId,
                $memberId
            );

            DB::commit();
        } catch (QueryException $e) {
            $mysqlError = (int) ($e->errorInfo[1] ?? 0);

            $errorMessage = $e->getMessage();

            if (DB::transactionLevel() > 0) {
                DB::rollBack();
            }
        }

        echo 'RESULT '.json_encode([
            'connection_id' => $connectionId,
            'snapshot' => $snapshot,
            'number' => $number,
            'mysql_error' => $mysqlError,
            'error_message' => $errorMessage,
        ], JSON_THROW_ON_ERROR).PHP_EOL;

        fflush(STDOUT);
    } finally {
        if (DB::transactionLevel() > 0) {
            DB::rollBack();
        }
    }
}

function eventAuditWaitForWorker(Process $process): int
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

        eventAuditCheck(
            $process->isRunning(),
            'Proceso B terminado prematuramente: '.
                $process->getErrorOutput()
        );

        usleep(20000);
    } while (microtime(true) < $deadline);

    throw new RuntimeException(
        'No se ha recibido la señal READY.'
    );
}

function eventAuditWaitForLock(
    Process $process,
    int $connectionId
): void {
    $deadline = microtime(true) + 5;

    $observations = 0;

    do {
        $process->checkTimeout();

        eventAuditCheck(
            $process->isRunning(),
            'Proceso B terminado antes de liberar el bloqueo.'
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
                preg_match(
                    '/\b(events|associations|event_code_locks)\b/i',
                    $sql
                )
                && preg_match(
                    '/\bfor\s+update\b|\binsert\s+into\b/i',
                    $sql
                )
            ) {
                $found = true;
            }
        }

        $observations = $found
            ? $observations + 1
            : 0;

        if ($observations >= 2) {
            echo "Proceso B: consulta concurrente observada.\n";

            return;
        }

        usleep(100000);
    } while (microtime(true) < $deadline);

    throw new RuntimeException(
        'No se ha demostrado el solapamiento.'
    );
}

function eventAuditPair(
    string $operation,
    int $eventId = 0,
    int $firstMemberId = 0,
    int $secondMemberId = 0
): array {
    $before = eventAuditSnapshot();

    $connectionId = eventAuditConnectionId();

    $process = new Process([
        PHP_BINARY,
        __FILE__,
        'worker',
        $operation,
        (string) $eventId,
        (string) $secondMemberId,
    ]);

    $process->setTimeout(30);

    try {
        DB::beginTransaction();

        $first = eventAuditOperation(
            $operation,
            $eventId,
            $firstMemberId
        );

        echo "Proceso A: conexión {$connectionId}\n";
        echo "Proceso A: {$first} sin confirmar.\n";

        $process->start();

        $workerId = eventAuditWaitForWorker($process);

        eventAuditCheck(
            $workerId !== $connectionId,
            'Los procesos comparten conexión.'
        );

        echo "Proceso B: conexión {$workerId}\n";

        eventAuditWaitForLock(
            $process,
            $workerId
        );

        DB::commit();

        echo "Proceso A: transacción confirmada.\n";

        eventAuditCheck(
            $process->wait() === 0,
            'Error del proceso B: '.
                $process->getErrorOutput()
        );

        eventAuditCheck(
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

        eventAuditCheck(
            $result['connection_id'] === $workerId,
            'El proceso B ha cambiado de conexión.'
        );

        eventAuditCheck(
            $result['snapshot'] === $before,
            'Instantánea inicial incorrecta.'
        );

        echo 'Resultado A: '.$first.PHP_EOL;

        echo 'Resultado B: '.
            ($result['number'] ?? 'Error MySQL').
            PHP_EOL;

        if ($result['mysql_error'] !== null) {
            echo 'Código MySQL: '.
                $result['mysql_error'].PHP_EOL;

            echo $result['error_message'].PHP_EOL;
        }

        return [
            'first' => $first,
            'second' => $result['number'],
            'error' => $result['mysql_error'],
            'message' => $result['error_message'],
        ];
    } finally {
        if (DB::transactionLevel() > 0) {
            DB::rollBack();
        }

        if ($process->isRunning()) {
            $process->stop(1);
        }
    }
}

function eventAuditMain(): int
{
    $tables = [
        'associations',
        'members',
        'quotas',
        'events',
        'registrations',
        'transactions',
    ];

    foreach ($tables as $table) {
        eventAuditCheck(
            DB::table($table)->count() === 0,
            "La tabla {$table} no está vacía."
        );
    }

    $association = Association::factory()->create([
        'name' => 'AUDITORIA NUMERACION EVENTOS',
        'last_member_number' => 224,
        'last_receipt_number' => 64,
        'receipt_number_mask' => '{Y:2}-{N:4}',
    ]);

    $year = now()->addWeek()->format('y');

    $event = eventAuditCreateEvent(
        "EVT-{$year}-0001"
    );

    $firstMember = Member::create([
        'first_name' => 'PERSONA',
        'last_name' => 'PRUEBA UNO',
        'member_type' => MemberType::NoSocio,
    ]);

    $secondMember = Member::create([
        'first_name' => 'PERSONA',
        'last_name' => 'PRUEBA DOS',
        'member_type' => MemberType::NoSocio,
    ]);

    echo "NUMERACION CONCURRENTE DE EVENTOS\n";
    echo "================================\n";

    echo PHP_EOL."1. Inscripciones simultáneas\n";
    echo str_repeat('-', 50).PHP_EOL;

    $registrations = eventAuditPair(
        'registration',
        (int) $event->id,
        (int) $firstMember->id,
        (int) $secondMember->id
    );

    eventAuditCheck(
        $registrations['error'] === null
            && $registrations['first'] ===
                $event->event_code.'-0001'
            && $registrations['second'] ===
                $event->event_code.'-0002',
        'Numeración de inscripciones incorrecta.'
    );

    eventAuditCheck(
        $event->refresh()->last_registration_sequence === 2,
        'Contador del evento incorrecto.'
    );

    eventAuditCheck(
        $event->registrations()->count() === 2,
        'Número de inscripciones incorrecto.'
    );

    eventAuditCheck(
        $event->registrations()
            ->where('status', RegistrationStatus::Pendiente->value)
            ->count() === 2,
        'Estado de las inscripciones incorrecto.'
    );

    echo "PASS: numeración simultánea de inscripciones.\n";

    echo PHP_EOL."2. Creación simultánea de eventos\n";
    echo str_repeat('-', 50).PHP_EOL;

    $events = eventAuditPair('event');

    eventAuditCheck(
        $events['first'] === "EVT-{$year}-0002",
        'Código inicial de evento incorrecto.'
    );

    $collision = false;

    if ($events['error'] === 1062) {
        eventAuditCheck(
            str_contains(
                (string) $events['message'],
                'events_event_code_unique'
            ),
            'La duplicidad no corresponde al código de evento.'
        );

        eventAuditCheck(
            Event::query()->count() === 2,
            'Recuento de eventos incorrecto tras la colisión.'
        );

        $collision = true;

        echo "DEFECTO REPRODUCIDO: colisión de código de evento.\n";
    } else {
        eventAuditCheck(
            $events['error'] === null
                && $events['second'] === "EVT-{$year}-0003"
                && Event::query()->count() === 3,
            'Resultado inesperado al crear eventos.'
        );

        echo "PASS: numeración simultánea de eventos.\n";
    }

    $association->refresh();

    eventAuditCheck(
        (int) $association->last_member_number === 224
            && (int) $association->last_receipt_number === 64,
        'Se han alterado los contadores generales.'
    );

    eventAuditCheck(
        DB::table('transactions')->count() === 0
            && DB::table('quotas')->count() === 0,
        'Se han generado movimientos inesperados.'
    );

    echo "PASS: contadores generales intactos.\n";
    echo "PASS: sin movimientos económicos inesperados.\n";

    // Limpiar exclusivamente los registros ficticios
    // de esta ejecución, en la base aislada.
    DB::transaction(function () use (
        $association,
        $event,
        $firstMember,
        $secondMember,
        $year
    ): void {
        DB::table('registrations')
            ->where('event_id', $event->id)
            ->whereIn('member_id', [
                $firstMember->id,
                $secondMember->id,
            ])
            ->delete();

        DB::table('events')
            ->whereIn('event_code', [
                "EVT-{$year}-0001",
                "EVT-{$year}-0002",
                "EVT-{$year}-0003",
            ])
            ->where('name', 'AUDITORIA NUMERACION EVENTOS')
            ->delete();

        DB::table('members')
            ->whereIn('id', [
                $firstMember->id,
                $secondMember->id,
            ])
            ->delete();

        DB::table('associations')
            ->where('id', $association->id)
            ->delete();
    });

    foreach ($tables as $table) {
        eventAuditCheck(
            DB::table($table)->count() === 0,
            "Limpieza incorrecta de {$table}."
        );
    }

    echo "PASS: limpieza de datos ficticios.\n";

    if ($collision) {
        echo PHP_EOL;
        echo "RESULTADO: 1/2 pruebas superadas.\n";
        echo "Defecto de numeración de eventos reproducido.\n";

        return 2;
    }

    echo PHP_EOL."RESULTADO: 2/2 pruebas superadas.\n";

    return 0;
}

try {
    require __DIR__.'/bootstrap.php';

    $mode = $argv[1] ?? 'run';

    if ($mode === 'worker') {
        eventAuditWorker(
            $argv[2] ?? '',
            (int) ($argv[3] ?? 0),
            (int) ($argv[4] ?? 0)
        );

        exit(0);
    }

    eventAuditCheck(
        $mode === 'run',
        'Modo no permitido.'
    );

    exit(eventAuditMain());
} catch (Throwable $e) {
    fwrite(
        STDERR,
        get_class($e).': '.$e->getMessage().PHP_EOL
    );

    exit(1);
}
