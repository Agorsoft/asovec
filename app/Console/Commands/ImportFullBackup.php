<?php

namespace App\Console\Commands;

use App\Services\BackupSafetyException;
use App\Services\DatabaseBackup;
use App\Services\DatabaseBackupManifest;
use App\Services\DatabaseNativeConnection;
use App\Services\DatabaseRestore;
use App\Services\ExternalSqlBackup;
use App\Services\ExternalSqlDumpReader;
use App\Services\FullBackupArchive;
use App\Services\FullBackupImportFiles;
use App\Services\FullBackupProtection;
use App\Services\PortableBackupSchema;
use App\Services\WebDatabaseRestore;
use App\Services\WebRestoreGate;
use App\Support\MemberPhoto;
use Illuminate\Console\Command;
use ZipArchive;

final class ImportFullBackup extends Command
{
    protected $signature = 'asovec:backup-full-import {file : Ruta privada del ZIP} {--check : Autenticar y comprobar compatibilidad sin restaurar}';

    protected $description = 'Comprobar o trasladar una copia completa a un destino compatible, sin sobrescribir archivos';

    public function handle(DatabaseBackup $backups, ExternalSqlBackup $external, DatabaseRestore $restore, WebDatabaseRestore $web): int
    {
        $gate = $scratch = $stage = $zip = null;
        $prepared = [];
        try {
            if (! $this->input->isInteractive() || ! app()->isDownForMaintenance() || config('app.maintenance.driver', 'file') !== 'file') {
                throw new BackupSafetyException('Se requiere terminal interactiva, escritores detenidos y mantenimiento local, incluso para --check.');
            }
            $gate = WebRestoreGate::lock('http', LOCK_EX);
            if (! $gate || WebRestoreGate::active() || $backups->hasPendingRestore()) {
                throw new BackupSafetyException('Hay peticiones activas o recuperación pendiente.');
            }
            $web->checkEnvironment();
            if (! $this->confirm('¿El ZIP procede de una instalación de Asovec de confianza?', false)) {
                return self::FAILURE;
            }
            $file = (string) $this->argument('file');
            $protected = FullBackupProtection::isProtected($file);
            $key = (string) $this->secret($protected ? 'Código de recuperación de la copia protegida' : 'APP_KEY de origen (vacío solo si coincide con la clave actual; no se guarda)', false);
            if ($key === '' && ! $protected) {
                $key = DatabaseBackupManifest::key();
            }
            if (strlen($key) > 256) {
                throw new BackupSafetyException('Clave de origen inválida.');
            }
            $scratch = $backups->directory().'/.full-import-'.bin2hex(random_bytes(16));
            if (! mkdir($scratch, 0700)) {
                $scratch = null;
                throw new BackupSafetyException('No se pudo preparar el espacio privado de importación.');
            }
            if ($protected) {
                FullBackupProtection::decrypt($file, $scratch.'/unlocked.zip', $key);
                $file = $scratch.'/unlocked.zip';
                $key = FullBackupProtection::signingKey($key);
            }
            $manifest = FullBackupArchive::verify($file, $key);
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
            $stage = $external->stage($sql, $sidecar, $key, 'cli');
            unset($key);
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
            $this->info('ZIP autenticado; inventario SQL exacto; esquema compatible.');
            $this->line('Origen: '.$stage['source_engine'].'; destino: '.$stage['destination_engine']);
            $this->line('Registros de negocio: '.array_sum($stage['counts']).'; archivos: '.count($refs).'; nuevos: '.$new.'; idénticos: '.(count($refs) - $new));
            if ($this->option('check')) {
                $this->info('Comprobación finalizada; no se han modificado datos ni archivos de negocio.');

                return self::SUCCESS;
            }
            $database = $target->config['database'];
            $this->warn('Se sustituirán datos de destino; SMTP local conservado, correo desactivado, autenticación adaptada. No se sobrescribirá ni eliminará ningún archivo existente.');
            if (! $this->confirm('¿Ha detenido todos los escritores y dispone de respaldo completo independiente del destino?', false)) {
                return self::FAILURE;
            }
            $confirmation = (string) $this->ask('Escriba exactamente RESTAURAR '.$database);
            $result = $restore->restoreExternal($stage['name'], $confirmation, $external, fn ($phase) => $this->line($phase), function () use ($external, $web): void {
                $web->checkEnvironment();
                $external->clearFileCache();
                $web->invalidateSessions();
            }, false, function () use ($refs, $canonical, $manifest, $prepared): void {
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
            $this->line('Copia preventiva: '.$result['prior']);
            $this->line('Resultado: '.$result['status'].'. Mantenga el mantenimiento hasta comprobar el destino.');

            return $result['status'] === 'restored' ? self::SUCCESS : self::FAILURE;
        } catch (BackupSafetyException $e) {
            $this->error($e->getMessage());
        } catch (\Throwable) {
            $this->error('Importación ZIP interrumpida. No se muestran secretos. Revise el registro privado de recuperación.');
        } finally {
            unset($key);
            if ($zip instanceof ZipArchive) {
                $zip->close();
            }
            if ($stage !== null) {
                try {
                    $external->discard($stage['name'], null, true);
                } catch (\Throwable) {
                }
            }
            if ($scratch !== null && is_dir($scratch) && ! is_link($scratch)) {
                foreach (scandir($scratch) ?: [] as $name) {
                    if ($name !== '.' && $name !== '..' && (is_file($scratch.'/'.$name) || is_link($scratch.'/'.$name))) {
                        @unlink($scratch.'/'.$name);
                    }
                }
                if (! @rmdir($scratch)) {
                    $this->warn('Queda un directorio temporal privado de importación; no elimine archivos de negocio.');
                }
            }
            WebRestoreGate::unlock($gate);
        }

        return self::FAILURE;
    }
}
