<?php

use App\Enums\MemberStatus;
use App\Enums\MemberType;
use App\Enums\PaymentMethod;
use App\Enums\UserType;
use App\Filament\Resources\Members\Pages\CreateMember;
use App\Filament\Resources\Members\Pages\EditMember;
use App\Models\Association;
use App\Models\Member;
use App\Models\User;
use App\Support\MemberPhoto;
use Illuminate\Contracts\Foundation\MaintenanceMode;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Livewire;

function photoPrivacyPng(): string
{
    return base64_decode('iVBORw0KGgoAAAANSUhEUgAAABAAAAAQCAIAAACQkWg2AAAAGUlEQVR4nGM0SpnGQApgIkn1qIZRDUNKAwDIQQFM/x7kSwAAAABJRU5ErkJggg==', true);
}

function photoPrivacyPrivatePath(): string
{
    return 'members/photos/private-'.str_repeat('a', 32).'.png';
}

function photoPrivacyMaintenance(): void
{
    test()->mock(MaintenanceMode::class, fn ($mock) => $mock->shouldReceive('active')->andReturn(true));
}

beforeEach(function () {
    Storage::fake('public');
    Storage::fake(MemberPhoto::DISK);
    // Never scan the developer's real public/storage while testing migrations.
    $this->app->usePublicPath(Storage::disk('public')->path('test-webroot'));
    Association::factory()->create([
        'payment_methods' => [PaymentMethod::Transferencia],
        'role_permissions' => [UserType::Vocal->value => ['members.view']],
    ]);
});

test('la consulta y descarga privadas requieren permiso y conservan el nombre de socio', function () {
    $path = photoPrivacyPrivatePath();
    Storage::disk(MemberPhoto::DISK)->put($path, photoPrivacyPng());
    $member = Member::factory()->create(['member_number' => '30', 'photo_path' => $path]);
    $this->actingAs(User::factory()->create(['is_admin' => false, 'user_type' => UserType::Vocal]));

    $response = $this->get(route('members.photo.show', $member))->assertOk()->assertHeader('Content-Type', 'image/png');
    expect($response->headers->get('Cache-Control'))->toContain('no-store')->toContain('private');
    $response->assertHeader('X-Content-Type-Options', 'nosniff');
    $this->get(route('members.photo.download', $member))->assertOk()->assertDownload('socio-0030.png');
});

test('un visitante no autenticado no obtiene ninguna fotografia', function () {
    $path = photoPrivacyPrivatePath();
    Storage::disk(MemberPhoto::DISK)->put($path, photoPrivacyPng());
    $member = Member::factory()->create(['photo_path' => $path]);

    $this->get(route('members.photo.show', $member))->assertRedirect();
    $this->get(route('members.photo.download', $member))->assertRedirect();
});

test('un usuario sin permiso de consulta no puede ver ni descargar fotos', function () {
    $path = photoPrivacyPrivatePath();
    Storage::disk(MemberPhoto::DISK)->put($path, photoPrivacyPng());
    $member = Member::factory()->create(['photo_path' => $path]);
    $this->actingAs(User::factory()->create(['is_admin' => false, 'user_type' => UserType::Vocal]));
    Association::query()->first()->update(['role_permissions' => [UserType::Vocal->value => []]]);

    $this->get(route('members.photo.show', $member))->assertForbidden();
    $this->get(route('members.photo.download', $member))->assertForbidden();
});

test('no socios y referencias inexistentes o manipuladas no exponen archivos', function () {
    Storage::disk(MemberPhoto::DISK)->put(photoPrivacyPrivatePath(), photoPrivacyPng());
    Storage::disk(MemberPhoto::DISK)->put('orphans/test.png', photoPrivacyPng());
    $this->actingAs(User::factory()->create(['is_admin' => true]));
    $member = Member::factory()->create(['member_type' => MemberType::NoSocio, 'photo_path' => photoPrivacyPrivatePath()]);
    $this->get(route('members.photo.show', $member))->assertNotFound();
    $member->update(['member_type' => MemberType::Socio, 'photo_path' => 'orphans/test.png']);
    $this->get(route('members.photo.download', $member))->assertNotFound();
    $member->update(['photo_path' => 'members/photos/../../orphans/test.png']);
    $this->get(route('members.photo.show', $member))->assertNotFound();
    $member->update(['photo_path' => null]);
    $this->get(route('members.photo.show', $member))->assertNotFound();
});

test('el socio pendiente sin numero puede descargar la foto con su ID', function () {
    $path = photoPrivacyPrivatePath();
    Storage::disk(MemberPhoto::DISK)->put($path, photoPrivacyPng());
    $member = Member::factory()->create(['member_number' => null, 'status' => MemberStatus::Pendiente, 'photo_path' => $path]);
    $this->actingAs(User::factory()->create(['is_admin' => true]));

    $this->get(route('members.photo.download', $member))->assertOk()->assertDownload('socio-pendiente-'.$member->id.'.png');
});

test('el diagnostico no modifica archivos ni referencias y aplicar exige mantenimiento', function () {
    $old = 'members/photos/legacy.png';
    Storage::disk('public')->put($old, photoPrivacyPng());
    $member = Member::factory()->create(['photo_path' => $old]);
    $this->artisan('asovec:photos-private')->expectsOutput('Archivos vinculados: 1')->assertSuccessful();
    $this->artisan('asovec:photos-private', ['--apply' => true])->assertFailed();
    Storage::disk('public')->assertExists($old);
    expect($member->fresh()->photo_path)->toBe($old)
        ->and(Storage::disk(MemberPhoto::DISK)->allFiles())->toBe([]);
});

test('traslada fotos vinculadas y huerfanas verificando ambas ubicaciones y admite reejecucion', function () {
    $old = 'members/photos/legacy.png';
    $orphan = 'members/photos/orphan.png';
    $public = Storage::disk('public');
    $private = Storage::disk(MemberPhoto::DISK);
    $public->put($old, photoPrivacyPng());
    $public->put($orphan, photoPrivacyPng());
    $public->put('test-webroot/storage/'.$old, photoPrivacyPng());
    $public->put('logos/logo.png', photoPrivacyPng());
    $member = Member::factory()->create(['photo_path' => $old]);
    $shared = Member::factory()->create(['photo_path' => $old]);
    photoPrivacyMaintenance();

    $this->artisan('asovec:photos-private', ['--apply' => true])
        ->expectsOutput('Archivos vinculados: 1')->expectsOutput('Archivos huérfanos: 1')->assertSuccessful();
    $new = $member->fresh()->photo_path;
    expect(MemberPhoto::validPath($new))->toBeTrue()
        ->and($shared->fresh()->photo_path)->toBe($new)
        ->and($private->get($new))->toBe(photoPrivacyPng());
    $public->assertMissing([$old, $orphan, 'test-webroot/storage/'.$old]);
    $public->assertExists('logos/logo.png');
    $orphans = $private->allFiles('orphans');
    expect($orphans)->toHaveCount(1)->and($private->get($orphans[0]))->toBe(photoPrivacyPng());

    $this->artisan('asovec:photos-private', ['--apply' => true])->expectsOutput('Referencias ya privadas: 2')->assertSuccessful();
    expect($member->fresh()->photo_path)->toBe($new)->and($private->allFiles('orphans'))->toBe($orphans);
});

test('si las copias publicas difieren no borra ninguna ni modifica la referencia', function () {
    $old = 'members/photos/legacy.png';
    $public = Storage::disk('public');
    $public->put($old, photoPrivacyPng());
    $public->put('test-webroot/storage/'.$old, 'contenido diferente');
    $member = Member::factory()->create(['photo_path' => $old]);
    photoPrivacyMaintenance();

    $this->artisan('asovec:photos-private', ['--apply' => true])->assertFailed();
    expect($member->fresh()->photo_path)->toBe($old);
    $public->assertExists([$old, 'test-webroot/storage/'.$old]);
});

test('una referencia sin archivo se informa y se conserva', function () {
    $old = 'members/photos/missing.png';
    $member = Member::factory()->create(['photo_path' => $old]);
    photoPrivacyMaintenance();
    $this->artisan('asovec:photos-private', ['--apply' => true])->assertFailed();
    expect($member->fresh()->photo_path)->toBe($old);
});

test('las altas con foto utilizan nombres anonimos y almacenamiento privado', function () {
    $this->actingAs(User::factory()->create(['is_admin' => true]));
    Livewire::test(CreateMember::class)
        ->fillForm([
            'first_name' => 'María',
            'last_name' => 'García',
            'payment_method_id' => PaymentMethod::Transferencia->value,
            'photo_path' => UploadedFile::fake()->createWithContent('nombre-personal.png', photoPrivacyPng()),
        ])
        ->call('create')
        ->assertHasNoFormErrors();
    $member = Member::query()->sole();
    expect(MemberPhoto::validPath($member->photo_path))->toBeTrue();
    Storage::disk(MemberPhoto::DISK)->assertExists($member->photo_path);
    expect(Storage::disk('public')->allFiles('members/photos'))->toBe([]);
});

test('un formulario no permite apropiarse de una ruta de fotografia ajena', function (?string $original) {
    $this->actingAs(User::factory()->create(['is_admin' => true]));

    $path = photoPrivacyPrivatePath();

    Storage::disk(MemberPhoto::DISK)->put($path, photoPrivacyPng());

    $other = Member::factory()->create([
        'photo_path' => $path,
    ]);

    $member = Member::factory()->create([
        'photo_path' => $original,
        'status' => MemberStatus::Pendiente,
        'payment_method_id' => PaymentMethod::Transferencia,
    ]);

    $component = Livewire::test(EditMember::class, [
        'record' => $member->id,
    ])->assertStatus(200);

    $component
        ->set('data.photo_path', [
            (string) Str::uuid() => $path,
        ])
        ->assertStatus(200);

    $component
        ->call('save')
        ->assertStatus(200)
        ->assertHasErrors(['data.photo_path']);

    expect($member->fresh()->photo_path)->toBe($original)
        ->and($other->fresh()->photo_path)->toBe($path);

    Storage::disk(MemberPhoto::DISK)->assertExists($path);
})->with([
    'sin foto' => [null],
    'referencia antigua' => ['members/photos/missing-legacy.png'],
]);

test('editar otros datos mantiene la foto privada y su vista previa autorizada', function () {
    $this->actingAs(User::factory()->create(['is_admin' => true]));
    $path = photoPrivacyPrivatePath();
    Storage::disk(MemberPhoto::DISK)->put($path, photoPrivacyPng());
    $member = Member::factory()->create(['photo_path' => $path, 'status' => MemberStatus::Pendiente, 'payment_method_id' => PaymentMethod::Transferencia]);
    expect(MemberPhoto::uploadPreview($member, $path)['url'])->toBe(route('members.photo.show', $member))
        ->and(MemberPhoto::uploadPreview($member, 'orphans/test.png'))->toBeNull();
    Livewire::test(EditMember::class, ['record' => $member->id])
        ->fillForm(['notes' => 'Cambio de observaciones'])
        ->call('save')
        ->assertHasNoFormErrors();
    expect($member->fresh()->photo_path)->toBe($path);
    Storage::disk(MemberPhoto::DISK)->assertExists($path);
});

test('una referencia obsoleta no se carga en el formulario y no se pierde al editar otros datos', function (string $old) {
    $this->actingAs(User::factory()->create(['is_admin' => true]));
    $member = Member::factory()->create([
        'photo_path' => $old,
        'status' => MemberStatus::Pendiente,
        'payment_method_id' => PaymentMethod::Transferencia,
    ]);

    $component = Livewire::test(EditMember::class, ['record' => $member->id]);
    expect((array) $component->get('data.photo_path'))->toBe([]);
    expect($member->fresh()->photo_path)->toBe($old);

    $component
        ->fillForm(['notes' => 'Cambio de observaciones'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($member->fresh()->photo_path)->toBe($old)
        ->and($member->fresh()->notes)->toBe('Cambio de observaciones');
    expect(Storage::disk(MemberPhoto::DISK)->allFiles())->toBe([]);
})->with([
    'ruta publica antigua' => ['members/photos/missing-legacy.png'],
    'ruta privada sin archivo' => [photoPrivacyPrivatePath()],
]);

test('una referencia obsoleta puede sustituirse por una nueva fotografia privada', function (string $old) {
    $this->actingAs(User::factory()->create(['is_admin' => true]));
    $member = Member::factory()->create([
        'photo_path' => $old,
        'status' => MemberStatus::Pendiente,
        'payment_method_id' => PaymentMethod::Transferencia,
    ]);

    Livewire::test(EditMember::class, ['record' => $member->id])
        ->fillForm(['photo_path' => UploadedFile::fake()->createWithContent('reemplazo.png', photoPrivacyPng())])
        ->call('save')
        ->assertHasNoFormErrors();

    $new = $member->fresh()->photo_path;
    expect(MemberPhoto::validPath($new))->toBeTrue()
        ->and($new)->not->toBe($old)
        ->and(Storage::disk(MemberPhoto::DISK)->get($new))->toBe(photoPrivacyPng());
    expect(Storage::disk('public')->allFiles('members/photos'))->toBe([]);
})->with([
    'ruta publica antigua' => ['members/photos/missing-legacy.png'],
    'ruta privada sin archivo' => [photoPrivacyPrivatePath()],
]);
