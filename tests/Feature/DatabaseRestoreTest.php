<?php

use App\Services\BackupSafetyException;
use App\Services\DatabaseBackup;
use App\Services\DatabaseBackupManifest;
use App\Services\DatabaseRestore;
use Illuminate\Support\Facades\File;

beforeEach(function () {
    $this->oldStorage = app()->storagePath();
    $this->testStorage = sys_get_temp_dir().'/asovec-restore-'.bin2hex(random_bytes(8));
    app()->useStoragePath($this->testStorage);
    config(['app.key' => 'test-only-key']);
});

afterEach(function () {
    app()->useStoragePath($this->oldStorage);
    File::deleteDirectory($this->testStorage);
});

it('rejects legacy or modified manifests', function () {
    $name = 'asovec-20261204-120000-0123456789abcdef.sql';
    $path = app(DatabaseBackup::class)->directory().'/'.$name;
    file_put_contents($path, 'SELECT 1;');
    expect(fn () => DatabaseBackupManifest::read($path))->toThrow(BackupSafetyException::class, 'sin manifiesto');
    $data = ['format_version' => 1, 'name' => $name, 'app_version' => '1.5.0'];
    $data['hmac'] = DatabaseBackupManifest::sign($data, DatabaseBackupManifest::key());
    DatabaseBackupManifest::write($path.'.json', $data);
    expect(DatabaseBackupManifest::read($path)['name'])->toBe($name);
    $data['app_version'] = '1.4.2';
    DatabaseBackupManifest::write($path.'.json', $data);
    expect(fn () => DatabaseBackupManifest::read($path))->toThrow(BackupSafetyException::class, 'Firma');
});

it('refuses destructive restoration without maintenance', function () {
    expect(fn () => app(DatabaseRestore::class)->restore('anything.sql', 'wrong'))->toThrow(BackupSafetyException::class, 'mantenimiento');
    expect(fn () => app(DatabaseRestore::class)->recover('wrong'))->toThrow(BackupSafetyException::class, 'mantenimiento');
});

it('blocks backup creation and deletion while recovery is pending', function () {
    $service = app(DatabaseBackup::class);
    $dir = $service->directory();
    $name = 'asovec-20261204-120000-0123456789abcdef.sql';
    file_put_contents($dir.'/'.$name, 'SELECT 1;');
    file_put_contents($dir.'/.restore-pending.json', '{}');
    expect(fn () => $service->create())->toThrow(BackupSafetyException::class, 'restauración');
    expect(fn () => $service->delete($name))->toThrow(BackupSafetyException::class, 'restauración');
    expect(fn () => app(DatabaseRestore::class)->check($name))->toThrow(BackupSafetyException::class, 'restauración');
    expect($service->path($name))->not->toBeNull();
});

it('shares the exclusive restore lock with the updater', function () {
    $dir = storage_path('app/updates');
    mkdir($dir, 0700, true);
    $lock = fopen($dir.'/update.lock', 'c');
    flock($lock, LOCK_SH);
    try {
        expect(fn () => app(DatabaseRestore::class)->check('anything.sql'))->toThrow(BackupSafetyException::class, 'actualización en curso');
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
});
