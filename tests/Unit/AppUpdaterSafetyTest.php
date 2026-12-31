<?php

use App\Console\Commands\AppUpdate;
use App\Services\DatabaseBackupBinary;

// Exercise the real filesystem helpers in isolation; never use the application's files or DB.
beforeEach(function () {
    $this->fixture = sys_get_temp_dir().'/asovec-updater-test-'.bin2hex(random_bytes(6));
    mkdir($this->fixture.'/base/app', 0700, true);
    mkdir($this->fixture.'/run', 0700, true);
    mkdir($this->fixture.'/package', 0700, true);
    $this->updater = (new ReflectionClass(AppUpdate::class))->newInstanceWithoutConstructor();
    (new ReflectionProperty(AppUpdate::class, 'base'))->setValue($this->updater, $this->fixture.'/base');
    (new ReflectionProperty(AppUpdate::class, 'run'))->setValue($this->updater, $this->fixture.'/run');
});

afterEach(function () {
    (new ReflectionMethod(AppUpdate::class, 'removeTree'))->invoke($this->updater, $this->fixture);
});

function updaterInvoke(AppUpdate $updater, string $method, mixed ...$arguments): mixed
{
    return (new ReflectionMethod(AppUpdate::class, $method))->invoke($updater, ...$arguments);
}

it('keeps local files not included in an incremental update and restores changed and new files', function () {
    $base = $this->fixture.'/base';
    $source = $this->fixture.'/package';
    file_put_contents($base.'/app/Existing.php', 'old');
    file_put_contents($base.'/app/Unrelated.php', 'keep');
    file_put_contents($base.'/.env', 'private');
    mkdir($source.'/app', 0700);
    file_put_contents($source.'/app/Existing.php', 'new');
    file_put_contents($source.'/app/Added.php', 'added');
    $files = updaterInvoke($this->updater, 'packageFiles', $source);
    foreach ($files as $relative => $path) {
        updaterInvoke($this->updater, 'remember', $relative);
    }
    updaterInvoke($this->updater, 'saveJournal');
    foreach ($files as $relative => $path) {
        updaterInvoke($this->updater, 'installFile', $path, $relative);
    }
    expect(file_get_contents($base.'/app/Existing.php'))->toBe('new')
        ->and(file_get_contents($base.'/app/Unrelated.php'))->toBe('keep')
        ->and(file_get_contents($base.'/.env'))->toBe('private');
    updaterInvoke($this->updater, 'rollback', fn ($line) => null);
    expect(file_get_contents($base.'/app/Existing.php'))->toBe('old')
        ->and(file_exists($base.'/app/Added.php'))->toBeFalse()
        ->and(file_get_contents($base.'/app/Unrelated.php'))->toBe('keep');
});

it('protects environment files, repository metadata, generated files and storage', function () {
    foreach (['.env', '.env.backup', '.git/config', 'storage/app/file', 'vendor/autoload.php', 'node_modules/a', 'bootstrap/cache/config.php', 'database/database.sqlite', 'public/storage/file', 'public/hot', 'public/.env'] as $name) {
        expect(updaterInvoke($this->updater, 'allowed', $name))->toBeFalse();
    }
    foreach (['app/Models/Event.php', 'database/migrations/new.php', 'public/build/manifest.json', 'composer.lock'] as $name) {
        expect(updaterInvoke($this->updater, 'allowed', $name))->toBeTrue();
    }
});

it('does not replace the identity, license or clock marker during an update or rollback', function () {
    $base = $this->fixture.'/base';
    $source = $this->fixture.'/package';
    $relative = 'storage/app/asovec-licensing';
    mkdir($base.'/'.$relative, 0700, true);
    mkdir($source.'/'.$relative, 0700, true);
    mkdir($source.'/app', 0700);
    $state = ['installation.id' => str_repeat('a', 32), 'license.txt' => 'original-license', 'last-seen' => '1800000000', 'license.lock' => ''];
    foreach ($state as $name => $contents) {
        file_put_contents($base.'/'.$relative.'/'.$name, $contents);
        chmod($base.'/'.$relative.'/'.$name, 0600);
        file_put_contents($source.'/'.$relative.'/'.$name, 'replacement');
    }
    file_put_contents($source.'/app/New.php', 'new');
    $files = updaterInvoke($this->updater, 'packageFiles', $source);
    expect(array_keys($files))->toBe(['app/New.php']);
    foreach ($files as $name => $path) {
        updaterInvoke($this->updater, 'remember', $name);
        updaterInvoke($this->updater, 'installFile', $path, $name);
    }
    foreach ($state as $name => $contents) {
        expect(file_get_contents($base.'/'.$relative.'/'.$name))->toBe($contents);
    }
    updaterInvoke($this->updater, 'rollback', fn ($line) => null);
    foreach ($state as $name => $contents) {
        expect(file_get_contents($base.'/'.$relative.'/'.$name))->toBe($contents)
            ->and(fileperms($base.'/'.$relative.'/'.$name) & 0777)->toBe(0600);
    }
});

it('detects an outer GitHub folder without mistaking a partial app directory for it', function () {
    $dir = $this->fixture.'/package';
    mkdir($dir.'/app');
    expect(updaterInvoke($this->updater, 'sourceDirectory', $dir))->toBe($dir);
    rmdir($dir.'/app');
    mkdir($dir.'/asovec-main/app', 0700, true);
    expect(updaterInvoke($this->updater, 'sourceDirectory', $dir))->toBe($dir.'/asovec-main');
});

it('rejects unsafe archive paths', function (string $path) {
    expect(fn () => updaterInvoke($this->updater, 'validateRelativePath', $path))->toThrow(RuntimeException::class);
})->with(['../outside', 'app/../../outside', '/absolute', 'C:/absolute', 'app\\bad', 'app//bad', 'app/./file']);

it('rejects symbolic links in the destination', function () {
    if (! function_exists('symlink')) {
        $this->markTestSkipped('symlink is unavailable');
    }
    symlink($this->fixture.'/package', $this->fixture.'/base/app/link');
    expect(fn () => updaterInvoke($this->updater, 'safeDestination', 'app/link/file.php'))->toThrow(RuntimeException::class);
});

it('detects changed dependency manifests by content rather than mere inclusion', function () {
    $base = $this->fixture.'/base';
    $src = $this->fixture.'/package';
    file_put_contents($base.'/composer.lock', 'same');
    file_put_contents($src.'/composer.lock', 'same');
    expect(updaterInvoke($this->updater, 'dependencyChanges', ['composer.lock' => $src.'/composer.lock']))->toBeFalse();
    file_put_contents($src.'/composer.lock', 'changed');
    expect(updaterInvoke($this->updater, 'dependencyChanges', ['composer.lock' => $src.'/composer.lock']))->toBeTrue();
});

it('extracts valid ZIPs and rejects traversal and symlinks', function () {
    if (! class_exists(ZipArchive::class)) {
        $this->markTestSkipped('ZIP extension is unavailable');
    }
    $zip = new ZipArchive;
    $path = $this->fixture.'/valid.zip';
    $zip->open($path, ZipArchive::CREATE);
    $zip->addFromString('app/new.php', 'valid');
    $zip->close();
    updaterInvoke($this->updater, 'extractZip', $path, $this->fixture.'/package');
    expect(file_get_contents($this->fixture.'/package/app/new.php'))->toBe('valid');
    $path = $this->fixture.'/invalid.zip';
    $zip->open($path, ZipArchive::CREATE);
    $zip->addFromString('../escape.php', 'invalid');
    $zip->close();
    expect(fn () => updaterInvoke($this->updater, 'extractZip', $path, $this->fixture.'/package'))->toThrow(RuntimeException::class);
    expect(file_exists($this->fixture.'/escape.php'))->toBeFalse();
    $path = $this->fixture.'/link.zip';
    $zip->open($path, ZipArchive::CREATE);
    $zip->addFromString('app/link', '../escape.php');
    $zip->setExternalAttributesName('app/link', ZipArchive::OPSYS_UNIX, 0120777 << 16);
    $zip->close();
    expect(fn () => updaterInvoke($this->updater, 'extractZip', $path, $this->fixture.'/package'))->toThrow(RuntimeException::class);
});

it('prepares private Composer directories even without a HOME variable', function () {
    $previous = getenv('HOME');
    try {
        putenv('HOME');
        updaterInvoke($this->updater, 'prepareEnvironment', $this->fixture.'/run');
        $env = (new ReflectionProperty(AppUpdate::class, 'environment'))->getValue($this->updater);
        expect(is_dir($env['HOME']))->toBeTrue()
            ->and(is_dir($env['COMPOSER_HOME']))->toBeTrue()
            ->and($env['COMPOSER_NO_INTERACTION'])->toBe('1');
    } finally {
        if ($previous !== false) {
            putenv('HOME='.$previous);
        } else {
            putenv('HOME');
        }
    }
});

it('does not trust an installed dependency whose version differs from the lock file', function () {
    $base = $this->fixture.'/base';
    mkdir($base.'/vendor/composer', 0700, true);
    file_put_contents($base.'/vendor/autoload.php', '<?php');
    $package = ['name' => 'example/package', 'version' => '1.2.3', 'source' => ['reference' => 'abc']];
    file_put_contents($base.'/composer.lock', json_encode(['packages' => [$package]]));
    file_put_contents($base.'/vendor/composer/installed.json', json_encode(['packages' => [$package]]));
    expect(updaterInvoke($this->updater, 'vendorMatchesLock'))->toBeTrue();
    $package['version'] = '1.2.4';
    file_put_contents($base.'/vendor/composer/installed.json', json_encode(['packages' => [$package]]));
    expect(updaterInvoke($this->updater, 'vendorMatchesLock'))->toBeFalse();
});

it('configures PHP without creating executable files or symlinks in storage', function () {
    updaterInvoke($this->updater, 'prepareEnvironment', $this->fixture.'/run');
    $php = '/opt/alt/php85/usr/bin/php';
    (new ReflectionProperty(AppUpdate::class, 'php'))->setValue($this->updater, $php);
    updaterInvoke($this->updater, 'configurePhpEnvironment');
    $env = (new ReflectionProperty(AppUpdate::class, 'environment'))->getValue($this->updater);
    expect($env['PHP_BINARY'])->toBe($php)
        ->and(explode(PATH_SEPARATOR, $env['PATH'])[0])->toBe(dirname($php))
        ->and(file_exists($this->fixture.'/run/bin'))->toBeFalse();
});

it('filters identical files without dropping new or modified files', function () {
    $base = $this->fixture.'/base/app';
    $src = $this->fixture.'/package';
    file_put_contents($base.'/Same.php', 'same');
    file_put_contents($base.'/Changed.php', 'old');
    foreach (['Same.php' => 'same', 'Changed.php' => 'new', 'Added.php' => 'new'] as $name => $contents) {
        file_put_contents($src.'/'.$name, $contents);
    }
    $files = ['app/Same.php' => $src.'/Same.php', 'app/Changed.php' => $src.'/Changed.php', 'app/Added.php' => $src.'/Added.php'];
    expect(array_keys(updaterInvoke($this->updater, 'changedFiles', $files)))->toBe(['app/Changed.php', 'app/Added.php']);
});

it('resolves backup clients from a configured absolute path or PATH', function () {
    $bin = $this->fixture.'/package/mysqldump';
    file_put_contents($bin, '#!/bin/sh');
    chmod($bin, 0700);
    expect(DatabaseBackupBinary::resolve('mysql', '', ['mysql' => $bin]))->toBe($bin)
        ->and(DatabaseBackupBinary::resolve('mysql', dirname($bin)))->toBe($bin);
    expect(fn () => DatabaseBackupBinary::resolve('mysql', dirname($bin), ['mysql' => '/missing/mysqldump']))->toThrow(RuntimeException::class);
});
