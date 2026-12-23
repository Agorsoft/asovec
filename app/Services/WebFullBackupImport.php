<?php

namespace App\Services;

use App\Support\MemberPhoto;
use ZipArchive;

/** Request-local preparation. Never persists the source key or a reusable ZIP upload. */
final class WebFullBackupImport
{
    public const MAX_UPLOAD = 33554432;

    public const MAX_UNCOMPRESSED = 67108864;

    public const MAX_FILES = 1000;

    public function __construct(private DatabaseBackup $backups, private ExternalSqlBackup $external, private WebDatabaseRestore $web) {}

    public function prepare(string $file, #[\SensitiveParameter] string $key, string $owner, callable $use): mixed
    {
        $scratch = $stage = $zip = null;
        $prepared = [];
        $backups = $this->backups;
        $external = $this->external;
        if (! str_starts_with($owner, 'zip-web:') || $key === '' || strlen($key) > 256 || is_link($file) || ! is_file($file) || filesize($file) <= 0 || filesize($file) > self::MAX_UPLOAD) {
            throw new BackupSafetyException('ZIP o clave inválidos. El límite web es 32 MiB de ZIP; para copias mayores utilice el comando de terminal.');
        }
        $this->web->checkEnvironment();
        try {
            $scratch = $backups->directory().'/.full-import-'.bin2hex(random_bytes(16));
            if (! mkdir($scratch, 0700)) {
                $scratch = null;
                throw new BackupSafetyException('No se pudo preparar el espacio privado de importación.');
            }
            if (FullBackupProtection::isProtected($file)) {
                FullBackupProtection::decrypt($file, $scratch.'/unlocked.zip', $key, self::MAX_UPLOAD);
                $file = $scratch.'/unlocked.zip';
                $key = FullBackupProtection::signingKey($key);
            }
            $manifest = FullBackupArchive::verify($file, $key, self::MAX_UNCOMPRESSED, self::MAX_FILES);
            $zip = new ZipArchive;
            if ($zip->open($file, ZipArchive::RDONLY | ZipArchive::CHECKCONS) !== true) {
                $zip = null;
                throw new BackupSafetyException('No se pudo volver a abrir el ZIP autenticado.');
            }
            // No extractTo: each authenticated entry is copied to an independent private file.
            foreach ($manifest['entries'] as $entry => $meta) {
                $local = $scratch.'/'.(str_starts_with($entry, 'database/') ? basename($entry) : 'asset-'.count($prepared));
                $input = $zip->getStream($entry);
                if (! is_resource($input)) {
                    throw new BackupSafetyException('No se pudo abrir una entrada autenticada.');
                }
                try {
                    FullBackupImportFiles::copyVerified($input, $local, $meta);
                    $prepared[$entry] = $local;
                } finally {
                    fclose($input);
                }
            }
            $zip->close();
            $zip = null;
            $sql = $prepared['database/'.$manifest['sql_name']];
            $sidecar = $prepared['database/'.$manifest['sql_name'].'.json'];
            $native = DatabaseBackupManifest::readSigned($sidecar, $key);
            $target = new DatabaseNativeConnection;
            $target->assertClientTarget();
            $schema = PortableBackupSchema::inspect($target);
            $stage = $external->stage($sql, $sidecar, $key, $owner);
            unset($key);
            $external->assertWebSize($stage);
            $external->check($stage['name']);
            $refs = [];
            $input = DatabaseBackupManifest::verifiedInput($sql, $native);
            try {
                (new ExternalSqlDumpReader)->read($input, $schema['columns'], static function (string $table, array $row) use (&$refs): void {
                    FullBackupArchive::collectReference($refs, $table, $row);
                }, $stage['source_engine']);
            } finally {
                fclose($input);
            }
            FullBackupImportFiles::assertInventory($manifest['entries'], $manifest['sql_name'], $refs);
            $base = storage_path('app');
            if (is_link(storage_path()) || is_link($base) || ! is_dir($base) || ! is_string($canonical = realpath($base))) {
                throw new BackupSafetyException('Almacenamiento de destino inválido.');
            }
            $paths = [];
            $new = 0;
            foreach ($refs as $entry => [$disk, $relative]) {
                $root = match ($disk) {
                    'local' => $base.'/private', 'public' => $base.'/public', MemberPhoto::DISK => $base.'/member-photos-private',
                    default => throw new BackupSafetyException('Disco no admitido.'),
                };
                if (config('filesystems.disks.'.$disk.'.driver') !== 'local' || rtrim((string) config('filesystems.disks.'.$disk.'.root'), '/') !== $root) {
                    throw new BackupSafetyException('Configuración de disco de destino no admitida.');
                }
                if ($disk === MemberPhoto::DISK && MemberPhoto::mime($prepared[$entry]) === null) {
                    throw new BackupSafetyException('Formato de fotografía no admitido.');
                }
                $paths[$entry] = FullBackupImportFiles::destination($canonical, $disk, $relative);
                $new += (int) FullBackupImportFiles::needsFile($paths[$entry], $manifest['entries'][$entry]);
            }

            return $use($stage, count($refs), $new, function () use ($refs, $canonical, $manifest, $prepared): void {
                // Executed inside the SQL restoration lock, after its preventive dump and journal.
                foreach ($refs as $entry => [$disk, $relative]) {
                    $dest = FullBackupImportFiles::destination($canonical, $disk, $relative);
                    FullBackupImportFiles::needsFile($dest, $manifest['entries'][$entry]);
                }
                foreach ($refs as $entry => [$disk, $relative]) {
                    $dest = FullBackupImportFiles::destination($canonical, $disk, $relative, true);
                    FullBackupImportFiles::publish($prepared[$entry], $dest, $manifest['entries'][$entry], $disk === 'public');
                }
                foreach ($refs as $entry => [$disk, $relative]) {
                    if (! FullBackupImportFiles::matches(FullBackupImportFiles::destination($canonical, $disk, $relative), $manifest['entries'][$entry])) {
                        throw new BackupSafetyException('No se pudo verificar el conjunto de archivos de destino.');
                    }
                }
            });
        } finally {
            unset($key);
            if ($zip instanceof ZipArchive) {
                $zip->close();
            }
            // A registered interrupted operation is left fenced. Native recovery uses the preventive dump.
            if ($stage !== null && ! WebRestoreGate::active() && ! $backups->hasPendingRestore()) {
                try {
                    $external->discard($stage['name'], $owner);
                } catch (\Throwable) {
                }
            }
            if ($scratch !== null && is_dir($scratch) && ! is_link($scratch)) {
                foreach (scandir($scratch) ?: [] as $name) {
                    if ($name !== '.' && $name !== '..' && (is_file($scratch.'/'.$name) || is_link($scratch.'/'.$name))) {
                        @unlink($scratch.'/'.$name);
                    }
                }
                @rmdir($scratch);
            }
        }
    }
}
