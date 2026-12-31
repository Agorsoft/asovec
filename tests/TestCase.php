<?php

namespace Tests;

use App\Services\Licensing\LicenseAccess;
use App\Services\Licensing\LicenseResult;
use App\Services\Licensing\LicenseStatus;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Laravel\Fortify\Features;
use Mockery;
use RuntimeException;

abstract class TestCase extends BaseTestCase
{
    public function createApplication()
    {
        $cachedConfig = dirname(__DIR__).'/bootstrap/cache/config.php';

        if (is_file($cachedConfig)) {
            throw new RuntimeException(
                'Configuración cacheada. Ejecuta php artisan config:clear antes de las pruebas.'
            );
        }

        $app = parent::createApplication();

        $config = $app->make('config');

        if (
            ! $app->environment('testing')
            || $config->get('database.default') !== 'sqlite'
            || $config->get('database.connections.sqlite.database') !== ':memory:'
            || filled($config->get('database.connections.sqlite.url'))
        ) {
            throw new RuntimeException(
                'Pruebas bloqueadas: se requiere SQLite en memoria y entorno testing.'
            );
        }

        // Existing business tests assume an authorized installation. The
        // licensing enforcement tests replace this fixture with the real
        // verifier and their own isolated key, clock and storage.
        $license = Mockery::mock(LicenseAccess::class);
        $license->shouldReceive('status')->andReturn(new LicenseResult(LicenseStatus::Valid));
        $app->instance(LicenseAccess::class, $license);

        return $app;
    }

    protected function skipUnlessFortifyHas(
        string $feature,
        ?string $message = null
    ): void {
        if (! Features::enabled($feature)) {
            $this->markTestSkipped(
                $message ?? "Fortify feature [{$feature}] is not enabled."
            );
        }
    }
}
