<?php

use App\Enums\EventStatus;
use App\Enums\EventType;
use App\Enums\MemberStatus;
use App\Enums\MemberType;
use App\Enums\PaymentMethod;
use App\Enums\RegistrationStatus;
use App\Enums\RegistrationType;
use App\Enums\TransactionSourceType;
use App\Enums\TransactionType;
use App\Filament\Resources\Registrations\Pages\CreateRegistration;
use App\Filament\Resources\Registrations\Pages\ViewRegistration;
use App\Models\Association;
use App\Models\Event;
use App\Models\Member;
use App\Models\Registration;
use App\Models\Transaction;
use App\Models\User;
use App\Services\EventRegistrationCsv;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

beforeEach(function () {
    Association::factory()->create(['payment_methods' => [PaymentMethod::Efectivo]]);
    $this->administrator = User::factory()->create(['is_admin' => true]);
    $this->actingAs($this->administrator);
    $this->event = Event::factory()->create([
        'event_type' => EventType::Evento,
        'status' => EventStatus::Abierto,
        'start_date' => now()->addWeek(),
        'end_date' => now()->addWeek()->addHours(2),
        'registration_deadline' => now()->addDays(3),
        'base_price' => '20.00',
        'member_discount' => '3.00',
        'companion_discount' => '2.00',
        'companion_surcharge' => '5.00',
        'non_member_surcharge' => '8.00',
        'max_companions_per_member' => 1,
        'max_member_units' => 1,
        'max_companion_units' => 1,
    ]);
    $this->member = Member::factory()->create(['member_type' => MemberType::Socio, 'status' => MemberStatus::Activo]);
    $this->outsider = Member::factory()->create(['member_type' => MemberType::NoSocio, 'status' => MemberStatus::Pendiente]);
    $this->data = [
        'event_id' => $this->event->id,
        'member_id' => $this->member->id,
        'registration_type' => RegistrationType::Socio,
        'status' => RegistrationStatus::Pendiente,
        'is_invitation' => true,
    ];
});

test('una invitación conserva las tarifas de cada participante y no genera transacciones', function (RegistrationType $type, string $discount, string $surcharge, string $waived) {
    $record = Registration::create(array_replace($this->data, [
        'member_id' => $type === RegistrationType::Socio ? $this->member->id : $this->outsider->id,
        'registration_type' => $type,
        'sponsor_member_id' => $type === RegistrationType::Acompanante ? $this->member->id : null,
        'status' => RegistrationStatus::Confirmada,
        'payment_method' => 'Efectivo',
        'amount' => '1.00',
        'surcharge_amount' => '0.00',
        'discount_amount' => '0.00',
    ]))->refresh();

    expect($record->is_invitation)->toBeTrue()
        ->and($record->invitation_reason)->toBeNull()
        ->and($record->invited_by)->toBe($this->administrator->id)
        ->and($record->amount)->toBe('20.00')
        ->and($record->discount_amount)->toBe($discount)
        ->and($record->surcharge_amount)->toBe($surcharge)
        ->and($record->invitation_amount)->toBe($waived)
        ->and($record->total_amount)->toBe('0.00')
        ->and($record->payment_method)->toBeNull()
        ->and($record->paid_at)->not->toBeNull()
        ->and($record->registration_number)->not->toBeNull()
        ->and($record->transactions()->count())->toBe(0)
        ->and($record->canPrintReceipt())->toBeTrue()
        ->and($record->canPrintRefundReceipt())->toBeFalse();
})->with([
    'socio' => [RegistrationType::Socio, '3.00', '0.00', '17.00'],
    'acompañante' => [RegistrationType::Acompanante, '2.00', '5.00', '23.00'],
    'no socio' => [RegistrationType::NoSocio, '0.00', '8.00', '28.00'],
]);

test('invitación pendiente se confirma sin pago y se cancela sin devolución', function () {
    $record = Registration::create($this->data + ['invitation_reason' => '  Invitación de cortesía  ']);
    expect($record->invitation_reason)->toBe('Invitación de cortesía')
        ->and($record->paid_at)->toBeNull()->and($record->payment_method)->toBeNull()
        ->and($record->canPrintReceipt())->toBeFalse();

    $this->event->update(['base_price' => '30.00']);
    $record->confirm(null);
    expect($record->status)->toBe(RegistrationStatus::Confirmada)
        ->and($record->invitation_amount)->toBe('17.00')
        ->and($record->total_amount)->toBe('0.00')
        ->and($record->transactions()->count())->toBe(0)
        ->and($record->canPrintReceipt())->toBeTrue();
    $confirmedAt = $record->getRawOriginal('paid_at');
    $record->confirm('Efectivo');
    expect($record->getRawOriginal('paid_at'))->toBe($confirmedAt)
        ->and($record->payment_method)->toBeNull();

    foreach (['full', 'association', 'member'] as $type) {
        $this->get(route('registrations.receipt.show', ['registration' => $record->id, 'type' => $type]))->assertOk();
    }
    $record->update(['status' => RegistrationStatus::Cancelada]);
    expect($record->refresh()->canPrintReceipt())->toBeFalse()
        ->and($record->canPrintRefundReceipt())->toBeFalse()
        ->and($record->transactions()->count())->toBe(0);
});

test('los totales SQL y CSV distinguen la invitación de una inscripción de pago', function () {
    $invitation = Registration::create(array_replace($this->data, ['status' => RegistrationStatus::Confirmada]));
    $paid = Registration::create(array_replace($this->data, [
        'member_id' => $this->outsider->id,
        'registration_type' => RegistrationType::NoSocio,
        'status' => RegistrationStatus::Confirmada,
        'is_invitation' => false,
        'payment_method' => 'Efectivo',
    ]));
    $summary = DB::table('registrations')->where('event_id', $this->event->id)
        ->selectRaw('SUM('.Registration::TOTAL_AMOUNT_SQL.') as total, SUM('.Registration::INVITATION_AMOUNT_SQL.') as waived')->first();
    expect((float) $summary->total)->toBe(28.0)
        ->and((float) $summary->waived)->toBe(17.0)
        ->and($paid->total_amount)->toBe('28.00')
        ->and($paid->transactions()->root()->sole()->amount)->toBe('28.00')
        ->and($invitation->transactions()->count())->toBe(0);

    $response = EventRegistrationCsv::download($this->event, collect([$invitation, $paid]));
    ob_start();
    try {
        $response->sendContent();
        $csv = ob_get_contents();
    } finally {
        ob_end_clean();
    }
    expect($csv)->toContain('Importe exento')
        ->toContain('Invitación (sin cobro)')
        ->toContain('20,00;0,00;3,00;0,00')
        ->toContain('TOTALES;;;;;40,00;8,00;3,00;28,00');
});

test('no se puede modificar la gratuidad de inscripciones ya registradas', function () {
    $record = Registration::create($this->data);
    expect(fn () => $record->update(['is_invitation' => false]))->toThrow(ValidationException::class);
    expect(fn () => $record->refresh()->update(['invitation_reason' => 'cambiada']))->toThrow(ValidationException::class);
    $record->refresh()->confirm(null);
    expect(fn () => $record->update(['is_invitation' => false]))->toThrow(ValidationException::class);
    expect($record->refresh()->is_invitation)->toBeTrue()->and($record->transactions()->count())->toBe(0);
});

test('invitaciones no evitan las reglas de duplicados, patrocinadores ni ventas especiales', function () {
    Registration::create($this->data);
    expect(fn () => Registration::create($this->data))->toThrow(ValidationException::class);
    expect(fn () => Registration::create(array_replace($this->data, [
        'member_id' => $this->outsider->id,
        'registration_type' => RegistrationType::Acompanante,
        'sponsor_member_id' => null,
    ])))->toThrow(ValidationException::class);
    $sale = Event::factory()->create([
        'event_type' => EventType::Venta,
        'start_date' => now()->addWeek(),
        'end_date' => now()->addWeek()->addHours(2),
        'registration_deadline' => now()->addDays(3),
        'max_companion_units' => 1,
        'max_member_units' => 1,
    ]);
    expect(fn () => Registration::create(array_replace($this->data, ['event_id' => $sale->id, 'member_quantity' => 1])))->toThrow(ValidationException::class);
    expect(Registration::query()->count())->toBe(1);
});

test('el formulario recalcula una invitación y permite guardarla sin motivo ni método de pago', function () {
    $form = Livewire::test(CreateRegistration::class)
        ->set('data.event_id', $this->event->id)
        ->set('data.registration_type', RegistrationType::Socio->value)
        ->set('data.member_id', $this->member->id);
    expect((float) $form->get('data.total_amount'))->toBe(17.0);
    $form->set('data.is_invitation', true);
    expect((float) $form->get('data.total_amount'))->toBe(0.0);
    $form->set('data.is_invitation', false);
    expect((float) $form->get('data.total_amount'))->toBe(17.0);
    $form->set('data.is_invitation', true)
        ->set('data.status', RegistrationStatus::Pendiente->value)
        ->call('create')
        ->assertHasNoFormErrors();
    $record = Registration::query()->sole();
    expect($record->is_invitation)->toBeTrue()->and($record->invitation_reason)->toBeNull();
    Livewire::test(ViewRegistration::class, ['record' => $record->id])
        ->callAction('confirm');
    expect($record->refresh()->status)->toBe(RegistrationStatus::Confirmada)
        ->and($record->payment_method)->toBeNull()
        ->and($record->transactions()->count())->toBe(0);
});

test('una invitación incoherente no genera justificantes ni devoluciones', function () {
    $record = Registration::create(array_replace($this->data, ['status' => RegistrationStatus::Confirmada]));
    $record->transactions()->create([
        'type' => TransactionType::Ingreso,
        'source_type' => TransactionSourceType::InscripcionEvento,
        'amount' => '1.00',
        'date' => now(),
        'description' => 'Movimiento incoherente de prueba',
        'payment_method' => 'Efectivo',
        'receipt_number' => $record->registration_number,
    ]);
    expect($record->canPrintReceipt())->toBeFalse()
        ->and(fn () => $record->update(['status' => RegistrationStatus::Cancelada]))->toThrow(ValidationException::class)
        ->and($record->refresh()->status)->toBe(RegistrationStatus::Confirmada)
        ->and(Transaction::query()->count())->toBe(1);
});
