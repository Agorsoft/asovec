<?php

namespace App\Console\Commands;

use App\Services\BackupSafetyException;
use App\Services\FullBackupProtection;
use App\Services\ProtectedFullBackup;
use Illuminate\Console\Command;

final class ProtectFullBackup extends Command
{
    protected $signature = 'asovec:backup-full-protect {name : Nombre de una copia ZIP local ya creada}';

    protected $description = 'Cifrar una copia completa con un código de recuperación independiente de APP_KEY';

    public function handle(ProtectedFullBackup $service): int
    {
        try {
            if (! $this->input->isInteractive()) {
                throw new BackupSafetyException('Se requiere terminal interactiva y privada para custodiar el código de recuperación.');
            }
            $code = FullBackupProtection::newCode();
            $path = $service->protect((string) $this->argument('name'), $code);
            $this->info('Copia protegida: '.$path);
            $this->warn('Guarde este código en un gestor de contraseñas separado del archivo. No caduca, no se guarda en AsoVec y no se puede recuperar si se pierde. No lo comparta en chats ni registros.');
            $this->line($code);

            return self::SUCCESS;
        } catch (BackupSafetyException $e) {
            $this->error($e->getMessage());
        } catch (\Throwable) {
            $this->error('No se pudo completar la protección ZIP. Compruebe extensiones, espacio y permisos.');
        } finally {
            unset($code);
        }

        return self::FAILURE;
    }
}
