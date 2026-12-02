<?php

use App\Enums\EventType;
use App\Enums\MemberStatus;
use App\Enums\MemberType;
use App\Enums\PaymentMethod;
use App\Enums\RegistrationStatus;
use App\Enums\RegistrationType;
use App\Enums\TransactionSourceType;
use App\Enums\TransactionType;
use App\Filament\Resources\Registrations\Pages\CreateRegistration;
use App\Models\Association;
use App\Models\Event;
use App\Models\Member;
use App\Models\Registration;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->event = Event::factory()->create([
        'event_type' => EventType::Evento,
        'base_price' => 20,
        'member_discount' => 3,
        'companion_discount' => 2,
        'companion_surcharge' => 1,
        'non_member_surcharge' => 3,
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
        'payment_method' => 'Efectivo',
    ];
});

test('evento aplica bonificación de socio y conserva el histórico y los ingresos netos', function () {
    $registration = Registration::create($this->data + ['amount' => 1, 'discount_amount' => 0]);
    expect($registration->amount)->toBe('20.00')
        ->and($registration->discount_amount)->toBe('3.00')
        ->and($registration->total_amount)->toBe('17.00');
    $this->event->update(['member_discount' => 5]);
    $registration->confirm('Efectivo');
    expect($registration->refresh()->total_amount)->toBe('17.00')
        ->and($registration->transactions()->root()->value('amount'))->toBe('17.00')
        ->and($registration->transactions()->where('source_type', TransactionSourceType::BaseInscripcionEvento->value)->value('amount'))->toBe('17.00');
    $registration->update(['status' => RegistrationStatus::Cancelada]);
    expect($registration->transactions()->root()->where('type', TransactionType::Gasto->value)->value('amount'))->toBe('17.00');
});

test('acompañante bonificado y no socio tienen tarifas independientes', function () {
    $companion = Registration::create(array_replace($this->data, [
        'member_id' => $this->outsider->id,
        'registration_type' => RegistrationType::Acompanante,
        'sponsor_member_id' => $this->member->id,
    ]));
    expect($companion->total_amount)->toBe('19.00');
    $other = Member::factory()->create(['member_type' => MemberType::NoSocio, 'status' => MemberStatus::Pendiente]);
    $nonMember = Registration::create(array_replace($this->data, ['member_id' => $other->id, 'registration_type' => RegistrationType::NoSocio, 'discount_amount' => 10]));
    expect($nonMember->total_amount)->toBe('23.00')->and($nonMember->discount_amount)->toBe('0.00');
});

test('venta acumula bonificaciones y recargos y conserva el desglose histórico', function () {
    $this->event->update(['event_type' => EventType::Venta, 'companion_discount' => 0, 'companion_surcharge' => 0]);
    $sale = Registration::create($this->data + ['member_quantity' => 1, 'companion_quantity' => 1, 'non_member_quantity' => 2]);
    expect($sale->amount)->toBe('80.00')->and($sale->discount_amount)->toBe('3.00')
        ->and($sale->surcharge_amount)->toBe('6.00')->and($sale->total_amount)->toBe('83.00');
    $this->event->update(['member_discount' => 1, 'companion_discount' => 4]);
    $sale->confirm('Efectivo');
    $sale->refresh();
    expect($sale->saleLines()[0]['price'])->toEqual(17)
        ->and($sale->saleLines()[1]['price'])->toEqual(20)
        ->and($sale->transactions()->root()->value('amount'))->toBe('83.00')
        ->and($sale->transactions()->where('source_type', TransactionSourceType::BaseEspecial->value)->value('amount'))->toBe('77.00')
        ->and($sale->transactions()->where('source_type', TransactionSourceType::RecargoEspecial->value)->value('amount'))->toBe('6.00');
    $sale->update(['status' => RegistrationStatus::Cancelada]);
    expect($sale->transactions()->root()->where('type', TransactionType::Gasto->value)->value('amount'))->toBe('83.00');
});

test('bonificación inválida se rechaza y una inscripción gratuita no genera ingreso', function () {
    expect(fn () => $this->event->update(['member_discount' => 21]))->toThrow(ValidationException::class);
    $this->event->refresh();
    expect(fn () => $this->event->update(['member_discount' => -1]))->toThrow(ValidationException::class);
    $this->event->refresh()->update(['member_discount' => 20]);
    $registration = Registration::create(array_replace($this->data, ['status' => RegistrationStatus::Confirmada]));
    expect($registration->total_amount)->toBe('0.00')->and($registration->transactions()->count())->toBe(0);
});

test('una inscripción previa sin descuento conserva sus importes al configurar bonificaciones', function () {
    $this->event->update(['member_discount' => 0]);
    $registration = Registration::create($this->data);
    $this->event->update(['member_discount' => 3]);
    $registration->confirm('Efectivo');
    expect($registration->refresh()->total_amount)->toBe('20.00')->and($registration->discount_amount)->toBe('0.00');
});

test('formulario de evento muestra y recalcula las bonificaciones por tipo de inscripción', function () {
    $this->actingAs(User::factory()->create(['is_admin' => true]));
    Association::factory()->create(['payment_methods' => [PaymentMethod::Efectivo]]);
    $form = Livewire::test(CreateRegistration::class)
        ->set('data.event_id', $this->event->id)
        ->set('data.registration_type', RegistrationType::Socio->value);
    expect((float) $form->get('data.discount_amount'))->toBe(3.0)->and((float) $form->get('data.total_amount'))->toBe(17.0);
    $form->set('data.registration_type', RegistrationType::Acompanante->value);
    expect((float) $form->get('data.discount_amount'))->toBe(2.0)->and((float) $form->get('data.total_amount'))->toBe(19.0);
    $form->set('data.registration_type', RegistrationType::NoSocio->value);
    expect((float) $form->get('data.discount_amount'))->toBe(0.0)->and((float) $form->get('data.total_amount'))->toBe(23.0);
});
