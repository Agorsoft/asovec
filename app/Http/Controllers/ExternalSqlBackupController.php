<?php

namespace App\Http\Controllers;

use App\Filament\Pages\DatabaseBackupsPage;
use App\Services\BackupSafetyException;
use App\Services\BackupTransferCredential;
use App\Services\DatabaseBackup;
use App\Services\DatabaseBackupManifest;
use App\Services\DatabaseNativeConnection;
use App\Services\ExternalSqlBackup;
use App\Services\ExternalSqlDumpReader;
use App\Services\WebDatabaseRestore;
use Illuminate\Auth\SessionGuard;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;

final class ExternalSqlBackupController
{
    private function admin(Request $request): string
    {
        abort_unless($request->user()?->is_admin ?? false, 403);
        abort_unless($request->isSecure() || app()->environment('local', 'testing'), 403, 'La importación externa requiere HTTPS fuera de un entorno local.');

        return (string) $request->user()->getAuthIdentifier();
    }

    private function password(Request $request): void
    {
        $password = $request->input('password');
        if (! is_string($password) || strlen($password) > 1024 || ! Hash::check($password, $request->user()->getAuthPassword())) {
            throw new BackupSafetyException('Contraseña del administrador incorrecta.');
        }
    }

    private function message(\Throwable $error): string
    {
        // Never flash request inputs, source keys, SQL errors or decrypted values.
        return $error instanceof BackupSafetyException ? $error->getMessage() : 'No se pudo completar la comprobación SQL externa. Revise el diagnóstico, los archivos, los permisos y el espacio disponible.';
    }

    private function failure(\Throwable $error, string $field = 'external_sql', ?Request $request = null)
    {
        $message = $this->message($error);
        if ($request?->expectsJson()) {
            return response()->json(['message' => $message, 'not_started' => true], 422, $this->privateHeaders());
        }

        return redirect(DatabaseBackupsPage::getUrl())->withErrors([$field => $message]);
    }

    private function privateHeaders(): array
    {
        return ['Cache-Control' => 'private, no-store, max-age=0', 'Referrer-Policy' => 'no-referrer', 'X-Content-Type-Options' => 'nosniff', 'X-Frame-Options' => 'DENY', 'X-Robots-Tag' => 'noindex, nofollow'];
    }

    private function next(Request $request, string $url, string $field = 'url')
    {
        return $request->expectsJson()
            ? response()->json([$field => $url], 200, $this->privateHeaders())
            : redirect($url)->withHeaders($this->privateHeaders());
    }

    public function credential(Request $request, DatabaseBackup $backups)
    {
        $this->admin($request);
        $name = $request->input('name');
        $errorKey = is_string($name) && DatabaseBackup::validName($name) ? 'credential_'.hash('sha256', $name) : 'credential_general';
        try {
            $this->password($request);
            if (! is_string($name) || ! DatabaseBackup::validName($name) || ! $request->boolean('transfer_acknowledged')) {
                throw new BackupSafetyException('Confirme la custodia segura de la credencial de traslado.');
            }
            $credential = $backups->exclusive(function () use ($backups, $name): array {
                $path = $backups->path($name);
                if ($path === null) {
                    throw new BackupSafetyException('Copia inexistente.');
                }
                $manifest = DatabaseBackupManifest::read($path);
                if (($manifest['external_sql']['format'] ?? null) !== 1) {
                    throw new BackupSafetyException('Esta copia no admite traslado externo.');
                }

                return BackupTransferCredential::issue(DatabaseBackupManifest::key(), BackupTransferCredential::manifestHash($path.'.json'));
            });

            return response()->view('filament.pages.sql-transfer-credential', ['credential' => $credential, 'name' => $name, 'backUrl' => DatabaseBackupsPage::getUrl()], 200, [
                'Cache-Control' => 'private, no-store, max-age=0', 'Referrer-Policy' => 'no-referrer', 'X-Content-Type-Options' => 'nosniff', 'X-Frame-Options' => 'DENY', 'X-Robots-Tag' => 'noindex, nofollow',
                'Content-Security-Policy' => "default-src 'none'; style-src 'unsafe-inline'; base-uri 'none'; frame-ancestors 'none'",
            ]);
        } catch (\Throwable $e) {
            return $this->failure($e, $errorKey);
        } finally {
            $request->request->remove('password');
        }
    }

    public function preview(Request $request, ExternalSqlBackup $external, WebDatabaseRestore $restore)
    {
        $owner = $this->admin($request);
        try {
            $this->password($request);
            $sql = $request->file('sql_file');
            $manifest = $request->file('manifest_file');
            $key = ($request->input('source_app_key') ?? '');
            $credential = ($request->input('transfer_credential') ?? '');
            $code = ($request->input('transfer_code') ?? '');
            if ($request->has('mode')) {
                throw new BackupSafetyException('Formulario de una revisión anterior. Recargue la página y vuelva a verificar la copia.');
            }
            if (! $sql instanceof UploadedFile || ! $sql->isValid() || $sql->getSize() > ExternalSqlDumpReader::MAX_BYTES || ! $manifest instanceof UploadedFile || ! $manifest->isValid() || $manifest->getSize() > 16384 || ! is_string($key) || ! is_string($credential) || ! is_string($code) || ! $request->boolean('source_trusted')) {
                throw new BackupSafetyException('Seleccione el SQL y su manifiesto, indique la clave de origen y confirme que la copia procede de una instalación de confianza.');
            }
            if ($credential !== '' || $code !== '') {
                if ($key !== '') {
                    throw new BackupSafetyException('Utilice la credencial cifrada o la clave manual, no ambas.');
                }
                $key = BackupTransferCredential::unlock($credential, $code, BackupTransferCredential::manifestHash($manifest->getRealPath()));
            }
            $restore->checkEnvironment();
            $stage = $external->stage($sql->getRealPath(), $manifest->getRealPath(), $key, $owner);
            unset($key);
            $request->request->remove('source_app_key');
            $request->request->remove('password');

            return $this->next($request, route('asovec.sql.summary', ['name' => $stage['name']]));
        } catch (\Throwable $e) {
            return $this->failure($e, 'external_sql', $request);
        } finally {
            foreach (['source_app_key', 'transfer_credential', 'transfer_code', 'password'] as $field) {
                $request->request->remove($field);
            }
        }
    }

    /** The summary URL identifies a staged file set, not a credential. It is owner-bound. */
    public function summary(Request $request, string $name, ExternalSqlBackup $external)
    {
        $owner = $this->admin($request);
        try {
            $target = new DatabaseNativeConnection;
            $stage = $external->stageMetadata($name, $target, $owner);
            $attempt = bin2hex(random_bytes(16));
            $statusUrl = url('/asovec/restauracion/estado').'#'.WebDatabaseRestore::directCapability($name, $owner, $attempt);
            $webLimitMessage = null;
            try {
                $external->assertWebSize($stage);
            } catch (BackupSafetyException $e) {
                $webLimitMessage = $e->getMessage();
            }

            return response()->view('filament.pages.external-sql-result', [
                'stage' => $stage, 'database' => $target->config['database'], 'backUrl' => DatabaseBackupsPage::getUrl(),
                'attempt' => $attempt, 'statusUrl' => $statusUrl, 'webLimitMessage' => $webLimitMessage,
            ], 200, $this->privateHeaders() + [
                'Content-Security-Policy' => "default-src 'none'; script-src 'unsafe-inline'; style-src 'unsafe-inline'; connect-src 'self'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'",
            ]);
        } catch (\Throwable $e) {
            return $this->failure($e);
        }
    }

    public function start(Request $request, WebDatabaseRestore $restore)
    {
        $owner = $this->admin($request);
        $name = $request->input('name');
        try {
            $this->password($request);
            $confirmation = $request->input('confirmation');
            $attempt = $request->input('attempt');
            if (! is_string($name) || ! ExternalSqlBackup::validStageName($name) || ! is_string($attempt) || ! preg_match('/\A[a-f0-9]{32}\z/', $attempt) || ! is_string($confirmation) || strlen($confirmation) > 250 || ! $request->boolean('writers_stopped')) {
                throw new BackupSafetyException('Confirme el destino, su contraseña y la detención de todos los escritores.');
            }
            $guard = Auth::guard();
            if (! $guard instanceof SessionGuard || ! $request->hasSession()) {
                throw new BackupSafetyException('Se requiere una sesión web local que se pueda invalidar.');
            }
            $capability = $restore->runDirect($name, $confirmation, $owner, $attempt, function () use ($request, $guard): void {
                $guard->logoutCurrentDevice();
                $request->session()->invalidate();
                $request->session()->regenerateToken();
            });

            return $this->next($request, url('/asovec/restauracion/estado').'#'.$capability, 'status_url');
        } catch (\Throwable $e) {
            if ($request->expectsJson()) {
                return $this->failure($e, 'external_start', $request);
            }
            if (is_string($name) && ExternalSqlBackup::validStageName($name)) {
                return redirect()->route('asovec.sql.summary', ['name' => $name])->withErrors(['external_start' => $this->message($e)]);
            }

            return $this->failure($e);
        } finally {
            $request->request->remove('password');
        }
    }

    public function discard(Request $request, ExternalSqlBackup $external)
    {
        $owner = $this->admin($request);
        try {
            $name = $request->input('name');
            if (! is_string($name)) {
                throw new BackupSafetyException('Vista previa inválida.');
            }
            $external->discard($name, $owner);

            return redirect(DatabaseBackupsPage::getUrl());
        } catch (\Throwable $e) {
            return $this->failure($e);
        }
    }
}
