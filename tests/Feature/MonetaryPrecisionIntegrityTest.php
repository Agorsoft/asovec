<?php

use App\Enums\EventStatus;
use App\Enums\EventType;
use App\Enums\MemberStatus;
use App\Enums\MemberType;
use App\Enums\PaymentPeriod;
use App\Enums\QuotaStatus;
use App\Enums\RegistrationStatus;
use App\Enums\RegistrationType;
use App\Enums\TransactionSourceType;
use App\Enums\TransactionType;
use App\Models\Association;
use App\Models\Event;
use App\Models\Member;
use App\Models\Quota;
use App\Models\QuotaType;
use App\Models\Registration;
use App\Models\Transaction;
use App\Services\DirectSaleService;
use App\Services\MemberImportService;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    Association::factory()->create([
        'last_member_number' => 224,
        'last_receipt_number' => 64,
        'receipt_number_mask' => '{Y:2}-{N:4}',
    ]);
});

function moneyAuditEvent(array $overrides = []): Event
{
    return Event::factory()->create(array_replace([
        'event_code' => null,
        'event_type' => EventType::Evento,
        'status' => EventStatus::Abierto,
        'start_date' => now()->addWeek(),
        'end_date' => now()->addWeek()->addHours(2),
        'registration_deadline' => now()->addDays(3),
        'base_price' => '60.00',
        'member_discount' => '0.00',
        'companion_discount' => '0.00',
        'companion_surcharge' => '0.00',
        'non_member_surcharge' => '0.00',
        'max_companions_per_member' => 1,
        'max_member_units' => 3,
        'max_companion_units' => 3,
        'last_registration_sequence' => 0,
    ], $overrides));
}

function moneyAuditType(string $amount = '60.00'): QuotaType
{
    return QuotaType::factory()->create([
        'period_type' => PaymentPeriod::Mensual,
        'default_amount' => $amount,
        'refund_days' => 5,
    ]);
}

function moneyAuditQuotaData(QuotaType $type, mixed $amount): array
{
    $member = Member::factory()->create([
        'member_type' => MemberType::Socio,
        'status' => MemberStatus::Pendiente,
        'member_number' => null,
    ]);

    return [
        'member_id' => $member->id,
        'quota_type_id' => $type->id,
        'period_start' => now()->startOfMonth()->toDateString(),
        'period_end' => now()->endOfMonth()->toDateString(),
        'due_date' => now()->endOfMonth()->toDateString(),
        'amount' => $amount,
        'status' => QuotaStatus::Pendiente,
    ];
}

function moneyAuditPerson(): Member
{
    return Member::create([
        'first_name' => 'AUDITORIA',
        'last_name' => 'PRECISION',
        'member_type' => MemberType::NoSocio,
    ]);
}

function moneyAuditRegistration(Event $event, array $overrides = []): Registration
{
    return Registration::create(array_replace([
        'event_id' => $event->id,
        'member_id' => moneyAuditPerson()->id,
        'registration_type' => RegistrationType::NoSocio,
        'status' => RegistrationStatus::Pendiente,
    ], $overrides));
}

function moneyAuditTransactionData(mixed $amount, TransactionType $type = TransactionType::Ingreso): array
{
    return [
        'type' => $type,
        'source_type' => TransactionSourceType::Manual,
        'amount' => $amount,
        'date' => now()->toDateString(),
        'description' => 'PRUEBA PRECISION',
        'payment_method' => 'Transferencia',
    ];
}

function moneyAuditCountersUnchanged(): void
{
    $association = Association::query()->sole();
    expect((int) $association->last_member_number)->toBe(224)
        ->and((int) $association->last_receipt_number)->toBe(64);
}

// Validate raw input before Eloquent's decimal cast can round it.
test('precision rechaza un precio de evento invalido sin modificarlo', function (string $field, mixed $value) {
    $event = moneyAuditEvent();
    $original = $event->{$field};

    expect(fn () => $event->update([$field => $value]))
        ->toThrow(ValidationException::class);

    expect($event->refresh()->{$field})->toBe($original)
        ->and(Transaction::count())->toBe(0);
})->with([
    'base negativa' => ['base_price', '-0.01'],
    'base con tres decimales' => ['base_price', '60.001'],
    'base excesiva' => ['base_price', '100000000.00'],
    'base nula' => ['base_price', null],
    'recargo acompanante negativo' => ['companion_surcharge', '-0.01'],
    'recargo no socio con tres decimales' => ['non_member_surcharge', '0.001'],
    'bonificacion socio con tres decimales' => ['member_discount', '0.001'],
    'bonificacion acompanante mayor que base' => ['companion_discount', '60.01'],
]);

test('precision rechaza importes invalidos en cuotas tipos e ingresos y gastos', function (mixed $amount) {
    $type = moneyAuditType();
    $data = moneyAuditQuotaData($type, $amount);

    expect(fn () => $type->update(['default_amount' => $amount]))
        ->toThrow(ValidationException::class);
    expect(fn () => Quota::create($data))
        ->toThrow(ValidationException::class);
    expect(fn () => Quota::createAtCurrentTariff($data))
        ->toThrow(ValidationException::class);
    expect(fn () => Transaction::create(moneyAuditTransactionData($amount)))
        ->toThrow(ValidationException::class);
    expect(fn () => Transaction::create(moneyAuditTransactionData($amount, TransactionType::Gasto)))
        ->toThrow(ValidationException::class);

    expect($type->refresh()->default_amount)->toBe('60.00')
        ->and(Quota::count())->toBe(0)
        ->and(Transaction::count())->toBe(0);
    moneyAuditCountersUnchanged();
})->with([
    'cero' => ['0'],
    'negativo' => ['-0.01'],
    'exceso de precision' => ['60.001'],
    'exceso de rango' => ['100000000.00'],
    'no numerico' => ['12abc'],
    'nulo' => [null],
]);

test('precision admite los extremos positivos de cuota ingreso y devolucion', function (string $amount) {
    $type = moneyAuditType($amount);
    $quota = Quota::createAtCurrentTariff(moneyAuditQuotaData($type, $amount));
    $quota->markAsPaid('Transferencia');

    expect($quota->refresh()->amount)->toBe($amount)
        ->and($quota->transactions()->where('type', TransactionType::Ingreso->value)->sole()->amount)->toBe($amount);

    $quota->update(['status' => QuotaStatus::Cancelada]);

    expect($quota->refresh()->amount)->toBe($amount)
        ->and($quota->transactions()->where('type', TransactionType::Gasto->value)->sole()->amount)->toBe($amount);

    $manual = Transaction::create(moneyAuditTransactionData($amount));
    expect($manual->refresh()->amount)->toBe($amount);
})->with(['minimo' => ['0.01'], 'maximo' => ['99999999.99']]);

test('precision rechaza editar un movimiento a un importe con tres decimales', function () {
    $manual = Transaction::create(moneyAuditTransactionData('12.25'));
    expect(fn () => $manual->update(['amount' => '12.251']))
        ->toThrow(ValidationException::class);
    expect($manual->refresh()->amount)->toBe('12.25');
});

test('precision calcula una venta en centimos y conserva su desglose y devolucion', function () {
    $event = moneyAuditEvent([
        'event_type' => EventType::Venta,
        'base_price' => '0.33',
        'non_member_surcharge' => '0.07',
    ]);
    $sale = moneyAuditRegistration($event, [
        'member_quantity' => 0,
        'companion_quantity' => 0,
        'non_member_quantity' => 3,
    ]);
    expect($sale->refresh()->amount)->toBe('0.99')
        ->and($sale->surcharge_amount)->toBe('0.21')
        ->and($sale->total_amount)->toBe('1.20');
    $sale->confirm('Transferencia');
    $income = $sale->transactions()->where('type', TransactionType::Ingreso->value)->whereNull('parent_transaction_id')->sole();
    expect($income->amount)->toBe('1.20')
        ->and($income->childTransactions()->orderBy('amount')->get()->pluck('amount')->all())->toBe(['0.21', '0.99']);
    $sale->refresh()->update(['status' => RegistrationStatus::Cancelada]);
    $refund = $sale->transactions()->where('type', TransactionType::Gasto->value)->whereNull('parent_transaction_id')->sole();
    expect($refund->amount)->toBe('1.20')
        ->and($refund->childTransactions()->orderBy('amount')->get()->pluck('amount')->all())->toBe(['0.21', '0.99']);
});

test('precision rechaza venta excesiva antes de numerar o contabilizar', function (string $base, string $extra, int $quantity) {
    $event = moneyAuditEvent([
        'event_type' => EventType::Venta,
        'base_price' => $base,
        'non_member_surcharge' => $extra,
    ]);
    expect(fn () => DirectSaleService::pricing($event, 0, 0, $quantity))
        ->toThrow(ValidationException::class);
    expect(fn () => moneyAuditRegistration($event, [
        'member_quantity' => 0,
        'companion_quantity' => 0,
        'non_member_quantity' => $quantity,
    ]))->toThrow(ValidationException::class);
    expect(Registration::count())->toBe(0)
        ->and(Transaction::count())->toBe(0)
        ->and((int) $event->refresh()->last_registration_sequence)->toBe(0);
    moneyAuditCountersUnchanged();
})->with([
    'base acumulada excesiva' => ['50000000.00', '0.00', 2],
    'total excesivo por un centimo' => ['99999999.99', '0.01', 1],
    'recargo acumulado excesivo' => ['0.00', '50000000.00', 2],
    'desbordamiento entero' => ['99999999.99', '0.00', 2147483647],
]);

test('precision admite una inscripcion de importe maximo', function () {
    $event = moneyAuditEvent(['base_price' => '99999999.99']);
    $registration = moneyAuditRegistration($event);
    $registration->confirm('Transferencia');
    expect($registration->refresh()->total_amount)->toBe('99999999.99')
        ->and($registration->transactions()->whereNull('parent_transaction_id')->sole()->amount)->toBe('99999999.99');
});

test('precision rechaza inscripcion ordinaria superior al limite', function () {
    $event = moneyAuditEvent(['base_price' => '99999999.99', 'non_member_surcharge' => '0.01']);
    expect(fn () => moneyAuditRegistration($event))->toThrow(ValidationException::class);
    expect(Registration::count())->toBe(0)
        ->and(Transaction::count())->toBe(0)
        ->and((int) $event->refresh()->last_registration_sequence)->toBe(0);
});

test('precision una base totalmente bonificada genera solo recargo y su devolucion', function () {
    $sponsor = Member::create([
        'first_name' => 'AUDITORIA',
        'last_name' => 'PATROCINADOR',
        'member_type' => MemberType::Socio,
        'status' => MemberStatus::Activo,
        'member_number' => '224',
        'joined_at' => now()->toDateString(),
    ]);
    $event = moneyAuditEvent([
        'base_price' => '10.00',
        'companion_discount' => '10.00',
        'companion_surcharge' => '2.50',
    ]);
    $registration = moneyAuditRegistration($event, [
        'registration_type' => RegistrationType::Acompanante,
        'sponsor_member_id' => $sponsor->id,
    ]);
    $registration->confirm('Transferencia');
    expect($registration->refresh()->total_amount)->toBe('2.50');
    $income = $registration->transactions()->where('type', TransactionType::Ingreso->value)->whereNull('parent_transaction_id')->sole();
    $part = $income->childTransactions()->sole();
    expect($income->amount)->toBe('2.50')
        ->and($part->amount)->toBe('2.50')
        ->and($part->source_type)->toBe(TransactionSourceType::RecargoEvento);
    $registration->refresh()->update(['status' => RegistrationStatus::Cancelada]);
    $refund = $registration->transactions()->where('type', TransactionType::Gasto->value)->whereNull('parent_transaction_id')->sole();
    expect($refund->amount)->toBe('2.50')
        ->and($refund->childTransactions()->sole()->amount)->toBe('2.50')
        ->and($registration->transactions()->count())->toBe(4)
        ->and($registration->transactions()->where('amount', '<=', 0)->count())->toBe(0);
});

test('precision permite confirmar y cancelar una inscripcion gratuita sin movimientos', function () {
    $event = moneyAuditEvent(['base_price' => '0.00']);
    $registration = moneyAuditRegistration($event);
    $registration->confirm('Transferencia');
    expect($registration->refresh()->status)->toBe(RegistrationStatus::Confirmada)
        ->and($registration->total_amount)->toBe('0.00')
        ->and($registration->transactions()->count())->toBe(0);
    $registration->update(['status' => RegistrationStatus::Cancelada]);
    expect($registration->refresh()->status)->toBe(RegistrationStatus::Cancelada)
        ->and($registration->transactions()->count())->toBe(0);
});

// Exercise the actual CSV row parser, not a duplicate implementation.
function moneyAuditParseCsvAmount(string $value): ?string
{
    $method = new ReflectionMethod(MemberImportService::class, 'parseQuotaData');
    $data = $method->invoke(null, [
        'last_paid_date' => now()->toDateString(),
        'custom_amount' => $value,
    ]);

    return $data['custom_amount'];
}

test('precision el analizador CSV conserva importes validos', function (string $input, ?string $expected) {
    expect(moneyAuditParseCsvAmount($input))->toBe($expected);
})->with([
    'vacio' => ['', null],
    'entero' => ['12', '12'],
    'punto' => ['12.50', '12.50'],
    'coma' => ['12,50', '12.50'],
    'maximo' => ['99999999,99', '99999999.99'],
]);

test('precision el analizador CSV rechaza conversiones silenciosas', function (string $input) {
    expect(fn () => moneyAuditParseCsvAmount($input))->toThrow(InvalidArgumentException::class);
    expect(Quota::count())->toBe(0)->and(Transaction::count())->toBe(0);
})->with([
    'texto parcial' => ['12abc'],
    'tres decimales' => ['12.257'],
    'cero' => ['0'],
    'negativo' => ['-12'],
    'exceso de rango' => ['100000000'],
    'separadores de miles' => ['1.234,56'],
]);
