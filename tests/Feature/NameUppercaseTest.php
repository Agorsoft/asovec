<?php

use App\Models\Event;
use App\Models\Member;
use Illuminate\Support\Facades\DB;

test('normaliza nombres de socios al crear y editar sin alterar otros campos', function () {
    $member = Member::factory()->create([
        'first_name' => 'María José',
        'last_name' => 'Muñoz Pérez',
        'email' => 'maria@example.test',
        'address' => 'Calle Mayor',
    ]);

    expect($member->fresh()->first_name)->toBe('MARÍA JOSÉ')
        ->and($member->fresh()->last_name)->toBe('MUÑOZ PÉREZ');

    $member->update(['first_name' => 'Ángela', 'last_name' => 'Peña']);

    expect($member->fresh()->first_name)->toBe('ÁNGELA')
        ->and($member->fresh()->last_name)->toBe('PEÑA')
        ->and($member->fresh()->email)->toBe('maria@example.test')
        ->and($member->fresh()->address)->toBe('Calle Mayor');
});

test('normaliza el nombre de eventos sin cambiar la descripcion', function () {
    $event = Event::factory()->create(['name' => 'Excursión a Montserrat', 'description' => 'Salida por la mañana']);

    expect($event->fresh()->name)->toBe('EXCURSIÓN A MONTSERRAT');

    $event->update(['name' => 'Fiesta de otoño']);

    expect($event->fresh()->name)->toBe('FIESTA DE OTOÑO')
        ->and($event->fresh()->description)->toBe('Salida por la mañana');
});

test('no transforma registros historicos al leerlos o cambiar otros campos', function () {
    $member = Member::factory()->create();
    $event = Event::factory()->create();
    DB::table('members')->where('id', $member->id)->update(['first_name' => 'María', 'last_name' => 'Peña']);
    DB::table('events')->where('id', $event->id)->update(['name' => 'Fiesta anterior']);

    $member->refresh()->update(['notes' => 'Nota nueva']);
    $event->refresh()->update(['notes' => 'Nota nueva']);

    expect($member->fresh()->first_name)->toBe('María')
        ->and($member->fresh()->last_name)->toBe('Peña')
        ->and($event->fresh()->name)->toBe('Fiesta anterior');
});
