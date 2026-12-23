<?php

use App\Enums\MemberStatus;
use App\Enums\MemberType;
use App\Enums\PaymentPeriod;
use App\Enums\QuotaStatus;
use App\Enums\TransactionSourceType;
use App\Enums\TransactionType;
use App\Models\Association;
use App\Models\Member;
use App\Models\Quota;
use App\Models\QuotaType;
use App\Models\Transaction;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    Association::factory()->create([
        'last_member_number' => 224,
        'last_receipt_number' => 64,
        'receipt_number_mask' => '{Y:2}-{N:4}',
    ]);
});

function tariffAuditType(string $amount = '60.00'): QuotaType
{
    return QuotaType::factory()->create([
        'period_type' => PaymentPeriod::Mensual,
        'default_amount' => $amount,
        'refund_days' => 5,
    ]);
}

function tariffAuditQuota(QuotaType $type, QuotaStatus $status = QuotaStatus::Pendiente): Quota
{
    $member = Member::factory()->create([
        'member_type' => MemberType::Socio,
        'status' => MemberStatus::Pendiente,
        'member_number' => null,
    ]);

    return Quota::create([
        'member_id' => $member->id,
        'quota_type_id' => $type->id,
        'period_start' => now()->startOfMonth()->toDateString(),
        'period_end' => now()->endOfMonth()->toDateString(),
        'due_date' => now()->endOfMonth()->toDateString(),
        'amount' => $type->default_amount,
        'status' => $status,
    ])->refresh();
}

test('una cuota abierta no admite editar individualmente su importe', function (QuotaStatus $status) {
    $quota = tariffAuditQuota(tariffAuditType(), $status);

    expect(fn () => $quota->update(['amount' => '75.00']))
        ->toThrow(ValidationException::class, 'El importe de la cuota solo se puede modificar desde su tipo de cuota.');

    expect($quota->refresh()->amount)->toBe('60.00')
        ->and($quota->transactions()->count())->toBe(0);
})->with([QuotaStatus::Pendiente, QuotaStatus::Vencida]);

test('cambiar el tipo de cuota obtiene su importe aunque se envie otro', function () {
    $quota = tariffAuditQuota(tariffAuditType());
    $target = tariffAuditType('75.25');

    $quota->update(['quota_type_id' => $target->id, 'amount' => '0.01']);

    expect($quota->refresh()->amount)->toBe('75.25')
        ->and((int) $quota->quota_type_id)->toBe((int) $target->id)
        ->and($quota->transactions()->count())->toBe(0);
});

test('una tarifa actualiza solo cuotas abiertas del mismo tipo sin movimientos', function () {
    $type = tariffAuditType();
    $pending = tariffAuditQuota($type);
    $overdue = tariffAuditQuota($type, QuotaStatus::Vencida);
    $paid = tariffAuditQuota($type);
    $cancelled = tariffAuditQuota($type);
    $anomalous = tariffAuditQuota($type);
    $other = tariffAuditQuota(tariffAuditType('40.00'));

    $paid->markAsPaid('Transferencia');
    $cancelled->update(['status' => QuotaStatus::Cancelada]);
    $anomalous->transactions()->create([
        'type' => TransactionType::Ingreso,
        'source_type' => TransactionSourceType::Cuota,
        'amount' => '60.00',
        'date' => now()->toDateString(),
        'description' => 'Movimiento anomalo ficticio',
        'payment_method' => 'Transferencia',
    ]);
    $receipt = $paid->receipt_number;
    $paidAt = $paid->getRawOriginal('paid_at');

    $type->update(['default_amount' => '75.25']);

    expect($type->refresh()->default_amount)->toBe('75.25')
        ->and($pending->refresh()->amount)->toBe('75.25')
        ->and($overdue->refresh()->amount)->toBe('75.25')
        ->and($paid->refresh()->amount)->toBe('60.00')
        ->and($paid->receipt_number)->toBe($receipt)
        ->and($paid->getRawOriginal('paid_at'))->toBe($paidAt)
        ->and($paid->transactions()->sole()->amount)->toBe('60.00')
        ->and($cancelled->refresh()->amount)->toBe('60.00')
        ->and($anomalous->refresh()->amount)->toBe('60.00')
        ->and($other->refresh()->amount)->toBe('40.00')
        ->and($pending->transactions()->count())->toBe(0)
        ->and($overdue->transactions()->count())->toBe(0);

    $paid->update(['status' => QuotaStatus::Cancelada]);
    expect($paid->refresh()->amount)->toBe('60.00')
        ->and($paid->transactions()->where('type', TransactionType::Gasto->value)->sole()->amount)->toBe('60.00');
});

test('una tarifa desactualizada no sobrescribe otra modificacion', function () {
    $type = tariffAuditType();
    $quota = tariffAuditQuota($type);
    $stale = QuotaType::findOrFail($type->id);

    $type->update(['default_amount' => '75.00']);

    expect(fn () => $stale->update(['default_amount' => '80.00']))
        ->toThrow(ValidationException::class);

    expect($type->refresh()->default_amount)->toBe('75.00')
        ->and($quota->refresh()->amount)->toBe('75.00');
});

test('un fallo al guardar el tipo revierte la propagacion completa', function () {
    $type = tariffAuditType();
    $quota = tariffAuditQuota($type);

    QuotaType::updating(function () {
        throw new RuntimeException('Fallo simulado de tarifa');
    });

    expect(fn () => $type->update(['default_amount' => '75.00']))
        ->toThrow(RuntimeException::class, 'Fallo simulado de tarifa');

    expect($type->refresh()->default_amount)->toBe('60.00')
        ->and($quota->refresh()->amount)->toBe('60.00');
});

test('un importe de tarifa invalido no modifica el tipo ni sus cuotas', function ($amount) {
    $type = tariffAuditType();
    $quota = tariffAuditQuota($type);

    expect(fn () => $type->update(['default_amount' => $amount]))
        ->toThrow(ValidationException::class);

    expect($type->refresh()->default_amount)->toBe('60.00')
        ->and($quota->refresh()->amount)->toBe('60.00');
})->with([
    'negativo' => ['-0.01'],
    'tres decimales' => ['60.001'],
    'excede limite' => ['100000000.00'],
    'nulo' => [null],
]);

function tariffAuditNewQuotaData(QuotaType $type): array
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
        'status' => QuotaStatus::Pendiente,
    ];
}

test('una nueva cuota ordinaria utiliza la tarifa vigente', function () {
    $type = tariffAuditType('60.00');

    $type->update(['default_amount' => '75.25']);

    $quota = Quota::createAtCurrentTariff(
        tariffAuditNewQuotaData($type)
    );

    expect($quota->refresh()->amount)->toBe('75.25')
        ->and($quota->status)->toBe(QuotaStatus::Pendiente)
        ->and($quota->transactions()->count())->toBe(0);
});

test('una nueva cuota no admite una tarifa antigua', function () {
    $type = tariffAuditType('60.00');

    $data = tariffAuditNewQuotaData($type);
    $data['amount'] = '60.00';

    $type->update(['default_amount' => '75.00']);

    expect(fn () => Quota::createAtCurrentTariff($data))
        ->toThrow(ValidationException::class);

    expect(Quota::query()->count())->toBe(0)
        ->and(Transaction::query()->count())->toBe(0)
        ->and(
            Association::query()->firstOrFail()->last_receipt_number
        )->toBe(64);
});

test('una nueva cuota rechaza un importe individual manipulado', function () {
    $type = tariffAuditType('60.00');

    $data = tariffAuditNewQuotaData($type);
    $data['amount'] = '0.01';

    expect(fn () => Quota::createAtCurrentTariff($data))
        ->toThrow(ValidationException::class);

    expect(Quota::query()->count())->toBe(0)
        ->and(Transaction::query()->count())->toBe(0);
});
