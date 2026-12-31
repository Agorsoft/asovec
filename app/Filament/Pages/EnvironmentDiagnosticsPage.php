<?php

namespace App\Filament\Pages;

use App\Services\EnvironmentDiagnostics;
use Filament\Pages\Page;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Locked;
use UnitEnum;

class EnvironmentDiagnosticsPage extends Page
{
    protected static ?string $navigationLabel = 'Diagnóstico del entorno';

    protected static ?string $title = 'Diagnóstico del entorno';

    protected static string|UnitEnum|null $navigationGroup = 'Administración del sistema';

    protected static ?int $navigationSort = 40;

    protected string $view = 'filament.pages.environment-diagnostics';

    #[Locked]
    public array $results = [];

    public static function canAccess(): bool
    {
        return Auth::user()?->is_admin ?? false;
    }

    public function runDiagnostics(): void
    {
        abort_unless(static::canAccess(), 403);
        $this->results = app(EnvironmentDiagnostics::class)->report();
    }
}
