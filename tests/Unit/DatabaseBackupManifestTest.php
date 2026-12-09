<?php

use App\Services\BackupSafetyException;
use App\Services\DatabaseBackupBinary;
use App\Services\DatabaseBackupManifest;

it('authenticates metadata and changes the signature when any field is changed', function () {
    $data = ['format_version' => 1, 'app_version' => '1.5.0', 'sha256' => str_repeat('a', 64)];
    $signature = DatabaseBackupManifest::sign($data, 'key-a');
    expect(DatabaseBackupManifest::sign($data, 'key-a'))->toBe($signature)
        ->and(DatabaseBackupManifest::sign($data, 'key-b'))->not->toBe($signature)
        ->and(DatabaseBackupManifest::sign([...$data, 'app_version' => '1.4.2'], 'key-a'))->not->toBe($signature);
});

it('verifies exact bytes before returning an input stream and rejects altered SQL', function () {
    $path = tempnam(sys_get_temp_dir(), 'asovec-sql-');
    try {
        $sql = "SELECT 1;\n";
        file_put_contents($path, $sql);
        $metadata = ['bytes' => strlen($sql), 'sha256' => hash('sha256', $sql)];
        $file = DatabaseBackupManifest::verifiedInput($path, $metadata);
        expect(stream_get_contents($file))->toBe($sql);
        fclose($file);
        file_put_contents($path, "SELECT 2;\n");
        expect(fn () => DatabaseBackupManifest::verifiedInput($path, $metadata))->toThrow(BackupSafetyException::class, 'SHA-256');
    } finally {
        unlink($path);
    }
});

it('writes private atomic JSON and resolves a client beside the dump binary', function () {
    $dir = sys_get_temp_dir().'/asovec-restore-test-'.bin2hex(random_bytes(8));
    mkdir($dir, 0700);
    try {
        $path = $dir.'/test.json';
        DatabaseBackupManifest::write($path, ['test' => true]);
        expect(json_decode(file_get_contents($path), true))->toBe(['test' => true])
            ->and(fileperms($path) & 0777)->toBe(0600);
        file_put_contents($dir.'/mysql', '');
        chmod($dir.'/mysql', 0700);
        expect(DatabaseBackupBinary::resolveClient('mysql', '', null, $dir.'/mysqldump'))->toBe($dir.'/mysql');
        expect(fn () => DatabaseBackupBinary::resolveClient('mysql', '', '/not/a/client', $dir.'/mysqldump'))->toThrow(BackupSafetyException::class);
    } finally {
        foreach (glob($dir.'/*') ?: [] as $path) {
            unlink($path);
        }
        rmdir($dir);
    }
});
