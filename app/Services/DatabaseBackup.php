<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use RuntimeException;
use Symfony\Component\Process\Process;

final class DatabaseBackup
{
    public function directory(): string
    {
        $directory = storage_path('app/private/asovec-backups');
        if (is_link($directory) || (! is_dir($directory) && ! @mkdir($directory, 0700, true) && ! is_dir($directory))) {
            throw new RuntimeException('No se pudo preparar el directorio privado de copias.');
        }
        if (! @chmod($directory, 0700)) {
            throw new RuntimeException('No se pudieron proteger los permisos del directorio de copias.');
        }
        return $directory;
    }

    public static function validName(string $name): bool
    {
        return preg_match('/\Aasovec-[0-9]{8}-[0-9]{6}-[a-f0-9]{16}\.sql\z/', $name) === 1;
    }

    public function path(string $name): ?string
    {
        if (! self::validName($name)) return null;
        $path = $this->directory().'/'.$name;
        return ! is_link($path) && is_file($path) && filesize($path) > 0 ? $path : null;
    }

    public function listing(): array
    {
        $files = [];
        foreach (glob($this->directory().'/asovec-*.sql') ?: [] as $path) {
            $name = basename($path);
            if ($this->path($name) === null) continue;
            $files[] = ['name' => $name, 'bytes' => filesize($path), 'date' => filemtime($path)];
        }
        usort($files, fn ($a, $b) => [$b['date'], $b['name']] <=> [$a['date'], $a['name']]);
        return $files;
    }

    public function create(int $timeout = 90): string
    {
        $directory = $this->directory();
        $name = 'asovec-'.gmdate('Ymd-His').'-'.bin2hex(random_bytes(8)).'.sql';
        $temporary = $directory.'/.'.$name.'.partial';
        $file = null;
        $lock = $this->lock();
        $updateLock = null;
        try {
            $updateLock = $this->lockAgainstUpdate();
            $connection = DB::connection();
            $cfg = $connection->getConfig();
            $driver = $connection->getDriverName();
            if (! in_array($driver, ['mysql', 'mariadb'], true)) {
                throw new RuntimeException('Esta versión de las copias manuales requiere MySQL o MariaDB.');
            }
            if (is_array($cfg['host'] ?? null) || isset($cfg['read']) || isset($cfg['write']) || ! empty($cfg['options'])) {
                throw new RuntimeException('La conexión requiere opciones especiales. Solicite una copia al proveedor.');
            }
            $path = (getenv('PATH') ?: '').PATH_SEPARATOR.'/usr/local/bin:/usr/bin:/bin:/opt/homebrew/bin';
            $binary = DatabaseBackupBinary::resolve($driver, $path, ['mysql' => config('updates.mysqldump_binary')]);
            $command = [$binary, '--no-defaults', '--single-transaction', '--quick', '--skip-lock-tables', '--default-character-set=utf8mb4', '--hex-blob', '--user='.(string) $cfg['username']];
            if (basename($binary) === 'mysqldump') {
                $probe = new Process([$binary, '--version'], base_path(), ['PATH' => $path]);
                $probe->setTimeout(10);
                $probe->mustRun();
                if (! str_contains(strtolower($probe->getOutput()), 'mariadb')) {
                    $command[] = '--no-tablespaces';
                    $command[] = '--set-gtid-purged=OFF';
                }
            }
            if (! empty($cfg['unix_socket'])) {
                $command[] = '--socket='.$cfg['unix_socket'];
            } else {
                $command[] = '--host='.($cfg['host'] ?? '127.0.0.1');
                $command[] = '--port='.($cfg['port'] ?? 3306);
            }
            $command[] = '--';
            $command[] = (string) $cfg['database'];
            // Refuse to advertise a consistent transactional snapshot of non-transactional tables.
            $engines = $connection->select("SELECT ENGINE AS engine FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_TYPE = 'BASE TABLE'", [$cfg['database']]);
            foreach ($engines as $table) {
                if (strcasecmp((string) $table->engine, 'InnoDB') !== 0) {
                    throw new RuntimeException('Hay tablas no InnoDB. Se requiere una copia con la aplicación detenida.');
                }
            }
            $file = @fopen($temporary, 'xb');
            if (! is_resource($file) || ! @chmod($temporary, 0600)) throw new RuntimeException('No se pudo crear el archivo privado de copia.');
            $process = new Process($command, base_path(), ['PATH' => $path, 'MYSQL_PWD' => (string) ($cfg['password'] ?? '')]);
            $process->setTimeout($timeout);
            try {
                $process->run(function (string $type, string $buffer) use ($file, $process): void {
                    if ($type === Process::OUT && fwrite($file, $buffer) !== strlen($buffer)) {
                        throw new RuntimeException('Error de escritura de la copia.');
                    }
                    $process->clearOutput();
                    $process->clearErrorOutput();
                });
            } finally {
                if ($process->isRunning()) $process->stop(1);
            }
            if (! $process->isSuccessful() || ! fflush($file)) throw new RuntimeException('No se completó el volcado de la base de datos.');
            $closed = fclose($file);
            $file = null;
            if (! $closed) throw new RuntimeException('No se pudo cerrar el archivo de copia.');
            clearstatcache(true, $temporary);
            if (! is_file($temporary) || filesize($temporary) === 0 || ! rename($temporary, $directory.'/'.$name)) {
                throw new RuntimeException('No se pudo finalizar la copia.');
            }
            return $name;
        } finally {
            if (is_resource($file)) fclose($file);
            if (is_file($temporary)) @unlink($temporary);
            if (is_resource($updateLock)) $this->unlock($updateLock);
            $this->unlock($lock);
        }
    }

    public function delete(string $name): bool
    {
        $lock = $this->lock();
        try {
            $path = $this->path($name);
            return $path !== null && @unlink($path);
        } finally {
            $this->unlock($lock);
        }
    }

    // Share the updater's existing lock: updates cannot start during the dump.
    private function lockAgainstUpdate()
    {
        $root = storage_path('app/updates');
        if (! is_dir($root) && ! @mkdir($root, 0700, true) && ! is_dir($root)) {
            throw new RuntimeException('No se pudo preparar el bloqueo del actualizador.');
        }
        $path = $root.'/update.lock';
        if (is_link($path)) throw new RuntimeException('Bloqueo del actualizador inválido.');
        $file = @fopen($path, 'c');
        if (! is_resource($file)) throw new RuntimeException('No se pudo abrir el bloqueo del actualizador.');
        if (! flock($file, LOCK_SH | LOCK_NB)) {
            fclose($file);
            throw new RuntimeException('Hay una actualización en curso.');
        }
        return $file;
    }

    private function lock()
    {
        $path = $this->directory().'/.lock';
        if (is_link($path)) throw new RuntimeException('Bloqueo de copias inválido.');
        $file = @fopen($path, 'c');
        if (! is_resource($file)) throw new RuntimeException('No se pudo abrir el bloqueo de copias.');
        if (! @chmod($path, 0600) || ! flock($file, LOCK_EX | LOCK_NB)) {
            fclose($file);
            throw new RuntimeException('Hay otra operación de copia en curso o no se pudo adquirir el bloqueo.');
        }
        return $file;
    }

    private function unlock($file): void
    {
        flock($file, LOCK_UN);
        fclose($file);
    }
}
