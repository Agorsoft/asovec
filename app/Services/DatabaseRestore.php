<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/** Native local restore stays CLI-only; external web import is permitted under the exclusive request fence. */
final class DatabaseRestore
{
    public function __construct(private DatabaseBackup $backups) {}

    private function pending(): string
    {
        return $this->backups->directory().'/.restore-pending.json';
    }

    private function requireMaintenance(bool $directWeb = false): void
    {
        if ($directWeb) {
            WebRestoreGate::assertDirectRequest();
            if (! WebRestoreGate::active()) {
                throw new BackupSafetyException('Falta el registro activo de importación web.');
            }
        }
        if ((! $directWeb && PHP_SAPI !== 'cli') || config('app.maintenance.driver', 'file') !== 'file' || ! app()->isDownForMaintenance()) {
            throw new BackupSafetyException('Se requiere terminal y modo mantenimiento local (php artisan down). Detenga también todos los procesos que escriban en la base de datos.');
        }
    }

    private function inspect(string $name, DatabaseNativeConnection $target, bool $compareSchema = true): array
    {
        $path = $this->backups->path($name);
        if ($path === null) {
            throw new BackupSafetyException('Copia inexistente o nombre inválido.');
        }
        $data = DatabaseBackupManifest::read($path);
        if (! self::compatibleVersion($data['app_version'] ?? null, AppVersion::installed()) || ($data['driver'] ?? null) !== $target->driver || ($data['target_sha256'] ?? null) !== $target->fingerprint || ($data['supported'] ?? false) !== true) {
            throw new BackupSafetyException('Copia incompatible: versión, instalación, servidor o estructura no admitidos.');
        }
        if ($compareSchema) {
            $this->assertSchema($target, $data);
        }

        return [$data, DatabaseBackupManifest::verifiedInput($path, $data)];
    }

    /** Allow known schema-compatible upgrades only; retain signed schema/migrations/target checks. */
    public static function compatibleVersion(?string $backup, ?string $installed): bool
    {
        return $backup !== null && ($backup === $installed
            || ($backup === '1.5.0' && $installed === '1.5.1')
            || ($installed === '1.6.0' && in_array($backup, ['1.5.0', '1.5.1'], true))
            || ($installed === '1.6.1' && in_array($backup, ['1.5.0', '1.5.1', '1.6.0'], true))
            || ($installed === '1.6.2' && in_array($backup, ['1.5.0', '1.5.1', '1.6.0', '1.6.1'], true))
            || ($backup === '1.7.0' && $installed === '1.8.0'));
    }

    private function assertSchema(DatabaseNativeConnection $target, array $data): void
    {
        $schema = DatabaseBackupManifest::schema($target, true);
        $matches = in_array($data['schema_sha256'] ?? null, [$schema['schema_sha256'], ...$schema['equivalent_schema_sha256']], true);
        if (! $schema['supported'] || ! $matches || $schema['migrations_sha256'] !== ($data['migrations_sha256'] ?? null)) {
            throw new BackupSafetyException('La estructura o el historial de migraciones no coincide con la copia.');
        }
    }

    public function check(string $name): void
    {
        $this->backups->exclusive(function () use ($name): void {
            if ($this->backups->hasPendingRestore()) {
                throw new BackupSafetyException('Hay una restauración sin finalizar.');
            }
            $target = new DatabaseNativeConnection;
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
        if (is_link($path) || ! is_file($path) || filesize($path) > 16384) {
            throw new BackupSafetyException('No hay un registro de recuperación válido.');
        }
        $entry = json_decode(file_get_contents($path), true, 16, JSON_THROW_ON_ERROR);
        if (! is_array($entry)) {
            throw new BackupSafetyException('Registro de recuperación inválido.');
        }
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
        if (! unlink($this->pending())) {
            throw new BackupSafetyException('No se pudo cerrar el registro. Mantenga el mantenimiento y revise la recuperación.');
        }

        return $entry;
    }

    private function import(DatabaseNativeConnection $target, array $data, $file, bool $directWeb = false): void
    {
        $this->requireMaintenance($directWeb);
        $target->assertClientTarget();
        if (! rewind($file)) {
            throw new BackupSafetyException('No se pudo leer la copia.');
        }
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
            if ($process->isRunning()) {
                $process->stop(1);
            }
        }
        if (! $process->isSuccessful()) {
            throw new BackupSafetyException('El cliente SQL no completó la restauración.');
        }
        DB::purge();
        $fresh = new DatabaseNativeConnection;
        if ($fresh->fingerprint !== $target->fingerprint) {
            throw new BackupSafetyException('La conexión cambió durante la restauración.');
        }
        $this->assertSchema($fresh, $data);
    }

    public function restore(string $name, string $confirmation, ?callable $progress = null, ?callable $afterImport = null): array
    {
        $this->requireMaintenance();

        return $this->backups->exclusive(function ($create) use ($name, $confirmation, $progress, $afterImport): array {
            if ($this->backups->hasPendingRestore()) {
                throw new BackupSafetyException('Hay una restauración sin finalizar. Utilice --recover.');
            }
            $target = new DatabaseNativeConnection;
            $this->confirm($target, $confirmation);
            $target->assertClientTarget();
            [$data, $input] = $this->inspect($name, $target);
            try {
                return $this->restorePrepared($target, $name, $create, fn () => $this->import($target, $data, $input), $progress, $afterImport);
            } finally {
                fclose($input);
            }
        }, true);
    }

    /** Import only the authenticated, locally staged rows of a standard external SQL dump. */
    public function restoreExternal(string $name, string $confirmation, ExternalSqlBackup $external, ?callable $progress = null, ?callable $afterImport = null, bool $directWeb = false, ?callable $beforeImport = null): array
    {
        if ($directWeb && (($beforeImport !== null) !== WebRestoreGate::directFullRequestLocked())) {
            throw new BackupSafetyException('La preparación de archivos no corresponde a esta ruta de importación.');
        }
        $this->requireMaintenance($directWeb);

        return $this->backups->exclusive(function ($create) use ($name, $confirmation, $external, $progress, $afterImport, $directWeb, $beforeImport): array {
            if ($this->backups->hasPendingRestore()) {
                throw new BackupSafetyException('Hay una restauración sin finalizar. Utilice --recover.');
            }
            $target = new DatabaseNativeConnection;
            $this->confirm($target, $confirmation);
            $target->assertClientTarget();
            [$stage, $files, $schema] = $external->openStage($name, $target);
            try {
                if (str_starts_with((string) ($stage['owner'] ?? ''), 'zip-web:') !== ($directWeb && WebRestoreGate::directFullRequestLocked() && $beforeImport !== null)) {
                    throw new BackupSafetyException('Una preparación ZIP web no puede restaurarse como SQL independiente.');
                }
                if ($directWeb) {
                    $external->assertWebSize($stage);
                }

                return $this->restorePrepared($target, $name, $create, function () use ($external, $stage, $files, $schema, $target, $directWeb, $beforeImport): void {
                    if ($beforeImport !== null) {
                        $beforeImport();
                    }
                    $external->apply($stage, $files, $schema, $directWeb);
                    $fresh = new DatabaseNativeConnection;
                    if ($fresh->fingerprint !== $target->fingerprint) {
                        throw new BackupSafetyException('La conexión cambió durante la importación SQL externa.');
                    }
                    $fresh->assertClientTarget();
                }, $progress, $afterImport, $directWeb);
            } finally {
                foreach ($files as $file) {
                    fclose($file);
                }
            }
        }, true);
    }

    /** Common recovery journal; the preventive backup is always native to the destination. */
    private function restorePrepared(DatabaseNativeConnection $target, string $name, callable $create, callable $importer, ?callable $progress, ?callable $afterImport, bool $directWeb = false): array
    {
        $priorInput = null;
        try {
            $this->reportProgress($progress, 'backing_up');
            $prior = $create($directWeb ? 90 : 3000, 'preventive');
            [$priorData, $priorInput] = $this->inspect($prior, $target);
            $entry = ['id' => bin2hex(random_bytes(16)), 'started_at' => gmdate(DATE_ATOM), 'selected' => $name, 'prior' => $prior, 'target_sha256' => $target->fingerprint, 'status' => 'running'];
            $this->savePending($entry);
            try {
                $this->reportProgress($progress, 'importing', $prior);
                $importer();
                if ($afterImport !== null) {
                    $this->reportProgress($progress, 'verifying');
                    $afterImport();
                }
            } catch (\Throwable) {
                try {
                    $this->reportProgress($progress, 'recovering');
                    $this->import($target, $priorData, $priorInput, $directWeb);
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
            if (is_resource($priorInput)) {
                fclose($priorInput);
            }
        }
    }

    private function reportProgress(?callable $progress, string $phase, ?string $prior = null): void
    {
        // A failed progress write must never interrupt the import or the recovery path.
        try {
            if ($progress !== null) {
                $progress($phase, $prior);
            }
        } catch (\Throwable) {
        }
    }

    public function recover(string $confirmation): array
    {
        $this->requireMaintenance();

        return $this->backups->exclusive(function () use ($confirmation): array {
            $entry = $this->readPending();
            $target = new DatabaseNativeConnection;
            $this->confirm($target, $confirmation);
            if ($target->fingerprint !== $entry['target_sha256']) {
                throw new BackupSafetyException('La instalación no coincide con el registro de recuperación.');
            }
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
        if (! hash_equals('RESTAURAR '.$target->config['database'], $confirmation)) {
            throw new BackupSafetyException('Confirmación incorrecta.');
        }
    }
}
