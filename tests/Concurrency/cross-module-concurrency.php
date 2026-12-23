<?php

declare(strict_types=1);

use App\Enums\EventStatus;
use App\Enums\EventType;
use App\Enums\MemberStatus;
use App\Enums\MemberType;
use App\Enums\PaymentPeriod;
use App\Enums\QuotaStatus;
use App\Enums\RegistrationStatus;
use App\Enums\RegistrationType;
use App\Models\Association;
use App\Models\Event;
use App\Models\Member;
use App\Models\Quota;
use App\Models\QuotaType;
use App\Models\Registration;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\Process\Process;

const FIXTURE = 'AUDITORIA CRUZADA';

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
    check(Association::query()->count() === 1 && Association::query()->where('name', FIXTURE)->exists(), 'Asociación ficticia incorrecta.');
}

function newMember(string $label, MemberType $type = MemberType::Socio): Member
{
    $data = ['first_name' => FIXTURE, 'last_name' => $label, 'member_type' => $type, 'member_number' => null, 'joined_at' => null];
    if ($type === MemberType::Socio) {
        $data['status'] = MemberStatus::Pendiente;
    }

    return Member::create($data);
}

function newQuota(Member $member, QuotaType $type): Quota
{
    return Quota::create([
        'member_id' => $member->id,
        'quota_type_id' => $type->id,
        'period_start' => now()->startOfMonth()->toDateString(),
        'period_end' => now()->endOfMonth()->toDateString(),
        'due_date' => now()->addMonth()->endOfMonth()->toDateString(),
        'amount' => 60,
        'status' => QuotaStatus::Pendiente,
    ]);
}

function newEvent(EventType $type): Event
{
    return Event::factory()->create([
        'event_code' => null, 'name' => FIXTURE,
        'event_type' => $type, 'status' => EventStatus::Abierto,
        'start_date' => now()->addWeek(), 'end_date' => now()->addWeek()->addHours(2),
        'registration_deadline' => now()->addDays(3),
        'base_price' => 25, 'member_discount' => 5, 'companion_discount' => 3,
        'companion_surcharge' => 4, 'non_member_surcharge' => 5,
        'max_companions_per_member' => 1, 'max_member_units' => 2,
        'max_companion_units' => 1, 'last_registration_sequence' => 0,
    ]);
}

function sale(Event $event, Member $member): Registration
{
    return Registration::create([
        'event_id' => $event->id, 'member_id' => $member->id,
        'registration_type' => RegistrationType::Socio, 'status' => RegistrationStatus::Pendiente,
        'member_quantity' => 1, 'companion_quantity' => 0, 'non_member_quantity' => 0,
    ]);
}

function ordinary(Event $event, Member $participant, ?Member $sponsor = null): Registration
{
    return Registration::create([
        'event_id' => $event->id, 'member_id' => $participant->id,
        'sponsor_member_id' => $sponsor?->id,
        'registration_type' => $sponsor ? RegistrationType::Acompanante : RegistrationType::NoSocio,
        'status' => RegistrationStatus::Pendiente,
    ]);
}

function snapshot(Event $event, Member $member, ?Quota $quota): array
{
    $a = Association::query()->sole();

    return [
        'event_type' => $event->fresh()->event_type->value,
        'sequence' => (int) $event->fresh()->last_registration_sequence,
        'registrations' => $event->registrations()->count(),
        'member_status' => $member->fresh()->status?->value,
        'member_number' => $member->fresh()->member_number,
        'quota_status' => $quota?->fresh()->status->value,
        'receipt' => $quota?->fresh()->receipt_number,
        'member_counter' => (int) $a->last_member_number,
        'receipt_counter' => (int) $a->last_receipt_number,
        'movements' => DB::table('transactions')->count(),
    ];
}

function worker(string $operation, int $eventId, int $memberId, int $quotaId, int $participantId): void
{
    assertFixture();
    DB::beginTransaction();
    try {
        $event = Event::findOrFail($eventId);
        $member = Member::findOrFail($memberId);
        $quota = $quotaId ? Quota::findOrFail($quotaId) : null;
        $participant = $participantId ? Member::findOrFail($participantId) : null;
        check($event->name === FIXTURE && $member->first_name === FIXTURE
            && (! $quota || (int) $quota->member_id === $memberId)
            && (! $participant || $participant->first_name === FIXTURE), 'Registro ajeno a la prueba.');
        $before = snapshot($event, $member, $quota);
        echo 'READY '.connectionId().PHP_EOL;
        fflush(STDOUT);
        $error = null;
        try {
            match ($operation) {
                'sale' => sale($event, $member),
                'cancel' => $quota->update(['status' => QuotaStatus::Cancelada]),
                'companion' => ordinary($event, $participant, $member),
                'change-type' => $event->update(['event_type' => EventType::Venta]),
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
            'connection' => connectionId(), 'before' => $before,
            'after' => snapshot($event, $member, $quota), 'error' => $error,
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

function waitLock(Process $process, int $workerId, string $table): void
{
    $deadline = microtime(true) + 5;
    $observations = 0;
    do {
        $process->checkTimeout();
        check($process->isRunning(), 'Proceso B terminó antes de confirmar A: '.$process->getOutput().' '.$process->getErrorOutput());
        $found = false;
        foreach (DB::connection()->getPdo()->query('SHOW FULL PROCESSLIST')->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $row = array_change_key_case($row);
            $sql = (string) ($row['info'] ?? '');
            if ((int) $row['id'] === $workerId
                && preg_match('/\b'.preg_quote($table, '/').'\b/i', $sql)
                && preg_match('/\bfor\s+update\b/i', $sql)) {
                $found = true;
            }
        }
        $observations = $found ? $observations + 1 : 0;
        if ($observations >= 2) {
            echo "Proceso B: consulta FOR UPDATE sobre {$table} observada.\n";

            return;
        }
        usleep(100000);
    } while (microtime(true) < $deadline);
    throw new RuntimeException('No se pudo demostrar el solapamiento sobre '.$table.'.');
}

function pair(string $label, Event $event, Member $member, ?Quota $quota, callable $first, string $operation, string $lockTable, ?string $expectedField = null, ?string $expectedMessage = null, ?Member $participant = null): void
{
    echo PHP_EOL.$label.PHP_EOL;
    $before = snapshot($event, $member, $quota);
    $process = new Process([PHP_BINARY, __FILE__, 'worker', $operation, (string) $event->id, (string) $member->id, (string) ($quota?->id ?? 0), (string) ($participant?->id ?? 0)]);
    $process->setTimeout(30);
    try {
        DB::beginTransaction();
        $first();
        echo 'Proceso A: conexión '.connectionId().'; operación sin confirmar.'.PHP_EOL;
        $process->start();
        $workerId = waitReady($process);
        check($workerId !== connectionId(), 'Conexión compartida.');
        echo "Proceso B: conexión {$workerId}\n";
        waitLock($process, $workerId, $lockTable);
        DB::commit();
        check($process->wait() === 0, 'Error proceso B: '.$process->getErrorOutput());
        check(preg_match('/^RESULT (.+)$/m', $process->getOutput(), $matches) === 1, 'Falta resultado B.');
        $r = json_decode($matches[1], true, 512, JSON_THROW_ON_ERROR);
        check($r['connection'] === $workerId && $r['before'] === $before, 'Conexión o instantánea inicial B incorrecta.');
        if ($expectedField !== null) {
            $message = json_encode($r['error'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            check(isset($r['error'][$expectedField]) && str_contains(implode(' ', $r['error'][$expectedField]), (string) $expectedMessage), 'Rechazo inesperado: '.$message);
            echo 'Rechazo esperado: '.$message.PHP_EOL;
        } else {
            check($r['error'] === null, 'Operación B rechazada: '.json_encode($r, JSON_UNESCAPED_UNICODE));
        }
        check($r['after'] === snapshot($event, $member, $quota), 'Estado final comunicado por B incorrecto.');
    } finally {
        while (DB::transactionLevel() > 0) {
            DB::rollBack();
        }
        if ($process->isRunning()) {
            $process->stop(1);
        }
    }
}

function assertSale(Event $event, Member $member): void
{
    $r = $event->registrations()->sole();
    check((int) $event->fresh()->last_registration_sequence === 1 && (int) $r->registration_sequence === 1
        && $r->registration_number === $event->event_code.'-0001', 'Numeración de venta incorrecta.');
    check((int) $r->member_id === (int) $member->id && $r->status === RegistrationStatus::Pendiente
        && (int) $r->member_quantity === 1 && (int) $r->companion_quantity === 0 && (int) $r->non_member_quantity === 0
        && (string) $r->amount === '25.00' && (string) $r->discount_amount === '5.00' && (string) $r->surcharge_amount === '0.00'
        && $r->paid_at === null && $r->transactions()->count() === 0, 'Venta reducida incorrecta.');
}

function assertEmptyEvent(Event $event): void
{
    check($event->registrations()->count() === 0 && (int) $event->fresh()->last_registration_sequence === 0, 'Alta rechazada consumió numeración o creó inscripción.');
}

function assertQuota(Quota $quota, Member $member, bool $cancelled, int $number, int $sequence): void
{
    $q = $quota->fresh();
    $m = $member->fresh();
    $receipt = sprintf('%s-%04d', now()->format('y'), $sequence);
    check($q->status === ($cancelled ? QuotaStatus::Cancelada : QuotaStatus::Pagada) && $q->receipt_number === $receipt
        && (string) $q->amount === '60.00' && $q->paid_at !== null, 'Cuota incorrecta.');
    check($m->status === ($cancelled ? MemberStatus::Pendiente : MemberStatus::Activo)
        && (string) $m->member_number === (string) $number && $m->joined_at !== null, 'Estado o número del socio incorrecto.');
    $rows = $q->transactions()->get();
    check($rows->count() === ($cancelled ? 2 : 1), 'Movimientos de cuota incorrectos.');
    foreach ($rows as $row) {
        check($row->parent_transaction_id === null && $row->receipt_number === $receipt && (string) $row->amount === '60.00', 'Importe o recibo incorrecto.');
    }
    check($rows->filter(fn ($row) => $row->getRawOriginal('type') === 'Ingreso')->count() === 1
        && $rows->filter(fn ($row) => $row->getRawOriginal('type') === 'Gasto')->count() === ($cancelled ? 1 : 0), 'Ingreso o devolución incorrectos.');
}

function runAudit(): void
{
    $tables = ['associations', 'members', 'quota_types', 'quotas', 'events', 'registrations', 'transactions'];
    foreach ($tables as $table) {
        check(DB::table($table)->count() === 0, "La tabla {$table} no está vacía.");
    }
    $association = Association::factory()->create([
        'name' => FIXTURE, 'last_member_number' => 224, 'last_receipt_number' => 64, 'receipt_number_mask' => '{Y:2}-{N:4}',
    ]);
    $type = QuotaType::create([
        'name' => FIXTURE, 'period_type' => PaymentPeriod::Mensual->value, 'default_amount' => 60,
        'grace_days' => 0, 'refund_days' => 10, 'sort_order' => 1, 'align_period_start' => false,
    ]);
    $m1 = newMember('UNO');
    $m2 = newMember('DOS');
    $m3 = newMember('TRES');
    $m4 = newMember('CUATRO');
    $participant = newMember('PARTICIPANTE', MemberType::NoSocio);
    $q1 = newQuota($m1, $type);
    $q2 = newQuota($m2, $type);
    $q3 = newQuota($m3, $type);
    $q4 = newQuota($m4, $type);
    foreach ([$q2, $q3, $q4] as $q) {
        $q->markAsPaid('Transferencia', 'PREPARACION');
    }
    $e1 = newEvent(EventType::Venta);
    $e2 = newEvent(EventType::Venta);
    $e3 = newEvent(EventType::Venta);
    $e4 = newEvent(EventType::Evento);
    $e5 = newEvent(EventType::Evento);

    pair('1. Cobro de cuota antes de compra reducida', $e1, $m1, $q1,
        fn () => $q1->fresh()->markAsPaid('Transferencia', 'COBRO A'), 'sale', 'members');
    assertQuota($q1, $m1, false, 228, 68);
    assertSale($e1, $m1);
    echo "PASS: compra bonificada con activación recién confirmada.\n";

    pair('2. Cancelación de cuota antes de compra reducida', $e2, $m2, $q2,
        fn () => $q2->fresh()->update(['status' => QuotaStatus::Cancelada]), 'sale', 'members', 'member_quantity', 'unidades disponibles');
    assertQuota($q2, $m2, true, 225, 65);
    assertEmptyEvent($e2);
    echo "PASS: pérdida de cobertura impide nueva compra reducida.\n";

    pair('3. Compra reducida antes de cancelar cuota', $e3, $m3, $q3,
        fn () => sale($e3, $m3), 'cancel', 'members');
    assertQuota($q3, $m3, true, 226, 66);
    assertSale($e3, $m3);
    echo "PASS: compra válida conserva su histórico y devolución posterior correcta.\n";

    pair('4. Cancelación de cuota antes de inscribir acompañante bonificado', $e4, $m4, $q4,
        fn () => $q4->fresh()->update(['status' => QuotaStatus::Cancelada]), 'companion', 'members', 'sponsor_member_id', 'al corriente de pago', $participant);
    assertQuota($q4, $m4, true, 227, 67);
    assertEmptyEvent($e4);
    echo "PASS: patrocinador sin cobertura no concede bonificación.\n";

    pair('5. Nueva inscripción antes de cambiar el tipo de evento', $e5, $participant, null,
        fn () => ordinary($e5, $participant), 'change-type', 'events', 'event_type', 'No se puede cambiar el tipo');
    $r = $e5->registrations()->sole();
    check($e5->fresh()->event_type === EventType::Evento && (int) $e5->fresh()->last_registration_sequence === 1
        && (int) $r->member_id === (int) $participant->id && $r->status === RegistrationStatus::Pendiente
        && (string) $r->amount === '25.00' && (string) $r->surcharge_amount === '5.00' && (string) $r->discount_amount === '0.00'
        && $r->transactions()->count() === 0, 'Evento o inscripción alterados.');
    echo "PASS: no se cambia el tipo de un evento recién inscrito.\n";

    $a = $association->fresh();
    check((int) $a->last_member_number === 228 && (int) $a->last_receipt_number === 68, 'Contadores generales incorrectos.');
    check(DB::table('registrations')->count() === 3 && DB::table('transactions')->count() === 7
        && DB::table('transactions')->where('type', 'Ingreso')->count() === 4
        && DB::table('transactions')->where('type', 'Gasto')->count() === 3
        && (string) DB::table('transactions')->where('type', 'Ingreso')->sum('amount') === '240.00'
        && (string) DB::table('transactions')->where('type', 'Gasto')->sum('amount') === '180.00', 'Balance final incorrecto.');
    echo "Contadores: socios=228; recibos=68; inscripciones=3; movimientos=7; saldo=60,00.\n";

    $quotaIds = [$q1->id, $q2->id, $q3->id, $q4->id];
    $eventIds = [$e1->id, $e2->id, $e3->id, $e4->id, $e5->id];
    $memberIds = [$m1->id, $m2->id, $m3->id, $m4->id, $participant->id];
    $registrationIds = DB::table('registrations')->whereIn('event_id', $eventIds)->pluck('id')->all();
    DB::transaction(function () use ($association, $type, $quotaIds, $eventIds, $memberIds, $registrationIds): void {
        foreach ([Quota::class => $quotaIds, Registration::class => $registrationIds] as $class => $ids) {
            $rows = DB::table('transactions')->where('reference_type', $class)->whereIn('reference_id', $ids);
            (clone $rows)->whereNotNull('parent_transaction_id')->delete();
            $rows->delete();
        }
        DB::table('registrations')->whereIn('id', $registrationIds)->delete();
        DB::table('quotas')->whereIn('id', $quotaIds)->delete();
        DB::table('events')->whereIn('id', $eventIds)->where('name', FIXTURE)->delete();
        DB::table('members')->whereIn('id', $memberIds)->where('first_name', FIXTURE)->delete();
        DB::table('quota_types')->where('id', $type->id)->delete();
        DB::table('associations')->where('id', $association->id)->where('name', FIXTURE)->delete();
    });
    foreach ($tables as $table) {
        check(DB::table($table)->count() === 0, "Limpieza incorrecta de {$table}.");
    }
    echo "PASS: limpieza de datos ficticios.\nRESULTADO: 5/5 pruebas cruzadas superadas.\n";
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
        check($ids[0] > 0 && $ids[1] > 0, 'Identificadores obligatorios.');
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
