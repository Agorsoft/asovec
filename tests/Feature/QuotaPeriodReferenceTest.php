<?php

use App\Enums\PaymentPeriod;
use App\Models\Member;
use App\Models\QuotaType;
use App\Services\QuotaPeriodService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

test('el periodo de una cuota utiliza la referencia del tipo seleccionado', function (
    PaymentPeriod $period,
    string $reference,
    string $expectedStart,
    string $expectedEnd
) {
    $this->travelTo(
        Carbon::parse('2026-12-12 12:00:00')
    );

    $member = new Member([
        'joined_at' => '2024-01-01',
    ]);

    $quotaType = new QuotaType([
        'period_type' => $period,
        'period_reference_date' => $reference,
        'align_period_start' => true,
        'grace_days' => 15,
    ]);

    $dates = QuotaPeriodService::forMember(
        $member,
        $quotaType
    );

    expect($dates['period_start'])->toBe($expectedStart)
        ->and($dates['period_end'])->toBe($expectedEnd)
        ->and($dates['due_date'])->toBe(
            Carbon::parse($expectedStart)
                ->addDays(15)
                ->toDateString()
        );
})->with([
    'anual actual' => [
        PaymentPeriod::Anual,
        '2026-01-01',
        '2026-01-01',
        '2026-12-31',
    ],
    'anual futuro' => [
        PaymentPeriod::Anual,
        '2027-01-01',
        '2027-01-01',
        '2027-12-31',
    ],
    'semestral futuro' => [
        PaymentPeriod::Semestral,
        '2027-07-01',
        '2027-07-01',
        '2027-12-31',
    ],
    'trimestral futuro' => [
        PaymentPeriod::Trimestral,
        '2027-04-01',
        '2027-04-01',
        '2027-06-30',
    ],
    'mensual futuro' => [
        PaymentPeriod::Mensual,
        '2027-02-01',
        '2027-02-01',
        '2027-02-28',
    ],
    'mensual bisiesto' => [
        PaymentPeriod::Mensual,
        '2028-02-01',
        '2028-02-01',
        '2028-02-29',
    ],
]);

test('una referencia explicita tiene prioridad sobre la del tipo de cuota', function () {
    $member = new Member([
        'joined_at' => '2024-01-01',
    ]);

    $quotaType = new QuotaType([
        'period_type' => PaymentPeriod::Anual,
        'period_reference_date' => '2027-01-01',
        'align_period_start' => true,
        'grace_days' => 15,
    ]);

    $dates = QuotaPeriodService::forMember(
        $member,
        $quotaType,
        referenceDate: Carbon::parse('2028-01-01')
    );

    expect($dates['period_start'])->toBe('2028-01-01')
        ->and($dates['period_end'])->toBe('2028-12-31');
});

test('una cuota sin referencia utiliza la fecha actual', function () {
    $this->travelTo(
        Carbon::parse('2026-12-12 12:00:00')
    );

    $member = new Member([
        'joined_at' => '2024-01-01',
    ]);

    $quotaType = new QuotaType([
        'period_type' => PaymentPeriod::Anual,
        'period_reference_date' => null,
        'align_period_start' => true,
        'grace_days' => 15,
    ]);

    $dates = QuotaPeriodService::forMember(
        $member,
        $quotaType
    );

    expect($dates['period_start'])->toBe('2026-01-01')
        ->and($dates['period_end'])->toBe('2026-12-31');
});
