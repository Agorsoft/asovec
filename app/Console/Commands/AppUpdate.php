<?php

namespace App\Console\Commands;

use App\Services\AppVersion;
use App\Services\DatabaseBackupBinary;
use App\Services\DatabaseNativeConnection;
use App\Services\UpdateHistory;
use App\Services\UpdatePackageUrl;
use App\Services\WebRestoreGate;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;

#[Signature('app:update {source : URL HTTPS o ruta local a un ZIP} {--keep-backups=3} {--no-migrate} {--no-composer} {--checksum=} {--run-id=}')]
#[Description('Aplica una actualización ZIP completa o parcial sin eliminar archivos ajenos al paquete')]
class AppUpdate extends Command
{
    private const MAX_ARCHIVE_BYTES = 268435456;

    private const MAX_ENTRY_BYTES = 268435456;

    private const MAX_EXPANDED_BYTES = 2147483648;

    private const MAX_ENTRIES = 20000;

    private const MAX_PATH_NODES = 50000;

    private array $environment = [];

    private array $journal = [];

    private array $createdDirectories = [];

    private string $php;

    private ?string $composer = null;

    private string $base;

    private string $run;

    private bool $vendorBackedUp = false;

    private bool $vendorInstalling = false;

    private ?array $generatedBefore = null;

    private array $originalModes = [];

    public function handle(): int
    {
        $this->base = base_path();
        $root = storage_path('app/updates');
        $runId = $this->option('run-id') ?: date('YmdHis').'_'.bin2hex(random_bytes(4));
        if (! preg_match('/\A[a-zA-Z0-9_-]{1,80}\z/', $runId)) {
            $this->error('Identificador de actualización inválido.');

            return self::FAILURE;
        }
        $this->run = $root.'/runs/run_'.$runId;
        $this->mkdir($this->run, 0700);
        if (is_file($this->run.'/started') || is_file($this->run.'/success') || is_file($this->run.'/failed')) {
            $this->error('Este identificador ya se ha utilizado.');

            return self::FAILURE;
        }
        $log = function (string $message): void {
            // A full disk must not prevent the error handler from attempting recovery.
            try {
                @file_put_contents($this->run.'/log.txt', $message.PHP_EOL, FILE_APPEND | LOCK_EX);
            } catch (\Throwable) {
                // Console output remains available.
            }
            $this->line($message);
        };
        // Use the same inode as DatabaseBackup; never follow a symbolic lock.
        $lockPath = $root.'/update.lock';
        $lock = is_link($lockPath) ? false : @fopen($lockPath, 'ce');
        if (! $lock || ! @chmod($lockPath, 0600) || ! flock($lock, LOCK_EX | LOCK_NB)) {
            $log('Error durante la actualización: ya hay otra actualización en curso.');
            file_put_contents($this->run.'/failed', date(DATE_ATOM));
            if ($lock) {
                fclose($lock);
            }

            return self::FAILURE;
        }
        $httpLock = null;
        $launchLock = null;
        $maintenance = false;
        $migrationStarted = false;
        $rollbackOk = true;
        $history = new UpdateHistory($root.'/history');
        $entry = null;
        try {
            if (is_file($this->run.'/journal.json') || is_file($this->run.'/started')) {
                $this->error('Este identificador ya se ha utilizado.');

                return self::FAILURE;
            }
            if (file_put_contents($this->run.'/started', date(DATE_ATOM)) === false) {
                throw new \RuntimeException('No se pudo registrar el inicio.');
            }
            $entry = [
                'run_id' => $runId,
                'started_at' => date(DATE_ATOM),
                'previous_version' => null,
                'package_version' => null,
                'status' => 'running',
            ];
            $entry['previous_version'] = AppVersion::installed();
            $history->save($entry);
            $log('Inicio de actualización: '.$runId);
            $log('Versión del código actual: '.($entry['previous_version'] ?? 'sin identificar'));
            if (config('app.maintenance.driver', 'file') !== 'file') {
                throw new \RuntimeException('El actualizador integrado requiere APP_MAINTENANCE_DRIVER=file en un servidor único.');
            }
            // All acquisitions are non-blocking. A restore may already own the HTTP
            // fence and request update.lock, so never wait while holding update.lock.
            // Also exclude a queued restore's launch between checking its marker and
            // taking the application offline. Keep both fences until final recovery.
            $launchLock = WebRestoreGate::lock('launch', LOCK_EX);
            if (! $launchLock) {
                throw new \RuntimeException('Se está iniciando una restauración. No se inició la actualización.');
            }
            $httpLock = WebRestoreGate::lock('http', LOCK_EX);
            if (! $httpLock) {
                throw new \RuntimeException('Hay peticiones u operaciones activas. No se inició la actualización.');
            }
            $log('Bloqueos exclusivos de peticiones y restauraciones adquiridos.');
            if (WebRestoreGate::active()) {
                throw new \RuntimeException('Hay una restauración web en curso o pendiente.');
            }
            if (is_file(storage_path('app/private/asovec-backups/.restore-pending.json')) || is_link(storage_path('app/private/asovec-backups/.restore-pending.json'))) {
                throw new \RuntimeException('Hay una restauración de base de datos sin finalizar.');
            }
            if (app()->isDownForMaintenance()) {
                throw new \RuntimeException('La aplicación ya está en mantenimiento. Revise la actualización anterior.');
            }
            if (! function_exists('proc_open')) {
                throw new \RuntimeException('proc_open no está disponible. Actualice manualmente mediante SSH o contacte con su proveedor.');
            }
            $this->prepareEnvironment($root);
            $this->php = $this->findPhp();
            $this->configurePhpEnvironment();
            $log('PHP CLI: '.$this->php);
            $this->runProcess([$this->php, '-r', 'echo PHP_VERSION, PHP_EOL;'], $log);
            $archive = $this->obtainArchive((string) $this->argument('source'));
            $checksum = $this->option('checksum');
            if ($checksum && (! preg_match('/\A[0-9a-f]{64}\z/i', $checksum) || ! hash_equals(strtolower($checksum), hash_file('sha256', $archive)))) {
                throw new \RuntimeException('Checksum SHA256 incorrecto.');
            }
            $tmp = $this->run.'/tmp';
            $this->mkdir($tmp, 0700);
            $this->extractZip($archive, $tmp);
            $source = $this->sourceDirectory($tmp);
            $files = $this->packageFiles($source);
            $entry['package_version'] = isset($files[AppVersion::MANIFEST])
                ? AppVersion::read($files[AppVersion::MANIFEST]) : null;
            $history->save($entry);
            $log('Versión del paquete: '.($entry['package_version'] ?? 'sin identificar (paquete anterior o parcial)'));
            if ($entry['previous_version'] !== null && $entry['package_version'] !== null
                && version_compare($entry['package_version'], $entry['previous_version'], '<')) {
                throw new \RuntimeException('El paquete contiene una versión anterior. La recuperación de versiones requiere un procedimiento coordinado de código y base de datos.');
            }
            $full = isset($files['artisan'], $files['composer.json'], $files['bootstrap/app.php'], $files['public/index.php']);
            $log(($full ? 'Paquete completo' : 'Paquete parcial').' — copia incremental de '.count($files).' archivos; no se eliminan archivos ausentes.');
            if (is_dir($source.'/vendor')) {
                $log('vendor del ZIP no se utiliza: las dependencias se verifican o instalan para este servidor.');
            }
            $files = $this->changedFiles($files);
            $log('Archivos nuevos o modificados: '.count($files).'.');
            $this->preflightFiles($files);
            $dependencyChanges = $this->dependencyChanges($files);
            $needComposer = $dependencyChanges || ! $this->vendorMatchesLock() || ! $this->autoloadIsUsable();
            if ($needComposer && $this->option('no-composer')) {
                throw new \RuntimeException('Las dependencias deben instalarse o repararse; --no-composer no es seguro.');
            }
            if ($needComposer) {
                $this->verifyComposerScriptPhp();
                $this->composer = $this->findComposer();
                $log('Composer: '.$this->composer);
                $check = $this->run.'/dependency-check';
                $this->mkdir($check, 0700);
                foreach (['composer.json', 'composer.lock'] as $name) {
                    $this->copyFile($files[$name] ?? $this->base.'/'.$name, $check.'/'.$name);
                }
                $this->runProcess([$this->php, $this->composer, 'validate', '--no-check-publish', '--no-interaction'], $log, $check);
                $this->runProcess([$this->php, $this->composer, 'check-platform-reqs', '--lock', '--no-dev', '--no-interaction'], $log, $check);
            } else {
                $log('Dependencias sin cambios y versiones instaladas coincidentes con composer.lock; se omite composer install.');
            }
            if (! $files && ! $needComposer && ! $this->hasPendingMigrations()) {
                $this->removeTree($tmp);
                $this->removeTree($archive);
                file_put_contents($this->run.'/success', date(DATE_ATOM));
                $entry['status'] = 'unchanged';
                $log('La aplicación ya está actualizada. No hay migraciones pendientes.');

                return self::SUCCESS;
            }
            $dumpBinary = null;
            if (! $this->option('no-migrate')) {
                $dumpBinary = $this->backupBinary();
                if ($dumpBinary !== null) {
                    $log('Herramienta de respaldo: '.$dumpBinary);
                    $this->runProcess([$dumpBinary, '--version'], $log);
                }
            }
            // Use the current application to enter maintenance, and a fresh CLI to run new code.
            $maintenance = true;
            $this->runArtisan(['down'], $log);
            $databaseFingerprint = null;
            if (! $this->option('no-migrate')) {
                $databaseFingerprint = $this->databaseFingerprint();
                $this->backupDatabase($log, $dumpBinary);
            }
            // Back up every file before changing any of them.
            foreach ($files as $relative => $path) {
                $this->remember($relative);
            }
            $this->saveJournal();
            $this->withInstallationMask(function () use ($files): void {
                foreach ($files as $relative => $path) {
                    $this->installFile($path, $relative);
                }
            });
            $this->saveJournal();
            $this->snapshotGeneratedFiles();
            if ($needComposer) {
                $vendor = $this->base.'/vendor';
                if (is_link($vendor)) {
                    throw new \RuntimeException('vendor es un enlace simbólico; requiere actualización manual.');
                }
                if (is_dir($vendor)) {
                    // Composer may change or remove existing packages; retain a complete copy.
                    $this->copyTree($vendor, $this->run.'/vendor-before');
                    $this->vendorBackedUp = true;
                }
                $this->vendorInstalling = true;
                $this->saveJournal();
                $this->withInstallationMask(function () use ($log): void {
                    $this->runProcess([$this->php, $this->composer, 'install', '--no-dev', '--optimize-autoloader', '--no-interaction', '--prefer-dist'], $log);
                });
                $this->runProcess([$this->php, $this->composer, 'check-platform-reqs', '--no-dev', '--no-interaction'], $log);
            }
            if (! $this->autoloadIsUsable()) {
                throw new \RuntimeException('El autoload de Composer no está operativo o es autoritativo.');
            }
            $this->runArtisan(['config:clear'], $log);
            $this->runArtisan(['--version'], $log);
            if (! $this->option('no-migrate')) {
                if (! hash_equals($databaseFingerprint, $this->cliDatabaseFingerprint())) {
                    throw new \RuntimeException('La conexión de BD de PHP CLI no coincide con la que se ha respaldado.');
                }
                $this->saveJournal(true);
                $migrationStarted = true;
                $this->runArtisan(['migrate', '--force'], $log);
            }
            $this->runArtisan(['optimize:clear'], $log);
            $this->runArtisan(['--version'], $log);
            $this->runArtisan(['up'], $log);
            $maintenance = false;
            // Metadata and cleanup are best effort after reopening the successfully updated app.
            try {
                file_put_contents($root.'/last-success.json', json_encode([
                    'run_id' => $runId, 'date' => date(DATE_ATOM), 'sha256' => hash_file('sha256', $archive),
                    'type' => $full ? 'full' : 'partial', 'files' => count($files),
                    'previous_version' => $entry['previous_version'], 'package_version' => $entry['package_version'],
                ], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
                $this->removeTree($tmp);
                $this->removeTree($archive);
                $this->rotateSuccessfulRuns($root, max(1, (int) $this->option('keep-backups')));
            } catch (\Throwable $e) {
                $log('AVISO: limpieza de temporales: '.$e->getMessage());
            }
            file_put_contents($this->run.'/success', date(DATE_ATOM));
            $entry['status'] = 'completed';
            $log('Actualización aplicada con éxito.');

            return self::SUCCESS;
        } catch (\Throwable $e) {
            $log('Error durante la actualización: '.$e->getMessage());
            if (! $maintenance && ! $migrationStarted && ! $this->journal) {
                try {
                    $this->removeTree($this->run.'/tmp');
                    $this->removeTree($this->run.'/package.zip');
                } catch (\Throwable $cleanupError) {
                    $log('AVISO: limpieza de preparación: '.$cleanupError->getMessage());
                }
            }
            if ($migrationStarted) {
                // MySQL DDL may commit partially. Never blindly import a dump over a live DB.
                $log('La migración pudo modificar la base de datos. Se conservan código nuevo y respaldos; no se restaura automáticamente la BD. Revise el log y restaure una copia coherente o complete la migración por SSH.');
                $log('La aplicación permanece en mantenimiento si no se había reabierto.');
            } else {
                try {
                    $this->rollback($log);
                    if ($maintenance) {
                        $this->runArtisan(['config:clear'], $log);
                        $this->runArtisan(['up'], $log);
                        $maintenance = false;
                    }
                } catch (\Throwable $restoreError) {
                    $rollbackOk = false;
                    $log('Rollback incompleto: '.$restoreError->getMessage());
                }
                $log($rollbackOk ? 'Rollback de archivos completado.' : 'Se requiere recuperación manual desde '.$this->run);
            }
            file_put_contents($this->run.'/failed', date(DATE_ATOM));
            if ($entry !== null) {
                $entry['status'] = ($migrationStarted || ! $rollbackOk) ? 'recovery_required' : 'failed';
            }

            return self::FAILURE;
        } finally {
            if ($entry !== null) {
                try {
                    $entry['finished_at'] = date(DATE_ATOM);
                    $history->save($entry);
                } catch (\Throwable $historyError) {
                    $log('AVISO: no se pudo finalizar el historial: '.$historyError->getMessage());
                }
            }
            WebRestoreGate::unlock($httpLock);
            WebRestoreGate::unlock($launchLock);
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    private function prepareEnvironment(string $root): void
    {
        $home = getenv('HOME');
        if (! $home || ! is_dir($home) || ! is_writable($home)) {
            $home = $root.'/process-home';
        }
        $composerHome = $root.'/composer-home';
        $this->mkdir($home, 0700);
        $this->mkdir($composerHome, 0700);
        $path = array_filter(array_merge(explode(PATH_SEPARATOR, getenv('PATH') ?: ''), [PHP_BINDIR, '/opt/homebrew/bin', '/usr/local/bin', '/usr/bin', '/bin']));
        $this->environment = ['HOME' => $home, 'COMPOSER_HOME' => $composerHome, 'COMPOSER_CACHE_DIR' => $composerHome.'/cache', 'PATH' => implode(PATH_SEPARATOR, array_unique($path)), 'COMPOSER_NO_INTERACTION' => '1', 'COMPOSER' => 'composer.json', 'COMPOSER_VENDOR_DIR' => false, 'COMPOSER_IGNORE_PLATFORM_REQS' => false, 'COMPOSER_IGNORE_PLATFORM_REQ' => false];
    }

    private function configurePhpEnvironment(): void
    {
        // Shared hosting may prohibit executing scripts or symlinks inside storage.
        // Invoke the verified PHP directly and prefer its installed directory in PATH.
        $this->environment['PATH'] = dirname($this->php).PATH_SEPARATOR.$this->environment['PATH'];
        $this->environment['PHP_BINARY'] = $this->php;
    }

    private function verifyComposerScriptPhp(): void
    {
        // Composer scripts may invoke bare php instead of @php. Check that the
        // actual shell resolves it to the correct CLI branch before changing files.
        $code = 'echo PHP_SAPI."|".PHP_MAJOR_VERSION.".".PHP_MINOR_VERSION;';
        $process = Process::fromShellCommandline('php -r '.escapeshellarg($code), $this->base, $this->environment);
        $process->setTimeout(10)->run();
        $expected = 'cli|'.PHP_MAJOR_VERSION.'.'.PHP_MINOR_VERSION;
        if (! $process->isSuccessful() || trim($process->getOutput()) !== $expected) {
            throw new \RuntimeException('El PHP de PATH no coincide con el PHP CLI seleccionado para los scripts de Composer. Configure UPDATE_PHP_BINARY con un ejecutable php de la rama correcta, o instale las dependencias mediante SSH antes de actualizar.');
        }
    }

    private function candidates(array $names): array
    {
        $paths = [];
        foreach (explode(PATH_SEPARATOR, $this->environment['PATH']) as $dir) {
            foreach ($names as $name) {
                $paths[] = rtrim($dir, '/').'/'.$name;
            }
        }

        return $paths;
    }

    private function findPhp(): string
    {
        $override = config('updates.php_binary');
        $branch = PHP_MAJOR_VERSION.'.'.PHP_MINOR_VERSION;
        $compact = PHP_MAJOR_VERSION.PHP_MINOR_VERSION;
        $paths = $override ? [$override] : array_merge(
            [PHP_BINDIR.'/php', dirname(PHP_BINARY).'/php', PHP_BINARY, '/opt/alt/php'.$compact.'/usr/bin/php', '/opt/cpanel/ea-php'.$compact.'/root/usr/bin/php', '/opt/plesk/php/'.$branch.'/bin/php'],
            $this->candidates(['php'.$branch, 'php'.$compact, 'php']),
            glob('/opt/alt/php*/usr/bin/php') ?: [], glob('/opt/cpanel/ea-php*/root/usr/bin/php') ?: [], glob('/opt/plesk/php/*/bin/php') ?: []
        );
        foreach (array_unique($paths) as $path) {
            if (! str_starts_with($path, '/') || ! is_file($path) || ! is_executable($path)) {
                continue;
            }
            try {
                $p = new Process([$path, '-r', 'echo PHP_SAPI."|".PHP_MAJOR_VERSION.".".PHP_MINOR_VERSION;'], $this->base, $this->environment);
                $p->setTimeout(10)->run();
                if ($p->isSuccessful() && trim($p->getOutput()) === 'cli|'.$branch) {
                    return $path;
                }
            } catch (\Throwable) {
                // Try another candidate.
            }
        }
        throw new \RuntimeException('No se encontró PHP CLI de la misma rama que PHP web ('.$branch.'). Configure UPDATE_PHP_BINARY en .env.');
    }

    private function findComposer(): string
    {
        $override = config('updates.composer_binary');
        $paths = $override ? [$override] : array_merge($this->candidates(['composer2', 'composer', 'composer.phar']), [$this->base.'/composer.phar']);
        foreach (array_unique($paths) as $path) {
            if (! str_starts_with($path, '/') || ! is_file($path) || ! is_readable($path)) {
                continue;
            }
            try {
                $p = new Process([$this->php, $path, '--version', '--no-ansi'], $this->base, $this->environment);
                $p->setTimeout(15)->run();
                if ($p->isSuccessful() && preg_match('/Composer version 2\./i', $p->getOutput().$p->getErrorOutput())) {
                    return $path;
                }
            } catch (\Throwable) {
                // Try another candidate.
            }
        }
        throw new \RuntimeException('Composer 2 no está disponible con el PHP seleccionado. Configure UPDATE_COMPOSER_BINARY en .env.');
    }

    private function runProcess(array $command, callable $log, ?string $cwd = null): void
    {
        $log('Ejecutando: '.implode(' ', array_map(fn ($arg) => escapeshellarg($arg), $command)));
        $p = new Process($command, $cwd ?? $this->base, $this->environment);
        $p->setTimeout(3000);
        $p->run(function ($type, $buffer) use ($log) {
            $log(trim($buffer));
        });
        if (! $p->isSuccessful()) {
            throw new \RuntimeException('Comando falló (código '.$p->getExitCode().'): '.$command[0].' '.($command[1] ?? ''));
        }
    }

    private function runArtisan(array $arguments, callable $log): void
    {
        $this->runProcess([$this->php, $this->base.'/artisan', ...$arguments], $log);
    }

    private function obtainArchive(string $source): string
    {
        // Verify and extract the same private snapshot, not a mutable upload path.
        $target = $this->run.'/package.zip';
        if (file_exists($target) || is_link($target)) {
            throw new \RuntimeException('Ya existe una preparación del paquete.');
        }
        if (preg_match('~^https://~i', $source)) {
            $out = @fopen($target, 'xb');
            if (! $out) {
                throw new \RuntimeException('No se pudo reservar el paquete privado.');
            }
            try {
                if (! chmod($target, 0600)) {
                    throw new \RuntimeException('No se pudo proteger el paquete privado.');
                }
                UpdatePackageUrl::download($source, $this->option('checksum'), $out, self::MAX_ARCHIVE_BYTES);
            } catch (\Throwable $e) {
                if (is_resource($out)) {
                    fclose($out);
                }
                @unlink($target);
                throw $e;
            } finally {
                if (is_resource($out)) {
                    fclose($out);
                }
            }
        } elseif (preg_match('~^[a-z][a-z0-9+.-]*://~i', $source)) {
            throw new \RuntimeException('Solo se admiten URLs HTTPS.');
        } else {
            clearstatcache(true, $source);
            if (is_link($source) || ! is_file($source) || ! is_readable($source)) {
                throw new \RuntimeException('Paquete inexistente, enlazado o ilegible.');
            }
            $in = @fopen($source, 'rb');
            if (! $in) {
                throw new \RuntimeException('No se pudo abrir el paquete.');
            }
            $out = null;
            try {
                $stat = fstat($in);
                $size = $stat['size'] ?? -1;
                if (! $stat || ($stat['mode'] & 0170000) !== 0100000 || $size < 1 || $size > self::MAX_ARCHIVE_BYTES) {
                    throw new \RuntimeException('Paquete vacío, especial o superior a 256 MiB.');
                }
                $out = @fopen($target, 'xb');
                if (! $out || ! chmod($target, 0600) || stream_copy_to_stream($in, $out, self::MAX_ARCHIVE_BYTES + 1) !== $size || ! fflush($out)) {
                    throw new \RuntimeException('No se pudo preparar una copia exacta del paquete.');
                }
            } catch (\Throwable $e) {
                if (is_resource($out)) {
                    fclose($out);
                    @unlink($target);
                }
                throw $e;
            } finally {
                fclose($in);
                if (is_resource($out)) {
                    fclose($out);
                }
            }
        }
        clearstatcache(true, $target);
        $size = is_file($target) ? filesize($target) : false;
        if ($size === false || $size < 1 || $size > self::MAX_ARCHIVE_BYTES || is_link($target)) {
            @unlink($target);
            throw new \RuntimeException('Paquete vacío, ilegible o superior a 256 MiB.');
        }

        return $target;
    }

    private function pathKey(string $path): string
    {
        // Match common case-insensitive filesystems, including macOS when intl is present.
        if (class_exists(\Normalizer::class)) {
            $path = \Normalizer::normalize($path, \Normalizer::FORM_C);
            if ($path === false) {
                throw new \RuntimeException('Nombre Unicode inválido en paquete.');
            }
        }

        return function_exists('mb_strtolower') ? mb_strtolower($path, 'UTF-8') : strtolower($path);
    }

    private function extractZip(string $archive, string $dest): void
    {
        if (! class_exists(\ZipArchive::class)) {
            throw new \RuntimeException('Se requiere la extensión PHP zip.');
        }
        if (is_link($dest) || ! is_dir($dest)) {
            throw new \RuntimeException('Directorio de extracción no válido.');
        }
        $zip = new \ZipArchive;
        if ($zip->open($archive, \ZipArchive::RDONLY | \ZipArchive::CHECKCONS) !== true) {
            throw new \RuntimeException('Paquete ZIP inválido o inconsistente.');
        }
        try {
            $total = 0;
            $seen = [];
            $nodes = [];
            $pathBytes = 0;
            $entries = [];
            if ($zip->numFiles < 1 || $zip->numFiles > self::MAX_ENTRIES) {
                throw new \RuntimeException('Número de entradas no admitido en ZIP.');
            }
            // Validate the entire central directory before writing any entry.
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $stat = $zip->statIndex($i);
                if (! is_array($stat) || ! is_string($stat['name'] ?? null) || ! is_int($stat['size'] ?? null) || ! is_int($stat['crc'] ?? null)) {
                    throw new \RuntimeException('Metadatos ZIP inválidos.');
                }
                $name = $stat['name'];
                $directory = str_ends_with($name, '/');
                $relative = $directory ? substr($name, 0, -1) : $name;
                $this->validateRelativePath($relative);
                $key = $this->pathKey($relative);
                if (isset($seen[$key])) {
                    throw new \RuntimeException('Ruta duplicada o ambigua en ZIP: '.$relative);
                }
                $seen[$key] = true;
                $opsys = $attributes = 0;
                if (! $zip->getExternalAttributesIndex($i, $opsys, $attributes)) {
                    throw new \RuntimeException('Atributos ZIP no disponibles.');
                }
                $mode = ($attributes >> 16) & 0170000;
                if ($opsys === \ZipArchive::OPSYS_UNIX && ! in_array($mode, [0, $directory ? 0040000 : 0100000], true)) {
                    throw new \RuntimeException('Enlace simbólico o archivo especial en ZIP: '.$relative);
                }
                if (($stat['encryption_method'] ?? 0) !== 0 || $stat['size'] < 0 || $stat['size'] > self::MAX_ENTRY_BYTES || ($directory && $stat['size'] !== 0)) {
                    throw new \RuntimeException('Entrada ZIP cifrada, inválida o superior a 256 MiB.');
                }
                $total += $stat['size'];
                if ($total > self::MAX_EXPANDED_BYTES) {
                    throw new \RuntimeException('ZIP descomprimido superior a 2 GiB.');
                }
                $prefix = '';
                $parts = explode('/', $relative);
                foreach ($parts as $j => $part) {
                    $prefix .= ($j === 0 ? '' : '/').$part;
                    $nodeKey = $this->pathKey($prefix);
                    $isDir = $j < count($parts) - 1 || $directory;
                    if (isset($nodes[$nodeKey]) && $nodes[$nodeKey] !== [$prefix, $isDir]) {
                        throw new \RuntimeException('Conflicto de rutas o tipos en ZIP: '.$relative);
                    }
                    if (! isset($nodes[$nodeKey])) {
                        $pathBytes += strlen($prefix) + strlen($nodeKey);
                        if (count($nodes) >= self::MAX_PATH_NODES || $pathBytes > 8388608) {
                            throw new \RuntimeException('Inventario de rutas ZIP demasiado complejo.');
                        }
                    }
                    $nodes[$nodeKey] = [$prefix, $isDir];
                }
                $entries[] = [$name, $relative, $directory, $stat];
            }
            $free = disk_free_space($dest);
            if ($free === false || $free < $total) {
                throw new \RuntimeException('Espacio insuficiente para descomprimir el ZIP.');
            }
            foreach ($entries as [$name, $relative, $directory, $stat]) {
                // Existing links or files cannot redirect an extraction.
                $target = $dest;
                $parts = explode('/', $relative);
                foreach ($parts as $j => $part) {
                    $target .= '/'.$part;
                    $isDir = $j < count($parts) - 1 || $directory;
                    if (is_link($target) || (file_exists($target) && (! $isDir || ! is_dir($target)))) {
                        throw new \RuntimeException('Destino de extracción ocupado o enlazado.');
                    }
                    if ($isDir) {
                        $this->mkdir($target, 0700);
                    }
                }
                if ($directory) {
                    continue;
                }
                $in = $zip->getStream($name);
                $out = $in ? @fopen($target, 'xb') : false;
                if (! $in || ! $out) {
                    if (is_resource($in)) {
                        fclose($in);
                    }
                    throw new \RuntimeException('No se pudo extraer '.$relative);
                }
                try {
                    if (! chmod($target, 0600) || stream_copy_to_stream($in, $out, $stat['size'] + 1) !== $stat['size'] || ! fflush($out)) {
                        throw new \RuntimeException('Extracción incompleta: '.$relative);
                    }
                    if (hash_file('crc32b', $target) !== sprintf('%08x', $stat['crc'] & 0xFFFFFFFF)) {
                        throw new \RuntimeException('CRC incorrecto en ZIP: '.$relative);
                    }
                } finally {
                    fclose($in);
                    fclose($out);
                }
            }
        } finally {
            $zip->close();
        }
    }

    private function validateRelativePath(string $relative): void
    {
        if ($relative === '' || strlen($relative) > 1024 || preg_match('//u', $relative) !== 1 || str_contains($relative, '\\') || preg_match('/[\x00-\x1f\x7f:]/', $relative) || preg_match('~(^|/)(\.{1,2})($|/)~', $relative) || str_starts_with($relative, '/') || str_ends_with($relative, '/') || str_contains($relative, '//')) {
            throw new \RuntimeException('Ruta inválida en paquete.');
        }
        foreach (explode('/', $relative) as $part) {
            if (strlen($part) > 255 || rtrim($part, ' .') !== $part) {
                throw new \RuntimeException('Componente de ruta inválido en paquete.');
            }
        }
    }

    private function sourceDirectory(string $tmp): string
    {
        $entries = array_values(array_filter(scandir($tmp), fn ($name) => ! in_array($name, ['.', '..', '__MACOSX', '.DS_Store'], true)));
        $roots = ['app', 'bootstrap', 'config', 'database', 'lang', 'public', 'resources', 'routes', 'tests', 'storage', 'vendor', 'node_modules', '.git', '__macosx'];
        if (count($entries) === 1 && is_dir($tmp.'/'.$entries[0]) && ! in_array($this->pathKey($entries[0]), $roots, true) && ! str_starts_with($entries[0], '.')) {
            return $tmp.'/'.$entries[0];
        }

        return $tmp;
    }

    private function allowed(string $relative): bool
    {
        $parts = explode('/', $relative);
        foreach (explode('/', $this->pathKey($relative)) as $part) {
            if ($part === '.git' || $part === '.ds_store' || $part === 'auth.json' || str_starts_with($part, '.env') || preg_match('/\.(sqlite[0-9]?|sqlite-wal|sqlite-shm|sql|log|bak)$/i', $part)) {
                return false;
            }
        }
        if (in_array($relative, ['artisan', 'composer.json', 'composer.lock', 'package.json', 'package-lock.json', 'vite.config.js', 'phpunit.xml', 'pint.json'], true)) {
            return true;
        }
        $key = $this->pathKey($relative);
        if (str_starts_with($key, 'bootstrap/cache/') || $key === 'bootstrap/cache' || str_starts_with($key, 'public/storage/') || $key === 'public/storage' || $key === 'public/hot' || ($key === 'public/.htaccess' && ($relative !== 'public/.htaccess' || is_file($this->base.'/public/.htaccess')))) {
            return false;
        }
        if ($parts[0] === 'database') {
            return in_array($parts[1] ?? '', ['migrations', 'factories', 'seeders'], true);
        }

        return in_array($parts[0], ['app', 'bootstrap', 'config', 'lang', 'public', 'resources', 'routes', 'tests'], true) && count($parts) > 1;
    }

    private function packageFiles(string $source): array
    {
        $result = [];
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($source, \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $file) {
            $relative = substr($file->getPathname(), strlen($source) + 1);
            if (! $this->allowed($relative)) {
                continue;
            }
            if (! $file->isFile() || $file->isLink()) {
                throw new \RuntimeException('Archivo no regular: '.$relative);
            }
            $this->safeDestination($relative);
            $result[$relative] = $file->getPathname();
        }
        if (! $result) {
            throw new \RuntimeException('El ZIP no contiene archivos de aplicación admitidos.');
        }
        ksort($result);

        return $result;
    }

    private function safeDestination(string $relative): string
    {
        clearstatcache();
        $this->validateRelativePath($relative);
        $path = $this->base;
        $parts = explode('/', $relative);
        foreach ($parts as $i => $part) {
            if (is_dir($path)) {
                $names = scandir($path);
                if ($names === false) {
                    throw new \RuntimeException('No se pudo comprobar el directorio de destino.');
                }
                $matched = in_array($part, $names, true);
                foreach ($names as $existing) {
                    if ($existing === $part || $existing === '.' || $existing === '..') {
                        continue;
                    }
                    if ($this->pathKey($existing) === $this->pathKey($part)) {
                        // macOS may expose the same spelling in decomposed form.
                        if (class_exists(\Normalizer::class) && \Normalizer::normalize($existing) === \Normalizer::normalize($part) && file_exists($path.'/'.$part)) {
                            $matched = true;

                            continue;
                        }
                        throw new \RuntimeException('Destino con nombre ambiguo: '.$relative);
                    }
                }
                if (! $matched && (file_exists($path.'/'.$part) || is_link($path.'/'.$part))) {
                    throw new \RuntimeException('Destino con nombre ambiguo: '.$relative);
                }
            }
            $path .= '/'.$part;
            if (is_link($path)) {
                throw new \RuntimeException('Destino con enlace simbólico: '.$relative);
            }
            if (file_exists($path) && ($i === count($parts) - 1 ? ! is_file($path) : ! is_dir($path))) {
                throw new \RuntimeException('Conflicto de tipo de archivo: '.$relative);
            }
        }

        return $path;
    }

    private function changedFiles(array $files): array
    {
        return array_filter($files, function (string $source, string $relative): bool {
            $dest = $this->safeDestination($relative);
            if (! is_file($dest)) {
                return true;
            }
            $a = hash_file('sha256', $source);
            $b = hash_file('sha256', $dest);
            if ($a === false || $b === false) {
                throw new \RuntimeException('No se pudo comparar: '.$relative);
            }

            return ! hash_equals($a, $b);
        }, ARRAY_FILTER_USE_BOTH);
    }

    private function hasPendingMigrations(): bool
    {
        $migrator = app('migrator');
        if (! $migrator->repositoryExists()) {
            return true;
        }
        $files = $migrator->getMigrationFiles(array_merge($migrator->paths(), [database_path('migrations')]));

        return count(array_diff(array_keys($files), $migrator->getRepository()->getRan())) > 0;
    }

    private function preflightFiles(array $files): void
    {
        $bytes = 0;
        foreach ($files as $relative => $source) {
            $dest = $this->safeDestination($relative);
            $parent = dirname($dest);
            while (! is_dir($parent)) {
                $parent = dirname($parent);
            }
            if (! is_writable($parent)) {
                throw new \RuntimeException('Directorio no escribible: '.$parent);
            }
            $bytes += filesize($source) + (is_file($dest) ? filesize($dest) : 0);
        }
        foreach ([$this->base, $this->run] as $dir) {
            $free = @disk_free_space($dir);
            if ($free !== false && $free < $bytes) {
                throw new \RuntimeException('Espacio insuficiente para archivos y sus copias de seguridad.');
            }
        }
    }

    private function dependencyChanges(array $files): bool
    {
        foreach (['composer.json', 'composer.lock'] as $name) {
            if (isset($files[$name]) && (! is_file($this->base.'/'.$name) || hash_file('sha256', $files[$name]) !== hash_file('sha256', $this->base.'/'.$name))) {
                return true;
            }
        }

        return false;
    }

    private function vendorMatchesLock(): bool
    {
        try {
            if (! is_file($this->base.'/composer.lock') || ! is_file($this->base.'/vendor/composer/installed.json')) {
                return false;
            }
            $lock = json_decode(file_get_contents($this->base.'/composer.lock'), true, flags: JSON_THROW_ON_ERROR);
            $installed = json_decode(file_get_contents($this->base.'/vendor/composer/installed.json'), true, flags: JSON_THROW_ON_ERROR);
            if (! is_file($this->base.'/vendor/autoload.php') || ! isset($lock['packages'], $installed['packages'])) {
                return false;
            }
            $versions = array_column($installed['packages'], null, 'name');
            foreach ($lock['packages'] as $package) {
                $actual = $versions[$package['name']] ?? [];
                if (($actual['version'] ?? null) !== $package['version'] || ($actual['source']['reference'] ?? null) !== ($package['source']['reference'] ?? null)) {
                    return false;
                }
            }

            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    private function remember(string $relative): void
    {
        if (array_key_exists($relative, $this->journal)) {
            return;
        }
        $dest = $this->safeDestination($relative);
        $exists = is_file($dest);
        if ($exists) {
            $this->copyFile($dest, $this->run.'/backups/'.$relative);
            $this->originalModes[$relative] = fileperms($dest) & 0777;
        }
        $this->journal[$relative] = $exists;
    }

    private function saveJournal(bool $migrationStarted = false): void
    {
        $data = json_encode(['files' => $this->journal, 'directories' => $this->createdDirectories, 'generated_before' => $this->generatedBefore, 'modes' => $this->originalModes, 'vendor_backed_up' => $this->vendorBackedUp, 'vendor_installing' => $this->vendorInstalling, 'migration_started' => $migrationStarted], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR);
        if (file_put_contents($this->run.'/journal.json.tmp', $data, LOCK_EX) === false || ! rename($this->run.'/journal.json.tmp', $this->run.'/journal.json')) {
            throw new \RuntimeException('No se pudo guardar el registro de recuperación.');
        }
    }

    /** The detached web launcher uses 0077 for private recovery files.
     * Installation directories and Composer-published public assets need normal
     * read/traverse permissions. Restore the inherited mask even on failure.
     */
    private function withInstallationMask(callable $operation): void
    {
        $previous = umask(0022);
        try {
            $operation();
        } finally {
            umask($previous);
        }
    }

    private function installFile(string $source, string $relative): void
    {
        $dest = $this->safeDestination($relative);
        $dir = dirname($dest);
        $missing = [];
        while (! is_dir($dir)) {
            $missing[] = $dir;
            $dir = dirname($dir);
        }
        foreach (array_reverse($missing) as $directory) {
            $this->mkdir($directory);
            $this->createdDirectories[] = $directory;
        }
        $mode = is_file($dest) ? fileperms($dest) & 0777 : ($relative === 'artisan' ? 0755 : 0644);
        $temp = tempnam(dirname($dest), '.asovec-update-');
        if ($temp === false) {
            throw new \RuntimeException('No se pudo crear archivo temporal.');
        }
        try {
            $this->copyFile($source, $temp);
            if (! chmod($temp, $mode) || ! rename($temp, $dest)) {
                throw new \RuntimeException('No se pudo instalar '.$relative);
            }
        } finally {
            if (is_file($temp)) {
                unlink($temp);
            }
        }
    }

    private function generatedFiles(): array
    {
        $result = [];
        foreach (['public', 'bootstrap/cache'] as $root) {
            $dir = $this->base.'/'.$root;
            if (! is_dir($dir)) {
                continue;
            }
            $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));
            foreach ($it as $file) {
                $relative = substr($file->getPathname(), strlen($this->base) + 1);
                if ($file->isLink() || ! $file->isFile()) {
                    continue;
                }
                if (str_starts_with($relative, 'public/storage/')) {
                    continue;
                }
                $result[$relative] = true;
            }
        }

        return $result;
    }

    private function snapshotGeneratedFiles(): void
    {
        $this->generatedBefore = $this->generatedFiles();
        foreach ($this->generatedBefore as $relative => $_) {
            $this->remember($relative);
        }
        $this->saveJournal();
    }

    private function rollback(callable $log): void
    {
        if ($this->vendorInstalling) {
            $this->removeTree($this->base.'/vendor');
        }
        if ($this->vendorInstalling && $this->vendorBackedUp && ! @rename($this->run.'/vendor-before', $this->base.'/vendor')) {
            $this->copyTree($this->run.'/vendor-before', $this->base.'/vendor');
        }
        if ($this->generatedBefore !== null) {
            foreach (array_diff_key($this->generatedFiles(), $this->generatedBefore) as $relative => $_) {
                if (! unlink($this->safeDestination($relative))) {
                    throw new \RuntimeException('No se pudo retirar '.$relative);
                }
            }
        }
        foreach (array_reverse($this->journal, true) as $relative => $existed) {
            $dest = $this->safeDestination($relative);
            if ($existed) {
                $this->installFile($this->run.'/backups/'.$relative, $relative);
                if (! chmod($dest, $this->originalModes[$relative])) {
                    throw new \RuntimeException('No se pudo restaurar permisos de '.$relative);
                }
            } elseif (is_file($dest) && ! unlink($dest)) {
                throw new \RuntimeException('No se pudo retirar '.$relative);
            }
        }
        foreach (array_reverse($this->createdDirectories) as $dir) {
            if (is_dir($dir) && count(scandir($dir)) === 2) {
                rmdir($dir);
            }
        }
    }

    private function autoloadIsUsable(): bool
    {
        $code = <<<'CODE'
$loader = require 'vendor/autoload.php';
$lock = json_decode(file_get_contents('composer.lock'), true, flags: JSON_THROW_ON_ERROR);
foreach (array_merge([$lock['platform'] ?? []], array_column($lock['packages'], 'require')) as $requirements) {
    foreach ($requirements as $name => $constraint) {
        if (str_starts_with($name, 'ext-') && !extension_loaded(substr($name, 4))) { exit(2); }
    }
}
exit(!$loader->isClassMapAuthoritative() && class_exists('Illuminate\Foundation\Application') ? 0 : 1);
CODE;
        $p = new Process([$this->php, '-r', $code], $this->base, $this->environment);
        $p->setTimeout(30)->run();

        return $p->isSuccessful();
    }

    private function databaseFingerprint(): string
    {
        $connection = DB::connection();
        $cfg = $connection->getConfig();

        return hash('sha256', json_encode([$connection->getDriverName(), $connection->getDatabaseName(), $cfg['host'] ?? null, $cfg['port'] ?? null, $cfg['unix_socket'] ?? null, $cfg['username'] ?? null, $cfg['prefix'] ?? null], JSON_THROW_ON_ERROR));
    }

    private function cliDatabaseFingerprint(): string
    {
        $code = <<<'CODE'
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
if (!$app->isDownForMaintenance()) { exit(2); }
$c = Illuminate\Support\Facades\DB::connection();
$cfg = $c->getConfig();
echo hash('sha256', json_encode([$c->getDriverName(), $c->getDatabaseName(), $cfg['host'] ?? null, $cfg['port'] ?? null, $cfg['unix_socket'] ?? null, $cfg['username'] ?? null, $cfg['prefix'] ?? null], JSON_THROW_ON_ERROR));
CODE;
        $p = new Process([$this->php, '-r', $code], $this->base, $this->environment);
        $p->setTimeout(60)->run();
        if (! $p->isSuccessful()) {
            throw new \RuntimeException('No se pudo verificar la conexión de BD de PHP CLI.');
        }

        return trim($p->getOutput());
    }

    private function backupBinary(): ?string
    {
        $driver = DB::connection()->getDriverName();
        if ($driver === 'sqlite') {
            return null;
        }

        if (in_array($driver, ['mysql', 'mariadb'], true)) {
            return (new DatabaseNativeConnection($this->environment['PATH']))->dumpBinary();
        }

        return DatabaseBackupBinary::resolve($driver, $this->environment['PATH'], [
            'mysql' => config('updates.mysqldump_binary'),
            'pgsql' => config('updates.pg_dump_binary'),
        ]);
    }

    private function backupDatabase(callable $log, ?string $binary): void
    {
        $connection = DB::connection();
        $cfg = $connection->getConfig();
        $driver = $connection->getDriverName();
        if (is_array($cfg['host'] ?? null) || (isset($cfg['read']) || isset($cfg['write']))) {
            throw new \RuntimeException('La conexión usa varios servidores; el respaldo requiere configuración manual.');
        }
        if ($driver === 'sqlite') {
            $path = $this->run.'/database.sqlite';
            $pdo = $connection->getPdo();
            $pdo->exec('VACUUM INTO '.$pdo->quote($path));
            if (! is_file($path) || filesize($path) === 0) {
                throw new \RuntimeException('Copia SQLite inválida.');
            }
            chmod($path, 0600);
            $log('Copia SQLite creada.');

            return;
        }
        $environment = $this->environment;
        $target = null;
        if (in_array($driver, ['mysql', 'mariadb'], true)) {
            if ($binary === null) {
                throw new \RuntimeException('Falta la herramienta de respaldo.');
            }
            // Same verified target, transport and vendor-aware flags as manual backups.
            $target = new DatabaseNativeConnection($this->environment['PATH']);
            if ($target->dumpBinary() !== $binary) {
                throw new \RuntimeException('La herramienta de respaldo cambió durante la actualización.');
            }
            $target->assertClientTarget();
            $command = $target->dumpCommand();
        } elseif ($driver === 'pgsql') {
            if ($binary === null) {
                throw new \RuntimeException('Falta la herramienta de respaldo.');
            }
            $command = [$binary, '--no-password', '--host='.($cfg['host'] ?? '127.0.0.1'), '--port='.($cfg['port'] ?? 5432), '--username='.$cfg['username'], '--dbname='.$cfg['database']];
            $environment['PGPASSWORD'] = (string) ($cfg['password'] ?? '');
            $environment['PGSSLMODE'] = (string) ($cfg['sslmode'] ?? 'prefer');
        } else {
            throw new \RuntimeException('No hay copia automática segura para '.$driver.'. Actualice manualmente.');
        }
        $path = $this->run.'/db_dump.sql';
        $fp = fopen($path, 'xb');
        if (! $fp) {
            throw new \RuntimeException('No se pudo crear el respaldo SQL.');
        }
        chmod($path, 0600);
        try {
            $p = $target !== null ? $target->process($command, 3000) : new Process($command, $this->base, $environment);
            $p->setTimeout(3000);
            $p->run(function ($type, $buffer) use ($fp) {
                if ($type === Process::OUT && fwrite($fp, $buffer) !== strlen($buffer)) {
                    throw new \RuntimeException('Error al escribir el respaldo SQL.');
                }
            });
            if (! $p->isSuccessful()) {
                throw new \RuntimeException('La herramienta de copia de BD falló (código '.$p->getExitCode().'). Compruebe permisos y conexión.');
            }
        } catch (\Throwable $e) {
            fclose($fp);
            unlink($path);
            throw $e;
        }
        fclose($fp);
        if (filesize($path) === 0) {
            unlink($path);
            throw new \RuntimeException('La copia de BD está vacía.');
        }
        $log('Copia de base de datos creada correctamente ('.($target?->engine ?? $driver).').');
    }

    private function mkdir(string $path, int $mode = 0755): void
    {
        if (! is_dir($path) && ! mkdir($path, $mode, true) && ! is_dir($path)) {
            throw new \RuntimeException('No se pudo crear '.$path);
        }
    }

    private function copyFile(string $source, string $dest): void
    {
        $this->mkdir(dirname($dest), 0700);
        if (! copy($source, $dest) || hash_file('sha256', $source) !== hash_file('sha256', $dest)) {
            throw new \RuntimeException('No se pudo copiar '.$source);
        }
    }

    private function copyTree(string $source, string $dest): void
    {
        if (is_link($source)) {
            if (! symlink(readlink($source), $dest)) {
                throw new \RuntimeException('No se pudo respaldar enlace '.$source);
            }

            return;
        }
        if (is_dir($source)) {
            $this->mkdir($dest, 0700);
            foreach (new \FilesystemIterator($source, \FilesystemIterator::SKIP_DOTS) as $item) {
                $this->copyTree($item->getPathname(), $dest.'/'.$item->getFilename());
            }
        } else {
            if (! is_file($source)) {
                throw new \RuntimeException('Archivo especial en vendor: '.$source);
            }
            $this->copyFile($source, $dest);
        }
        if (! chmod($dest, fileperms($source) & 0777)) {
            throw new \RuntimeException('No se pudieron conservar permisos en respaldo.');
        }
    }

    private function removeTree(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            if (! unlink($path)) {
                throw new \RuntimeException('No se pudo eliminar '.$path);
            }

            return;
        }
        if (! is_dir($path)) {
            return;
        }
        foreach (new \FilesystemIterator($path, \FilesystemIterator::SKIP_DOTS) as $item) {
            $this->removeTree($item->getPathname());
        }
        if (! rmdir($path)) {
            throw new \RuntimeException('No se pudo eliminar '.$path);
        }
    }

    private function rotateSuccessfulRuns(string $root, int $keep): void
    {
        $runs = array_filter(glob($root.'/runs/run_*', GLOB_ONLYDIR) ?: [], fn ($dir) => is_file($dir.'/success'));
        rsort($runs);
        // Current run does not yet have its success marker.
        foreach (array_slice($runs, max(0, $keep - 1)) as $dir) {
            $this->removeTree($dir);
        }
    }
}
