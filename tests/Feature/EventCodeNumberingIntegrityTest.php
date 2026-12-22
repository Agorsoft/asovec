<?php

use App\Enums\EventStatus;
use App\Enums\EventType;
use App\Models\Association;
use App\Models\Event;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

function eventCodeAuditCreate(
    ?string $code = null,
    EventType $type = EventType::Evento,
    int $year = 2031
): Event {
    return Event::factory()->create([
        'event_code' => $code,
        'name' => 'AUDITORIA NUMERACION EVENTOS',
        'event_type' => $type,
        'status' => EventStatus::Abierto,
        'start_date' => "{$year}-06-15 10:00:00",
        'end_date' => "{$year}-06-15 12:00:00",
        'registration_deadline' => "{$year}-06-14",
        'base_price' => 25,
        'member_discount' => 0,
        'companion_discount' => 0,
        'companion_surcharge' => 0,
        'non_member_surcharge' => 0,
        'last_registration_sequence' => 0,
    ])->refresh();
}

test('la numeracion de eventos no necesita crear una asociacion', function () {
    $first = eventCodeAuditCreate();

    $second = eventCodeAuditCreate();

    expect($first->event_code)
        ->toBe('EVT-31-0001')
        ->and($second->event_code)
        ->toBe('EVT-31-0002')
        ->and(Association::query()->count())
        ->toBe(0)
        ->and(DB::table('event_code_locks')->count())
        ->toBe(1);
});

test('la numeracion de eventos supera correctamente los cuatro digitos', function () {
    $historical = eventCodeAuditCreate(
        'EVT-31-9999'
    );

    $first = eventCodeAuditCreate();

    $second = eventCodeAuditCreate();

    expect($historical->refresh()->event_code)
        ->toBe('EVT-31-9999')
        ->and($first->event_code)
        ->toBe('EVT-31-10000')
        ->and($second->event_code)
        ->toBe('EVT-31-10001');
});

test('eventos y ventas mantienen series independientes por tipo y anio', function () {
    $association = Association::factory()->create([
        'last_member_number' => 224,
        'last_receipt_number' => 64,
    ]);

    $historical = eventCodeAuditCreate(
        'evt-31-0042'
    );

    $next = eventCodeAuditCreate();

    $sale = eventCodeAuditCreate(
        type: EventType::Venta
    );

    $followingYear = eventCodeAuditCreate(
        year: 2032
    );

    expect($historical->event_code)
        ->toBe('EVT-31-0042')
        ->and($next->event_code)
        ->toBe('EVT-31-0043')
        ->and($sale->event_code)
        ->toBe('VNT-31-0001')
        ->and($followingYear->event_code)
        ->toBe('EVT-32-0001')
        ->and($association->refresh()->last_member_number)
        ->toBe(224)
        ->and($association->last_receipt_number)
        ->toBe(64);
});

test('la numeracion ignora codigos historicos no numericos sin modificarlos', function () {
    $historical = eventCodeAuditCreate(
        'EVT-31-ANTIGUO'
    );

    eventCodeAuditCreate('EVT-31-0025');

    $next = eventCodeAuditCreate();

    expect($next->event_code)
        ->toBe('EVT-31-0026')
        ->and($historical->refresh()->event_code)
        ->toBe('EVT-31-ANTIGUO');
});

test('una creacion revertida no consume numeracion de eventos', function () {
    eventCodeAuditCreate();

    expect(fn () => DB::transaction(function (): void {
        $event = eventCodeAuditCreate();

        expect($event->event_code)
            ->toBe('EVT-31-0002');

        throw new RuntimeException(
            'Fallo simulado'
        );
    }))->toThrow(
        RuntimeException::class,
        'Fallo simulado'
    );

    expect(Event::query()->count())
        ->toBe(1)
        ->and(eventCodeAuditCreate()->event_code)
        ->toBe('EVT-31-0002');
});

test('el agotamiento de numeracion se controla sin crear otro evento', function () {
    $historical = eventCodeAuditCreate(
        'EVT-31-'.PHP_INT_MAX
    );

    expect(fn () => eventCodeAuditCreate())
        ->toThrow(
            ValidationException::class,
            'Se ha alcanzado el límite de numeración de eventos.'
        );

    expect(Event::query()->count())
        ->toBe(1)
        ->and($historical->refresh()->event_code)
        ->toBe('EVT-31-'.PHP_INT_MAX);
});
