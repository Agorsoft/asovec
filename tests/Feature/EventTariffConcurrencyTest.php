<?php

use App\Enums\EventType;
use App\Models\Event;
use Illuminate\Validation\ValidationException;

function eventTariffFixture(
    EventType $type = EventType::Evento
): Event {
    return Event::factory()->create([
        'event_type' => $type,
        'base_price' => '10.00',
        'member_discount' => '0.00',
        'companion_discount' => '0.00',
        'companion_surcharge' => '0.00',
        'non_member_surcharge' => '0.00',
    ]);
}

it('rechaza modificaciones desactualizadas de tarifas', function (
    EventType $type,
    array $firstChange,
    array $secondChange
) {
    $event = eventTariffFixture($type);

    $first = Event::findOrFail($event->id);
    $second = Event::findOrFail($event->id);

    $first->update($firstChange);

    $before = $event->fresh()->getAttributes();

    expect(fn () => $second->update($secondChange))
        ->toThrow(ValidationException::class);

    expect($event->fresh()->getAttributes())
        ->toBe($before);
})->with([
    'precio antes que bonificacion socio' => [
        EventType::Evento,
        ['base_price' => '5.00'],
        ['member_discount' => '8.00'],
    ],
    'bonificacion socio antes que precio' => [
        EventType::Evento,
        ['member_discount' => '8.00'],
        ['base_price' => '5.00'],
    ],
    'precio antes que bonificacion acompanante' => [
        EventType::Venta,
        ['base_price' => '5.00'],
        ['companion_discount' => '8.00'],
    ],
    'bonificacion acompanante antes que precio' => [
        EventType::Venta,
        ['companion_discount' => '8.00'],
        ['base_price' => '5.00'],
    ],
]);

it('permite editar notas aunque hayan cambiado las tarifas', function () {
    $event = eventTariffFixture();

    $first = Event::findOrFail($event->id);
    $second = Event::findOrFail($event->id);

    $first->update(['base_price' => '5.00']);

    $second->update(['notes' => 'Notas actualizadas']);

    $event->refresh();

    expect($event->base_price)->toBe('5.00')
        ->and($event->notes)->toBe('Notas actualizadas');
});

it('permite modificar tarifas despues de recargar', function () {
    $event = eventTariffFixture();

    $first = Event::findOrFail($event->id);
    $second = Event::findOrFail($event->id);

    $first->update(['base_price' => '5.00']);

    $second->refresh();

    $second->update(['member_discount' => '3.00']);

    $event->refresh();

    expect($event->base_price)->toBe('5.00')
        ->and($event->member_discount)->toBe('3.00');
});
it('inicializa las tarifas predeterminadas sin exigir recarga', function () {
    $event = Event::factory()->create();

    expect($event->member_discount)->toBe('0.00')
        ->and($event->companion_discount)->toBe('0.00');

    $event->update([
        'base_price' => '20.00',
        'member_discount' => '5.00',
    ]);

    $event->refresh();

    expect($event->base_price)->toBe('20.00')
        ->and($event->member_discount)->toBe('5.00')
        ->and($event->companion_discount)->toBe('0.00');
});
