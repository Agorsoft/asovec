<?php

use App\Enums\EventType;
use App\Enums\MemberType;
use App\Enums\RegistrationStatus;
use App\Enums\RegistrationType;
use App\Filament\Resources\Events\Pages\ViewEvent;
use App\Filament\Resources\Events\RelationManagers\RegistrationsRelationManager;
use App\Filament\Resources\Registrations\Pages\ListRegistrations;
use App\Models\Event;
use App\Models\Member;
use App\Models\Registration;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->actingAs(User::factory()->create(['is_admin' => true]));

    $this->campaign = Event::factory()->create(['event_type' => EventType::Venta, 'name' => 'Loteria especial']);
    $otherEvent = Event::factory()->create(['event_type' => EventType::Evento, 'name' => 'Excursion cultural']);

    $createRegistration = function (Event $event, string $firstName, string $lastName, string $number): Registration {
        $member = Member::query()->create([
            'member_number' => $number,
            'first_name' => $firstName,
            'last_name' => $lastName,
            'member_type' => MemberType::NoSocio->value,
        ]);

        return Registration::query()->create([
            'event_id' => $event->id,
            'member_id' => $member->id,
            'registration_type' => RegistrationType::NoSocio->value,
            'status' => RegistrationStatus::Pendiente->value,
            ...($event->event_type === EventType::Venta ? ['non_member_quantity' => 1] : []),
        ]);
    };

    $this->sale = $createRegistration($this->campaign, 'Alba', 'Rosales', 'NM-9901');
    $this->otherSale = $createRegistration($this->campaign, 'Bruno', 'Martinez', 'NM-9902');
    $this->eventRegistration = $createRegistration($otherEvent, 'Clara', 'Soler', 'NM-9903');
});

test('el buscador general encuentra inscripciones por numero, evento, nombre y apellidos', function () {
    foreach ([$this->sale->registration_number, 'Alba', 'Rosales'] as $term) {
        Livewire::test(ListRegistrations::class)
            ->searchTable($term)
            ->assertCanSeeTableRecords([$this->sale])
            ->assertCanNotSeeTableRecords([$this->otherSale, $this->eventRegistration]);
    }

    Livewire::test(ListRegistrations::class)
        ->searchTable('Loteria especial')
        ->assertCanSeeTableRecords([$this->sale, $this->otherSale])
        ->assertCanNotSeeTableRecords([$this->eventRegistration]);

    Livewire::test(ListRegistrations::class)
        ->searchTable($this->eventRegistration->registration_number)
        ->assertCanSeeTableRecords([$this->eventRegistration])
        ->assertCanNotSeeTableRecords([$this->sale, $this->otherSale]);
});

test('el buscador dentro del evento encuentra inscripciones por numero, nombre y apellidos', function () {
    foreach ([$this->sale->registration_number, 'Alba', 'Rosales'] as $term) {
        Livewire::test(RegistrationsRelationManager::class, [
            'ownerRecord' => $this->campaign,
            'pageClass' => ViewEvent::class,
        ])
            ->searchTable($term)
            ->assertCanSeeTableRecords([$this->sale])
            ->assertCanNotSeeTableRecords([$this->otherSale, $this->eventRegistration]);
    }
});
