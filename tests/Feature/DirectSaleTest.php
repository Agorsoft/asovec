<?php

use App\Enums\EventType;
use App\Enums\MemberStatus;
use App\Enums\MemberType;
use App\Enums\PaymentMethod;
use App\Enums\RegistrationStatus;
use App\Enums\RegistrationType;
use App\Enums\TransactionSourceType;
use App\Filament\Resources\Registrations\Pages\CreateRegistration;
use App\Filament\Resources\Registrations\Schemas\RegistrationForm;
use App\Models\Association;
use App\Models\Event;
use App\Models\Member;
use App\Models\Registration;
use App\Models\User;
use App\Services\DirectSaleService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->campaign = Event::factory()->create([
        'event_type' => EventType::Venta,
        'base_price' => 20,
        'companion_surcharge' => 1,
        'non_member_surcharge' => 3,
        'max_member_units' => 1,
        'max_companion_units' => 1,
    ]);
    $this->buyer = Member::factory()->create([
        'member_type' => MemberType::Socio,
        'status' => MemberStatus::Activo,
    ]);
    $this->saleData = [
        'event_id' => $this->campaign->id,
        'member_id' => $this->buyer->id,
        'registration_type' => RegistrationType::Socio,
        'status' => RegistrationStatus::Pendiente,
        'member_quantity' => 1,
        'companion_quantity' => 1,
        'non_member_quantity' => 2,
        'payment_method' => 'Efectivo',
    ];
});

test('una venta combina tarifas y el servidor recalcula los importes y conserva precios', function () {
    $sale = Registration::create(array_replace($this->saleData, ['amount' => 1, 'surcharge_amount' => 0]));
    expect($sale->amount)->toBe('80.00')
        ->and($sale->surcharge_amount)->toBe('7.00')
        ->and($sale->total_amount)->toBe('87.00')
        ->and($sale->registration_number)->toStartWith('VNT-')
        ->and($sale->sponsor_member_id)->toBeNull();

    $this->campaign->update(['base_price' => 30, 'companion_surcharge' => 8]);
    $sale->confirm('Efectivo');
    expect($sale->refresh()->total_amount)->toBe('87.00')
        ->and($sale->saleLines()[1]['price'])->toEqual(21)
        ->and($sale->transactions()->where('source_type', TransactionSourceType::InscripcionEspecial->value)->value('amount'))->toBe('87.00')
        ->and($sale->transactions()->where('source_type', TransactionSourceType::BaseEspecial->value)->value('amount'))->toBe('80.00')
        ->and($sale->transactions()->where('source_type', TransactionSourceType::RecargoEspecial->value)->value('amount'))->toBe('7.00');
});

test('las compras sucesivas respetan los cupos acumulados y las cancelaciones los liberan', function () {
    $first = Registration::create($this->saleData);
    expect(DirectSaleService::remaining($this->campaign, $this->buyer))->toBe(['member_quantity' => 0, 'companion_quantity' => 0]);
    expect(fn () => Registration::create($this->saleData))->toThrow(ValidationException::class);

    $second = Registration::create(array_replace($this->saleData, ['member_quantity' => 0, 'companion_quantity' => 0, 'non_member_quantity' => 3]));
    expect($second->total_amount)->toBe('69.00')->and($second->registration_sequence)->toBe(2);
    $first->confirm('Efectivo');
    $first->update(['status' => RegistrationStatus::Cancelada]);
    expect($first->transactions()->where('source_type', TransactionSourceType::ReembolsoEspecial->value)->whereNull('parent_transaction_id')->value('amount'))->toBe('87.00')
        ->and(DirectSaleService::remaining($this->campaign, $this->buyer))->toBe(['member_quantity' => 1, 'companion_quantity' => 1]);

    $third = Registration::create(array_replace($this->saleData, ['member_quantity' => 0, 'non_member_quantity' => 0]));
    expect($third->total_amount)->toBe('21.00');
    expect(fn () => $first->update(['status' => RegistrationStatus::Confirmada]))->toThrow(ValidationException::class);
});

test('un socio pendiente compra solo a tarifa no socio', function () {
    $this->buyer->update(['status' => MemberStatus::Pendiente]);
    expect(fn () => Registration::create($this->saleData))->toThrow(ValidationException::class);
    $sale = Registration::create(array_replace($this->saleData, ['member_quantity' => 0, 'companion_quantity' => 0]));
    expect($sale->total_amount)->toBe('46.00');
});

test('un no socio puede repetir compras pero nunca obtener tarifas reducidas', function () {
    $outsider = Member::factory()->create(['member_type' => MemberType::NoSocio, 'status' => MemberStatus::Pendiente]);
    $data = array_replace($this->saleData, ['member_id' => $outsider->id, 'registration_type' => RegistrationType::NoSocio]);
    expect(fn () => Registration::create($data))->toThrow(ValidationException::class);
    $data = array_replace($data, ['member_quantity' => 0, 'companion_quantity' => 0]);
    expect(Registration::create($data)->total_amount)->toBe('46.00')
        ->and(Registration::create($data)->total_amount)->toBe('46.00');
});

test('se rechazan ventas vacias y cantidades negativas o fraccionarias', function () {
    foreach ([0, -1, 0.5] as $quantity) {
        expect(fn () => Registration::create(array_replace($this->saleData, ['member_quantity' => 0, 'companion_quantity' => 0, 'non_member_quantity' => $quantity])))->toThrow(ValidationException::class);
    }
    expect($this->campaign->refresh()->last_registration_sequence)->toBe(0);
});

test('una venta guardada no puede modificar cantidades ni eliminar su historial', function () {
    $sale = Registration::create($this->saleData);
    expect(fn () => $sale->update(['non_member_quantity' => 4]))->toThrow(ValidationException::class);
    $sale->refresh();
    expect(fn () => $sale->delete())->toThrow(ValidationException::class);
});

test('las ventas historicas conservan sus importes y consumen un cupo', function () {
    $id = DB::table('registrations')->insertGetId([
        'event_id' => $this->campaign->id,
        'member_id' => $this->buyer->id,
        'registration_type' => RegistrationType::Socio->value,
        'status' => RegistrationStatus::Pendiente->value,
        'registration_sequence' => 99,
        'registration_number' => 'VNT-HIST-0099',
        'amount' => 15,
        'surcharge_amount' => 0,
    ]);
    $historic = Registration::findOrFail($id);
    expect($historic->saleLines()[0]['price'])->toEqual(15)
        ->and($historic->saleQuantities()['member_quantity'])->toBe(1)
        ->and(DirectSaleService::remaining($this->campaign, $this->buyer)['member_quantity'])->toBe(0);
});

test('el formulario de venta utiliza el recurso de inscripciones existente', function () {
    $this->actingAs(User::factory()->create(['is_admin' => true]));
    Association::factory()->create(['payment_methods' => [PaymentMethod::Efectivo]]);
    expect(RegistrationForm::registrationTypeOptions($this->campaign))->not()->toHaveKey(RegistrationType::Acompanante->value);
    Livewire::test(CreateRegistration::class)
        ->fillForm([
            'event_id' => $this->campaign->id,
            'registration_type' => RegistrationType::Socio->value,
            'member_id' => $this->buyer->id,
            'member_quantity' => 1,
            'companion_quantity' => 1,
            'non_member_quantity' => 2,
            'status' => RegistrationStatus::Pendiente->value,
            'payment_method' => PaymentMethod::Efectivo->value,
        ])
        ->call('create')
        ->assertHasNoFormErrors()
        ->assertRedirect();
    expect(Registration::firstOrFail()->total_amount)->toBe('87.00');
});

test('una venta permite seleccionar un socio pendiente como no socio sin tarifas reducidas', function () {
    $this->buyer->update(['status' => MemberStatus::Pendiente]);
    $data = array_replace($this->saleData, ['registration_type' => RegistrationType::NoSocio]);
    expect(fn () => Registration::create($data))->toThrow(ValidationException::class);

    $data = array_replace($data, ['member_quantity' => 0, 'companion_quantity' => 0]);
    $sale = Registration::create($data);
    expect($sale->registration_type)->toBe(RegistrationType::NoSocio)
        ->and($sale->total_amount)->toBe('46.00');

    $this->buyer->update(['status' => MemberStatus::Activo]);
    expect(fn () => Registration::create($data))->toThrow(ValidationException::class);
});

test('la inscripcion muestra los precios iniciales y recalcula cambios sucesivos de cantidad', function () {
    $this->actingAs(User::factory()->create(['is_admin' => true]));
    Association::factory()->create(['payment_methods' => [PaymentMethod::Efectivo]]);

    $form = Livewire::test(CreateRegistration::class)
        ->set('data.event_id', $this->campaign->id)
        ->assertSee('Base: 20,00 € · Bonif. socio: 0,00 € · Bonif. acompañante: 0,00 € · Recargo acompañante: 1,00 € · Recargo no socio: 3,00 €')
        ->set('data.registration_type', RegistrationType::Socio->value)
        ->set('data.member_id', $this->buyer->id);

    expect((float) $form->get('data.amount'))->toBe(0.0)
        ->and((float) $form->get('data.surcharge_amount'))->toBe(0.0);

    $form->set('data.member_quantity', 1)->set('data.non_member_quantity', 1);
    expect((float) $form->get('data.total_amount'))->toBe(43.0);

    $form->set('data.non_member_quantity', 2);
    expect((float) $form->get('data.amount'))->toBe(60.0)
        ->and((float) $form->get('data.surcharge_amount'))->toBe(6.0)
        ->and((float) $form->get('data.total_amount'))->toBe(66.0);

    $form->set('data.companion_quantity', 1);
    expect((float) $form->get('data.total_amount'))->toBe(87.0);
});

test('el selector de no socios incluye socios pendientes y permite guardar la compra', function () {
    $this->actingAs(User::factory()->create(['is_admin' => true]));
    Association::factory()->create(['payment_methods' => [PaymentMethod::Efectivo]]);
    $this->buyer->update(['status' => MemberStatus::Pendiente]);
    $active = Member::factory()->create(['member_type' => MemberType::Socio, 'status' => MemberStatus::Activo]);

    Livewire::test(CreateRegistration::class)
        ->set('data.event_id', $this->campaign->id)
        ->set('data.registration_type', RegistrationType::NoSocio->value)
        ->assertFormFieldExists('member_id', fn (\Filament\Forms\Components\Select $field): bool => array_key_exists($this->buyer->id, $field->getOptions()) && ! array_key_exists($active->id, $field->getOptions()))
        ->set('data.member_id', $this->buyer->id)
        ->set('data.non_member_quantity', 2)
        ->call('create')
        ->assertHasNoFormErrors()
        ->assertRedirect();

    expect(Registration::firstOrFail()->total_amount)->toBe('46.00');
});
