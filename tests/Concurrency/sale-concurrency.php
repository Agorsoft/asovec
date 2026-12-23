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
use App\Services\DirectSaleService;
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
        && Association::query()->where('name', 'AUDITORIA VENTAS')->exists(),
        'Asociación ficticia incorrecta.');
}

function newEvent(): Event
{
    return Event::factory()->create([
        'event_code' => null,
        'name' => 'AUDITORIA VENTAS',
        'event_type' => EventType::Venta,
        'status' => EventStatus::Abierto,
        'start_date' => now()->addWeek(),
        'end_date' => now()->addWeek()->addHours(2),
        'registration_deadline' => now()->addDays(3),
        'base_price' => 25,
        'member_discount' => 5,
        'companion_discount' => 3,
        'companion_surcharge' => 4,
        'non_member_surcharge' => 5,
        'max_member_units' => 2,
        'max_companion_units' => 1,
        'last_registration_sequence' => 0,
    ]);
}

function register(int $event, int $member, array $quantities): Registration
{
    return Registration::create([
        'event_id' => $event,
        'member_id' => $member,
        'registration_type' => RegistrationType::Socio,
        'status' => RegistrationStatus::Pendiente,
        'member_quantity' => $quantities[0],
        'companion_quantity' => $quantities[1],
        'non_member_quantity' => $quantities[2],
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
        'quantities' => $r ? [(int) $r->member_quantity, (int) $r->companion_quantity, (int) $r->non_member_quantity] : null,
        'amount' => $r?->amount,
        'discount' => $r?->discount_amount,
        'surcharge' => $r?->surcharge_amount,
        'movements' => DB::table('transactions')->count(),
    ];
}

function worker(string $operation, int $eventId, int $registrationId, int $memberId, array $quantities): void
{
    assertFixture();
    DB::beginTransaction();
    try {
        $event = Event::findOrFail($eventId);
        check($event->name === 'AUDITORIA VENTAS', 'Evento ajeno a la prueba.');
        $registration = $registrationId ? Registration::findOrFail($registrationId) : null;
        check(! $registration || (int) $registration->event_id === $eventId, 'Inscripción ajena al evento.');
        $before = snapshot($eventId, $registrationId);
        echo 'READY '.connectionId().PHP_EOL;
        fflush(STDOUT);
        $error = null;
        try {
            match ($operation) {
                'confirm' => $registration->confirm('Transferencia', 'COBRO B'),
                'register' => register($eventId, $memberId, $quantities),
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

function pair(string $label, Event $event, ?Registration $registration, callable $first, string $operation, ?string $expectedError = null, int $memberId = 0, array $quantities = [0, 0, 0]): void
{
    echo PHP_EOL.$label.PHP_EOL;
    $eventId = (int) $event->id;
    $registrationId = (int) ($registration?->id ?? 0);
    $before = snapshot($eventId, $registrationId);
    $process = new Process([PHP_BINARY, __FILE__, 'worker', $operation, (string) $eventId, (string) $registrationId, (string) $memberId, json_encode($quantities, JSON_THROW_ON_ERROR)]);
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

function assertSale(Registration $record, array $quantities, RegistrationStatus $status, string $base, string $discount, string $surcharge): Registration
{
    $r = $record->fresh();
    check($r->status === $status, 'Estado de venta incorrecto.');
    check([(int) $r->member_quantity, (int) $r->companion_quantity, (int) $r->non_member_quantity] === $quantities, 'Cantidades incorrectas.');
    check((string) $r->amount === $base && (string) $r->discount_amount === $discount && (string) $r->surcharge_amount === $surcharge, 'Importes incorrectos.');
    check((string) $r->unit_base_price === '25.00' && (string) $r->unit_member_discount === '5.00' && (string) $r->unit_companion_discount === '3.00' && (string) $r->unit_companion_surcharge === '4.00' && (string) $r->unit_non_member_surcharge === '5.00', 'Tarifas históricas incorrectas.');
    check($r->sponsor_member_id === null, 'Patrocinador inesperado.');
    if ($status !== RegistrationStatus::Confirmada) {
        check($r->transactions()->count() === 0 && $r->paid_at === null, 'Movimiento o fecha de pago inesperados.');
    }

    return $r;
}

function assertEvent(Event $event, int $count, int $sequence): void
{
    check($event->registrations()->count() === $count && (int) $event->fresh()->last_registration_sequence === $sequence, 'Recuento o correlativo incorrecto.');
    foreach ($event->registrations()->get() as $r) {
        check($r->registration_number === sprintf('%s-%04d', $event->event_code, $r->registration_sequence), 'Número de venta incorrecto.');
    }
}

function assertRemaining(Event $event, Member $member, int $m, int $c): void
{
    $remaining = DirectSaleService::remaining($event->fresh(), $member->fresh());
    check($remaining === ['member_quantity' => $m, 'companion_quantity' => $c], 'Cupo restante incorrecto.');
    echo "Cupo restante: socio={$m}; acompañante={$c}.\n";
}

function runAudit(): void
{
    $tables = ['associations', 'members', 'quota_types', 'quotas', 'events', 'registrations', 'transactions'];
    foreach ($tables as $table) {
        check(DB::table($table)->count() === 0, "La tabla {$table} no está vacía.");
    }
    $association = Association::factory()->create([
        'name' => 'AUDITORIA VENTAS',
        'last_member_number' => 224,
        'last_receipt_number' => 64,
        'receipt_number_mask' => '{Y:2}-{N:4}',
    ]);
    // Socio ficticio activo: aislamos la venta de los cobros de cuotas.
    $member = Member::create([
        'first_name' => 'AUDITORIA',
        'last_name' => 'COMPRADOR',
        'member_type' => MemberType::Socio,
        'status' => MemberStatus::Activo,
        'member_number' => '224',
        'joined_at' => now()->toDateString(),
    ]);
    $m = (int) $member->id;

    $e1 = newEvent();
    pair('1. Dos compras para el mismo cupo de socio', $e1, null,
        fn () => register((int) $e1->id, $m, [2, 0, 0]),
        'register', 'unidades disponibles', $m, [1, 0, 0]);
    assertEvent($e1, 1, 1);
    assertSale($e1->registrations()->sole(), [2, 0, 0], RegistrationStatus::Pendiente, '50.00', '10.00', '0.00');
    assertRemaining($e1, $member, 0, 1);
    echo "PASS: cupo de socio respetado; alta excedente rechazada.\n";

    $e2 = newEvent();
    pair('2. Dos compras para una única unidad de acompañante', $e2, null,
        fn () => register((int) $e2->id, $m, [0, 1, 0]),
        'register', 'unidades disponibles', $m, [0, 1, 0]);
    assertEvent($e2, 1, 1);
    assertSale($e2->registrations()->sole(), [0, 1, 0], RegistrationStatus::Pendiente, '25.00', '3.00', '4.00');
    assertRemaining($e2, $member, 2, 0);
    echo "PASS: cupo de acompañante respetado.\n";

    $e3 = newEvent();
    $r3 = register((int) $e3->id, $m, [1, 0, 0]);
    pair('3. Ampliar una venta pendiente frente a una nueva compra', $e3, $r3,
        fn () => $r3->fresh()->update(['member_quantity' => 2]),
        'register', 'unidades disponibles', $m, [1, 0, 0]);
    assertEvent($e3, 1, 1);
    assertSale($r3, [2, 0, 0], RegistrationStatus::Pendiente, '50.00', '10.00', '0.00');
    assertRemaining($e3, $member, 0, 1);
    echo "PASS: ampliación correcta; nueva compra excedente rechazada.\n";

    $e4 = newEvent();
    $r4 = register((int) $e4->id, $m, [2, 0, 0]);
    assertRemaining($e4, $member, 0, 1);
    pair('4. Cancelar venta pendiente y reutilizar el cupo', $e4, $r4,
        fn () => $r4->fresh()->update(['status' => RegistrationStatus::Cancelada]),
        'register', null, $m, [2, 0, 0]);
    assertEvent($e4, 2, 2);
    assertSale($r4, [2, 0, 0], RegistrationStatus::Cancelada, '50.00', '10.00', '0.00');
    $replacement = $e4->registrations()->where('status', RegistrationStatus::Pendiente->value)->sole();
    assertSale($replacement, [2, 0, 0], RegistrationStatus::Pendiente, '50.00', '10.00', '0.00');
    check((int) $replacement->registration_sequence === 2, 'Correlativo de sustitución incorrecto.');
    assertRemaining($e4, $member, 0, 1);
    echo "PASS: cupo liberado y reutilizado sin perder historial.\n";

    $e5 = newEvent();
    $r5 = register((int) $e5->id, $m, [1, 1, 1]);
    pair('5. Modificar cantidades antes de confirmar una venta antigua', $e5, $r5,
        fn () => $r5->fresh()->update(['member_quantity' => 2]),
        'confirm', 'Recarga la página');
    assertEvent($e5, 1, 1);
    $r = assertSale($r5, [2, 1, 1], RegistrationStatus::Pendiente, '100.00', '13.00', '9.00');
    assertRemaining($e5, $member, 0, 0);
    check(DB::table('transactions')->count() === 0, 'El cobro rechazado generó movimientos.');
    echo "PASS: confirmación desactualizada rechazada; sin cobro.\n";
    // Control positivo secuencial: recargar y confirmar los datos vigentes.
    $r->confirm('Transferencia', 'COBRO ACTUALIZADO');
    $r = assertSale($r, [2, 1, 1], RegistrationStatus::Confirmada, '100.00', '13.00', '9.00');
    check($r->paid_at !== null && $r->notes === 'COBRO ACTUALIZADO', 'Pago actualizado incorrecto.');
    $rows = $r->transactions()->get();
    check($rows->count() === 3, 'Recuento contable incorrecto.');
    $root = $rows->filter(fn ($row) => $row->parent_transaction_id === null)->sole();
    check((string) $root->amount === '96.00' && $root->getRawOriginal('source_type') === 'Especial', 'Ingreso principal incorrecto.');
    $parts = [];
    foreach ($rows as $row) {
        check($row->getRawOriginal('type') === 'Ingreso' && $row->receipt_number === $r->registration_number && $row->getRawOriginal('payment_method') === 'Transferencia', 'Movimiento o recibo incorrecto.');
        if ($row->parent_transaction_id !== null) {
            check((int) $row->parent_transaction_id === (int) $root->id, 'Relación de desglose incorrecta.');
            $parts[$row->getRawOriginal('source_type')] = (string) $row->amount;
        }
    }
    ksort($parts);
    check($parts === ['Base Especial' => '87.00', 'Recargo Especial' => '9.00'], 'Desglose incorrecto.');
    echo "PASS: recarga y cobro válido de 96,00 (87,00 + 9,00).\n";

    $a = $association->fresh();
    check((int) $a->last_member_number === 224 && (int) $a->last_receipt_number === 64, 'Contadores generales alterados.');
    check(DB::table('events')->count() === 5 && DB::table('registrations')->count() === 6 && DB::table('transactions')->count() === 3 && DB::table('quotas')->count() === 0, 'Recuento final incorrecto.');
    check(DB::table('registrations')->where('status', 'Pendiente')->count() === 4 && DB::table('registrations')->where('status', 'Cancelada')->count() === 1 && DB::table('registrations')->where('status', 'Confirmada')->count() === 1, 'Estados finales incorrectos.');
    echo "Contadores: socios=224; recibos=64; ventas=6; movimientos=3; saldo=96,00.\n";

    $eventIds = [$e1->id, $e2->id, $e3->id, $e4->id, $e5->id];
    $registrationIds = DB::table('registrations')->whereIn('event_id', $eventIds)->pluck('id')->all();
    DB::transaction(function () use ($association, $eventIds, $registrationIds, $member): void {
        $movements = DB::table('transactions')->where('reference_type', Registration::class)->whereIn('reference_id', $registrationIds);
        (clone $movements)->whereNotNull('parent_transaction_id')->delete();
        $movements->delete();
        DB::table('registrations')->whereIn('id', $registrationIds)->delete();
        DB::table('events')->whereIn('id', $eventIds)->where('name', 'AUDITORIA VENTAS')->delete();
        DB::table('members')->where('id', $member->id)->delete();
        DB::table('associations')->where('id', $association->id)->where('name', 'AUDITORIA VENTAS')->delete();
    });
    foreach ($tables as $table) {
        check(DB::table($table)->count() === 0, "Limpieza incorrecta de {$table}.");
    }
    echo "PASS: limpieza de datos ficticios.\nRESULTADO: 5/5 pruebas concurrentes superadas.\n";
}

try {
    require __DIR__.'/bootstrap.php';
    $mode = $argv[1] ?? 'run';
    if ($mode === 'worker') {
        $ids = [];
        for ($i = 3; $i <= 5; $i++) {
            $id = filter_var($argv[$i] ?? null, FILTER_VALIDATE_INT);
            check($id !== false && $id >= 0, 'Identificador incorrecto.');
            $ids[] = $id;
        }
        $quantities = json_decode($argv[6] ?? '', true, 16, JSON_THROW_ON_ERROR);
        check($ids[0] > 0 && is_array($quantities) && array_keys($quantities) === [0, 1, 2], 'Argumentos incorrectos.');
        foreach ($quantities as $quantity) {
            check(is_int($quantity) && $quantity >= 0, 'Cantidad incorrecta.');
        }
        worker($argv[2] ?? '', $ids[0], $ids[1], $ids[2], $quantities);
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
