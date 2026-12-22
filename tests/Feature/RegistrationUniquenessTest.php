<?php

use App\Enums\MemberStatus;
use App\Enums\MemberType;
use App\Enums\RegistrationStatus;
use App\Enums\RegistrationType;
use App\Models\Association;
use App\Models\Event;
use App\Models\Member;
use App\Models\Registration;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    Association::factory()->create();
});

function registrationUniquenessEvent(): Event
{
    return Event::factory()->create([
        'event_type' => 'Evento',
        'status' => 'Abierto',
        'start_date' => now()->addWeek(),
        'end_date' => now()->addWeek()->addHours(2),
        'registration_deadline' => now()->addDays(3),
        'base_price' => 25,
        'member_discount' => 0,
        'companion_discount' => 0,
        'companion_surcharge' => 0,
        'non_member_surcharge' => 0,
        'max_companions_per_member' => 1,
    ]);
}

function registrationUniquenessMember(): Member
{
    return Member::create([
        'first_name' => 'Persona',
        'last_name' => 'Prueba',
        'member_type' => MemberType::NoSocio,
    ]);
}

function registrationUniquenessCreate(
    Event $event,
    Member $member,
    array $attributes = []
): Registration {
    return Registration::create(array_merge([
        'event_id' => $event->id,
        'member_id' => $member->id,
        'registration_type' => RegistrationType::NoSocio,
        'status' => RegistrationStatus::Pendiente,
    ], $attributes))->refresh();
}

test('una inscripcion ordinaria no cancelada impide duplicar el participante', function (
    RegistrationStatus $status
) {
    $event = registrationUniquenessEvent();
    $member = registrationUniquenessMember();

    $first = registrationUniquenessCreate(
        $event,
        $member,
        ['status' => $status]
    );

    expect(fn () => registrationUniquenessCreate($event, $member))
        ->toThrow(
            ValidationException::class,
            'Este participante ya está inscrito en el evento.'
        );

    expect(Registration::query()
        ->where('event_id', $event->id)
        ->where('member_id', $member->id)
        ->count())->toBe(1)
        ->and($first->refresh()->status)->toBe($status);
})->with([
    'pendiente' => [RegistrationStatus::Pendiente],
    'confirmada' => [RegistrationStatus::Confirmada],
]);

test('cancelar una inscripcion permite crear otra conservando el historial', function () {
    $event = registrationUniquenessEvent();
    $member = registrationUniquenessMember();

    $first = registrationUniquenessCreate($event, $member);

    $first->update([
        'status' => RegistrationStatus::Cancelada,
    ]);

    $second = registrationUniquenessCreate($event, $member);

    expect($second->id)->not->toBe($first->id)
        ->and($second->registration_number)
        ->not->toBe($first->registration_number)
        ->and($first->refresh()->status)
        ->toBe(RegistrationStatus::Cancelada)
        ->and($second->status)
        ->toBe(RegistrationStatus::Pendiente);

    expect(Registration::query()->count())->toBe(2);
});

test('la proteccion permite distintos participantes y distintos eventos', function () {
    $firstEvent = registrationUniquenessEvent();
    $secondEvent = registrationUniquenessEvent();

    $firstMember = registrationUniquenessMember();
    $secondMember = registrationUniquenessMember();

    registrationUniquenessCreate($firstEvent, $firstMember);
    registrationUniquenessCreate($firstEvent, $secondMember);
    registrationUniquenessCreate($secondEvent, $firstMember);

    expect(Registration::query()->count())->toBe(3);
});

test('el cupo de acompanantes se respeta y se libera tras cancelar', function () {
    $event = registrationUniquenessEvent();

    $sponsor = Member::factory()->create([
        'member_type' => MemberType::Socio,
        'status' => MemberStatus::Activo,
    ]);

    $firstMember = registrationUniquenessMember();
    $secondMember = registrationUniquenessMember();

    $attributes = [
        'registration_type' => RegistrationType::Acompanante,
        'sponsor_member_id' => $sponsor->id,
    ];

    $first = registrationUniquenessCreate(
        $event,
        $firstMember,
        $attributes
    );

    expect(fn () => registrationUniquenessCreate(
        $event,
        $secondMember,
        $attributes
    ))->toThrow(
        ValidationException::class,
        'Se alcanzó el número máximo de acompañantes para este socio.'
    );

    $first->update([
        'status' => RegistrationStatus::Cancelada,
    ]);

    $second = registrationUniquenessCreate(
        $event,
        $secondMember,
        $attributes
    );

    expect($first->refresh()->status)
        ->toBe(RegistrationStatus::Cancelada)
        ->and($second->status)
        ->toBe(RegistrationStatus::Pendiente)
        ->and(Registration::query()->count())
        ->toBe(2);
});
