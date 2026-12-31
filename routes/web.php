<?php

use App\Http\Controllers\AssociationSepaMandateController;
use App\Http\Controllers\ConsentSheetController;
use App\Http\Controllers\DatabaseBackupDownloadController;
use App\Http\Controllers\DatabaseRestoreStartController;
use App\Http\Controllers\DocumentTemplateGenerateController;
use App\Http\Controllers\ExternalSqlBackupController;
use App\Http\Controllers\FullBackupController;
use App\Http\Controllers\FullBackupImportController;
use App\Http\Controllers\HelpPdfController;
use App\Http\Controllers\InstallerController;
use App\Http\Controllers\LabelPrintController;
use App\Http\Controllers\LicenseActivationController;
use App\Http\Controllers\MemberImportDownloadController;
use App\Http\Controllers\MemberPhotoController;
use App\Http\Controllers\QuotaReceiptController;
use App\Http\Controllers\RegistrationReceiptController;
use App\Http\Controllers\TransactionReceiptController;
use App\Http\Controllers\UpdateStatusController;
use App\Http\Controllers\WhatsAppOpenController;
use App\Http\Middleware\AuthorizeDocumentAccess;
use App\Http\Middleware\RequireValidLicense;
use App\Http\Middleware\SyncDailyStatuses;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;

// Si la aplicación no está instalada, redirigimos todas las peticiones
// al instalador (excepto las rutas de instalador mismas).
$installed = (bool) config('app.installed');

if (! $installed) {
    Route::get('/install', [InstallerController::class, 'show'])->name('install.show');
    Route::post('/install', [InstallerController::class, 'store'])->name('install.store');

    Route::get('/', function () {
        return redirect()->route('install.show');
    })->name('home');

    // Fallback: cualquier otra ruta redirige al instalador mientras no esté instalada
    Route::fallback(fn () => redirect()->route('install.show'));

    return;
}

// Si ya está instalada la aplicación, bloquear cualquier intento de acceder
// al instalador devolviendo 404 para evitar re-ejecución o exposición.
Route::any('/install/{any?}', fn () => abort(404))->where('any', '.*');

Route::get('/', function () {
    return redirect()->route(
        Auth::check()
            ? 'filament.admin.pages.dashboard'
            : 'filament.admin.auth.login'
    );
})->name('home');

Route::view('asovec/licencia/bloqueada', 'filament.pages.license-blocked')
    ->middleware(['auth', 'verified'])->name('asovec.license.blocked');

Route::middleware(['auth', 'verified', RequireValidLicense::class])->group(function () {
    Route::view('dashboard', 'dashboard')->name('dashboard');
    Route::post('asovec/licencia/activar', LicenseActivationController::class)
        ->middleware('throttle:10,1')->name('asovec.license.activate');
    Route::post('asovec/restauracion/iniciar', DatabaseRestoreStartController::class)
        ->middleware('throttle:5,1')->name('asovec.restore.start');
    Route::get('asovec/copias/{name}', DatabaseBackupDownloadController::class)
        ->name('asovec.backups.download');
    Route::post('asovec/copias-completas/crear', [FullBackupController::class, 'create'])->withoutMiddleware(SyncDailyStatuses::class)->middleware('throttle:5,1')->name('asovec.full-backups.create');
    Route::get('asovec/copias-completas/{name}', [FullBackupController::class, 'download'])->withoutMiddleware(SyncDailyStatuses::class)->name('asovec.full-backups.download');
    Route::post('asovec/copias-protegidas/proteger', [FullBackupController::class, 'protect'])->withoutMiddleware(SyncDailyStatuses::class)->middleware('throttle:5,1')->name('asovec.protected-backups.protect');
    Route::get('asovec/copias-protegidas/{name}', [FullBackupController::class, 'downloadProtected'])->withoutMiddleware(SyncDailyStatuses::class)->name('asovec.protected-backups.download');
    Route::post('asovec/zip/verificar', [FullBackupImportController::class, 'preview'])->withoutMiddleware(SyncDailyStatuses::class)->middleware('throttle:5,1')->name('asovec.zip.preview');
    Route::post('asovec/zip/restaurar', [FullBackupImportController::class, 'start'])->withoutMiddleware(SyncDailyStatuses::class)->middleware('throttle:5,1')->name('asovec.zip.start');
    Route::post('asovec/sql/credencial', [ExternalSqlBackupController::class, 'credential'])->middleware('throttle:5,1')->name('asovec.sql.credential');
    Route::post('asovec/sql/verificar', [ExternalSqlBackupController::class, 'preview'])->withoutMiddleware(SyncDailyStatuses::class)->middleware('throttle:5,1')->name('asovec.sql.preview');
    Route::get('asovec/sql/resumen/{name}', [ExternalSqlBackupController::class, 'summary'])->where('name', 'asovec-sql-import-[a-f0-9]{32}')->withoutMiddleware(SyncDailyStatuses::class)->name('asovec.sql.summary');
    Route::post('asovec/sql/restaurar', [ExternalSqlBackupController::class, 'start'])->withoutMiddleware(SyncDailyStatuses::class)->middleware('throttle:5,1')->name('asovec.sql.start');
    Route::post('asovec/sql/cancelar', [ExternalSqlBackupController::class, 'discard'])->name('asovec.sql.discard');
    Route::get('socios/whatsapp/abrir', WhatsAppOpenController::class)
        ->withoutMiddleware(SyncDailyStatuses::class)->name('members.whatsapp.open');
    Route::get('socios/{member}/foto', [MemberPhotoController::class, 'show'])
        ->middleware(AuthorizeDocumentAccess::class.':members.view')->name('members.photo.show');
    Route::get('socios/{member}/foto/descargar', [MemberPhotoController::class, 'download'])
        ->middleware(AuthorizeDocumentAccess::class.':members.view')->name('members.photo.download');
    Route::get('socios/{member}/consentimiento', [ConsentSheetController::class, 'show'])
        ->middleware(AuthorizeDocumentAccess::class)
        ->name('members.consent.print');
    Route::get('asociacion/{association}/mandato-sepa', AssociationSepaMandateController::class)
        ->middleware(AuthorizeDocumentAccess::class.':administrator')
        ->name('associations.sepa.print');
    Route::get('socios/importacion/descargar-ejemplo', MemberImportDownloadController::class.'@download')
        ->name('members.import.download-example');
    Route::get('inscripciones/{registration}/recibo', [RegistrationReceiptController::class, 'show'])
        ->middleware(AuthorizeDocumentAccess::class.':registrations.view')
        ->name('registrations.receipt.show');
    Route::get('cuotas/{quota}/recibo', [QuotaReceiptController::class, 'show'])
        ->middleware(AuthorizeDocumentAccess::class.':quotas.view')
        ->name('quotas.receipt.show');
    Route::get('transacciones/{transaction}/recibo', [TransactionReceiptController::class, 'show'])
        ->middleware(AuthorizeDocumentAccess::class.':transactions.view')
        ->name('transactions.receipt.show');
    Route::get('etiquetas/imprimir', [LabelPrintController::class, 'generate'])
        ->middleware(AuthorizeDocumentAccess::class)
        ->name('labels.print.generate');
    // Endpoint seguro para que la interfaz consulte el estado/logs de una actualización
    Route::get('_update-status/{runId}', [UpdateStatusController::class, 'show'])
        ->name('update.status');
    Route::get('documentos/plantilla/generar', DocumentTemplateGenerateController::class)
        ->middleware(AuthorizeDocumentAccess::class)
        ->name('document.template.generate');
    Route::get('ayuda/manual.pdf', HelpPdfController::class)
        ->name('help.pdf');
});

require __DIR__.'/settings.php';
