<?php

use App\Enums\EventStatus;
use App\Enums\EventType;
use App\Enums\MemberStatus;
use App\Enums\MemberType;
use App\Enums\PaymentMethod;
use App\Enums\RegistrationStatus;
use App\Enums\RegistrationType;
use App\Enums\UserType;
use App\Filament\Resources\Events\EventResource;
use App\Filament\Resources\Events\Pages\ViewEvent;
use App\Filament\Resources\Events\RelationManagers\RegistrationsRelationManager;
use App\Filament\Resources\Registrations\Pages\CreateRegistration;
use App\Filament\Resources\Registrations\RegistrationResource;
use App\Models\Association;
use App\Models\Event;
use App\Models\Member;
use App\Models\Registration;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Livewire\Livewire;

beforeEach(function () {
    $this->association = Association::factory()->create(['payment_methods' => [PaymentMethod::Efectivo]]);
    $this->actingAs(User::factory()->create(['is_admin' => true]));
    $this->event = Event::factory()->create([
        'event_type' => EventType::Evento,
        'status' => EventStatus::Abierto,
        'start_date' => now()->addWeek(),
        'end_date' => now()->addWeek()->addHours(2),
        'registration_deadline' => now()->addDays(3),
        'base_price' => '20.00',
        'member_discount' => '3.00',
        'companion_discount' => '0.00',
        'companion_surcharge' => '2.00',
        'non_member_surcharge' => '5.00',
        'max_companions_per_member' => 1,
    ]);
    $this->member = Member::factory()->create(['member_type' => MemberType::Socio, 'status' => MemberStatus::Activo]);
});

test('la relación del evento muestra un enlace de alta con el evento seleccionado', function () {
    $url = RegistrationResource::getUrl('create', ['from_event' => $this->event->id]);

    Livewire::test(RegistrationsRelationManager::class, [
        'ownerRecord' => $this->event,
        'pageClass' => ViewEvent::class,
    ])
        ->assertActionVisible(TestAction::make('addRegistration')->table())
        ->assertActionHasUrl(TestAction::make('addRegistration')->table(), $url)
        ->assertActionVisible(TestAction::make('exportFilteredRegistrations')->table());

    $this->get($url)->assertOk();
});

test('el botón y el acceso directo respetan el estado y plazo de inscripciones', function (EventStatus $status, bool $expired) {
    $this->event->update([
        'status' => $status,
        'registration_deadline' => $expired ? now()->subDay() : now()->addDays(3),
    ]);

    Livewire::test(RegistrationsRelationManager::class, [
        'ownerRecord' => $this->event->fresh(),
        'pageClass' => ViewEvent::class,
    ])->assertActionHidden(TestAction::make('addRegistration')->table());

    $this->get(RegistrationResource::getUrl('create', ['from_event' => $this->event->id]))
        ->assertForbidden();
})->with([
    'cerrado' => [EventStatus::Cerrado, false],
    'cancelado' => [EventStatus::Cancelado, false],
    'finalizado' => [EventStatus::Finalizado, false],
    'plazo vencido' => [EventStatus::Abierto, true],
]);

test('un usuario de consulta no puede abrir el alta desde un evento', function () {
    $this->association->update([
        'role_permissions' => [UserType::Vocal->value => ['events.view', 'registrations.view']],
    ]);
    $this->actingAs(User::factory()->create(['is_admin' => false, 'user_type' => UserType::Vocal]));

    Livewire::test(RegistrationsRelationManager::class, [
        'ownerRecord' => $this->event,
        'pageClass' => ViewEvent::class,
    ])->assertActionHidden(TestAction::make('addRegistration')->table());

    $this->get(RegistrationResource::getUrl('create', ['from_event' => $this->event->id]))
        ->assertForbidden();
});

test('el alta contextual requiere permiso para consultar el evento', function () {
    $this->association->update([
        'role_permissions' => [UserType::Vocal->value => ['registrations.view', 'registrations.create']],
    ]);
    $this->actingAs(User::factory()->create(['is_admin' => false, 'user_type' => UserType::Vocal]));

    $this->get(RegistrationResource::getUrl('create', ['from_event' => $this->event->id]))
        ->assertForbidden();
});

test('un evento inexistente o un identificador inválido no abre el alta contextual', function () {
    foreach (['invalido', '0', '-1', (string) ($this->event->id + 1000)] as $id) {
        $this->get(RegistrationResource::getUrl('create', ['from_event' => $id]))
            ->assertNotFound();
    }

    expect(Registration::query()->count())->toBe(0);
});

test('el formulario contextual bloquea el evento y vuelve a su ficha al guardar o cancelar', function (bool $invitation) {
    $eventUrl = EventResource::getUrl('view', ['record' => $this->event]);

    $form = Livewire::withQueryParams(['from_event' => (string) $this->event->id])
        ->test(CreateRegistration::class)
        ->assertSet('sourceEventId', $this->event->id)
        ->assertSet('data.event_id', $this->event->id)
        ->assertFormFieldDisabled('event_id')
        ->assertActionHasUrl(TestAction::make('cancel')->schemaComponent('form-actions', schema: 'content'), $eventUrl);

    expect((float) $form->get('data.total_amount'))->toBe(20.0);

    $form->set('data.registration_type', RegistrationType::Socio->value)
        ->set('data.member_id', $this->member->id);

    expect((float) $form->get('data.total_amount'))->toBe(17.0);

    if ($invitation) {
        $form->set('data.is_invitation', true);
    }

    $form->set('data.status', RegistrationStatus::Confirmada->value)
        ->call('create')
        ->assertHasNoFormErrors()
        ->assertRedirect($eventUrl);

    $record = Registration::query()->sole();
    expect((int) $record->event_id)->toBe($this->event->id)
        ->and($record->status)->toBe(RegistrationStatus::Confirmada)
        ->and($record->is_invitation)->toBe($invitation)
        ->and($record->total_amount)->toBe($invitation ? '0.00' : '17.00');

    if ($invitation) {
        expect($record->transactions()->count())->toBe(0);
    } else {
        expect($record->transactions()->count())->toBeGreaterThan(0);
    }
})->with(['ordinaria' => [false], 'invitación' => [true]]);

test('el servidor rechaza la manipulación del evento bloqueado', function () {
    $other = Event::factory()->create();

    Livewire::withQueryParams(['from_event' => (string) $this->event->id])
        ->test(CreateRegistration::class)
        ->set('data.event_id', $other->id)
        ->set('data.registration_type', RegistrationType::Socio->value)
        ->set('data.member_id', $this->member->id)
        ->call('create')
        ->assertNotified('No se puede guardar la inscripción');

    expect(Registration::query()->count())->toBe(0);
});

test('el cierre del evento mientras el formulario está abierto impide guardar', function () {
    $form = Livewire::withQueryParams(['from_event' => (string) $this->event->id])
        ->test(CreateRegistration::class)
        ->set('data.registration_type', RegistrationType::Socio->value)
        ->set('data.member_id', $this->member->id);

    $this->event->update(['status' => EventStatus::Cerrado]);

    $form->call('create')->assertNotified('No se puede guardar la inscripción');

    expect(Registration::query()->count())->toBe(0);
});

test('el acceso general a inscripciones conserva el selector libre', function () {
    Livewire::test(CreateRegistration::class)
        ->assertSet('sourceEventId', null)
        ->assertFormFieldEnabled('event_id')
        ->set('data.event_id', $this->event->id)
        ->set('data.registration_type', RegistrationType::Socio->value)
        ->set('data.member_id', $this->member->id)
        ->call('create')
        ->assertHasNoFormErrors()
        ->assertRedirect();

    expect((int) Registration::query()->sole()->event_id)->toBe($this->event->id);
});

test('la venta especial puede crearse desde su propia ficha sin habilitar invitaciones', function () {
    $sale = Event::factory()->create([
        'event_type' => EventType::Venta,
        'start_date' => now()->addWeek(),
        'end_date' => now()->addWeek()->addHours(2),
        'registration_deadline' => now()->addDays(3),
        'base_price' => '20.00',
        'member_discount' => '0.00',
        'companion_discount' => '0.00',
        'companion_surcharge' => '1.00',
        'non_member_surcharge' => '3.00',
        'max_member_units' => 1,
        'max_companion_units' => 1,
    ]);

    Livewire::withQueryParams(['from_event' => (string) $sale->id])
        ->test(CreateRegistration::class)
        ->assertSet('data.event_id', $sale->id)
        ->assertFormFieldDisabled('event_id')
        ->assertFormFieldHidden('is_invitation')
        ->set('data.registration_type', RegistrationType::Socio->value)
        ->set('data.member_id', $this->member->id)
        ->set('data.member_quantity', 1)
        ->set('data.companion_quantity', 1)
        ->set('data.non_member_quantity', 2)
        ->call('create')
        ->assertHasNoFormErrors()
        ->assertRedirect(EventResource::getUrl('view', ['record' => $sale]));

    $record = Registration::query()->sole();
    expect((int) $record->event_id)->toBe($sale->id)
        ->and($record->total_amount)->toBe('87.00')
        ->and($record->is_invitation)->toBeFalse();
});
