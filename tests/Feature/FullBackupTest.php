<?php

use App\Models\User;
use App\Services\DatabaseBackup;
use App\Services\FullBackup;
use App\Services\WebRestoreGate;
use Illuminate\Support\Facades\File;

beforeEach(function () {
    $this->oldStorage = app()->storagePath();
    $this->zipStorage = sys_get_temp_dir().'/asovec-full-backup-test-'.bin2hex(random_bytes(8));
    app()->useStoragePath($this->zipStorage);
});

afterEach(function () {
    app()->useStoragePath($this->oldStorage);
    File::deleteDirectory($this->zipStorage);
});

it('separates ZIP listings from SQL and never lists partial, empty or linked files', function () {
    $dir = app(DatabaseBackup::class)->directory();
    $name = 'asovec-completa-20261220-120000-0123456789abcdef.zip';
    file_put_contents($dir.'/'.$name, 'fixture');
    file_put_contents($dir.'/.'.$name.'.partial', 'incomplete');
    file_put_contents($dir.'/asovec-completa-20261220-120000-1111111111111111.zip', '');
    symlink($dir.'/'.$name, $dir.'/asovec-completa-20261220-120000-2222222222222222.zip');
    $service = app(FullBackup::class);
    expect(array_column($service->listing(), 'name'))->toBe([$name]);
    expect(app(DatabaseBackup::class)->listing())->toBe([]);
    expect($service->path('../'.$name))->toBeNull();
    expect($service->delete('../'.$name))->toBeFalse();
    expect($service->delete($name))->toBeTrue();
});

it('requires an administrator to create and download full backups', function () {
    $name = 'asovec-completa-20261220-120000-0123456789abcdef.zip';
    file_put_contents(app(DatabaseBackup::class)->directory().'/'.$name, 'fixture');
    $download = route('asovec.full-backups.download', ['name' => $name]);
    $create = route('asovec.full-backups.create');
    $this->get($download)->assertRedirect();
    $this->post($create)->assertRedirect();
    $this->actingAs(User::factory()->create(['is_admin' => false]));
    $this->get($download)->assertForbidden();
    $this->post($create)->assertForbidden();
    $this->actingAs(User::factory()->create(['is_admin' => true]));
    $this->get($download)->assertOk()->assertDownload($name);
    $this->get(route('asovec.full-backups.download', ['name' => 'invalid.zip']))->assertNotFound();
    $this->post($create)->assertRedirect()->assertSessionHasErrors('full_backup');
});

it('blocks complete backup creation while a shared writer fence is held', function () {
    $lock = WebRestoreGate::lock('http', LOCK_SH);
    try {
        expect(is_resource($lock))->toBeTrue();
        $this->post(route('asovec.full-backups.create'))->assertStatus(503);
    } finally {
        WebRestoreGate::unlock($lock);
    }
});
