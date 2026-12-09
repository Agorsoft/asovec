<?php

namespace App\Console\Commands;

use App\Services\BackupSafetyException;
use App\Services\BackupTransferCredential;
use App\Services\DatabaseRestore;
use App\Services\ExternalSqlBackup;
use App\Services\WebDatabaseRestore;
use App\Services\WebRestoreGate;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

final class ImportExternalSqlBackup extends Command
{
    protected $signature = 'asovec:sql-import {file : Ruta del SQL} {--manifest= : Ruta del manifiesto; por defecto archivo.sql.json} {--check : Solo autenticar y verificar, sin sustituir datos}';

    protected $description = 'Verificar o importar una copia SQL externa autenticada de Asovec';

    public function handle(ExternalSqlBackup $external, DatabaseRestore $restore, WebDatabaseRestore $web): int
    {
        $gate = null;
        $stage = null;
        try {
            if (! $this->input->isInteractive()) {
                throw new BackupSafetyException('Se requiere una terminal interactiva y privada.');
            }
            $check = $this->option('check');
            if (! $check) {
                if (! app()->isDownForMaintenance()) {
                    throw new BackupSafetyException('Detenga usuarios, colas, cron y otros escritores y ejecute php artisan down antes de importar.');
                }
                $gate = WebRestoreGate::lock('http', LOCK_EX);
                if (! $gate || WebRestoreGate::active()) {
                    throw new BackupSafetyException('Hay una restauración web o peticiones activas.');
                }
            }
            $web->checkEnvironment();
            if (! $this->confirm('¿El SQL, manifiesto y clave proceden de una instalación de Asovec de confianza?', false)) {
                return self::FAILURE;
            }
            $file = (string) $this->argument('file');
            $manifest = $this->option('manifest') ?: $file.'.json';
            $key = (string) $this->secret('Credencial cifrada o APP_KEY del origen (no se guarda)');
            if (str_starts_with($key, 'ASOVEC1.')) {
                $key = BackupTransferCredential::unlock($key, (string) $this->secret('Código de apertura'), BackupTransferCredential::manifestHash($manifest));
            }
            $stage = $external->stage($file, $manifest, $key, 'cli');
            unset($key);
            $external->check($stage['name']);
            $database = DB::connection()->getDatabaseName();
            $this->line('Origen: '.$stage['source_engine'].' '.$stage['source_version'].' · Asovec '.$stage['app_version']);
            $this->line('Destino: '.$database.' · '.$stage['destination_engine'].' '.$stage['destination_version']);
            $this->line('Registros de negocio: '.array_sum($stage['counts']));
            $this->line('SHA-256: '.$stage['source_sha256']);
            $this->info('Copia autenticada y estructura compatible; no se han modificado los datos.');
            if ($check) {
                return self::SUCCESS;
            }
            $this->warn('Se sustituirán los datos del destino. Se conserva SMTP local y se desactiva el correo. Las sesiones y trabajos antiguos no se trasladan.');
            if (! $this->confirm('¿Ha detenido todos los escritores, dispone de una copia descargada y acepta la sustitución?', false)) {
                return self::FAILURE;
            }
            $confirmation = (string) $this->ask('Escriba exactamente RESTAURAR '.$database);
            $result = $restore->restoreExternal($stage['name'], $confirmation, $external, fn ($phase) => $this->line($phase), function () use ($external, $web): void {
                $web->checkEnvironment();
                $external->clearFileCache();
                $web->invalidateSessions();
            });
            $this->line('Copia preventiva: '.$result['prior']);
            $this->line('Resultado: '.$result['status'].'. Compruebe los datos antes de ejecutar php artisan up.');

            return $result['status'] === 'restored' ? self::SUCCESS : self::FAILURE;
        } catch (BackupSafetyException $e) {
            $this->error($e->getMessage());
        } catch (\Throwable) {
            $this->error('No se pudo completar la importación externa. No se muestran secretos ni errores SQL. Revise el registro privado de recuperación.');
        } finally {
            if ($stage !== null) {
                try {
                    $external->discard($stage['name'], null, true);
                } catch (\Throwable) {
                }
            }
            WebRestoreGate::unlock($gate);
        }

        return self::FAILURE;
    }
}
