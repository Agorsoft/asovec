<?php

use App\Filament\Pages\DatabaseBackupsPage;
use App\Models\User;
use App\Services\DatabaseBackup;
use Illuminate\Support\Facades\File;

beforeEach(function () {
    $this->originalStorage = app()->storagePath();
    $this->backupStorage = sys_get_temp_dir().'/asovec-backup-test-'.bin2hex(random_bytes(8));
    // Leave Laravel's normal session/log storage untouched; only this service uses the test path.
    app()->useStoragePath($this->backupStorage);
});

afterEach(function () {
    app()->useStoragePath($this->originalStorage);
    File::deleteDirectory($this->backupStorage);
});

it('lists only finished backups and rejects traversal and symlinks', function () {
    $service = app(DatabaseBackup::class);
    $dir = $service->directory();
    $name = 'asovec-20261203-120000-0123456789abcdef.sql';
    file_put_contents($dir.'/'.$name, 'SELECT 1;');
    file_put_contents($dir.'/.'.$name.'.partial', 'partial');
    file_put_contents($dir.'/asovec-20261203-120000-1111111111111111.sql', '');
    symlink($dir.'/'.$name, $dir.'/asovec-20261203-120000-2222222222222222.sql');
    expect(array_column($service->listing(), 'name'))->toBe([$name]);
    expect($service->path('../'.$name))->toBeNull();
    expect($service->delete('../'.$name))->toBeFalse();
    expect($service->delete($name))->toBeTrue();
    expect($service->listing())->toBe([]);
});

it('requires administrator access to download or manage backups', function () {
    $name = 'asovec-20261203-120000-0123456789abcdef.sql';
    file_put_contents(app(DatabaseBackup::class)->directory().'/'.$name, 'SELECT 1;');
    $url = route('asovec.backups.download', ['name' => substr($name, 0, -4)]);
    $this->get($url)->assertRedirect();
    $this->actingAs(User::factory()->create(['is_admin' => false]));
    expect(DatabaseBackupsPage::canAccess())->toBeFalse();
    $this->get($url)->assertForbidden();
    $this->actingAs(User::factory()->create(['is_admin' => true]));
    expect(DatabaseBackupsPage::canAccess())->toBeTrue();
    $this->get($url)->assertOk()->assertDownload($name);
    $this->get(route('asovec.backups.download', ['name' => $name]))->assertOk()->assertDownload($name);
    $this->get(route('asovec.backups.download', ['name' => 'invalid']))->assertNotFound();
    $this->get(route('asovec.backups.download', ['name' => 'invalid.sql']))->assertNotFound();
});

it('does not create manual backups for unsupported drivers', function () {
    $service = app(DatabaseBackup::class);
    expect(fn () => $service->create())->toThrow(RuntimeException::class, 'MySQL o MariaDB');
    expect($service->listing())->toBe([]);
});

it('does not create a backup during an application update', function () {
    $dir = storage_path('app/updates');
    mkdir($dir, 0700, true);
    $lock = fopen($dir.'/update.lock', 'c');
    flock($lock, LOCK_EX);
    try {
        expect(fn () => app(DatabaseBackup::class)->create())->toThrow(RuntimeException::class, 'actualización en curso');
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
});
