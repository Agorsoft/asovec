<?php

namespace App\Services;

/** Resolve native database backup clients without relying on the web server PATH. */
final class DatabaseBackupBinary
{
    public static function resolve(string $driver, string $path, array $overrides = [], ?callable $accept = null): string
    {
        $names = match ($driver) {
            'mysql' => ['mysqldump', 'mariadb-dump'],
            'mariadb' => ['mariadb-dump', 'mysqldump'],
            'pgsql' => ['pg_dump'],
            default => throw new BackupSafetyException('No hay copia automática segura para '.$driver.'.'),
        };
        $override = $overrides[$driver === 'pgsql' ? 'pgsql' : 'mysql'] ?? null;
        if ($override !== null && $override !== '') {
            if (is_string($override) && str_starts_with($override, '/') && is_file($override) && is_executable($override)) {
                if ($accept !== null && ! $accept($override)) {
                    throw new BackupSafetyException('El ejecutable de respaldo configurado no corresponde al motor SQL.');
                }

                return $override;
            }
            throw new BackupSafetyException('La ruta configurada de respaldo no es un ejecutable absoluto válido. Revise UPDATE_MYSQLDUMP_BINARY o UPDATE_PG_DUMP_BINARY.');
        }
        $patterns = $driver === 'pgsql'
            ? ['/Users/Shared/DBngin/postgresql/*/bin', '/opt/homebrew/opt/postgresql*/bin', '/usr/local/opt/postgresql*/bin', '/usr/lib/postgresql/*/bin']
            : ['/Users/Shared/DBngin/mysql/*/bin', '/Users/Shared/DBngin/mariadb/*/bin', '/opt/homebrew/opt/mysql*/bin', '/opt/homebrew/opt/mariadb*/bin', '/usr/local/opt/mysql*/bin', '/usr/local/opt/mariadb*/bin', '/usr/local/mysql/bin', '/Applications/MAMP/Library/bin', '/Applications/MAMP/Library/bin/mysql*/bin'];
        $dirs = array_filter(explode(PATH_SEPARATOR, $path), fn ($dir) => str_starts_with($dir, '/'));
        foreach ($patterns as $pattern) {
            $matches = glob($pattern, GLOB_ONLYDIR) ?: [];
            usort($matches, fn ($a, $b) => strnatcmp($b, $a));
            array_push($dirs, ...$matches);
        }
        foreach (array_unique($dirs) as $dir) {
            foreach ($names as $name) {
                $candidate = rtrim($dir, '/').'/'.$name;
                if (is_file($candidate) && is_executable($candidate) && ($accept === null || $accept($candidate))) {
                    return $candidate;
                }
            }
        }
        throw new BackupSafetyException('No está disponible: '.implode(' / ', $names).'. Configure UPDATE_MYSQLDUMP_BINARY o UPDATE_PG_DUMP_BINARY. No se modificará la aplicación sin respaldo.');
    }

    /** The filename may be a symlink; determine the vendor from the version output. */
    public static function family(string $output): ?string
    {
        if (stripos($output, 'mariadb') !== false) {
            return 'mariadb';
        }
        if (preg_match('/\bMySQL\b/i', $output)) {
            return 'mysql';
        }

        return null;
    }

    /** Prefer the matching client next to the dump executable (DBngin/Hostinger). */
    public static function resolveClient(string $driver, string $path, mixed $override, string $dump, ?callable $accept = null): string
    {
        if ($override !== null && $override !== '') {
            if (is_string($override) && str_starts_with($override, '/') && is_file($override) && is_executable($override)) {
                if ($accept !== null && ! $accept($override)) {
                    throw new BackupSafetyException('El cliente SQL configurado no corresponde al motor SQL.');
                }

                return $override;
            }
            throw new BackupSafetyException('Revise BACKUP_MYSQL_BINARY: debe ser un ejecutable absoluto.');
        }
        $names = $driver === 'mariadb' || basename($dump) === 'mariadb-dump' ? ['mariadb', 'mysql'] : ['mysql', 'mariadb'];
        $dirs = [dirname($dump), ...array_filter(explode(PATH_SEPARATOR, $path), fn ($dir) => str_starts_with($dir, '/'))];
        foreach (array_unique($dirs) as $dir) {
            foreach ($names as $name) {
                $candidate = rtrim($dir, '/').'/'.$name;
                if (is_file($candidate) && is_executable($candidate) && ($accept === null || $accept($candidate))) {
                    return $candidate;
                }
            }
        }
        throw new BackupSafetyException('No se encuentra mysql/mariadb. Configure BACKUP_MYSQL_BINARY.');
    }
}
