<?php

use App\Filament\Resources\Associations\Pages\EditAssociation;
use App\Models\Association;
use App\Models\User;
use Livewire\Livewire;

it('almacena cifrada la contraseña SMTP y no la serializa', function () {
    $password = 'SMTP-Prueba-Ficticia-123';

    $association = Association::factory()->create([
        'mail_password' => $password,
    ])->refresh();

    expect($association->mail_password)->toBe($password)
        ->and($association->getRawOriginal('mail_password'))
        ->not->toBe($password)
        ->and(array_key_exists(
            'mail_password',
            $association->toArray()
        ))->toBeFalse()
        ->and($association->toJson())
        ->not->toContain($password);
});

it('no precarga la contraseña SMTP en el formulario', function () {
    $this->actingAs(User::factory()->create([
        'is_admin' => true,
    ]));

    $association = Association::factory()->create([
        'use_email' => true,
        'mail_mailer' => 'smtp',
        'mail_host' => 'smtp.example.test',
        'mail_port' => 587,
        'mail_encryption' => 'tls',
        'mail_username' => 'pruebas@example.test',
        'mail_password' => 'SMTP-Prueba-Ficticia-123',
    ]);

    Livewire::test(EditAssociation::class, [
        'record' => $association->getRouteKey(),
    ])->assertSet('data.mail_password', null)
        ->assertDontSee('SMTP-Prueba-Ficticia-123');
});

it('conserva la contraseña SMTP al modificar otros datos', function () {
    $association = Association::factory()->create([
        'mail_password' => 'SMTP-Prueba-Ficticia-123',
    ])->refresh();

    $encrypted = $association->getRawOriginal('mail_password');

    $association->update([
        'name' => 'ASOCIACION DE PRUEBA',
        'use_email' => false,
    ]);

    $association->refresh();

    expect($association->mail_password)
        ->toBe('SMTP-Prueba-Ficticia-123')
        ->and($association->getRawOriginal('mail_password'))
        ->toBe($encrypted);
});

it('gestiona la contraseña SMTP desde el formulario de edicion', function (
    bool $enabled,
    ?string $newPassword
) {
    $this->actingAs(User::factory()->create([
        'is_admin' => true,
    ]));

    $originalPassword = 'SMTP-Original-Ficticia-123';

    $association = Association::factory()->create([
        'use_email' => true,
        'mail_mailer' => 'smtp',
        'mail_host' => 'smtp.example.test',
        'mail_port' => 587,
        'mail_encryption' => 'tls',
        'mail_username' => 'pruebas@example.test',
        'mail_password' => $originalPassword,
        'mail_from_address' => 'pruebas@example.test',
    ])->refresh();

    $originalEncrypted = $association->getRawOriginal('mail_password');

    Livewire::test(EditAssociation::class, [
        'record' => $association->getRouteKey(),
    ])
        ->assertSet('data.mail_password', null)
        ->set('data.name', 'ASOCIACION DE PRUEBA')
        ->set('data.use_email', $enabled)
        ->set('data.mail_password', $newPassword)
        ->call('save')
        ->assertHasNoErrors();

    $association->refresh();

    expect($association->name)->toBe('ASOCIACION DE PRUEBA')
        ->and($association->use_email)->toBe($enabled)
        ->and($association->mail_password)
        ->toBe($newPassword ?? $originalPassword);

    if ($newPassword === null) {
        expect($association->getRawOriginal('mail_password'))
            ->toBe($originalEncrypted);
    } else {
        expect($association->getRawOriginal('mail_password'))
            ->not->toBe($originalEncrypted)
            ->not->toBe($newPassword);
    }

    Livewire::test(EditAssociation::class, [
        'record' => $association->getRouteKey(),
    ])->assertSet('data.mail_password', null);
})->with([
    'conservar contraseña' => [true, null],
    'sustituir contraseña' => [true, 'SMTP-Nueva-Ficticia-456'],
    'desactivar correo' => [false, null],
]);
