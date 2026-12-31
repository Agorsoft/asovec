<?php

use App\Services\BackupSafetyException;
use App\Services\DatabaseRestore;
use App\Services\ExternalSqlBackup;
use App\Services\FullBackupArchive;
use App\Services\FullBackupImportFiles;

it('admits backups from 1.7.0 in 1.8.0 but not the reverse or unknown versions', function () {
    foreach ([DatabaseRestore::class, ExternalSqlBackup::class] as $service) {
        expect($service::compatibleVersion('1.7.0', '1.8.0'))->toBeTrue()
            ->and($service::compatibleVersion('1.8.0', '1.8.0'))->toBeTrue()
            ->and($service::compatibleVersion('1.8.0', '1.7.0'))->toBeFalse()
            ->and($service::compatibleVersion('1.6.2', '1.8.0'))->toBeFalse()
            ->and($service::compatibleVersion(null, '1.8.0'))->toBeFalse();
    }
});

it('rejects licensing files as portable archive entries and import destinations', function (string $disk, string $path) {
    $sql = 'asovec-20261231-000000-0123456789abcdef.sql';
    expect(FullBackupArchive::validAsset($disk, $path))->toBeFalse()
        ->and(FullBackupArchive::entryName('files/'.$disk.'/'.$path, $sql))->toBeFalse();
    expect(fn () => FullBackupImportFiles::destination(realpath(sys_get_temp_dir()), $disk, $path))
        ->toThrow(BackupSafetyException::class);
})->with([
    ['local', 'asovec-licensing/license.txt'],
    ['local', '../asovec-licensing/installation.id'],
    ['public', 'asovec-licensing/license.lock'],
    ['member_photos', '../asovec-licensing/last-seen'],
    ['asovec-licensing', 'license.txt'],
]);
