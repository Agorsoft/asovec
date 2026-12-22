<?php

use App\Enums\EventStatus;
use App\Enums\EventType;
use App\Enums\MemberStatus;
use App\Enums\MemberType;
use App\Enums\PaymentPeriod;
use App\Enums\QuotaStatus;
use App\Enums\RegistrationStatus;
use App\Enums\RegistrationType;
use App\Enums\TransactionType;
use App\Models\Association;
use App\Models\Event;
use App\Models\Member;
use App\Models\Quota;
use App\Models\QuotaType;
use App\Models\Registration;
use App\Services\QuotaPeriodService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Date;

beforeEach(function () {
    config(['app.association_timezone' => 'UTC']);
    Association::factory()->create([
        'timezone' => 'Europe/Madrid',
        'last_member_number' => 224,
        'last_receipt_number' => 64,
        'receipt_number_mask' => '{Y:2}-{N:4}',
    ]);
});

afterEach(function () {
    Date::setTestNow();
});

function tzAuditFreeze(string $utc): void
{
    Date::setTestNow(CarbonImmutable::parse($utc, 'UTC'));
}

function tzAuditQuota(string $start, string $end, string $due, int $refundDays = 5): Quota
{
    $type = QuotaType::factory()->create([
        'period_type' => PaymentPeriod::Anual,
        'default_amount' => '60.25',
        'refund_days' => $refundDays,
    ]);
    $member = Member::factory()->create([
        'member_type' => MemberType::Socio,
        'status' => MemberStatus::Pendiente,
        'member_number' => null,
        'joined_at' => '2025-01-01',
    ]);

    return Quota::createAtCurrentTariff([
        'member_id' => $member->id,
        'quota_type_id' => $type->id,
        'period_start' => $start,
        'period_end' => $end,
        'due_date' => $due,
        'amount' => '60.25',
        'status' => QuotaStatus::Pendiente,
    ]);
}

function tzAuditRegistration(bool $sale, array $attributes = []): Registration
{
    $event = Event::factory()->create([
        'event_code' => null,
        'event_type' => $sale ? EventType::Venta : EventType::Evento,
        'status' => EventStatus::Abierto,
        'start_date' => '2026-08-01 10:00:00',
        'end_date' => '2026-08-01 12:00:00',
        'registration_deadline' => '2026-07-31',
        'base_price' => '25.00',
        'member_discount' => '0.00',
        'companion_discount' => '0.00',
        'companion_surcharge' => '0.00',
        'non_member_surcharge' => '5.00',
        'max_companions_per_member' => 1,
        'max_member_units' => 3,
        'max_companion_units' => 3,
        'last_registration_sequence' => 0,
    ]);
    $member = Member::create([
        'first_name' => 'AUDITORIA',
        'last_name' => 'HORARIA',
        'member_type' => MemberType::NoSocio,
    ]);

    return Registration::create($attributes + [
        'event_id' => $event->id,
        'member_id' => $member->id,
        'registration_type' => RegistrationType::NoSocio,
        'status' => RegistrationStatus::Pendiente,
    ] + ($sale ? [
        'member_quantity' => 0,
        'companion_quantity' => 0,
        'non_member_quantity' => 1,
    ] : []));
}

test('horaria cobro de cuota utiliza dia y ejercicio local y conserva timestamp tecnico UTC', function (
    string $zone, string $utc, string $local, string $year
) {
    Association::firstOrFail()->update(['timezone' => $zone]);
    tzAuditFreeze($utc);
    $quota = tzAuditQuota($year.'-01-01', $year.'-12-31', $year.'-12-31');
    $quota->markAsPaid('Transferencia');
    $income = $quota->transactions()->where('type', TransactionType::Ingreso->value)->sole();
    expect($quota->fresh()->paid_at->toDateTimeString())->toBe($local)
        ->and($income->date->toDateString())->toBe(substr($local, 0, 10))
        ->and($quota->receipt_number)->toBe(substr($year, -2).'-0065')
        ->and($income->receipt_number)->toBe($quota->receipt_number)
        ->and($income->created_at->toDateTimeString())->toBe($utc)
        ->and($quota->member()->firstOrFail()->status)->toBe(MemberStatus::Activo);
})->with([
    'Madrid anio siguiente' => ['Europe/Madrid', '2026-12-31 23:30:00', '2027-01-01 00:30:00', '2027'],
    'Nueva York anio anterior' => ['America/New_York', '2027-01-01 00:30:00', '2026-12-31 19:30:00', '2026'],
]);

test('horaria inscripcion y venta contabilizan cobro y devolucion en sus dias locales', function (bool $sale) {
    tzAuditFreeze('2026-07-15 21:30:00');
    $registration = tzAuditRegistration($sale);
    $registration->confirm('Transferencia');
    expect($registration->fresh()->paid_at->toDateTimeString())->toBe('2026-07-15 23:30:00');
    $income = $registration->transactions()->where('type', TransactionType::Ingreso->value)->get();
    expect($income)->toHaveCount(3)
        ->and($income->map(fn ($movement) => $movement->date->toDateString())->unique()->values()->all())->toBe(['2026-07-15']);

    tzAuditFreeze('2026-07-15 22:30:00');
    $registration->refresh()->update(['status' => RegistrationStatus::Cancelada]);
    $refund = $registration->transactions()->where('type', TransactionType::Gasto->value)->get();
    expect($refund)->toHaveCount(3)
        ->and($refund->map(fn ($movement) => $movement->date->toDateString())->unique()->values()->all())->toBe(['2026-07-16'])
        ->and($registration->fresh()->paid_at->toDateTimeString())->toBe('2026-07-15 23:30:00')
        ->and($registration->canPrintRefundReceipt())->toBeTrue();
})->with(['inscripcion' => [false], 'venta' => [true]]);

test('horaria conserva la fecha explicita de un cobro historico', function () {
    tzAuditFreeze('2026-07-15 22:30:00');
    $historic = '2026-06-10 18:25:00';
    $quota = tzAuditQuota('2026-01-01', '2026-12-31', '2026-12-31');
    $quota->update([
        'status' => QuotaStatus::Pagada,
        'paid_at' => $historic,
        'payment_method' => 'Transferencia',
    ]);
    $registration = tzAuditRegistration(false, [
        'status' => RegistrationStatus::Confirmada,
        'paid_at' => $historic,
        'payment_method' => 'Transferencia',
    ]);
    expect($quota->fresh()->paid_at->toDateTimeString())->toBe($historic)
        ->and($quota->transactions()->sole()->date->toDateString())->toBe('2026-06-10')
        ->and($registration->fresh()->paid_at->toDateTimeString())->toBe($historic)
        ->and($registration->transactions()->count())->toBe(3)
        ->and($registration->transactions()->get()->map(fn ($movement) => $movement->date->toDateString())->unique()->values()->all())->toBe(['2026-06-10']);
});

test('horaria vencimiento y periodo cambian a medianoche local y el comando usa ese dia', function () {
    tzAuditFreeze('2026-12-31 22:30:00');
    $quota = tzAuditQuota('2026-01-01', '2026-12-31', '2026-12-31');
    expect($quota->effectiveStatus())->toBe(QuotaStatus::Pendiente)
        ->and($quota->isCurrentPeriod())->toBeTrue();
    $this->artisan('members:apply-overdue-baja')->assertSuccessful();
    expect($quota->member()->firstOrFail()->status)->toBe(MemberStatus::Pendiente);

    tzAuditFreeze('2026-12-31 23:30:00');
    expect($quota->effectiveStatus())->toBe(QuotaStatus::Vencida)
        ->and($quota->isCurrentPeriod())->toBeFalse()
        ->and($quota->isPastPeriod())->toBeTrue();
    $this->artisan('members:apply-overdue-baja')->assertSuccessful();
    expect($quota->member()->firstOrFail()->status)->toBe(MemberStatus::Baja);
});

test('horaria plazo de devolucion de cuota compara dias naturales locales', function () {
    tzAuditFreeze('2026-07-15 21:30:00');
    $quota = tzAuditQuota('2026-01-01', '2026-12-31', '2026-12-31', 1);
    $quota->markAsPaid('Transferencia');
    tzAuditFreeze('2026-07-16 21:59:00');
    expect($quota->canBeCancelled())->toBeTrue();
    tzAuditFreeze('2026-07-16 22:00:00');
    expect($quota->canBeCancelled())->toBeFalse();
    tzAuditFreeze('2026-07-16 21:59:00');
    $quota->update(['status' => QuotaStatus::Cancelada]);
    expect($quota->transactions()->where('type', TransactionType::Gasto->value)->sole()->date->toDateString())->toBe('2026-07-16');
});

test('horaria periodo de cuota sin referencia toma el nuevo ejercicio local', function () {
    tzAuditFreeze('2026-12-31 23:30:00');
    $type = QuotaType::factory()->create([
        'period_type' => PaymentPeriod::Anual,
        'period_reference_date' => null,
        'align_period_start' => true,
        'default_amount' => '60.25',
        'grace_days' => 5,
    ]);
    $member = Member::factory()->create(['joined_at' => '2025-01-01']);
    expect(QuotaPeriodService::forMember($member, $type))->toBe([
        'period_start' => '2027-01-01',
        'period_end' => '2027-12-31',
        'due_date' => '2027-01-06',
    ]);
});

test('horaria inscripciones abiertas hasta el final de su dia limite local', function () {
    tzAuditFreeze('2026-12-31 22:30:00');
    $event = Event::factory()->create([
        'event_code' => null,
        'event_type' => EventType::Evento,
        'status' => EventStatus::Abierto,
        'start_date' => '2027-01-03 10:00:00',
        'end_date' => '2027-01-03 12:00:00',
        'registration_deadline' => '2026-12-31',
        'base_price' => '25.00',
        'member_discount' => '0.00',
        'companion_discount' => '0.00',
        'companion_surcharge' => '0.00',
        'non_member_surcharge' => '0.00',
    ]);
    expect($event->canAcceptRegistrations())->toBeTrue();
    $this->artisan('events:update-statuses')->assertSuccessful();
    expect($event->fresh()->status)->toBe(EventStatus::Abierto);
    tzAuditFreeze('2026-12-31 23:30:00');
    expect($event->fresh()->canAcceptRegistrations())->toBeFalse();
    $this->artisan('events:update-statuses')->assertSuccessful();
    expect($event->fresh()->status)->toBe(EventStatus::Cerrado);
});
