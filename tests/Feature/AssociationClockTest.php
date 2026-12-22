<?php

use App\Models\Association;
use App\Services\AssociationClock;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Date;
use Illuminate\Validation\ValidationException;

afterEach(function (): void {
    Date::setTestNow();
});

it('utiliza la configuracion si no existe asociacion', function () {
    config(['app.association_timezone' => 'Europe/Madrid']);

    expect(AssociationClock::timezone())
        ->toBe('Europe/Madrid');
});

it('utiliza la configuracion si la zona de asociacion es nula', function () {
    config(['app.timezone' => 'UTC', 'app.association_timezone' => 'Europe/Madrid']);

    Association::factory()->create(['timezone' => null]);

    expect(AssociationClock::timezone())
        ->toBe('Europe/Madrid');
});

it('prioriza la zona de la asociacion y detecta sus cambios', function () {
    config(['app.timezone' => 'UTC']);

    $association = Association::factory()->create([
        'timezone' => 'Europe/Madrid',
    ]);

    expect(AssociationClock::timezone())
        ->toBe('Europe/Madrid');

    $association->update(['timezone' => 'Atlantic/Canary']);

    expect(AssociationClock::timezone())
        ->toBe('Atlantic/Canary');
});

it('calcula correctamente el calendario local', function (
    string $utc,
    string $local,
    string $day
) {
    Association::factory()->create([
        'timezone' => 'Europe/Madrid',
    ]);

    Date::setTestNow(CarbonImmutable::parse($utc, 'UTC'));

    expect(AssociationClock::localDateTime())
        ->toBe($local)
        ->and(AssociationClock::today())
        ->toBe($day);
})->with([
    'invierno' => [
        '2026-01-15 23:30:00',
        '2026-01-16 00:30:00',
        '2026-01-16',
    ],
    'verano' => [
        '2026-07-15 22:30:00',
        '2026-07-16 00:30:00',
        '2026-07-16',
    ],
]);

it('utiliza el ejercicio local al cambiar de anio', function () {
    Association::factory()->create([
        'timezone' => 'Europe/Madrid',
    ]);

    Date::setTestNow(
        CarbonImmutable::parse('2026-12-31 23:30:00', 'UTC')
    );

    expect(AssociationClock::year())
        ->toBe(2027)
        ->and(AssociationClock::today())
        ->toBe('2027-01-01');
});

it('rechaza una zona horaria inexistente', function () {
    expect(fn () => Association::factory()->create([
        'timezone' => 'Europe/Inexistente',
    ]))->toThrow(ValidationException::class);
});
