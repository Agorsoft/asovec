<?php

declare(strict_types=1);

use App\Enums\EventStatus;
use App\Enums\EventType;
use App\Enums\MemberStatus;
use App\Enums\MemberType;
use App\Enums\RegistrationStatus;
use App\Enums\RegistrationType;
use App\Models\Association;
use App\Models\Event;
use App\Models\Member;
use App\Models\Registration;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\Process\Process;

function check(bool $ok, string $message): void
{
    if (! $ok) {
        throw new RuntimeException($message);
    }
}

function connectionId(): int
{
    return (int) DB::selectOne('SELECT CONNECTION_ID() AS id')->id;
}

function assertFixture(): void
{
    check(Association::query()->count() === 1
        && Association::query()->where('name', 'AUDITORIA INSCRIPCIONES')->exists(),
        'Asociación ficticia incorrecta.');
}

function newEvent(): Event
{
    return Event::factory()->create([
        'event_code' => null,
        'name' => 'AUDITORIA INSCRIPCIONES',
        'event_type' => EventType::Evento,
        'status' => EventStatus::Abierto,
        'start_date' => now()->addWeek(),
        'end_date' => now()->addWeek()->addHours(2),
        'registration_deadline' => now()->addDays(3),
        'base_price' => 25,
        'member_discount' => 0,
        'companion_discount' => 0,
        'companion_surcharge' => 5,
        'non_member_surcharge' => 5,
        'max_companions_per_member' => 1,
        'last_registration_sequence' => 0,
    ]);
}

function newPerson(string $name): Member
{
    return Member::create([
        'first_name' => 'AUDITORIA',
        'last_name' => $name,
        'member_type' => MemberType::NoSocio,
    ]);
}

function register(int $event, int $member, int $sponsor = 0): Registration
{
    return Registration::create([
        'event_id' => $event,
        'member_id' => $member,
        'registration_type' => $sponsor ? RegistrationType::Acompanante : RegistrationType::NoSocio,
        'sponsor_member_id' => $sponsor ?: null,
        'status' => RegistrationStatus::Pendiente,
    ]);
}

function snapshot(int $eventId, int $registrationId): array
{
    $event = Event::findOrFail($eventId);
    $r = $registrationId ? Registration::findOrFail($registrationId) : null;

    return [
        'event_status' => $event->status->value,
        'sequence' => (int) $event->last_registration_sequence,
        'registrations' => $event->registrations()->count(),
        'registration_status' => $r?->status->value,
        'movements' => DB::table('transactions')->count(),
    ];
}

function worker(string $operation, int $eventId, int $registrationId, int $memberId, int $sponsorId): void
{
    assertFixture();
    DB::beginTransaction();
    try {
        $event = Event::findOrFail($eventId);
        check($event->name === 'AUDITORIA INSCRIPCIONES', 'Evento ajeno a la prueba.');
        $registration = $registrationId ? Registration::findOrFail($registrationId) : null;
        check(! $registration || (int) $registration->event_id === $eventId, 'Inscripción ajena al evento.');
        $before = snapshot($eventId, $registrationId);
        echo 'READY '.connectionId().PHP_EOL;
        fflush(STDOUT);
        $error = null;
        try {
            match ($operation) {
                'confirm' => $registration->confirm('Transferencia', 'COBRO B'),
                'cancel-event' => $event->update(['status' => EventStatus::Cancelado]),
                'register' => register($eventId, $memberId, $sponsorId),
                default => throw new RuntimeException('Operación no permitida.'),
            };
            DB::commit();
        } catch (ValidationException $e) {
            $error = $e->errors();
            while (DB::transactionLevel() > 0) {
                DB::rollBack();
            }
        }
        echo 'RESULT '.json_encode([
            'connection' => connectionId(),
            'before' => $before,
            'after' => snapshot($eventId, $registrationId),
            'error' => $error,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE).PHP_EOL;
        fflush(STDOUT);
    } finally {
        while (DB::transactionLevel() > 0) {
            DB::rollBack();
        }
    }
}

function waitReady(Process $process): int
{
    $deadline = microtime(true) + 10;
    do {
        $process->checkTimeout();
        if (preg_match('/^READY ([0-9]+)$/m', $process->getOutput(), $matches)) {
            return (int) $matches[1];
        }
        check($process->isRunning(), 'Proceso B terminó: '.$process->getErrorOutput());
        usleep(20000);
    } while (microtime(true) < $deadline);
    throw new RuntimeException('No llegó READY.');
}

function waitLock(Process $process, int $workerId): void
{
    $deadline = microtime(true) + 5;
    $observations = 0;
    do {
        $process->checkTimeout();
        check($process->isRunning(), 'Proceso B terminó antes de confirmar A: '.$process->getErrorOutput());
        $found = false;
        foreach (DB::connection()->getPdo()->query('SHOW FULL PROCESSLIST')->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $row = array_change_key_case($row);
            $sql = (string) ($row['info'] ?? '');
            if ((int) $row['id'] === $workerId
                && preg_match('/\b(events|members|registrations|transactions)\b/i', $sql)
                && preg_match('/\bfor\s+update\b/i', $sql)) {
                $found = true;
            }
        }
        $observations = $found ? $observations + 1 : 0;
        if ($observations >= 2) {
            echo "Proceso B: consulta FOR UPDATE observada.\n";

            return;
        }
        usleep(100000);
    } while (microtime(true) < $deadline);
    throw new RuntimeException('No se pudo demostrar el solapamiento.');
}

function pair(string $label, Event $event, ?Registration $registration, callable $first, string $operation, ?string $expectedError = null, int $memberId = 0, int $sponsorId = 0): void
{
    echo PHP_EOL.$label.PHP_EOL;
    $eventId = (int) $event->id;
    $registrationId = (int) ($registration?->id ?? 0);
    $before = snapshot($eventId, $registrationId);
    $process = new Process([PHP_BINARY, __FILE__, 'worker', $operation, (string) $eventId, (string) $registrationId, (string) $memberId, (string) $sponsorId]);
    $process->setTimeout(30);
    try {
        DB::beginTransaction();
        $first();
        echo 'Proceso A: conexión '.connectionId().'; operación sin confirmar.'.PHP_EOL;
        $process->start();
        $workerId = waitReady($process);
        check($workerId !== connectionId(), 'Conexión compartida.');
        echo "Proceso B: conexión {$workerId}\n";
        waitLock($process, $workerId);
        DB::commit();
        check($process->wait() === 0, 'Error proceso B: '.$process->getErrorOutput());
        check(preg_match('/^RESULT (.+)$/m', $process->getOutput(), $matches) === 1, 'Falta resultado B.');
        $r = json_decode($matches[1], true, 512, JSON_THROW_ON_ERROR);
        check($r['connection'] === $workerId, 'Conexión B modificada.');
        check($r['before'] === $before, 'Instantánea inicial de B incorrecta.');
        if ($expectedError !== null) {
            $message = json_encode($r['error'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            check($r['error'] !== null && str_contains($message, $expectedError), 'Rechazo inesperado: '.$message);
            echo 'Rechazo esperado: '.$message.PHP_EOL;
        } else {
            check($r['error'] === null, 'Operación B rechazada: '.json_encode($r, JSON_UNESCAPED_UNICODE));
        }
        check($r['after'] === snapshot($eventId, $registrationId), 'Estado final comunicado por B incorrecto.');
    } finally {
        while (DB::transactionLevel() > 0) {
            DB::rollBack();
        }
        if ($process->isRunning()) {
            $process->stop(1);
        }
    }
}

function assertOne(Event $event, RegistrationStatus $status): Registration
{
    $event = $event->fresh();
    check((int) $event->last_registration_sequence === 1, 'Correlativo incorrecto.');
    check($event->registrations()->count() === 1, 'Recuento de inscripciones incorrecto.');
    $r = $event->registrations()->sole();
    check($r->status === $status && $r->registration_number === $event->event_code.'-0001', 'Estado o número incorrecto.');

    return $r;
}

function assertAccounting(Registration $r, bool $refunded): void
{
    $rows = $r->transactions()->get();
    check($rows->count() === ($refunded ? 6 : 3), 'Recuento contable incorrecto.');
    foreach ($refunded ? ['Ingreso', 'Gasto'] : ['Ingreso'] as $type) {
        $group = $rows->filter(fn ($row) => $row->getRawOriginal('type') === $type);
        $roots = $group->filter(fn ($row) => $row->parent_transaction_id === null);
        check($group->count() === 3 && $roots->count() === 1, 'Principal duplicado o ausente.');
        $root = $roots->first();
        $expectedSource = $type === 'Ingreso' ? 'Inscripción' : 'Reembolso Inscripción';
        check((string) $root->amount === '30.00' && $root->getRawOriginal('source_type') === $expectedSource, 'Principal incorrecto.');
        $children = $group->filter(fn ($row) => $row->parent_transaction_id !== null);
        $parts = [];
        foreach ($group as $row) {
            check($row->receipt_number === $r->registration_number && $row->getRawOriginal('payment_method') === 'Transferencia', 'Recibo o método de pago incorrecto.');
        }
        foreach ($children as $row) {
            check((int) $row->parent_transaction_id === (int) $root->id, 'Relación contable incorrecta.');
            $parts[$row->getRawOriginal('source_type')] = (string) $row->amount;
        }
        ksort($parts);
        $expected = $type === 'Ingreso'
            ? ['Base' => '25.00', 'Recargo' => '5.00']
            : ['Reembolso Inscripción' => '25.00', 'Reembolso Recargo' => '5.00'];
        ksort($expected);
        check($parts === $expected, 'Desglose incorrecto.');
    }
    echo "Inscripción {$r->registration_number}: ingreso 30,00 (25,00 + 5,00)".($refunded ? '; devolución 30,00 (25,00 + 5,00)' : '').".\n";
}

function runAudit(): void
{
    $tables = ['associations', 'members', 'quota_types', 'quotas', 'events', 'registrations', 'transactions'];
    foreach ($tables as $table) {
        check(DB::table($table)->count() === 0, "La tabla {$table} no está vacía.");
    }
    $association = Association::factory()->create([
        'name' => 'AUDITORIA INSCRIPCIONES',
        'last_member_number' => 224,
        'last_receipt_number' => 64,
        'receipt_number_mask' => '{Y:2}-{N:4}',
    ]);
    $p1 = newPerson('UNO');
    $p2 = newPerson('DOS');
    // Patrocinador ficticio activo, sin crear cobros de cuotas para esta prueba.
    $sponsor = Member::create([
        'first_name' => 'AUDITORIA',
        'last_name' => 'PATROCINADOR',
        'member_type' => MemberType::Socio,
        'status' => MemberStatus::Activo,
        'member_number' => '224',
        'joined_at' => now()->toDateString(),
    ]);
    $e1 = newEvent();
    $r1 = register((int) $e1->id, (int) $p1->id);
    $payment = [];
    pair('1. Doble confirmación de la misma inscripción', $e1, $r1, function () use ($r1, &$payment): void {
        $r1->fresh()->confirm('Transferencia', 'COBRO A');
        $payment = $r1->fresh()->getRawOriginal();
    }, 'confirm');
    $r = assertOne($e1, RegistrationStatus::Confirmada);
    foreach (['paid_at', 'payment_method', 'notes', 'registration_number', 'amount', 'surcharge_amount', 'discount_amount'] as $field) {
        check($r->getRawOriginal($field) === $payment[$field], 'Dato original alterado: '.$field);
    }
    check($r->notes === 'COBRO A' && $r->paid_at !== null, 'Cobro original no conservado.');
    assertAccounting($r, false);
    echo "PASS: confirmación única y cobro original intacto.\n";

    $e2 = newEvent();
    pair('2. Dos altas del mismo participante', $e2, null, fn () => register((int) $e2->id, (int) $p1->id), 'register', 'ya está inscrito', (int) $p1->id);
    $r = assertOne($e2, RegistrationStatus::Pendiente);
    check((int) $r->member_id === (int) $p1->id && $r->transactions()->count() === 0, 'Alta duplicada o movimiento indebido.');
    echo "PASS: alta duplicada rechazada; correlativo intacto.\n";

    $e3 = newEvent();
    $r3 = register((int) $e3->id, (int) $p1->id);
    pair('3. Confirmación antes de cancelar el evento', $e3, $r3, fn () => $r3->fresh()->confirm('Transferencia', 'COBRO A'), 'cancel-event');
    $r = assertOne($e3, RegistrationStatus::Cancelada);
    check($e3->fresh()->status === EventStatus::Cancelado && $r->paid_at !== null, 'Cancelación incorrecta.');
    assertAccounting($r, true);
    echo "PASS: evento cancelado con devolución íntegra.\n";

    $e4 = newEvent();
    $r4 = register((int) $e4->id, (int) $p1->id);
    pair('4. Cancelación del evento antes de confirmar', $e4, $r4, fn () => $e4->fresh()->update(['status' => EventStatus::Cancelado]), 'confirm', 'No se puede confirmar una inscripción cancelada');
    $r = assertOne($e4, RegistrationStatus::Cancelada);
    check($e4->fresh()->status === EventStatus::Cancelado && $r->paid_at === null && $r->transactions()->count() === 0, 'Movimiento indebido tras cancelar.');
    echo "PASS: confirmación rechazada; sin movimientos.\n";

    $e5 = newEvent();
    pair('5. Dos acompañantes para una única plaza', $e5, null, fn () => register((int) $e5->id, (int) $p1->id, (int) $sponsor->id), 'register', 'número máximo de acompañantes', (int) $p2->id, (int) $sponsor->id);
    $r = assertOne($e5, RegistrationStatus::Pendiente);
    check((int) $r->member_id === (int) $p1->id && (int) $r->sponsor_member_id === (int) $sponsor->id && $r->registration_type === RegistrationType::Acompanante && $r->transactions()->count() === 0, 'Cupo o acompañante incorrecto.');
    echo "PASS: cupo de acompañantes respetado.\n";

    $a = $association->fresh();
    check((int) $a->last_member_number === 224 && (int) $a->last_receipt_number === 64, 'Contadores generales alterados.');
    check(DB::table('events')->count() === 5 && DB::table('registrations')->count() === 5 && DB::table('transactions')->count() === 9 && DB::table('quotas')->count() === 0, 'Recuento final incorrecto.');
    $roots = DB::table('transactions')->whereNull('parent_transaction_id');
    check((float) (clone $roots)->where('type', 'Ingreso')->sum('amount') === 60.0 && (float) (clone $roots)->where('type', 'Gasto')->sum('amount') === 30.0, 'Balance final incorrecto.');
    echo "Contadores: socios=224; recibos=64; movimientos=9; saldo=30,00.\n";

    $eventIds = [$e1->id, $e2->id, $e3->id, $e4->id, $e5->id];
    $registrationIds = DB::table('registrations')->whereIn('event_id', $eventIds)->pluck('id')->all();
    DB::transaction(function () use ($association, $eventIds, $registrationIds, $p1, $p2, $sponsor): void {
        $movements = DB::table('transactions')->where('reference_type', Registration::class)->whereIn('reference_id', $registrationIds);
        (clone $movements)->whereNotNull('parent_transaction_id')->delete();
        $movements->delete();
        DB::table('registrations')->whereIn('id', $registrationIds)->delete();
        DB::table('events')->whereIn('id', $eventIds)->where('name', 'AUDITORIA INSCRIPCIONES')->delete();
        DB::table('members')->whereIn('id', [$p1->id, $p2->id, $sponsor->id])->delete();
        DB::table('associations')->where('id', $association->id)->where('name', 'AUDITORIA INSCRIPCIONES')->delete();
    });
    foreach ($tables as $table) {
        check(DB::table($table)->count() === 0, "Limpieza incorrecta de {$table}.");
    }
    echo "PASS: limpieza de datos ficticios.\nRESULTADO: 5/5 pruebas superadas.\n";
}

try {
    require __DIR__.'/bootstrap.php';
    $mode = $argv[1] ?? 'run';
    if ($mode === 'worker') {
        $ids = [];
        for ($i = 3; $i <= 6; $i++) {
            $id = filter_var($argv[$i] ?? null, FILTER_VALIDATE_INT);
            check($id !== false && $id >= 0, 'Identificador incorrecto.');
            $ids[] = $id;
        }
        check($ids[0] > 0, 'Evento incorrecto.');
        worker($argv[2] ?? '', ...$ids);
    } elseif ($mode === 'run') {
        runAudit();
    } else {
        throw new RuntimeException('Modo no permitido.');
    }
    exit(0);
} catch (Throwable $e) {
    fwrite(STDERR, get_class($e).': '.$e->getMessage().PHP_EOL);
    exit(1);
}
