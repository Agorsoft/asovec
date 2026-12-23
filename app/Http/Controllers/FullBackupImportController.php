<?php

namespace App\Http\Controllers;

use App\Filament\Pages\DatabaseBackupsPage;
use App\Services\BackupSafetyException;
use App\Services\DatabaseBackupManifest;
use App\Services\DatabaseNativeConnection;
use App\Services\FullBackupPreviewTicket;
use App\Services\WebDatabaseRestore;
use App\Services\WebFullBackupImport;
use App\Services\WebRestoreGate;
use Illuminate\Auth\SessionGuard;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;

final class FullBackupImportController
{
    private function owner(Request $request): string
    {
        abort_unless($request->user()?->is_admin ?? false, 403);
        abort_unless($request->isSecure() || app()->environment('local', 'testing'), 403);
        abort_unless($request->hasSession(), 403);

        return 'zip-web:'.(string) $request->user()->getAuthIdentifier();
    }

    private function input(Request $request): array
    {
        $password = $request->input('password');
        $key = $request->input('source_app_key', '');
        $request->request->remove('password');
        $request->request->remove('source_app_key');
        if (! is_string($password) || strlen($password) > 1024 || ! Hash::check($password, $request->user()->getAuthPassword())) {
            throw new BackupSafetyException('Contraseña del administrador incorrecta.');
        }
        unset($password);
        $upload = $request->file('zip_file');
        if (! $request->boolean('source_trusted') || ! is_string($key) || strlen($key) > 256 || ! $upload instanceof UploadedFile || ! $upload->isValid()
            || $upload->getSize() <= 0 || $upload->getSize() > WebFullBackupImport::MAX_UPLOAD || ! is_string($file = $upload->getRealPath()) || ! is_string($sha = hash_file('sha256', $file))) {
            throw new BackupSafetyException('Seleccione un ZIP válido de hasta 32 MiB y confirme que procede de una instalación de confianza. También se aplican los límites de PHP y del servidor.');
        }

        return [$file, $sha, $key === '' ? DatabaseBackupManifest::key() : $key];
    }

    private function headers(): array
    {
        return ['Cache-Control' => 'private, no-store, max-age=0', 'Referrer-Policy' => 'no-referrer', 'X-Content-Type-Options' => 'nosniff', 'X-Frame-Options' => 'DENY', 'X-Robots-Tag' => 'noindex, nofollow', 'Content-Security-Policy' => "default-src 'none'; style-src 'unsafe-inline'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'"];
    }

    private function failure(\Throwable $e)
    {
        $message = $e instanceof BackupSafetyException ? $e->getMessage() : 'No se pudo completar la operación ZIP. Revise el diagnóstico y el estado de recuperación antes de repetirla.';

        return redirect(DatabaseBackupsPage::getUrl())->withErrors(['full_import' => $message])->withHeaders($this->headers());
    }

    public function preview(Request $request, WebFullBackupImport $import)
    {
        $owner = $this->owner($request);
        try {
            [$file, $sha, $key] = $this->input($request);

            return $import->prepare($file, $key, $owner, function (array $stage, int $count, int $new) use ($request, $owner, $file, $sha) {
                $target = new DatabaseNativeConnection;
                if (! hash_equals($stage['target'], $target->fingerprint) || ! hash_equals($sha, (string) hash_file('sha256', $file))) {
                    throw new BackupSafetyException('La copia o el destino cambió durante la comprobación.');
                }
                $ticket = FullBackupPreviewTicket::issue($owner, $request->session()->getId(), $target->fingerprint, $sha, DatabaseBackupManifest::key());
                $attempt = FullBackupPreviewTicket::verify($ticket, $owner, $request->session()->getId(), $target->fingerprint, $sha, DatabaseBackupManifest::key());
                $status = url('/asovec/restauracion/estado').'#'.WebDatabaseRestore::directCapability('asovec-sql-import-'.$attempt, $owner, $attempt);

                return response()->view('filament.pages.full-backup-import-result', [
                    'ticket' => $ticket, 'sha' => $sha, 'database' => $target->config['database'], 'source' => $stage['source_engine'], 'destination' => $stage['destination_engine'],
                    'rows' => array_sum($stage['counts']), 'count' => $count, 'new' => $new, 'statusUrl' => $status, 'backUrl' => DatabaseBackupsPage::getUrl(),
                ], 200, $this->headers());
            });
        } catch (\Throwable $e) {
            return $this->failure($e);
        } finally {
            unset($key);
            foreach (['source_app_key', 'password'] as $field) {
                $request->request->remove($field);
            }
        }
    }

    public function start(Request $request, WebFullBackupImport $import, WebDatabaseRestore $restore)
    {
        $owner = $this->owner($request);
        try {
            WebRestoreGate::assertDirectRequest();
            if (! WebRestoreGate::directFullRequestLocked()) {
                throw new BackupSafetyException('Falta el bloqueo exclusivo ZIP.');
            }
            [$file, $sha, $key] = $this->input($request);
            $ticket = $request->input('preview_ticket');
            $confirmation = $request->input('confirmation');
            $target = new DatabaseNativeConnection;
            if (! is_string($ticket) || strlen($ticket) > 120 || ! is_string($confirmation) || strlen($confirmation) > 250 || ! hash_equals('RESTAURAR '.$target->config['database'], $confirmation)
                || ! $request->boolean('writers_stopped') || ! $request->boolean('independent_backup')) {
                throw new BackupSafetyException('Confirme el destino, el respaldo independiente y la detención de escritores externos.');
            }
            $attempt = FullBackupPreviewTicket::verify($ticket, $owner, $request->session()->getId(), $target->fingerprint, $sha, DatabaseBackupManifest::key());
            $guard = Auth::guard();
            if (! $guard instanceof SessionGuard) {
                throw new BackupSafetyException('Se requiere una sesión web local que se pueda invalidar.');
            }

            return $import->prepare($file, $key, $owner, function (array $stage, int $count, int $new, callable $publish) use ($restore, $request, $guard, $target, $file, $sha, $confirmation, $owner, $attempt) {
                if (! hash_equals($stage['target'], $target->fingerprint) || ! hash_equals($sha, (string) hash_file('sha256', $file))) {
                    throw new BackupSafetyException('La copia o el destino cambió durante la comprobación.');
                }
                $capability = $restore->runDirect($stage['name'], $confirmation, $owner, $attempt, function () use ($request, $guard): void {
                    $guard->logoutCurrentDevice();
                    $request->session()->invalidate();
                    $request->session()->regenerateToken();
                }, $publish);

                return redirect(url('/asovec/restauracion/estado').'#'.$capability)->withHeaders($this->headers());
            });
        } catch (\Throwable $e) {
            return $this->failure($e);
        } finally {
            unset($key);
            foreach (['source_app_key', 'password'] as $field) {
                $request->request->remove($field);
            }
        }
    }
}
