<?php

namespace App\Http\Middleware;

use App\Http\Controllers\DatabaseRestoreStatusController;
use App\Services\WebRestoreGate;
use Closure;
use Illuminate\Http\Request;

class CheckInstallation
{
    public function handle(Request $request, Closure $next)
    {
        // Bypass maintenance and session middleware only for the read-only status endpoint.
        if ($request->is('asovec/restauracion/estado')) {
            return app(DatabaseRestoreStatusController::class)($request);
        }
        if (WebRestoreGate::active()) return response('Restauración en curso.', 503, ['Cache-Control' => 'no-store', 'Retry-After' => '30']);
        // Hold the shared fence until Laravel has sent the response and terminated middleware.
        // This deployment supports a single PHP-FPM/CLI host with local storage.
        try {
            $lock = WebRestoreGate::lock('http', LOCK_SH);
        } catch (\Throwable) {
            return response('No se pudo comprobar el bloqueo de restauración.', 503, ['Cache-Control' => 'no-store']);
        }
        if (! $lock) return response('Restauración en curso.', 503, ['Cache-Control' => 'no-store', 'Retry-After' => '30']);
        app()->terminating(static fn () => WebRestoreGate::unlock($lock));
        if (WebRestoreGate::active()) return response('Restauración en curso.', 503, ['Cache-Control' => 'no-store', 'Retry-After' => '30']);
        if (is_file(storage_path('app/private/asovec-backups/.restore-pending.json')) || is_link(storage_path('app/private/asovec-backups/.restore-pending.json'))) {
            return response('Restauración de base de datos pendiente de verificación.', 503, ['Cache-Control' => 'no-store']);
        }

        $installed = (bool) config('app.installed');

        // Allow installer routes and assets to be accessed even when not installed
        if (! $installed) {
            $path = ltrim($request->path(), '/');

            if ($request->is('install') || $request->is('install/*') || $request->is('vendor/*') || $request->is('_ignition/*') || $request->is('sanctum/*')) {
                return $next($request);
            }

            return redirect()->route('install.show');
        }

        return $next($request);
    }
}
