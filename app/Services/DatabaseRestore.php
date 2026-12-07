<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;

/** Deliberately CLI-only. The operator must stop all other database writers. */
final class DatabaseRestore
{
    public function __construct(private DatabaseBackup $backups) {}

    private function pending(): string
    {
        return $this->backups->directory().'/.restore-pending.json';
    }

    private function requireMaintenance(): void
    {
        if (PHP_SAPI !== 'cli' || config('app.maintenance.driver', 'file') !== 'file' || ! app()->isDownForMaintenance()) {
            throw new BackupSafetyException('Se requiere terminal y modo mantenimiento local (php artisan down). Detenga también todos los procesos que escriban en la base de datos.');
        }
    }

    private function inspect(string $name, DatabaseNativeConnection $target, bool $compareSchema = true): array
    {
        $path = $this->backups->path($name);
        if ($path === null) throw new BackupSafetyException('Copia inexistente o nombre inválido.');
        $data = DatabaseBackupManifest::read($path);
        if (! self::compatibleVersion($data['app_version'] ?? null, AppVersion::installed()) || ($data['driver'] ?? null) !== $target->driver || ($data['target_sha256'] ?? null) !== $target->fingerprint || ($data['supported'] ?? false) !== true) {
            throw new BackupSafetyException('Copia incompatible: versión, instalación, servidor o estructura no admitidos.');
        }
        if ($compareSchema) $this->assertSchema($target, $data);
        return [$data, DatabaseBackupManifest::verifiedInput($path, $data)];
    }

    /** Allow known schema-compatible upgrades only; retain signed schema/migrations/target checks. */
    public static function compatibleVersion(?string $backup, ?string $installed): bool
    {
        return $backup !== null && ($backup === $installed || ($backup === '1.5.0' && $installed === '1.5.1') || ($installed === '1.6.0' && in_array($backup, ['1.5.0', '1.5.1'], true)));
    }

    private function assertSchema(DatabaseNativeConnection $target, array $data): void
    {
        $schema = DatabaseBackupManifest::schema($target);
        if (! $schema['supported'] || $schema['schema_sha256'] !== ($data['schema_sha256'] ?? null) || $schema['migrations_sha256'] !== ($data['migrations_sha256'] ?? null)) {
            throw new BackupSafetyException('La estructura o el historial de migraciones no coincide con la copia.');
        }
    }

    public function check(string $name): void
    {
        $this->backups->exclusive(function () use ($name): void {
            if ($this->backups->hasPendingRestore()) throw new BackupSafetyException('Hay una restauración sin finalizar.');
            $target = new DatabaseNativeConnection();
            $target->assertClientTarget();
            [, $file] = $this->inspect($name, $target);
            fclose($file);
        }, true);
    }

    private function savePending(array $entry): void
    {
        $entry['hmac'] = DatabaseBackupManifest::sign($entry, DatabaseBackupManifest::key());
        DatabaseBackupManifest::write($this->pending(), $entry);
    }

    private function readPending(): array
    {
        $path = $this->pending();
        if (is_link($path) || ! is_file($path) || filesize($path) > 16384) throw new BackupSafetyException('No hay un registro de recuperación válido.');
        $entry = json_decode(file_get_contents($path), true, 16, JSON_THROW_ON_ERROR);
        if (! is_array($entry)) throw new BackupSafetyException('Registro de recuperación inválido.');
        $hmac = $entry['hmac'] ?? null;
        unset($entry['hmac']);
        if (! is_string($hmac) || ! hash_equals(DatabaseBackupManifest::sign($entry, DatabaseBackupManifest::key()), $hmac) || ! preg_match('/\A[a-f0-9]{32}\z/', $entry['id'] ?? '')) {
            throw new BackupSafetyException('Registro de recuperación no autenticado.');
        }
        return $entry;
    }

    private function finish(array $entry, string $status): array
    {
        $entry['status'] = $status;
        $entry['finished_at'] = gmdate(DATE_ATOM);
        DatabaseBackupManifest::write($this->backups->directory().'/.restore-'.$entry['id'].'.json', $entry);
        if (! unlink($this->pending())) throw new BackupSafetyException('No se pudo cerrar el registro. Mantenga el mantenimiento y revise la recuperación.');
        return $entry;
    }

    private function import(DatabaseNativeConnection $target, array $data, $file): void
    {
        $this->requireMaintenance();
        $target->assertClientTarget();
        if (! rewind($file)) throw new BackupSafetyException('No se pudo leer la copia.');
        // Never allow reconnect, LOCAL INFILE or shell client commands; never use --force.
        $process = $target->process($target->clientCommand(), 3000);
        $process->setInput($file);
        try {
            $process->run(function (string $type, string $buffer) use ($process): void {
                // SQL errors may contain private data. Do not retain or print them.
                $process->clearOutput();
                $process->clearErrorOutput();
            });
        } finally {
            if ($process->isRunning()) $process->stop(1);
        }
        if (! $process->isSuccessful()) throw new BackupSafetyException('El cliente SQL no completó la restauración.');
        DB::purge();
        $fresh = new DatabaseNativeConnection();
        if ($fresh->fingerprint !== $target->fingerprint) throw new BackupSafetyException('La conexión cambió durante la restauración.');
        $this->assertSchema($fresh, $data);
    }

    public function restore(string $name, string $confirmation, ?callable $progress = null, ?callable $afterImport = null): array
    {
        $this->requireMaintenance();
        return $this->backups->exclusive(function ($create) use ($name, $confirmation, $progress, $afterImport): array {
            if ($this->backups->hasPendingRestore()) throw new BackupSafetyException('Hay una restauración sin finalizar. Utilice --recover.');
            $target = new DatabaseNativeConnection();
            $this->confirm($target, $confirmation);
            $target->assertClientTarget();
            [$data, $input] = $this->inspect($name, $target);
            $priorInput = null;
            try {
                // The lock is already held, so create the mandatory backup without reacquiring it.
                $this->reportProgress($progress, 'backing_up');
                $prior = $create(3000);
                [$priorData, $priorInput] = $this->inspect($prior, $target);
                $entry = ['id' => bin2hex(random_bytes(16)), 'started_at' => gmdate(DATE_ATOM), 'selected' => $name, 'prior' => $prior, 'target_sha256' => $target->fingerprint, 'status' => 'running'];
                $this->savePending($entry);
                try {
                    $this->reportProgress($progress, 'importing');
                    $this->import($target, $data, $input);
                    if ($afterImport !== null) {
                        $this->reportProgress($progress, 'verifying');
                        $afterImport();
                    }
                } catch (\Throwable) {
                    try {
                        $this->reportProgress($progress, 'recovering');
                        $this->import($target, $priorData, $priorInput);
                        if ($afterImport !== null) {
                            $this->reportProgress($progress, 'verifying');
                            $afterImport();
                        }
                    } catch (\Throwable) {
                        throw new BackupSafetyException('Restauración y recuperación automática fallidas. Mantenga el mantenimiento. Ejecute --recover tras resolver la causa. Copia previa: '.$prior);
                    }
                    return $this->finish($entry, 'rolled_back');
                }
                return $this->finish($entry, 'restored');
            } finally {
                fclose($input);
                if (is_resource($priorInput)) fclose($priorInput);
            }
        }, true);
    }

    private function reportProgress(?callable $progress, string $phase): void
    {
        // A failed progress write must never interrupt the import or the recovery path.
        try { if ($progress !== null) $progress($phase); } catch (\Throwable) {}
    }

    public function recover(string $confirmation): array
    {
        $this->requireMaintenance();
        return $this->backups->exclusive(function () use ($confirmation): array {
            $entry = $this->readPending();
            $target = new DatabaseNativeConnection();
            $this->confirm($target, $confirmation);
            if ($target->fingerprint !== $entry['target_sha256']) throw new BackupSafetyException('La instalación no coincide con el registro de recuperación.');
            // A failed import may have left an incomplete schema. Only the authenticated
            // pre-restore backup in the journal is eligible for this exception.
            [$data, $file] = $this->inspect($entry['prior'], $target, false);
            try {
                $this->import($target, $data, $file);
                return $this->finish($entry, 'recovered');
            } finally {
                fclose($file);
            }
        }, true);
    }

    private function confirm(DatabaseNativeConnection $target, string $confirmation): void
    {
        if (! hash_equals('RESTAURAR '.$target->config['database'], $confirmation)) throw new BackupSafetyException('Confirmación incorrecta.');
    }
}
