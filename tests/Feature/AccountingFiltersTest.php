<?php

use App\Enums\EventType;
use App\Enums\PaymentPeriod;
use App\Enums\QuotaStatus;
use App\Enums\RegistrationStatus;
use App\Enums\RegistrationType;
use App\Enums\TransactionSourceType;
use App\Enums\TransactionType;
use App\Models\Event;
use App\Models\Member;
use App\Models\Quota;
use App\Models\QuotaType;
use App\Models\Registration;
use App\Models\Transaction;
use App\Services\EventRegistrationCsv;
use App\Services\TransactionFilters;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

test('filtra cuotas por tipo y periodo real independientemente de fecha contable', function () {
    $member = Member::factory()->create();
    $type = QuotaType::factory()->create(['period_type' => PaymentPeriod::Anual]);
    $otherType = QuotaType::factory()->create(['period_type' => PaymentPeriod::Anual]);
    $create = function ($quotaType, $year) use ($member) {
        $quota = Quota::query()->create([
            'member_id' => $member->id, 'quota_type_id' => $quotaType->id,
            'period_start' => "$year-01-01", 'period_end' => "$year-12-31",
            'amount' => 30, 'status' => QuotaStatus::Pendiente,
        ]);

        return Transaction::factory()->create([
            'reference_type' => Quota::class, 'reference_id' => $quota->id,
            'source_type' => TransactionSourceType::Cuota, 'type' => TransactionType::Ingreso,
            'date' => '2026-02-01', 'amount' => 30,
        ]);
    };
    $expected = $create($type, 2025);
    $create($type, 2026);
    $create($otherType, 2024);
    $refund = Transaction::factory()->create([
        'reference_type' => Quota::class, 'reference_id' => $expected->reference_id,
        'source_type' => TransactionSourceType::ReembolsoCuota, 'type' => TransactionType::Gasto,
        'date' => '2026-03-01', 'amount' => 30,
    ]);
    $data = ['group' => 'cuotas', 'quota_type_id' => $type->id, 'period' => '2025-01-01|2025-12-31'];
    expect(TransactionFilters::origin(Transaction::query()->root(), $data)->orderBy('id')->pluck('id')->all())
        ->toBe([$expected->id, $refund->id]);
    expect(TransactionFilters::periodOptions($type->id))->toHaveKey('2025-01-01|2025-12-31');
});

test('al cambiar origen se ignoran los detalles incompatibles', function () {
    $manual = Transaction::factory()->create(['source_type' => TransactionSourceType::Manual]);
    Transaction::factory()->create(['source_type' => TransactionSourceType::Cuota]);
    expect(TransactionFilters::origin(Transaction::query()->root(), [
        'group' => 'manual', 'quota_type_id' => 123, 'event_id' => 456, 'kind' => 'recargo',
    ])->pluck('id')->all())->toBe([$manual->id]);
});

test('exportacion de evento contiene importes espanoles y totales', function () {
    $event = new Event(['event_type' => EventType::Venta, 'name' => 'Lotería']);
    $registration = new Registration([
        'registration_number' => 'VNT-1', 'registration_type' => RegistrationType::Socio,
        'status' => RegistrationStatus::Pendiente,
        'amount' => 1250.50, 'discount_amount' => 3, 'surcharge_amount' => 6,
        'member_quantity' => 1, 'companion_quantity' => 0, 'non_member_quantity' => 2,
    ]);
    $registration->setRelation('member', null)->setRelation('sponsorMember', null);
    $response = EventRegistrationCsv::download($event, collect([$registration]));
    ob_start();
    try {
        $response->sendContent();
        $csv = ob_get_contents();
    } finally {
        ob_end_clean();
    }
    expect($csv)->toContain('1.250,50;6,00;3,00;1.253,50')
        ->toContain('TOTALES;;;;;1;0;2;1.250,50;6,00;3,00;1.253,50');
});

test('exportacion ordena socios antes de otros participantes por apellidos y nombre', function () {
    $event = new Event(['name' => 'Salida']);
    $make = function ($number, $type, $first, $last) {
        $record = new Registration([
            'registration_number' => $number, 'registration_type' => $type,
            'status' => RegistrationStatus::Pendiente,
            'amount' => 10, 'discount_amount' => 0, 'surcharge_amount' => 0,
        ]);
        $record->setRelation('member', new Member(['first_name' => $first, 'last_name' => $last]));
        $record->setRelation('sponsorMember', $type === RegistrationType::Acompanante
            ? new Member(['first_name' => 'Luis', 'last_name' => 'Vidal']) : null);

        return $record;
    };
    $type = RegistrationType::class;
    $records = collect([
        $make('N1', $type::NoSocio, 'Ana', 'Alonso'),
        $make('S2', $type::Socio, 'Zoe', 'Vidal'),
        $make('A1', $type::Acompanante, 'Eva', 'Zamora'),
        $make('S1', $type::Socio, 'Ana', 'Vidal'),
        $make('S0', $type::Socio, 'Luis', 'Gil'),
    ]);
    $response = EventRegistrationCsv::download($event, $records);
    ob_start();
    try {
        $response->sendContent();
        $csv = ob_get_contents();
    } finally {
        ob_end_clean();
    }
    $rows = array_map(fn ($line) => str_getcsv($line, ';', '"', ''), explode("\n", trim($csv)));
    $data = array_values(array_filter($rows, fn ($row) => in_array($row[0], ['S0', 'S1', 'S2', 'N1', 'A1'], true)));
    expect(array_column($data, 0))->toBe(['S0', 'S1', 'S2', 'N1', 'A1'])
        ->and(array_column($data, 1))->toBe(['Gil, Luis', 'Vidal, Ana', 'Vidal, Zoe', 'Alonso, Ana', 'Zamora, Eva'])
        ->and($data[4][3])->toBe('Vidal, Luis')
        ->and($csv)->toContain('TOTALES;;;;;50,00;0,00;0,00;50,00');
});
