<?php

use App\Enums\EventStatus;
use App\Enums\EventType;
use App\Enums\MemberType;
use App\Enums\RegistrationStatus;
use App\Enums\RegistrationType;
use App\Enums\TransactionSourceType;
use App\Enums\TransactionType;
use App\Models\Association;
use App\Models\Event;
use App\Models\Member;
use App\Models\Registration;
use App\Models\Transaction;
use App\Models\User;
use App\Services\TransactionReceiptService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\View;

beforeEach(function () {
    Association::factory()->create([
        'last_member_number' => 224,
        'last_receipt_number' => 64,
        'receipt_number_mask' => '{Y:2}-{N:4}',
    ]);
    $this->actingAs(User::factory()->create(['is_admin' => true]));
});

function registrationReceiptFixture(
    bool $sale = false,
    bool $confirmed = true,
    bool $cancelled = false,
    string $base = '25.00',
    string $extra = '5.00'
): Registration {
    $event = Event::factory()->create([
        'event_code' => null,
        'event_type' => $sale ? EventType::Venta : EventType::Evento,
        'status' => EventStatus::Abierto,
        'start_date' => now()->addWeek(),
        'end_date' => now()->addWeek()->addHours(2),
        'registration_deadline' => now()->addDays(3),
        'base_price' => $base,
        'member_discount' => '0.00',
        'companion_discount' => '0.00',
        'companion_surcharge' => '0.00',
        'non_member_surcharge' => $extra,
        'max_companions_per_member' => 1,
        'max_member_units' => 3,
        'max_companion_units' => 3,
        'last_registration_sequence' => 0,
    ]);
    $member = Member::create([
        'first_name' => 'AUDITORIA',
        'last_name' => 'JUSTIFICANTE',
        'member_type' => MemberType::NoSocio,
    ]);
    $registration = Registration::create([
        'event_id' => $event->id,
        'member_id' => $member->id,
        'registration_type' => RegistrationType::NoSocio,
        'status' => RegistrationStatus::Pendiente,
    ] + ($sale ? [
        'member_quantity' => 0,
        'companion_quantity' => 0,
        'non_member_quantity' => 1,
    ] : []));
    if ($confirmed) {
        $registration->confirm('Transferencia');
    }
    if ($cancelled) {
        $registration->refresh()->update(['status' => RegistrationStatus::Cancelada]);
    }

    return $registration->refresh();
}

function registrationReceiptRoot(Registration $registration, TransactionType $type): Transaction
{
    return $registration->transactions()->where('type', $type->value)
        ->whereNull('parent_transaction_id')->sole();
}

function registrationReceiptUrl(Registration $registration, string $type = 'full'): string
{
    return route('registrations.receipt.show', ['registration' => $registration->id, 'type' => $type]);
}

function registrationReceiptSnapshot(): array
{
    return [
        DB::table('registrations')->orderBy('id')->get()->toArray(),
        DB::table('transactions')->orderBy('id')->get()->toArray(),
        DB::table('associations')->orderBy('id')->get()->toArray(),
    ];
}

// Only use direct SQL to simulate damaged historical data in the test database.
function registrationReceiptDamage(Transaction $root, string $fault): void
{
    $base = $root->childTransactions()->where('amount', '25.00')->sole();
    $extra = $root->childTransactions()->where('amount', '5.00')->sole();
    $change = static fn (Transaction $movement, array $data) => DB::table('transactions')
        ->where('id', $movement->id)->update($data);

    switch ($fault) {
        case 'amount': $change($root, ['amount' => '30.01']);
            break;
        case 'receipt': $change($root, ['receipt_number' => 'INCORRECTO']);
            break;
        case 'method': $change($root, ['payment_method' => 'Efectivo']);
            break;
        case 'source': $change($root, ['source_type' => TransactionSourceType::InscripcionEspecial->value]);
            break;
        case 'base': $change($base, ['amount' => '25.01']);
            break;
        case 'swapped':
            $change($base, ['amount' => '5.00']);
            $change($extra, ['amount' => '25.00']);
            break;
        case 'missing': DB::table('transactions')->where('id', $extra->id)->delete();
            break;
        case 'reference': $change($extra, ['reference_id' => 999999]);
            break;
        case 'root-note': $change($root, ['notes' => 'Reembolso de transacción #999999']);
            break;
        case 'child-note': $change($extra, ['notes' => 'Reembolso de transacción #999999']);
            break;
        default: throw new InvalidArgumentException('Caso de prueba desconocido: '.$fault);
    }
}

test('correspondencia permite justificantes correctos de inscripcion y venta', function (bool $sale, bool $cancelled) {
    $registration = registrationReceiptFixture(sale: $sale, cancelled: $cancelled);
    $income = registrationReceiptRoot($registration, TransactionType::Ingreso);
    $before = registrationReceiptSnapshot();
    expect($registration->canPrintReceipt())->toBeTrue()
        ->and(TransactionReceiptService::canPrint($income))->toBeTrue()
        ->and($registration->canPrintRefundReceipt())->toBe($cancelled);
    $this->get(registrationReceiptUrl($registration))->assertOk();
    if ($cancelled) {
        $refund = registrationReceiptRoot($registration, TransactionType::Gasto);
        expect(TransactionReceiptService::canPrint($refund))->toBeTrue();
        $this->get(registrationReceiptUrl($registration, 'refund'))->assertOk();
    } else {
        expect($this->get(registrationReceiptUrl($registration, 'refund'))->status())->toBeIn([403, 404]);
    }
    $this->assertEquals($before, registrationReceiptSnapshot());
})->with([
    'inscripcion confirmada' => [false, false],
    'inscripcion cancelada' => [false, true],
    'venta confirmada' => [true, false],
    'venta cancelada' => [true, true],
]);

test('correspondencia conserva justificante gratuito sin movimientos', function (bool $sale) {
    $registration = registrationReceiptFixture(sale: $sale, base: '0.00', extra: '0.00');
    expect($registration->total_amount)->toBe('0.00')
        ->and($registration->transactions()->count())->toBe(0)
        ->and($registration->canPrintReceipt())->toBeTrue()
        ->and($registration->canPrintRefundReceipt())->toBeFalse();
    $this->get(registrationReceiptUrl($registration))->assertOk();
    expect($this->get(registrationReceiptUrl($registration, 'refund'))->status())->toBeIn([403, 404]);
})->with(['inscripcion gratuita' => [false], 'venta gratuita' => [true]]);

test('correspondencia no imprime registros sin confirmar', function (bool $cancelled) {
    $registration = registrationReceiptFixture(confirmed: false, cancelled: $cancelled);
    expect($registration->transactions()->count())->toBe(0)
        ->and($registration->canPrintReceipt())->toBeFalse()
        ->and($registration->canPrintRefundReceipt())->toBeFalse();
    expect($this->get(registrationReceiptUrl($registration))->status())->toBeIn([403, 404]);
    expect($this->get(registrationReceiptUrl($registration, 'refund'))->status())->toBeIn([403, 404]);
})->with(['pendiente' => [false], 'cancelada sin cobro' => [true]]);

test('correspondencia bloquea ambos justificantes por ingreso incoherente', function (string $fault) {
    $registration = registrationReceiptFixture(cancelled: true);
    $income = registrationReceiptRoot($registration, TransactionType::Ingreso);
    $refund = registrationReceiptRoot($registration, TransactionType::Gasto);
    registrationReceiptDamage($income, $fault);
    $before = registrationReceiptSnapshot();
    expect($registration->refresh()->canPrintReceipt())->toBeFalse()
        ->and($registration->canPrintRefundReceipt())->toBeFalse()
        ->and(TransactionReceiptService::canPrint($income->fresh()))->toBeFalse()
        ->and(TransactionReceiptService::canPrint($refund->fresh()))->toBeFalse();
    expect($this->get(registrationReceiptUrl($registration))->status())->toBeIn([403, 404]);
    expect($this->get(registrationReceiptUrl($registration, 'refund'))->status())->toBeIn([403, 404]);
    $this->assertEquals($before, registrationReceiptSnapshot());
})->with(['amount', 'receipt', 'method', 'source', 'base', 'swapped', 'missing', 'reference']);

test('correspondencia bloquea solo devolucion incoherente de venta', function (string $fault) {
    $registration = registrationReceiptFixture(sale: true, cancelled: true);
    $income = registrationReceiptRoot($registration, TransactionType::Ingreso);
    $refund = registrationReceiptRoot($registration, TransactionType::Gasto);
    registrationReceiptDamage($refund, $fault);
    $before = registrationReceiptSnapshot();
    expect($registration->refresh()->canPrintReceipt())->toBeTrue()
        ->and($registration->canPrintRefundReceipt())->toBeFalse()
        ->and(TransactionReceiptService::canPrint($income->fresh()))->toBeTrue()
        ->and(TransactionReceiptService::canPrint($refund->fresh()))->toBeFalse();
    $this->get(registrationReceiptUrl($registration))->assertOk();
    expect($this->get(registrationReceiptUrl($registration, 'refund'))->status())->toBeIn([403, 404]);
    $this->assertEquals($before, registrationReceiptSnapshot());
})->with(['amount', 'receipt', 'method', 'root-note', 'child-note', 'swapped', 'reference']);

test('correspondencia admite ingreso y devolucion con solo recargo', function () {
    $registration = registrationReceiptFixture(cancelled: true, base: '0.00', extra: '5.00');
    expect($registration->transactions()->count())->toBe(4)
        ->and($registration->canPrintReceipt())->toBeTrue()
        ->and($registration->canPrintRefundReceipt())->toBeTrue();
    $this->get(registrationReceiptUrl($registration))->assertOk();
    $this->get(registrationReceiptUrl($registration, 'refund'))->assertOk();
});

test('correspondencia bloquea justificante gratuito con movimiento inesperado', function () {
    $registration = registrationReceiptFixture(base: '0.00', extra: '0.00');
    $income = $registration->transactions()->create([
        'type' => TransactionType::Ingreso,
        'source_type' => TransactionSourceType::InscripcionEvento,
        'amount' => '0.01',
        'date' => now()->toDateString(),
        'description' => 'Movimiento ficticio incoherente',
        'receipt_number' => $registration->registration_number,
        'payment_method' => 'Transferencia',
    ]);
    expect($registration->canPrintReceipt())->toBeFalse()
        ->and(TransactionReceiptService::canPrint($income))->toBeFalse();
    expect($this->get(registrationReceiptUrl($registration))->status())->toBeIn([403, 404]);
});

test('correspondencia permite justificante gratuito historico sin fecha', function (bool $sale) {
    $registration = registrationReceiptFixture(
        sale: $sale,
        base: '0.00',
        extra: '0.00'
    );

    DB::table('registrations')
        ->where('id', $registration->id)
        ->update(['paid_at' => null]);

    $registration->refresh();

    $before = registrationReceiptSnapshot();

    expect($registration->paid_at)->toBeNull()
        ->and($registration->canPrintReceipt())->toBeTrue()
        ->and($registration->canPrintRefundReceipt())->toBeFalse();

    foreach (['full', 'association', 'member'] as $format) {
        $this->get(registrationReceiptUrl($registration, $format))
            ->assertOk();
    }

    $this->assertEquals($before, registrationReceiptSnapshot());
})->with([
    'inscripcion gratuita' => [false],
    'venta gratuita' => [true],
]);

test('correspondencia sigue bloqueando cobros sin fecha', function () {
    $registration = registrationReceiptFixture();

    DB::table('registrations')
        ->where('id', $registration->id)
        ->update(['paid_at' => null]);

    expect($registration->refresh()->canPrintReceipt())
        ->toBeFalse();

    $this->get(registrationReceiptUrl($registration))
        ->assertNotFound();
});

test('correspondencia utiliza la fecha contable de devolucion', function (bool $sale) {
    $registration = registrationReceiptFixture(
        sale: $sale,
        cancelled: true
    );

    $refund = registrationReceiptRoot(
        $registration,
        TransactionType::Gasto
    );

    $expectedDate = $refund->date->format('d/m/Y');

    DB::table('registrations')
        ->where('id', $registration->id)
        ->update([
            'updated_at' => now()->addDays(2)->toDateTimeString(),
        ]);

    $dates = [];

    View::composer([
        'documents.registrations.RegistrationRefundReceiptA4',
        'documents.registrations.RegistrationRefundReceiptA5',
    ], function ($view) use (&$dates): void {
        $dates[] = $view->getData()['refundDate'] ?? null;
    });

    $before = registrationReceiptSnapshot();

    foreach (['refund', 'refundA5'] as $format) {
        $this->get(registrationReceiptUrl($registration, $format))
            ->assertOk();
    }

    expect($dates)->not->toBeEmpty();

    foreach ($dates as $date) {
        expect($date)->toBe($expectedDate);
    }

    $this->assertEquals($before, registrationReceiptSnapshot());
})->with([
    'inscripcion' => [false],
    'venta' => [true],
]);
