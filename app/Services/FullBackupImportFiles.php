<?php

namespace App\Services;

/** Import only authenticated, referenced files. Never overwrite or remove destination assets. */
final class FullBackupImportFiles
{
    public static function assertInventory(array $entries, string $sql, array $refs): void
    {
        $expected = array_keys($refs);
        $expected[] = 'database/'.$sql;
        $expected[] = 'database/'.$sql.'.json';
        $actual = array_keys($entries);
        sort($expected, SORT_STRING);
        sort($actual, SORT_STRING);
        if ($expected !== $actual) {
            throw new BackupSafetyException('El inventario ZIP no coincide exactamente con las referencias del SQL.');
        }
    }

    /** Destination directory traversal anchored to an existing canonical storage/app. */
    public static function destination(string $base, string $disk, string $relative, bool $create = false): string
    {
        if (! FullBackupArchive::validAsset($disk, $relative) || is_link($base) || ! is_dir($base) || realpath($base) !== $base) {
            throw new BackupSafetyException('Ruta de almacenamiento de destino inválida.');
        }
        $folder = match ($disk) {
            'local' => 'private', 'public' => 'public', 'member_photos' => 'member-photos-private',
            default => throw new BackupSafetyException('Disco no admitido.'),
        };
        $parts = explode('/', $folder.'/'.$relative);
        $path = $base;
        foreach ($parts as $i => $part) {
            // Enforce exact case even on case-insensitive filesystems, and reject
            // names which would collide after transfer to another filesystem.
            if (is_dir($path)) {
                $names = scandir($path);
                if ($names === false) {
                    throw new BackupSafetyException('No se pudo examinar el destino.');
                }
                foreach ($names as $name) {
                    if ($name !== $part && strcasecmp($name, $part) === 0) {
                        throw new BackupSafetyException('Colisión de nombres por mayúsculas en destino.');
                    }
                }
            }
            $path .= '/'.$part;
            clearstatcache(true, $path);
            if (is_link($path)) {
                throw new BackupSafetyException('Enlace simbólico en el destino.');
            }
            if ($i === count($parts) - 1) {
                if (file_exists($path) && ! is_file($path)) {
                    throw new BackupSafetyException('Archivo de destino no regular.');
                }
                break;
            }
            if (file_exists($path) && ! is_dir($path)) {
                throw new BackupSafetyException('Directorio de destino inválido.');
            }
            if (! is_dir($path) && $create) {
                $mode = $disk === 'public' ? 0755 : 0700;
                if (! mkdir($path, $mode) || ! chmod($path, $mode)) {
                    throw new BackupSafetyException('No se pudo crear el directorio de destino.');
                }
            }
            if (is_dir($path) && realpath($path) !== $path) {
                throw new BackupSafetyException('Directorio de destino fuera de su ruta admitida.');
            }
        }

        return $path;
    }

    public static function matches(string $file, array $meta): bool
    {
        clearstatcache(true, $file);

        return ! is_link($file) && is_file($file) && filesize($file) === $meta['bytes']
            && hash_file('sha256', $file) === $meta['sha256'];
    }

    /** Return true if a new file is needed; reject even one byte of conflicting content. */
    public static function needsFile(string $destination, array $meta): bool
    {
        clearstatcache(true, $destination);
        if (is_link($destination)) {
            throw new BackupSafetyException('Enlace simbólico en el destino.');
        }
        if (! file_exists($destination)) {
            return true;
        }
        if (! self::matches($destination, $meta)) {
            throw new BackupSafetyException('Existe un archivo distinto en la misma ruta de destino. No se sobrescribirá.');
        }

        return false;
    }

    /** Copy and hash the exact authenticated number of bytes, in bounded chunks. */
    public static function copyVerified($input, string $output, array $meta, int $mode = 0600): void
    {
        $mask = umask(0077);
        try {
            $handle = @fopen($output, 'xb');
        } finally {
            umask($mask);
        }
        if (! is_resource($handle)) {
            throw new BackupSafetyException('No se pudo reservar el archivo privado de importación.');
        }
        $ok = false;
        try {
            if (! chmod($output, $mode)) {
                throw new BackupSafetyException('No se pudieron proteger los permisos del archivo.');
            }
            $hash = hash_init('sha256');
            $bytes = 0;
            while (! feof($input)) {
                $chunk = fread($input, 65536);
                if ($chunk === false || ($chunk === '' && ! feof($input))) {
                    throw new BackupSafetyException('Lectura incompleta.');
                }
                $bytes += strlen($chunk);
                if ($bytes > $meta['bytes'] || fwrite($handle, $chunk) !== strlen($chunk)) {
                    throw new BackupSafetyException('Tamaño inesperado o escritura incompleta.');
                }
                hash_update($hash, $chunk);
            }
            if ($bytes !== $meta['bytes'] || ! hash_equals($meta['sha256'], hash_final($hash)) || ! fflush($handle) || (function_exists('fsync') && ! fsync($handle))) {
                throw new BackupSafetyException('El archivo no coincide con el inventario autenticado.');
            }
            $ok = true;
        } finally {
            fclose($handle);
            if (! $ok) {
                @unlink($output);
            }
        }
    }

    /** Publish atomically without overwriting even if a concurrent file appears. */
    public static function publish(string $source, string $destination, array $meta, bool $public): bool
    {
        if (! self::needsFile($destination, $meta)) {
            return false;
        }
        if (! self::matches($source, $meta)) {
            throw new BackupSafetyException('Archivo preparado alterado.');
        }
        $input = fopen($source, 'rb');
        if (! is_resource($input)) {
            throw new BackupSafetyException('No se pudo leer el archivo preparado.');
        }
        $temporary = dirname($destination).'/.asovec-import-'.bin2hex(random_bytes(16)).'.partial';
        $created = false;
        try {
            self::copyVerified($input, $temporary, $meta, 0600);
            $created = true;
            if ($public && ! chmod($temporary, 0644)) {
                throw new BackupSafetyException('No se pudieron ajustar los permisos del archivo público.');
            }
            if (! @link($temporary, $destination)) {
                throw new BackupSafetyException('No se pudo publicar el archivo sin sobrescribir.');
            }
            if (! self::matches($destination, $meta)) {
                throw new BackupSafetyException('El archivo publicado no coincide con el original.');
            }

            return true;
        } finally {
            fclose($input);
            if ($created && is_file($temporary) && ! is_link($temporary)) {
                @unlink($temporary);
            }
        }
    }
}
