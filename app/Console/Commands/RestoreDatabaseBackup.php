<?php

namespace App\Console\Commands;

use App\Services\BackupSafetyException;
use App\Services\DatabaseRestore;
use App\Services\WebRestoreGate;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class RestoreDatabaseBackup extends Command
{
    protected $signature = 'asovec:restore {name? : Nombre exacto del SQL en el directorio privado} {--check : Solo verificar, sin restaurar} {--recover : Recuperar exclusivamente la copia previa de una restauración interrumpida}';

    protected $description = 'Verificar o restaurar una copia autenticada de Asovec (requiere mantenimiento y procesos detenidos)';

    public function handle(DatabaseRestore $restore): int
    {
        $name = $this->argument('name');
        $check = $this->option('check');
        $recover = $this->option('recover');
        if (($recover && ($name || $check)) || (! $recover && ! $name)) {
            $this->error('Indique el nombre de la copia, opcionalmente --check, o utilice --recover sin nombre.');

            return self::FAILURE;
        }
        $gate = null;
        try {
            if (! $check) {
                $gate = WebRestoreGate::lock('http', LOCK_EX);
                if (! $gate || (WebRestoreGate::active() && ! $recover)) {
                    throw new BackupSafetyException('Hay una restauración web o peticiones activas. No se realizará esta operación.');
                }
            }
            if ($check) {
                $restore->check($name);
                $this->info('Verificación correcta: firma, SHA-256, versión, destino y estructura. No se ha ejecutado el SQL.');

                return self::SUCCESS;
            }
            if (! $this->input->isInteractive()) {
                $this->error('Esta operación requiere una confirmación interactiva en terminal.');

                return self::FAILURE;
            }
            $database = DB::connection()->getDatabaseName();
            $this->warn('Destino: '.$database.'. Se sustituirán todos los datos de las tablas de Asovec.');
            $this->warn('Compruebe que está en la instalación correcta, que no hay usuarios activos, y que ha detenido colas, cron y cualquier otro escritor.');
            if (! $this->confirm('¿Ha detenido todos los procesos y acepta la pérdida de los cambios posteriores a la copia?', false)) {
                return self::FAILURE;
            }
            $confirmation = (string) $this->ask('Escriba exactamente RESTAURAR '.$database);
            $result = $recover ? $restore->recover($confirmation) : $restore->restore($name, $confirmation);
            $this->line('Copia previa: '.$result['prior']);
            if ($result['status'] === 'rolled_back') {
                $this->error('La restauración falló; se recuperó la copia previa. Revise los datos antes de salir del mantenimiento.');

                return self::FAILURE;
            }
            $this->info('Operación completada: '.$result['status'].'. Compruebe los datos antes de ejecutar php artisan up.');

            return self::SUCCESS;
        } catch (BackupSafetyException $e) {
            $this->error($e->getMessage());
        } catch (\Throwable) {
            $this->error('No se pudo completar la operación. Revise conexión, permisos, cliente SQL y registro privado de recuperación. No se muestran errores SQL para proteger los datos.');
        } finally {
            WebRestoreGate::unlock($gate);
        }
        $this->warn('Si la aplicación está en mantenimiento, no ejecute artisan up hasta verificar el estado de la base de datos y la ausencia del registro pendiente.');

        return self::FAILURE;
    }
}
