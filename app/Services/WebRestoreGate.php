<?php

namespace App\Services;

/** A local, database-independent fence for web requests and known scheduled writers. */
final class WebRestoreGate
{
    public const DIRECT_LOCK_ATTRIBUTE = 'asovec.direct_sql_restore_lock';

    /** The resource is assigned only by the first global middleware after acquiring LOCK_EX. */
    public static function directRequestLocked(): bool
    {
        $request = request();

        return $request->isMethod('POST') && $request->is('asovec/sql/restaurar', 'asovec/zip/restaurar')
            && is_resource($request->attributes->get(self::DIRECT_LOCK_ATTRIBUTE));
    }

    public static function directFullRequestLocked(): bool
    {
        return self::directRequestLocked() && request()->is('asovec/zip/restaurar');
    }

    public static function assertDirectRequest(): void
    {
        if (! self::directRequestLocked()) {
            throw new BackupSafetyException('No se ha adquirido el bloqueo exclusivo de importación web.');
        }
    }

    public static function directory(): string
    {
        return (new DatabaseBackup)->directory();
    }

    public static function activePath(): string
    {
        return storage_path('app/private/asovec-backups/.web-restore-active.json');
    }

    public static function active(): bool
    {
        clearstatcache(true, self::activePath());

        return file_exists(self::activePath()) || is_link(self::activePath());
    }

    public static function lock(string $name, int $mode)
    {
        if (! in_array($name, ['http', 'launch'], true)) {
            throw new BackupSafetyException('Bloqueo no admitido.');
        }
        $path = self::directory().'/.web-restore-'.$name.'.lock';
        if (is_link($path)) {
            throw new BackupSafetyException('Bloqueo inválido.');
        }
        // Close-on-exec: the detached worker must not inherit the launching request's lock.
        $handle = @fopen($path, 'ce');
        if (! is_resource($handle)) {
            throw new BackupSafetyException('No se pudo abrir el bloqueo de restauración.');
        }
        if (! @chmod($path, 0600) || ! flock($handle, $mode | LOCK_NB)) {
            fclose($handle);

            return null;
        }

        return $handle;
    }

    public static function unlock($handle): void
    {
        if (is_resource($handle)) {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    /** Scheduled writers use the same fence as requests. External writers must be stopped separately. */
    public static function writer(callable $callback): mixed
    {
        $handle = self::lock('http', LOCK_SH);
        if (! $handle) {
            throw new BackupSafetyException('Restauración en curso.');
        }
        try {
            if (self::active() || app()->isDownForMaintenance()) {
                throw new BackupSafetyException('Restauración o mantenimiento en curso.');
            }

            return $callback();
        } finally {
            self::unlock($handle);
        }
    }
}
