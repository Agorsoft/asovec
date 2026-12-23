<?php

namespace App\Console\Commands;

use App\Services\BackupSafetyException;
use App\Services\FullBackup;
use Illuminate\Console\Command;

final class CreateFullBackup extends Command
{
    protected $signature = 'asovec:backup-full {--verify= : Verificar un ZIP local sin extraerlo}';

    protected $description = 'Crear o verificar una copia completa ZIP privada de Asovec';

    public function handle(FullBackup $backups): int
    {
        try {
            if ($this->option('verify') !== null) {
                $data = $backups->verify((string) $this->option('verify'));
                $this->info('ZIP autenticado: '.count($data['entries']).' entradas verificadas. No se han restaurado datos.');
            } else {
                $this->info('Copia ZIP creada: '.$backups->create(3000));
            }

            return self::SUCCESS;
        } catch (BackupSafetyException $e) {
            $this->error($e->getMessage());
        } catch (\Throwable) {
            $this->error('No se pudo completar la copia ZIP. Compruebe los archivos, permisos y espacio disponible.');
        }

        return self::FAILURE;
    }
}
