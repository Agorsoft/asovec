<?php

namespace App\Console\Commands;

use App\Services\WebAppUpdate;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('app:update-web {id}')]
#[Description('Ejecuta una solicitud privada y no repetible de actualización web')]
final class RunWebAppUpdate extends Command
{
    public function handle(WebAppUpdate $updates): int
    {
        if (PHP_SAPI !== 'cli') {
            return self::FAILURE;
        }
        $id = (string) $this->argument('id');

        return $updates->run($id, function (string $source, ?string $checksum) use ($id): int {
            $args = ['source' => $source, '--run-id' => $id];
            if ($checksum !== null) {
                $args['--checksum'] = $checksum;
            }

            return $this->call('app:update', $args);
        });
    }
}
