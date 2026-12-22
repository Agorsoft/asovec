<?php

use App\Enums\PaymentPeriod;
use App\Enums\QuotaStatus;
use App\Models\Association;
use App\Models\Member;
use App\Models\QuotaType;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    Association::factory()->create();

    $this->member = Member::factory()->create();

    $this->quotaType = QuotaType::factory()->create([
        'period_type' => PaymentPeriod::Anual,
    ]);
});

function quotaPeriodAuditInsert(array $attributes): int
{
    return DB::table('quotas')->insertGetId(array_merge([
        'period_start' => '2027-01-01',
        'period_end' => '2027-12-31',
        'due_date' => '2027-01-31',
        'amount' => 60,
        'status' => QuotaStatus::Pendiente->value,
        'receipt_number' => null,
        'created_at' => now(),
        'updated_at' => now(),
    ], $attributes));
}

test('una cuota no cancelada impide duplicar el periodo', function (
    QuotaStatus $status
) {
    $attributes = [
        'member_id' => $this->member->id,
        'quota_type_id' => $this->quotaType->id,
    ];

    quotaPeriodAuditInsert(array_merge($attributes, [
        'status' => $status->value,
    ]));

    expect(fn () => quotaPeriodAuditInsert($attributes))
        ->toThrow(
            QueryException::class,
            'UNIQUE constraint failed: quotas.member_id, quotas.period_start, quotas.period_end'
        );

    expect(DB::table('quotas')->count())->toBe(1);
})->with([
    'pendiente' => [QuotaStatus::Pendiente],
    'vencida' => [QuotaStatus::Vencida],
    'pagada' => [QuotaStatus::Pagada],
]);

test('cambiar el tipo de cuota no permite duplicar el periodo', function () {
    quotaPeriodAuditInsert([
        'member_id' => $this->member->id,
        'quota_type_id' => $this->quotaType->id,
    ]);

    $otherType = QuotaType::factory()->create([
        'period_type' => PaymentPeriod::Anual,
    ]);

    expect(fn () => quotaPeriodAuditInsert([
        'member_id' => $this->member->id,
        'quota_type_id' => $otherType->id,
    ]))->toThrow(QueryException::class);

    expect(DB::table('quotas')->count())->toBe(1);
});

test('se permite crear una nueva cuota tras cancelar la anterior', function () {
    $attributes = [
        'member_id' => $this->member->id,
        'quota_type_id' => $this->quotaType->id,
    ];

    $first = quotaPeriodAuditInsert($attributes);

    DB::table('quotas')->where('id', $first)->update([
        'status' => QuotaStatus::Cancelada->value,
    ]);

    $second = quotaPeriodAuditInsert($attributes);

    expect($second)->not->toBe($first);

    $this->assertDatabaseHas('quotas', [
        'id' => $first,
        'status' => QuotaStatus::Cancelada->value,
    ]);

    $this->assertDatabaseHas('quotas', [
        'id' => $second,
        'status' => QuotaStatus::Pendiente->value,
    ]);
});

test('se conservan varias cuotas canceladas del mismo periodo', function () {
    $attributes = [
        'member_id' => $this->member->id,
        'quota_type_id' => $this->quotaType->id,
    ];

    for ($i = 0; $i < 3; $i++) {
        quotaPeriodAuditInsert(array_merge($attributes, [
            'status' => QuotaStatus::Cancelada->value,
        ]));
    }

    quotaPeriodAuditInsert($attributes);

    expect(DB::table('quotas')->count())->toBe(4)
        ->and(DB::table('quotas')
            ->where('status', QuotaStatus::Cancelada->value)
            ->count())->toBe(3);
});

test('no se puede reactivar por SQL una cuota cancelada si existe otra activa', function () {
    $attributes = [
        'member_id' => $this->member->id,
        'quota_type_id' => $this->quotaType->id,
    ];

    $cancelled = quotaPeriodAuditInsert(array_merge(
        $attributes,
        ['status' => QuotaStatus::Cancelada->value]
    ));

    quotaPeriodAuditInsert($attributes);

    expect(fn () => DB::table('quotas')
        ->where('id', $cancelled)
        ->update([
            'status' => QuotaStatus::Pendiente->value,
        ]))->toThrow(QueryException::class);

    $this->assertDatabaseHas('quotas', [
        'id' => $cancelled,
        'status' => QuotaStatus::Cancelada->value,
    ]);
});

test('distintos socios pueden tener cuotas del mismo periodo', function () {
    $otherMember = Member::factory()->create();

    quotaPeriodAuditInsert([
        'member_id' => $this->member->id,
        'quota_type_id' => $this->quotaType->id,
    ]);

    quotaPeriodAuditInsert([
        'member_id' => $otherMember->id,
        'quota_type_id' => $this->quotaType->id,
    ]);

    expect(DB::table('quotas')->count())->toBe(2);
});

test('un socio puede tener cuotas de distintos periodos', function () {
    $attributes = [
        'member_id' => $this->member->id,
        'quota_type_id' => $this->quotaType->id,
    ];

    quotaPeriodAuditInsert($attributes);

    quotaPeriodAuditInsert(array_merge($attributes, [
        'period_start' => '2028-01-01',
        'period_end' => '2028-12-31',
        'due_date' => '2028-01-31',
    ]));

    expect(DB::table('quotas')->count())->toBe(2);
});
