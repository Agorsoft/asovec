<?php

use App\Enums\EventStatus;
use App\Enums\EventType;
use App\Enums\MemberStatus;
use App\Enums\MemberType;
use App\Enums\RegistrationStatus;
use App\Enums\RegistrationType;
use App\Enums\UserType;
use App\Filament\Resources\Registrations\Pages\ListRegistrations;
use App\Filament\Resources\Registrations\Pages\ViewRegistration;
use App\Filament\Resources\Registrations\RegistrationResource;
use App\Models\Association;
use App\Models\Event;
use App\Models\Member;
use App\Models\Registration;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->association = Association::factory()->create([
        'role_permissions' => [
            UserType::Vocal->value => [
                'registrations.view',
            ],
        ],
    ]);

    $this->user = User::factory()->create([
        'is_admin' => false,
        'user_type' => UserType::Vocal,
    ]);

    $this->event = Event::factory()->create([
        'event_type' => EventType::Evento,
        'status' => EventStatus::Abierto,
        'start_date' => now()->addDays(30),
        'end_date' => now()->addDays(31),
        'registration_deadline' => now()->addDays(20),
        'base_price' => 25,
        'member_discount' => 0,
        'companion_discount' => 0,
        'companion_surcharge' => 0,
        'non_member_surcharge' => 0,
    ]);

    $this->member = Member::factory()->create([
        'member_type' => MemberType::Socio,
        'status' => MemberStatus::Activo,
        'member_number' => '15',
    ]);

    $this->registration = Registration::query()->create([
        'event_id' => $this->event->id,
        'member_id' => $this->member->id,
        'registration_type' => RegistrationType::Socio,
        'status' => RegistrationStatus::Pendiente,
    ]);

    $this->actingAs($this->user);
});

test('un usuario de consulta puede ver inscripciones', function () {
    $this->get(
        RegistrationResource::getUrl('index', panel: 'admin')
    )->assertOk();

    $this->get(
        RegistrationResource::getUrl('view', [
            'record' => $this->registration,
        ], panel: 'admin')
    )->assertOk();
});

test('un usuario de consulta no puede crear inscripciones', function () {
    $this->get(
        RegistrationResource::getUrl('create', panel: 'admin')
    )->assertForbidden();

    expect(RegistrationResource::canCreate())
        ->toBeFalse();
});

test('un usuario de consulta no puede editar inscripciones', function () {
    $this->get(
        RegistrationResource::getUrl('edit', [
            'record' => $this->registration,
        ], panel: 'admin')
    )->assertForbidden();

    expect(RegistrationResource::canEdit($this->registration))
        ->toBeFalse();
});

test('un usuario de consulta no dispone de acciones contables en la ficha', function () {
    Livewire::test(ViewRegistration::class, [
        'record' => $this->registration->id,
    ])
        ->assertActionHidden('confirm')
        ->assertActionHidden('cancel');

    expect($this->registration->fresh()->status)
        ->toBe(RegistrationStatus::Pendiente)
        ->and($this->registration->transactions()->count())
        ->toBe(0);
});

test('un usuario de consulta no dispone de acciones contables en el listado', function () {
    Livewire::test(ListRegistrations::class)
        ->assertCanSeeTableRecords([$this->registration])
        ->assertTableActionHidden('confirm', $this->registration)
        ->assertTableActionHidden('cancel', $this->registration);

    expect($this->registration->fresh()->status)
        ->toBe(RegistrationStatus::Pendiente)
        ->and($this->registration->transactions()->count())
        ->toBe(0);
});

test('un usuario de consulta no puede cancelar una inscripcion cobrada', function () {
    $this->registration->confirm('Transferencia');

    $original = $this->registration->fresh()->getAttributes();

    $originalCount = $this->registration->transactions()->count();

    Livewire::test(ViewRegistration::class, [
        'record' => $this->registration->id,
    ])->assertActionHidden('cancel');

    Livewire::test(ListRegistrations::class)
        ->assertTableActionHidden('cancel', $this->registration);

    expect($this->registration->fresh()->getAttributes())
        ->toBe($original)
        ->and($this->registration->transactions()->count())
        ->toBe($originalCount);
});

test('un usuario de consulta puede imprimir una inscripcion cobrada', function () {
    $this->registration->confirm('Transferencia');

    $this->get(route('registrations.receipt.show', [
        'registration' => $this->registration->id,
        'type' => 'full',
    ]))->assertOk();
});

test('un usuario sin permiso de consulta no puede imprimir una inscripcion cobrada', function () {
    $this->registration->confirm('Transferencia');

    $this->association->update([
        'role_permissions' => [
            UserType::Vocal->value => [],
        ],
    ]);

    $this->get(route('registrations.receipt.show', [
        'registration' => $this->registration->id,
        'type' => 'full',
    ]))->assertForbidden();
});

test('ni siquiera un administrador puede eliminar inscripciones desde el recurso', function () {
    $this->actingAs(User::factory()->create([
        'is_admin' => true,
    ]));

    expect(RegistrationResource::canDelete($this->registration))
        ->toBeFalse()
        ->and(RegistrationResource::canDeleteAny())
        ->toBeFalse();
});
