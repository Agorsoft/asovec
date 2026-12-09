<?php

namespace App\Console\Commands;

use App\Services\BackupSafetyException;
use App\Services\WebDatabaseRestore;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

final class RunWebDatabaseRestore extends Command
{
    protected $signature = 'asovec:restore-web {id? : Identificador interno} {--release : Retirar el bloqueo web tras comprobar la recuperación}';

    protected $description = 'Proceso independiente de restauración web; liberación de emergencia desde terminal';

    public function handle(WebDatabaseRestore $restore): int
    {
        try {
            if ($this->option('release')) {
                if ($this->argument('id') || ! $this->input->isInteractive()) {
                    return self::FAILURE;
                }
                $this->warn('Solo después de verificar los datos y resolver cualquier recuperación pendiente. No se desactiva el mantenimiento.');
                if (! $this->confirm('¿Ha comprobado el estado de la base de datos?', false)) {
                    return self::FAILURE;
                }
                $confirmation = (string) $this->ask('Escriba LIBERAR '.DB::connection()->getDatabaseName());
                $restore->release($confirmation);
                $this->info('Bloqueo web retirado. Ejecute artisan up solo tras verificar los datos.');

                return self::SUCCESS;
            }

            return $restore->run((string) $this->argument('id'));
        } catch (BackupSafetyException $e) {
            $this->error($e->getMessage());
        } catch (\Throwable) {
            $this->error('No se pudo completar la operación. Consulte la guía de recuperación.');
        }

        return self::FAILURE;
    }
}
