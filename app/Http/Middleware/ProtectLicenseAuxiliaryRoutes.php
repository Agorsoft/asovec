<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class ProtectLicenseAuxiliaryRoutes
{
    public function handle(Request $request, Closure $next): Response
    {
        // Package routes outside the Filament panel, including already-issued
        // export/preview links. Keep the generic Livewire update endpoint
        // available: the original route's persistent middleware authorizes it.
        if ($request->routeIs(
            'filament.exports.*',
            'filament.imports.*',
            'livewire.upload-file',
            'livewire.preview-file',
        )) {
            return app(RequireValidLicense::class)->handle($request, $next);
        }

        return $next($request);
    }
}
