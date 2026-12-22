<?php

use App\Enums\MemberType;
use App\Enums\PaymentPeriod;
use App\Enums\QuotaStatus;
use App\Enums\RegistrationStatus;
use App\Enums\RegistrationType;
use App\Enums\TransactionSourceType;
use App\Enums\TransactionType;
use App\Filament\Resources\Associations\Pages\EditAssociation;
use App\Models\Association;
use App\Models\Event;
use App\Models\Member;
use App\Models\Quota;
use App\Models\QuotaType;
use App\Models\Registration;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-12-15 12:00:00'));

    $this->association = Association::factory()->create([
        'receipt_number_mask' => '{Y:2}-{N:4}',
        'last_member_number' => 0,
        'last_receipt_number' => 0,
    ]);
});

function numberingAuditQuota(?string $receipt = null): Quota
{
    $member = Member::factory()->create();

    $type = QuotaType::factory()->create([
        'period_type' => PaymentPeriod::Mensual,
        'period_reference_date' => null,
        'align_period_start' => false,
    ]);

    $quota = Quota::create([
        'member_id' => $member->id,
        'quota_type_id' => $type->id,
        'period_start' => now()->startOfMonth(),
        'period_end' => now()->endOfMonth(),
        'due_date' => now()->addMonth(),
        'amount' => 60,
        'status' => QuotaStatus::Pendiente,
    ]);

    // Datos históricos ficticios para probar la numeración
    // independientemente del proceso de cobro.
    if ($receipt !== null) {
        DB::table('quotas')
            ->where('id', $quota->id)
            ->update([
                'receipt_number' => $receipt,
                'status' => QuotaStatus::Cancelada->value,
            ]);
    }

    return $quota->refresh();
}

function numberingAuditTransaction(array $attributes = []): int
{
    return DB::table('transactions')->insertGetId(array_merge([
        'type' => TransactionType::Ingreso->value,
        'source_type' => TransactionSourceType::Manual->value,
        'amount' => 25,
        'date' => now()->toDateString(),
        'description' => 'Movimiento ficticio de numeración',
        'payment_method' => 'Transferencia',
        'receipt_number' => null,
        'parent_transaction_id' => null,
        'created_at' => now(),
        'updated_at' => now(),
    ], $attributes));
}

function numberingAuditRegistration(string $code): Registration
{
    $event = Event::factory()->create([
        'event_code' => $code,
        'start_date' => now()->addWeek(),
        'end_date' => now()->addWeek()->addHours(2),
        'registration_deadline' => now()->addDays(3),
        'base_price' => 25,
        'member_discount' => 0,
        'companion_discount' => 0,
        'companion_surcharge' => 0,
        'non_member_surcharge' => 0,
    ]);

    $member = Member::create([
        'first_name' => 'Persona',
        'last_name' => 'Prueba',
        'member_type' => MemberType::NoSocio,
    ]);

    return Registration::create([
        'event_id' => $event->id,
        'member_id' => $member->id,
        'registration_type' => RegistrationType::NoSocio,
        'status' => RegistrationStatus::Pendiente,
    ])->refresh();
}

test('la base de datos rechaza numeros completos de inscripcion duplicados', function () {
    $first = numberingAuditRegistration('EVT-2026-9001');
    $second = numberingAuditRegistration('EVT-2026-9002');

    $original = $second->registration_number;

    expect($first->registration_number)->not->toBe($original);

    expect(fn () => DB::table('registrations')
        ->where('id', $second->id)
        ->update([
            'registration_number' => $first->registration_number,
        ]))
        ->toThrow(
            QueryException::class,
            'UNIQUE constraint failed: registrations.registration_number'
        );

    expect($second->refresh()->registration_number)
        ->toBe($original);
});

test('la base de datos rechaza recibos de cuota duplicados', function () {
    $first = numberingAuditQuota('26-0040');
    $second = numberingAuditQuota();

    expect(fn () => DB::table('quotas')
        ->where('id', $second->id)
        ->update([
            'receipt_number' => $first->receipt_number,
        ]))
        ->toThrow(
            QueryException::class,
            'UNIQUE constraint failed: quotas.receipt_number'
        );

    expect($second->refresh()->receipt_number)->toBeNull();
});

test('se permiten varias cuotas pendientes sin numero de recibo', function () {
    numberingAuditQuota();
    numberingAuditQuota();
    numberingAuditQuota();

    expect(Quota::query()->whereNull('receipt_number')->count())
        ->toBe(3);
});

test('un ingreso y un gasto manual no pueden compartir numero de recibo', function () {
    numberingAuditTransaction([
        'receipt_number' => '26-0040',
    ]);

    expect(fn () => numberingAuditTransaction([
        'type' => TransactionType::Gasto->value,
        'receipt_number' => '26-0040',
    ]))->toThrow(
        QueryException::class,
        'UNIQUE constraint failed: transactions.receipt_number'
    );

    expect(DB::table('transactions')
        ->where('receipt_number', '26-0040')
        ->count())->toBe(1);
});

test('se conservan los movimientos manuales historicos sin recibo', function () {
    numberingAuditTransaction();
    numberingAuditTransaction();

    numberingAuditTransaction(['receipt_number' => '']);
    numberingAuditTransaction(['receipt_number' => '']);

    expect(DB::table('transactions')->count())->toBe(4);
});

test('los ingresos automaticos devoluciones y partidas pueden compartir recibo', function () {
    $parent = numberingAuditTransaction([
        'source_type' => TransactionSourceType::Cuota->value,
        'receipt_number' => '26-0040',
    ]);

    numberingAuditTransaction([
        'type' => TransactionType::Gasto->value,
        'source_type' => TransactionSourceType::ReembolsoCuota->value,
        'receipt_number' => '26-0040',
    ]);

    numberingAuditTransaction([
        'parent_transaction_id' => $parent,
        'receipt_number' => '26-0040',
    ]);

    expect(DB::table('transactions')
        ->where('receipt_number', '26-0040')
        ->count())->toBe(3);
});

test('el generador recupera el maximo historico de cuotas canceladas', function () {
    $quota = numberingAuditQuota('25-0075');

    $this->association->update([
        'last_receipt_number' => 10,
    ]);

    expect(Association::nextReceiptNumber())->toBe('26-0076')
        ->and($this->association->refresh()->last_receipt_number)
        ->toBe(76)
        ->and($quota->refresh()->receipt_number)
        ->toBe('25-0075');
});

test('el generador recupera el maximo historico de movimientos manuales', function () {
    numberingAuditQuota('26-0075');

    numberingAuditTransaction([
        'receipt_number' => '2025-0090',
    ]);

    expect(Association::nextReceiptNumber())->toBe('26-0091')
        ->and($this->association->refresh()->last_receipt_number)
        ->toBe(91);
});

test('el generador respeta los recibos conservados solo en movimientos historicos', function () {
    numberingAuditTransaction([
        'type' => TransactionType::Gasto->value,
        'source_type' => TransactionSourceType::ReembolsoCuota->value,
        'receipt_number' => '25-0120',
    ]);

    expect(Association::nextReceiptNumber())->toBe('26-0121')
        ->and($this->association->refresh()->last_receipt_number)
        ->toBe(121);
});

test('la numeracion de eventos y ventas no altera el contador general', function () {
    numberingAuditTransaction([
        'source_type' => TransactionSourceType::InscripcionEvento->value,
        'receipt_number' => 'EVT-2026-0001-9999',
    ]);

    numberingAuditTransaction([
        'source_type' => TransactionSourceType::InscripcionEspecial->value,
        'receipt_number' => 'VNT-2026-0001-9999',
    ]);

    expect(Association::nextReceiptNumber())->toBe('26-0001')
        ->and($this->association->refresh()->last_receipt_number)
        ->toBe(1);
});

test('las mascaras admitidas conservan el correlativo historico', function (
    string $mask,
    string $expected
) {
    $quota = numberingAuditQuota('25-0064');

    $this->association->update([
        'receipt_number_mask' => $mask,
    ]);

    expect(Association::nextReceiptNumber())->toBe($expected)
        ->and($this->association->refresh()->last_receipt_number)
        ->toBe(65)
        ->and($quota->refresh()->receipt_number)
        ->toBe('25-0064');
})->with([
    'formato actual' => ['{Y:2}-{N:4}', '26-0065'],
    'formato clasico' => ['{YYYY}-{NNNN}', '2026-0065'],
    'formato mixto anual' => ['{YYYY}-{N:4}', '2026-0065'],
    'formato mixto numerico' => ['{Y:2}-{NNNN}', '26-0065'],
    'seis posiciones' => ['{Y:4}-{N:6}', '2026-000065'],
]);

test('el modelo rechaza mascaras invalidas', function (string $mask) {
    expect(fn () => $this->association->update([
        'receipt_number_mask' => $mask,
    ]))->toThrow(ValidationException::class);

    expect($this->association->refresh()->receipt_number_mask)
        ->toBe('{Y:2}-{N:4}');
})->with([
    'anio cero' => '{Y:0}-{N:4}',
    'anio excesivo' => '{Y:5}-{N:4}',
    'secuencia cero' => '{Y:2}-{N:0}',
    'secuencia excesiva' => '{Y:2}-{N:999}',
    'texto adicional' => 'REC-{Y:2}-{N:4}',
]);

test('el modelo rechaza contadores negativos o fraccionarios', function (
    string $field,
    mixed $value
) {
    expect(fn () => $this->association->update([
        $field => $value,
    ]))->toThrow(ValidationException::class);

    expect($this->association->refresh()->getAttribute($field))
        ->toBe(0);
})->with([
    'socio negativo' => ['last_member_number', -1],
    'socio decimal' => ['last_member_number', 1.5],
    'recibo negativo' => ['last_receipt_number', -1],
    'recibo decimal' => ['last_receipt_number', 1.5],
]);

test('guardar una configuracion desactualizada no sobrescribe los contadores', function () {
    $this->actingAs(User::factory()->create([
        'is_admin' => true,
    ]));

    $component = Livewire::test(EditAssociation::class, [
        'record' => $this->association->getRouteKey(),
    ]);

    DB::table('associations')
        ->where('id', $this->association->id)
        ->update([
            'last_member_number' => 225,
            'last_receipt_number' => 65,
        ]);

    $component
        ->set('data.name', 'ASOCIACION DE PRUEBA')
        ->set('data.last_member_number', 0)
        ->set('data.last_receipt_number', 0)
        ->call('save')
        ->assertHasNoFormErrors();

    $this->association->refresh();

    expect($this->association->name)
        ->toBe('ASOCIACION DE PRUEBA')
        ->and($this->association->last_member_number)
        ->toBe(225)
        ->and($this->association->last_receipt_number)
        ->toBe(65);
});

test('el agotamiento del contador no permite generar un recibo incorrecto', function () {
    $this->association->update([
        'last_receipt_number' => PHP_INT_MAX,
    ]);

    expect(fn () => Association::nextReceiptNumber())
        ->toThrow(ValidationException::class);

    expect($this->association->refresh()->last_receipt_number)
        ->toBe(PHP_INT_MAX);
});
