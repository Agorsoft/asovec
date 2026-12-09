<?php

namespace App\Http\Controllers;

use App\Services\BackupSafetyException;
use App\Services\WebDatabaseRestore;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;

final class DatabaseRestoreStartController
{
    public function __invoke(Request $request, WebDatabaseRestore $restore)
    {
        $user = $request->user();
        abort_unless($user?->is_admin ?? false, 403);
        $name = $request->input('name');
        $confirmation = $request->input('confirmation');
        $password = $request->input('password');
        if (! is_string($name) || ! is_string($confirmation) || strlen($confirmation) > 250 || ! is_string($password) || strlen($password) > 1024 || ! $request->boolean('writers_stopped')) {
            return back()->withErrors(['restore' => 'Confirme el destino, su contraseña y que no hay procesos externos escribiendo.']);
        }
        try {
            if (! Hash::check($password, $user->getAuthPassword())) {
                return back()->withErrors(['restore' => 'Contraseña incorrecta.']);
            }
            $capability = $restore->queue($name, $confirmation);

            // Fragment is not sent to web server logs or the restored database.
            return redirect(url('/asovec/restauracion/estado').'#'.$capability)->withHeaders(['Referrer-Policy' => 'no-referrer', 'Cache-Control' => 'no-store']);
        } catch (BackupSafetyException $e) {
            return back()->withErrors(['restore' => $e->getMessage()]);
        } catch (\Throwable) {
            return back()->withErrors(['restore' => 'No se pudo preparar la restauración. Compruebe los permisos, la configuración y el estado de las copias.']);
        }
    }
}
