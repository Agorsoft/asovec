<?php

namespace App\Console\Commands;

use App\Services\Licensing\LicenseManager;
use App\Services\Licensing\LicenseStorageException;
use App\Services\Licensing\LicenseVerifier;
use Illuminate\Console\Command;

class LicenseStatusCommand extends Command
{
    protected $signature = 'asovec:license:status';

    protected $description = 'Muestra los datos de activación de esta instalación sin mostrar claves ni el código de licencia';

    public function handle(LicenseManager $licenses): int
    {
        if (! LicenseVerifier::supported()) {
            $this->error('PHP Sodium no está disponible.');

            return self::FAILURE;
        }

        $domain = $licenses->domain();

        if ($domain === null) {
            $this->error('APP_URL no contiene un nombre de dominio válido.');

            return self::FAILURE;
        }

        try {
            $id = $licenses->installationId();
        } catch (LicenseStorageException) {
            $this->error('No se pudo obtener el identificador de instalación.');

            return self::FAILURE;
        }

        $result = $licenses->status();

        $this->line('Dominio: '.$domain);
        $this->line('Identificador: '.$id);
        $this->line('Estado: '.$result->status->label());

        if ($result->claims !== null) {
            $this->line('Número: '.$result->claims['license_id']);
            $this->line('Tipo: '.($result->claims['type'] === 'trial' ? 'Temporal' : 'Permanente'));
        }

        return self::SUCCESS;
    }
}
