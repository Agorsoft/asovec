<?php

namespace App\Http\Middleware;

use App\Filament\Pages\DatabaseBackupsPage;
use App\Filament\Pages\EnvironmentDiagnosticsPage;
use App\Filament\Pages\HelpPage;
use App\Filament\Pages\LicensePage;
use App\Filament\Pages\UpdatePage;
use App\Services\Licensing\LicenseAccess;
use Closure;
use Filament\Facades\Filament;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

class RequireValidLicense
{
    private const RECOVERY_WEB_ROUTES = [
        'asovec.license.activate',
        'asovec.restore.start',
        'asovec.backups.download',
        'asovec.full-backups.create',
        'asovec.full-backups.download',
        'asovec.protected-backups.protect',
        'asovec.protected-backups.download',
        'asovec.zip.preview',
        'asovec.zip.start',
        'asovec.sql.credential',
        'asovec.sql.preview',
        'asovec.sql.summary',
        'asovec.sql.start',
        'asovec.sql.discard',
        'update.status',
    ];

    public function __construct(private readonly LicenseAccess $access) {}

    public static function recoveryPanelRoutes(): array
    {
        $panel = Filament::getPanel('admin');

        return [
            LicensePage::getRouteName($panel),
            DatabaseBackupsPage::getRouteName($panel),
            EnvironmentDiagnosticsPage::getRouteName($panel),
            UpdatePage::getRouteName($panel),
        ];
    }

    public function handle(Request $request, Closure $next): Response
    {
        // Livewire persistent middleware receives a replay of the original
        // route. Resolve its path/method, not the generic AJAX endpoint or
        // any route name supplied in an input field.
        $routeName = $this->routeName($request);

        if (in_array($routeName, [...self::recoveryPanelRoutes(), ...self::RECOVERY_WEB_ROUTES], true)) {
            abort_unless($request->user()?->is_admin, 403);

            return $next($request);
        }

        if (in_array($routeName, [
            'filament.admin.auth.logout',
            'filament.admin.auth.profile',
            HelpPage::getRouteName(Filament::getPanel('admin')),
            'help.pdf',
        ], true)) {
            return $next($request);
        }

        if ($this->access->status($request->getHost())->valid()) {
            return $next($request);
        }

        // Throw rather than returning a redirect inside a Livewire middleware
        // replay: an action must not run even if a response is discarded.
        if ($request === request()
            && $request->isMethod('GET')
            && ! $request->expectsJson()
            && ! $request->headers->has('X-Livewire')
            && str_starts_with($routeName, 'filament.admin.')) {
            return redirect()->to($request->user()?->is_admin
                ? route(LicensePage::getRouteName(Filament::getPanel('admin')), [], false)
                : route('asovec.license.blocked', [], false));
        }

        abort(403, 'AsoVec requiere una licencia válida. Contacta con el administrador de la aplicación.');
    }

    private function routeName(Request $request): string
    {
        $route = $request->route();

        if ($route !== null && $route->matches($request)) {
            return (string) $route->getName();
        }

        try {
            return (string) app('router')->getRoutes()->match($request)->getName();
        } catch (HttpExceptionInterface) {
            // An unrecognized replay never qualifies for a recovery exception.
            return '';
        }
    }
}
