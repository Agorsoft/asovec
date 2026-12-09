<?php

namespace App\Filament\Pages;

use App\Services\BackupSafetyException;
use App\Services\DatabaseBackup;
use App\Services\DatabaseRestore;
use App\Services\WebDatabaseRestore;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use UnitEnum;

class DatabaseBackupsPage extends Page
{
    protected static ?string $navigationLabel = 'Copias de seguridad';

    protected static ?string $title = 'Copias de seguridad de la base de datos';

    protected static string|UnitEnum|null $navigationGroup = 'Configuración';

    protected static ?int $navigationSort = 90;

    protected string $view = 'filament.pages.database-backups';

    public static function canAccess(): bool
    {
        return Auth::user()?->is_admin ?? false;
    }

    public function backups(): ?array
    {
        abort_unless(static::canAccess(), 403);
        try {
            return app(DatabaseBackup::class)->listing();
        } catch (\Throwable) {
            return null;
        }
    }

    public function restoreHistory(): array
    {
        abort_unless(static::canAccess(), 403);
        try {
            return WebDatabaseRestore::history();
        } catch (\Throwable) {
            return [];
        }
    }

    public function restoreDatabaseName(): string
    {
        abort_unless(static::canAccess(), 403);

        return DB::connection()->getDatabaseName();
    }

    public function createBackup(): void
    {
        abort_unless(static::canAccess(), 403);
        try {
            app(DatabaseBackup::class)->create();
            Notification::make()->title('Copia de base de datos creada')->success()->send();
        } catch (\Throwable) {
            // Do not expose native process errors (they may contain connection details).
            Notification::make()->title('No se pudo completar la copia')->body('Compruebe el ejecutable, la conexión, los permisos y el espacio disponible. Para bases grandes utilice php artisan asovec:backup.')->danger()->send();
        }
    }

    public function verifyBackup(string $name): void
    {
        abort_unless(static::canAccess(), 403);
        try {
            app(DatabaseRestore::class)->check($name);
            Notification::make()->title('Copia compatible y autenticada')->body('No se han modificado los datos. Esta comprobación no sustituye una prueba real de restauración.')->success()->send();
        } catch (BackupSafetyException $e) {
            Notification::make()->title('No se puede restaurar esta copia')->body($e->getMessage())->danger()->send();
        } catch (\Throwable) {
            Notification::make()->title('No se pudo verificar la copia')->body('Compruebe el cliente SQL, la conexión y los permisos.')->danger()->send();
        }
    }

    public function deleteBackup(string $name): void
    {
        abort_unless(static::canAccess(), 403);
        try {
            if (! app(DatabaseBackup::class)->delete($name)) {
                throw new \RuntimeException;
            }
            Notification::make()->title('Copia eliminada')->success()->send();
        } catch (\Throwable) {
            Notification::make()->title('No se pudo eliminar la copia')->danger()->send();
        }
    }
}
