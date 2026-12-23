<?php

namespace App\Http\Middleware;

use App\Http\Controllers\DatabaseRestoreStatusController;
use App\Services\FullBackup;
use App\Services\WebDatabaseRestore;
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
        $direct = $request->isMethod('POST') && $request->is('asovec/sql/restaurar', 'asovec/zip/restaurar');
        $fullBackup = $request->isMethod('POST') && $request->is('asovec/copias-completas/crear');
        if (WebRestoreGate::active()) {
            WebDatabaseRestore::expireQueued();
        }
        if (WebRestoreGate::active()) {
            return response('Restauración en curso.', 503, ['Cache-Control' => 'no-store', 'Retry-After' => '30']);
        }
        // The direct external import owns the exclusive fence from BEFORE session/auth
        // middleware through response termination. No shared-to-exclusive lock upgrade.
        // All other requests and known scheduled writers retain the shared fence.
        try {
            $lock = WebRestoreGate::lock('http', ($direct || $fullBackup) ? LOCK_EX : LOCK_SH);
        } catch (\Throwable) {
            return response('No se pudo comprobar el bloqueo de restauración.', 503, ['Cache-Control' => 'no-store']);
        }
        if (! $lock) {
            if ($direct && $request->expectsJson()) {
                return response()->json(['message' => 'Hay peticiones u otra restauración activas. Cierre otras pestañas y vuelva a intentarlo cuando termine la actividad.', 'not_started' => true], 503, ['Cache-Control' => 'no-store', 'Retry-After' => '5']);
            }

            return response($fullBackup ? 'Hay peticiones u otra operación activas. No se inició la copia completa.' : 'Hay peticiones u otra restauración activas. No se inició esta importación.', 503, ['Cache-Control' => 'no-store', 'Retry-After' => '5']);
        }
        app()->terminating(static fn () => WebRestoreGate::unlock($lock));
        if ($direct) {
            $request->attributes->set(WebRestoreGate::DIRECT_LOCK_ATTRIBUTE, $lock);
        }
        if ($fullBackup) {
            $request->attributes->set(FullBackup::CREATE_LOCK_ATTRIBUTE, $lock);
        }
        if (WebRestoreGate::active()) {
            return response('Restauración en curso.', 503, ['Cache-Control' => 'no-store', 'Retry-After' => '30']);
        }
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
