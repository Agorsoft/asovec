<?php

namespace App\Http\Controllers;

use App\Services\WebAppUpdate;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Auth;

class UpdateStatusController extends Controller
{
    public function show(Request $request, string $runId)
    {
        // Solo administradores pueden consultar los logs de actualización
        if (! Auth::check() || ! (Auth::user()->is_admin ?? false)) {
            return response()->json(['error' => 'Unauthorized'], 403);
        }

        abort_unless((bool) preg_match('/\A[a-zA-Z0-9_-]{1,80}\z/', $runId), 404);

        return response()->json(WebAppUpdate::status($runId))
            ->header('Cache-Control', 'no-store');
    }
}
