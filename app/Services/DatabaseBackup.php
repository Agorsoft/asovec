<?php

namespace App\Services;

use Symfony\Component\Process\Process;

final class DatabaseBackup
{
    public function directory(): string
    {
        $directory = storage_path('app/private/asovec-backups');
        if (is_link($directory) || (! is_dir($directory) && ! @mkdir($directory, 0700, true) && ! is_dir($directory))) {
            throw new BackupSafetyException('No se pudo preparar el directorio privado de copias.');
        }
        if (! @chmod($directory, 0700)) {
            throw new BackupSafetyException('No se pudieron proteger los permisos del directorio de copias.');
        }

        return $directory;
    }

    public static function validName(string $name): bool
    {
        return preg_match('/\Aasovec-[0-9]{8}-[0-9]{6}-[a-f0-9]{16}\.sql\z/', $name) === 1;
    }

    public function path(string $name): ?string
    {
        if (! self::validName($name)) {
            return null;
        }
        $path = $this->directory().'/'.$name;

        return ! is_link($path) && is_file($path) && filesize($path) > 0 ? $path : null;
    }

    public function listing(): array
    {
        $files = [];
        foreach (glob($this->directory().'/asovec-*.sql') ?: [] as $path) {
            $name = basename($path);
            if ($this->path($name) === null) {
                continue;
            }
            $manifest = is_file($path.'.json') && ! is_link($path.'.json');
            $external = false;
            $preventive = false;
            if ($manifest) {
                try {
                    $data = DatabaseBackupManifest::read($path);
                    $external = ($data['external_sql']['format'] ?? null) === 1;
                    $preventive = ($data['purpose'] ?? null) === 'preventive';
                } catch (\Throwable) {
                }
            }
            $files[] = ['name' => $name, 'bytes' => filesize($path), 'date' => filemtime($path), 'manifest' => $manifest, 'external' => $external, 'preventive' => $preventive];
        }
        usort($files, fn ($a, $b) => [$b['date'], $b['name']] <=> [$a['date'], $a['name']]);

        return $files;
    }

    public function create(int $timeout = 90): string
    {
        return $this->exclusive(fn ($create) => $create($timeout));
    }

    /** Serialize backups/restores and exclude the updater for the entire operation. */
    public function exclusive(callable $operation, bool $restore = false): mixed
    {
        $lock = $this->lock();
        $updateLock = null;
        try {
            $updateLock = $this->lockAgainstUpdate($restore);
            if (! $restore && ($this->hasPendingRestore() || WebRestoreGate::active())) {
                throw new BackupSafetyException('Hay una restauración sin finalizar. Revise el registro de recuperación.');
            }

            return $operation(fn (int $timeout = 3000, string $purpose = 'manual') => $this->createLocked($timeout, $purpose));
        } finally {
            if (is_resource($updateLock)) {
                $this->unlock($updateLock);
            }
            $this->unlock($lock);
        }
    }

    public function hasPendingRestore(): bool
    {
        $path = $this->directory().'/.restore-pending.json';

        return is_file($path) || is_link($path);
    }

    private function createLocked(int $timeout, string $purpose): string
    {
        $directory = $this->directory();
        $name = 'asovec-'.gmdate('Ymd-His').'-'.bin2hex(random_bytes(8)).'.sql';
        $temporary = $directory.'/.'.$name.'.partial';
        $file = null;
        try {
            $target = new DatabaseNativeConnection;
            $target->assertClientTarget();
            $schema = DatabaseBackupManifest::schema($target);
            DatabaseBackupManifest::key();
            $command = $target->dumpCommand();
            $file = @fopen($temporary, 'xb');
            if (! is_resource($file) || ! @chmod($temporary, 0600)) {
                throw new BackupSafetyException('No se pudo crear el archivo privado de copia.');
            }
            $process = $target->process($command, $timeout);
            try {
                $process->run(function (string $type, string $buffer) use ($file, $process): void {
                    if ($type === Process::OUT && fwrite($file, $buffer) !== strlen($buffer)) {
                        throw new BackupSafetyException('Error de escritura de la copia.');
                    }
                    $process->clearOutput();
                    $process->clearErrorOutput();
                });
            } finally {
                if ($process->isRunning()) {
                    $process->stop(1);
                }
            }
            if (! $process->isSuccessful() || ! fflush($file) || (function_exists('fsync') && ! fsync($file))) {
                throw new BackupSafetyException('No se completó el volcado de la base de datos.');
            }
            $closed = fclose($file);
            $file = null;
            if (! $closed) {
                throw new BackupSafetyException('No se pudo cerrar el archivo de copia.');
            }
            clearstatcache(true, $temporary);
            if (! is_file($temporary) || filesize($temporary) === 0 || DatabaseBackupManifest::schema($target) !== $schema) {
                throw new BackupSafetyException('La copia está vacía o la estructura cambió durante el volcado.');
            }
            // Publish the manifest first; incomplete SQL files never appear in the listing.
            DatabaseBackupManifest::seal($temporary, $name, $target, $schema, $purpose);
            if (! rename($temporary.'.json', $directory.'/'.$name.'.json') || ! rename($temporary, $directory.'/'.$name)) {
                @unlink($directory.'/'.$name.'.json');
                throw new BackupSafetyException('No se pudo finalizar la copia.');
            }

            return $name;
        } finally {
            if (is_resource($file)) {
                fclose($file);
            }
            if (is_file($temporary)) {
                @unlink($temporary);
            }
            if (is_file($temporary.'.json')) {
                @unlink($temporary.'.json');
            }
        }
    }

    public function delete(string $name): bool
    {
        $lock = $this->lock();
        try {
            if ($this->hasPendingRestore() || WebRestoreGate::active()) {
                throw new BackupSafetyException('Hay una restauración sin finalizar. No se pueden eliminar copias.');
            }
            $path = $this->path($name);
            if ($path === null || ! @unlink($path)) {
                return false;
            }
            if (is_file($path.'.json') || is_link($path.'.json')) {
                @unlink($path.'.json');
            }

            return true;
        } finally {
            $this->unlock($lock);
        }
    }

    // Share the updater's existing lock: updates cannot start during the dump.
    private function lockAgainstUpdate(bool $exclusive = false)
    {
        $root = storage_path('app/updates');
        if (! is_dir($root) && ! @mkdir($root, 0700, true) && ! is_dir($root)) {
            throw new BackupSafetyException('No se pudo preparar el bloqueo del actualizador.');
        }
        $path = $root.'/update.lock';
        if (is_link($path)) {
            throw new BackupSafetyException('Bloqueo del actualizador inválido.');
        }
        $file = @fopen($path, 'c');
        if (! is_resource($file)) {
            throw new BackupSafetyException('No se pudo abrir el bloqueo del actualizador.');
        }
        if (! flock($file, ($exclusive ? LOCK_EX : LOCK_SH) | LOCK_NB)) {
            fclose($file);
            throw new BackupSafetyException('Hay una actualización en curso.');
        }

        return $file;
    }

    private function lock()
    {
        $path = $this->directory().'/.lock';
        if (is_link($path)) {
            throw new BackupSafetyException('Bloqueo de copias inválido.');
        }
        $file = @fopen($path, 'c');
        if (! is_resource($file)) {
            throw new BackupSafetyException('No se pudo abrir el bloqueo de copias.');
        }
        if (! @chmod($path, 0600) || ! flock($file, LOCK_EX | LOCK_NB)) {
            fclose($file);
            throw new BackupSafetyException('Hay otra operación de copia en curso o no se pudo adquirir el bloqueo.');
        }

        return $file;
    }

    private function unlock($file): void
    {
        flock($file, LOCK_UN);
        fclose($file);
    }
}
