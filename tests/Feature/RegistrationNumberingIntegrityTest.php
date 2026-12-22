<?php

use App\Enums\MemberType;
use App\Enums\RegistrationStatus;
use App\Enums\RegistrationType;
use App\Models\Association;
use App\Models\Event;
use App\Models\Member;
use App\Models\Registration;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    Association::factory()->create([
        'last_member_number' => 224,
        'last_receipt_number' => 64,
    ]);
});

function registrationNumberingAuditEvent(
    string $code = 'EVT-26-9001'
): Event {
    return Event::factory()->create([
        'event_code' => $code,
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
        'last_registration_sequence' => 0,
    ]);
}

function registrationNumberingAuditMember(): Member
{
    return Member::create([
        'first_name' => 'Persona',
        'last_name' => 'Prueba',
        'member_type' => MemberType::NoSocio,
    ]);
}

function registrationNumberingAuditCreate(
    Event $event,
    ?Member $member = null
): Registration {
    $member ??= registrationNumberingAuditMember();

    return Registration::create([
        'event_id' => $event->id,
        'member_id' => $member->id,
        'registration_type' => RegistrationType::NoSocio,
        'status' => RegistrationStatus::Pendiente,
    ])->refresh();
}

test('el generador recupera el maximo historico incluyendo inscripciones canceladas', function () {
    $event = registrationNumberingAuditEvent();

    $first = registrationNumberingAuditCreate($event);
    $second = registrationNumberingAuditCreate($event);

    $second->update([
        'status' => RegistrationStatus::Cancelada,
    ]);

    DB::table('events')
        ->where('id', $event->id)
        ->update([
            'last_registration_sequence' => 0,
        ]);

    $third = registrationNumberingAuditCreate($event);

    expect((int) $first->registration_sequence)
        ->toBe(1)
        ->and((int) $second->registration_sequence)
        ->toBe(2)
        ->and((int) $third->registration_sequence)
        ->toBe(3)
        ->and($third->registration_number)
        ->toBe('EVT-26-9001-0003')
        ->and($event->refresh()->last_registration_sequence)
        ->toBe(3);

    $this->assertDatabaseHas('registrations', [
        'id' => $second->id,
        'registration_number' => 'EVT-26-9001-0002',
        'status' => RegistrationStatus::Cancelada->value,
    ]);
});

test('el generador conserva un contador superior al maximo historico', function () {
    $event = registrationNumberingAuditEvent();

    $first = registrationNumberingAuditCreate($event);

    DB::table('events')
        ->where('id', $event->id)
        ->update([
            'last_registration_sequence' => 9999,
        ]);

    $second = registrationNumberingAuditCreate($event);

    expect((int) $first->registration_sequence)
        ->toBe(1)
        ->and((int) $second->registration_sequence)
        ->toBe(10000)
        ->and($second->registration_number)
        ->toBe('EVT-26-9001-10000')
        ->and($event->refresh()->last_registration_sequence)
        ->toBe(10000);
});

test('cada evento mantiene su propia numeracion independiente', function () {
    $firstEvent = registrationNumberingAuditEvent(
        'EVT-26-9001'
    );

    $secondEvent = registrationNumberingAuditEvent(
        'EVT-26-9002'
    );

    registrationNumberingAuditCreate($firstEvent);

    $second = registrationNumberingAuditCreate($firstEvent);

    $other = registrationNumberingAuditCreate($secondEvent);

    expect($second->registration_number)
        ->toBe('EVT-26-9001-0002')
        ->and($other->registration_number)
        ->toBe('EVT-26-9002-0001')
        ->and($firstEvent->refresh()->last_registration_sequence)
        ->toBe(2)
        ->and($secondEvent->refresh()->last_registration_sequence)
        ->toBe(1);

    $association = Association::query()->firstOrFail();

    expect($association->last_member_number)
        ->toBe(224)
        ->and($association->last_receipt_number)
        ->toBe(64);
});

test('el agotamiento de numeracion se controla antes de guardar', function (
    bool $historical
) {
    $event = registrationNumberingAuditEvent();

    if ($historical) {
        $registration = registrationNumberingAuditCreate($event);

        DB::table('registrations')
            ->where('id', $registration->id)
            ->update([
                'registration_sequence' => 4294967295,
                'registration_number' =>
                    'EVT-26-9001-4294967295',
            ]);

        DB::table('events')
            ->where('id', $event->id)
            ->update([
                'last_registration_sequence' => 1,
            ]);
    } else {
        DB::table('events')
            ->where('id', $event->id)
            ->update([
                'last_registration_sequence' => 4294967295,
            ]);
    }

    $member = registrationNumberingAuditMember();

    $previousCounter =
        $event->refresh()->last_registration_sequence;

    $previousCount = Registration::query()->count();

    expect(fn () => registrationNumberingAuditCreate(
        $event,
        $member
    ))->toThrow(
        ValidationException::class,
        'Se ha alcanzado el límite de numeración de este evento.'
    );

    expect($event->refresh()->last_registration_sequence)
        ->toBe($previousCounter)
        ->and(Registration::query()->count())
        ->toBe($previousCount);
})->with([
    'contador agotado' => [false],
    'maximo historico agotado' => [true],
]);

test('una inscripcion revertida no consume numeracion del evento', function () {
    $event = registrationNumberingAuditEvent();

    $member = registrationNumberingAuditMember();

    expect(function () use ($event, $member) {
        DB::transaction(function () use ($event, $member) {
            $registration = registrationNumberingAuditCreate(
                $event,
                $member
            );

            expect($registration->registration_number)
                ->toBe('EVT-26-9001-0001');

            throw new \RuntimeException('Fallo simulado');
        });
    })->toThrow(
        \RuntimeException::class,
        'Fallo simulado'
    );

    expect($event->refresh()->last_registration_sequence)
        ->toBe(0)
        ->and(Registration::query()->count())
        ->toBe(0);

    $registration = registrationNumberingAuditCreate(
        $event,
        $member
    );

    expect($registration->registration_number)
        ->toBe('EVT-26-9001-0001')
        ->and($event->refresh()->last_registration_sequence)
        ->toBe(1);
});
