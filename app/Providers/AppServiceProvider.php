<?php

namespace App\Providers;

use App\Http\Middleware\ProtectLicenseAuxiliaryRoutes;
use App\Http\Middleware\RequireValidLicense;
use App\Services\Documents\DocumentVariableRegistry;
use App\Services\Licensing\LicenseManager;
use App\Services\Licensing\LicenseStore;
use App\Services\Licensing\LicenseVerifier;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;
use Livewire\Livewire;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(DocumentVariableRegistry::class);
        $this->app->singleton(LicenseManager::class, fn (): LicenseManager => new LicenseManager(
            new LicenseVerifier((array) config('asovec-license.public_keys', [])),
            new LicenseStore(storage_path('app/asovec-licensing')),
            (string) config('app.url'),
            fn (): int => time(),
        ));
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureDefaults();

        Livewire::addPersistentMiddleware([RequireValidLicense::class]);

        $this->callAfterResolving(HttpKernel::class, function ($kernel): void {
            $kernel->appendMiddlewareToGroup('web', ProtectLicenseAuxiliaryRoutes::class);
        });
    }

    /**
     * Configure default behaviors for production-ready applications.
     */
    protected function configureDefaults(): void
    {
        Date::use(CarbonImmutable::class);

        DB::prohibitDestructiveCommands(
            app()->isProduction(),
        );

        Password::defaults(fn (): ?Password => app()->isProduction()
            ? Password::min(12)
                ->mixedCase()
                ->letters()
                ->numbers()
                ->symbols()
                ->uncompromised()
            : null,
        );
    }
}
