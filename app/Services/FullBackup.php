<?php

namespace App\Services;

use App\Support\MemberPhoto;
use ZipArchive;

/** Export the signed SQL and exactly the durable files referenced by its rows. */
final class FullBackup
{
    public const CREATE_LOCK_ATTRIBUTE = 'asovec.full_backup_create_lock';

    public function __construct(private DatabaseBackup $backups) {}

    public function path(string $name): ?string
    {
        if (! FullBackupArchive::validName($name)) {
            return null;
        }
        $path = $this->backups->directory().'/'.$name;

        return ! is_link($path) && is_file($path) && filesize($path) > 0 ? $path : null;
    }

    public function listing(): array
    {
        $files = [];
        foreach (glob($this->backups->directory().'/asovec-completa-*.zip') ?: [] as $path) {
            $name = basename($path);
            if ($this->path($name) !== null) {
                $files[] = ['name' => $name, 'bytes' => filesize($path), 'date' => filemtime($path)];
            }
        }
        usort($files, fn ($a, $b) => [$b['date'], $b['name']] <=> [$a['date'], $a['name']]);

        return $files;
    }

    public function verify(string $name): array
    {
        return $this->backups->exclusive(function () use ($name): array {
            $path = $this->path($name);
            if ($path === null) {
                throw new BackupSafetyException('Copia ZIP inexistente.');
            }

            return FullBackupArchive::verify($path, DatabaseBackupManifest::key());
        });
    }

    public function delete(string $name): bool
    {
        return $this->backups->exclusive(function () use ($name): bool {
            $path = $this->path($name);

            return $path !== null && unlink($path);
        });
    }

    public function create(int $timeout = 90): string
    {
        if (! class_exists(ZipArchive::class)) {
            throw new BackupSafetyException('La extensión PHP zip no está disponible.');
        }
        $gate = null;
        $webRequest = request()->isMethod('POST') && request()->is('asovec/copias-completas/crear')
            && is_resource(request()->attributes->get(self::CREATE_LOCK_ATTRIBUTE));
        if (! $webRequest && app()->runningInConsole()) {
            if (! app()->isDownForMaintenance()) {
                throw new BackupSafetyException('Detenga los escritores y active el mantenimiento antes de crear el ZIP desde terminal.');
            }
            $gate = WebRestoreGate::lock('http', LOCK_EX);
            if (! $gate) {
                throw new BackupSafetyException('Hay peticiones u otra operación en curso.');
            }
        } elseif (! $webRequest) {
            throw new BackupSafetyException('No se ha adquirido el bloqueo exclusivo de copia completa.');
        }
        try {
            return $this->backups->exclusive(function ($create) use ($timeout): string {
                $target = new DatabaseNativeConnection;
                $target->assertClientTarget();
                $schema = PortableBackupSchema::inspect($target);
                $key = DatabaseBackupManifest::key();
                $sqlName = $create($timeout);
                $sql = $this->backups->path($sqlName);
                if ($sql === null) {
                    throw new BackupSafetyException('No se pudo localizar el SQL creado.');
                }
                // Keep the separately usable native SQL and its sidecar, even if ZIP creation fails.
                $native = DatabaseBackupManifest::read($sql);
                if (($native['external_sql']['format'] ?? null) !== 1
                    || ($native['external_sql']['logical_sha256'] ?? null) !== $schema['logical_sha256']
                    || ($native['external_sql']['migrations_sha256'] ?? null) !== $schema['migrations_sha256']
                    || ($native['external_sql']['engine'] ?? null) !== $schema['engine']
                    || ($native['bytes'] ?? PHP_INT_MAX) > ExternalSqlDumpReader::MAX_BYTES) {
                    throw new BackupSafetyException('El SQL no es portable o supera el límite de esta versión ZIP.');
                }
                $refs = [];
                $input = DatabaseBackupManifest::verifiedInput($sql, $native);
                try {
                    (new ExternalSqlDumpReader)->read($input, $schema['columns'], static function (string $table, array $row) use (&$refs): void {
                        FullBackupArchive::collectReference($refs, $table, $row);
                    }, $schema['engine']);
                } finally {
                    fclose($input);
                }
                $sources = ['database/'.$sqlName => $sql, 'database/'.$sqlName.'.json' => $sql.'.json'];
                foreach ($refs as $entry => [$disk, $relative]) {
                    $sources[$entry] = FullBackupArchive::sourceFile($this->root($disk), $relative);
                    if ($disk === MemberPhoto::DISK && MemberPhoto::mime($sources[$entry]) === null) {
                        throw new BackupSafetyException('Una fotografía referenciada tiene un formato no admitido.');
                    }
                }
                ksort($sources, SORT_STRING);
                $entries = [];
                $total = 0;
                foreach ($sources as $name => $source) {
                    clearstatcache(true, $source);
                    $bytes = filesize($source);
                    if (! is_int($bytes) || $bytes <= 0 || $bytes > FullBackupArchive::MAX_ENTRY || ($total += $bytes) > FullBackupArchive::MAX_TOTAL) {
                        throw new BackupSafetyException('La copia completa supera los límites de tamaño.');
                    }
                    $hash = hash_file('sha256', $source);
                    if (! is_string($hash)) {
                        throw new BackupSafetyException('No se pudo calcular la integridad de un archivo.');
                    }
                    $entries[$name] = ['bytes' => $bytes, 'sha256' => $hash];
                }
                if ($entries['database/'.$sqlName]['bytes'] !== $native['bytes'] || ! hash_equals($native['sha256'], $entries['database/'.$sqlName]['sha256'])) {
                    throw new BackupSafetyException('El SQL cambió durante la preparación del ZIP.');
                }
                $manifest = FullBackupArchive::seal(['format' => 'asovec-full-v1', 'app_version' => AppVersion::installed(), 'created_at' => gmdate(DATE_ATOM), 'sql_name' => $sqlName, 'entries' => $entries], $key);
                if (strlen($manifest) > FullBackupArchive::MAX_MANIFEST) {
                    throw new BackupSafetyException('Manifiesto ZIP demasiado grande.');
                }
                $name = 'asovec-completa-'.gmdate('Ymd-His').'-'.bin2hex(random_bytes(8)).'.zip';
                $directory = $this->backups->directory();
                $partial = $directory.'/.'.$name.'.partial';
                $handle = @fopen($partial, 'xb');
                if (! is_resource($handle)) {
                    throw new BackupSafetyException('No se pudo reservar el ZIP privado.');
                }
                fclose($handle);
                try {
                    if (! chmod($partial, 0600)) {
                        throw new BackupSafetyException('No se pudieron proteger los permisos del ZIP.');
                    }
                    $zip = new ZipArchive;
                    if ($zip->open($partial, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
                        throw new BackupSafetyException('No se pudo crear el ZIP.');
                    }
                    try {
                        foreach ($sources as $entry => $source) {
                            if (! $zip->addFile($source, $entry) || ! $zip->setExternalAttributesName($entry, ZipArchive::OPSYS_UNIX, 0100600 << 16)) {
                                throw new BackupSafetyException('No se pudo incorporar un archivo al ZIP.');
                            }
                        }
                        if (! $zip->addFromString('manifest.json', $manifest) || ! $zip->setExternalAttributesName('manifest.json', ZipArchive::OPSYS_UNIX, 0100600 << 16)) {
                            throw new BackupSafetyException('No se pudo incorporar el manifiesto ZIP.');
                        }
                    } finally {
                        if (! $zip->close()) {
                            throw new BackupSafetyException('No se pudo finalizar el ZIP.');
                        }
                    }
                    // libzip reads source files on close. Re-read all archived bytes before publication.
                    if (! chmod($partial, 0600) || FullBackupArchive::verify($partial, $key)['entries'] !== $entries
                        || file_exists($directory.'/'.$name) || ! rename($partial, $directory.'/'.$name)) {
                        throw new BackupSafetyException('No se pudo verificar y publicar la copia completa.');
                    }

                    return $name;
                } finally {
                    if (is_file($partial)) {
                        @unlink($partial);
                    }
                }
            });
        } finally {
            WebRestoreGate::unlock($gate);
        }
    }

    private function root(string $disk): string
    {
        $expected = match ($disk) {
            'local' => storage_path('app/private'),
            'public' => storage_path('app/public'),
            MemberPhoto::DISK => storage_path('app/member-photos-private'),
            default => throw new BackupSafetyException('Disco no admitido.'),
        };
        if (config('filesystems.disks.'.$disk.'.driver') !== 'local' || rtrim((string) config('filesystems.disks.'.$disk.'.root'), '/') !== $expected) {
            throw new BackupSafetyException('La configuración de almacenamiento no coincide con los discos locales admitidos.');
        }

        return $expected;
    }
}
