<?php

namespace App\Http\Controllers;

use App\Filament\Pages\DatabaseBackupsPage;
use App\Services\BackupSafetyException;
use App\Services\FullBackup;
use App\Services\FullBackupArchive;
use App\Services\FullBackupProtection;
use App\Services\ProtectedFullBackup;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;

final class FullBackupController
{
    private function authorizeRequest(Request $request): void
    {
        abort_unless($request->user()?->is_admin ?? false, 403);
        abort_unless($request->isSecure() || app()->environment('local', 'testing'), 403);
    }

    public function create(Request $request, FullBackup $backups, ProtectedFullBackup $protected)
    {
        $this->authorizeRequest($request);
        $name = null;
        try {
            $encrypt = $request->boolean('protected');
            if ($encrypt) {
                $this->confirmProtection($request);
            }
            if (! $request->boolean('writers_stopped')) {
                throw new BackupSafetyException('Confirme que ha detenido las colas y otros escritores externos.');
            }
            $name = $backups->create();
            if ($encrypt) {
                return $this->protectResult($protected, $name);
            }

            return redirect(DatabaseBackupsPage::getUrl())->with('full_backup_created', $name);
        } catch (BackupSafetyException $e) {
            return $this->failure($e, $name);
        } catch (\Throwable $e) {
            return $this->failure($e, $name);
        } finally {
            $request->request->remove('password');
        }
    }

    private function privateHeaders(): array
    {
        return ['Cache-Control' => 'private, no-store, max-age=0', 'Referrer-Policy' => 'no-referrer',
            'X-Content-Type-Options' => 'nosniff', 'X-Frame-Options' => 'DENY', 'X-Robots-Tag' => 'noindex, nofollow',
            'Content-Security-Policy' => "default-src 'none'; style-src 'unsafe-inline'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'"];
    }

    private function confirmProtection(Request $request): void
    {
        $password = $request->input('password');
        $request->request->remove('password');
        if (! is_string($password) || strlen($password) > 1024 || ! Hash::check($password, $request->user()->getAuthPassword())) {
            throw new BackupSafetyException('Contraseña del administrador incorrecta.');
        }
        if (! $request->boolean('recovery_acknowledged')) {
            throw new BackupSafetyException('Confirme que custodiará el código de recuperación por separado.');
        }
        if (! class_exists(\ZipArchive::class) || ! function_exists('sodium_crypto_secretstream_xchacha20poly1305_init_push')) {
            throw new BackupSafetyException('Se requieren las extensiones PHP zip y sodium.');
        }
    }

    private function failure(\Throwable $e, ?string $created = null)
    {
        $message = $e instanceof BackupSafetyException ? $e->getMessage() : 'No se pudo completar la copia. Compruebe extensiones, espacio y permisos.';
        if ($created !== null) {
            $message .= ' El ZIP local ya creado se conserva: '.$created;
        }

        return redirect(DatabaseBackupsPage::getUrl())->withErrors(['full_backup' => $message])->withHeaders($this->privateHeaders());
    }

    private function protectResult(ProtectedFullBackup $service, string $name)
    {
        $code = FullBackupProtection::newCode();
        try {
            $path = $service->protect($name, $code);

            return response()->view('filament.pages.full-backup-protected-result', [
                'code' => $code, 'name' => basename($path), 'backUrl' => DatabaseBackupsPage::getUrl(),
            ], 200, $this->privateHeaders());
        } finally {
            unset($code);
        }
    }

    public function protect(Request $request, ProtectedFullBackup $service)
    {
        $this->authorizeRequest($request);
        try {
            $this->confirmProtection($request);
            $name = $request->input('name');
            if (! is_string($name) || ! FullBackupArchive::validName($name)) {
                throw new BackupSafetyException('Nombre de ZIP inválido.');
            }

            return $this->protectResult($service, $name);
        } catch (\Throwable $e) {
            return $this->failure($e);
        } finally {
            $request->request->remove('password');
        }
    }

    public function downloadProtected(Request $request, string $name, ProtectedFullBackup $service)
    {
        $this->authorizeRequest($request);
        $path = $service->path($name);
        abort_if($path === null, 404);
        $file = @fopen($path, 'rb');
        abort_unless(is_resource($file), 404);

        return response()->streamDownload(static function () use ($file): void {
            try {
                fpassthru($file);
            } finally {
                fclose($file);
            }
        }, $name, ['Content-Type' => 'application/octet-stream', ...$this->privateHeaders()]);
    }

    public function download(Request $request, string $name, FullBackup $backups)
    {
        $this->authorizeRequest($request);
        $path = $backups->path($name);
        abort_if($path === null, 404);
        $file = @fopen($path, 'rb');
        abort_unless(is_resource($file), 404);

        return response()->streamDownload(static function () use ($file): void {
            try {
                fpassthru($file);
            } finally {
                fclose($file);
            }
        }, $name, ['Content-Type' => 'application/zip', 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
    }
}
