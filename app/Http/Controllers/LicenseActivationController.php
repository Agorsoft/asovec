<?php

namespace App\Http\Controllers;

use App\Filament\Pages\LicensePage;
use App\Models\Association;
use App\Services\Licensing\LicenseManager;
use App\Services\Licensing\LicenseVerifier;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;

class LicenseActivationController extends Controller
{
    public function __invoke(Request $request, LicenseManager $licenses): RedirectResponse
    {
        abort_unless($request->user()?->is_admin, 403);

        $code = $request->post('license_code');
        $file = $request->file('license_file');

        if ($code !== null && ! is_string($code)) {
            return $this->feedback(false, 'El código de licencia no es válido.');
        }

        $code = trim($code ?? '', " \t\r\n");

        if (($code !== '') === ($file !== null)) {
            return $this->feedback(false, 'Introduce un código o selecciona un archivo de licencia, pero no ambos.');
        }

        if ($file !== null) {
            if (! $file instanceof UploadedFile || ! $file->isValid()) {
                return $this->feedback(false, 'No se ha podido leer el archivo de licencia.');
            }

            $size = $file->getSize();

            if ($size === false || $size < 1 || $size > LicenseVerifier::MAX_TOKEN_BYTES) {
                return $this->feedback(false, 'El tamaño del archivo de licencia no es válido.');
            }

            $path = $file->getRealPath();
            $code = $path === false ? false : @file_get_contents($path, false, null, 0, LicenseVerifier::MAX_TOKEN_BYTES + 1);
        }

        if (! is_string($code) || strlen($code) > LicenseVerifier::MAX_TOKEN_BYTES || trim($code, " \t\r\n") === '') {
            return $this->feedback(false, 'El código de licencia está vacío o supera el tamaño permitido.');
        }

        $result = $licenses->activate($code, $request->getHost());

        return $this->feedback(
            $result->valid(),
            $result->valid() ? 'Licencia activada correctamente.' : $result->status->label(),
        );
    }

    private function feedback(bool $success, string $message): RedirectResponse
    {
        $destination = $success && ! Association::query()->exists()
            ? route('filament.admin.resources.associations.setup')
            : LicensePage::getUrl(panel: 'admin');

        // Never flash input, the submitted token, or uploaded file contents.
        return redirect()->to($destination)
            ->with('asovec_license_feedback', ['success' => $success, 'message' => $message]);
    }
}
