<?php

namespace App\Console\Commands;

use App\Services\DatabaseBackup;
use Illuminate\Console\Command;

class CreateDatabaseBackup extends Command
{
    protected $signature = 'asovec:backup';

    protected $description = 'Crear una copia privada de la base de datos de Asovec';

    public function handle(DatabaseBackup $backups): int
    {
        try {
            $name = $backups->create(3000);
            $this->info('Copia creada: '.$name);

            return self::SUCCESS;
        } catch (\Throwable) {
            $this->error('No se pudo completar la copia. Compruebe el ejecutable, conexión, permisos, espacio y tablas InnoDB.');

            return self::FAILURE;
        }
    }
}
