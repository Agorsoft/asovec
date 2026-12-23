<?php

use App\Models\User;
use App\Services\WebRestoreGate;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;

beforeEach(function () {
    $this->oldStorage = app()->storagePath();
    $this->zipStorage = sys_get_temp_dir().'/asovec-zip-web-test-'.bin2hex(random_bytes(8));
    app()->useStoragePath($this->zipStorage);
});
afterEach(function () {
    app()->useStoragePath($this->oldStorage);
    File::deleteDirectory($this->zipStorage);
});

it('requires administrator access on both ZIP import routes', function () {
    foreach (['asovec.zip.preview', 'asovec.zip.start'] as $name) {
        $this->post(route($name))->assertRedirect();
    }
    $this->actingAs(User::factory()->create(['is_admin' => false]));
    foreach (['asovec.zip.preview', 'asovec.zip.start'] as $name) {
        $this->post(route($name))->assertForbidden();
    }
});

it('requires a valid password and never flashes the source key or ticket', function () {
    $this->actingAs(User::factory()->create(['is_admin' => true]));
    foreach (['asovec.zip.preview', 'asovec.zip.start'] as $name) {
        $this->post(route($name), ['zip_file' => UploadedFile::fake()->create('fixture.zip', 1), 'password' => 'incorrect', 'source_app_key' => 'fixture-secret', 'preview_ticket' => 'fake-ticket', 'source_trusted' => '1'])
            ->assertRedirect()->assertSessionHasErrors('full_import');
        expect(session()->getOldInput('source_app_key'))->toBeNull()->and(session()->getOldInput('password'))->toBeNull()->and(session()->getOldInput('preview_ticket'))->toBeNull();
        expect(WebRestoreGate::active())->toBeFalse();
    }
});

it('blocks direct ZIP restoration while a writer holds the shared fence', function () {
    $lock = WebRestoreGate::lock('http', LOCK_SH);
    try {
        expect(is_resource($lock))->toBeTrue();
        $this->post(route('asovec.zip.start'))->assertStatus(503);
        expect(WebRestoreGate::active())->toBeFalse();
    } finally {
        WebRestoreGate::unlock($lock);
    }
});
