<?php

namespace App\Services;

use App\Support\MemberPhoto;
use ZipArchive;

/** Versioned, authenticated archive format. Never extracts or executes SQL. */
final class FullBackupArchive
{
    public const MAX_FILES = 10000;

    public const MAX_TOTAL = 1073741824;

    public const MAX_ENTRY = 134217728;

    public const MAX_MANIFEST = 4194304;

    public static function validName(string $name): bool
    {
        return preg_match('/\Aasovec-completa-[0-9]{8}-[0-9]{6}-[a-f0-9]{16}\.zip\z/D', $name) === 1;
    }

    public static function validAsset(string $disk, string $path): bool
    {
        if ($disk === 'member_photos') {
            return MemberPhoto::validPath($path);
        }
        // Current uploaders generate ASCII names. No arbitrary folders or executable files.
        $name = '[A-Za-z0-9][A-Za-z0-9_.-]{0,239}';

        return match ($disk) {
            'public' => preg_match('~\Aassociations/logos/'.$name.'\.(?:jpg|jpeg|png|webp|svg)\z~iD', $path) === 1,
            'local' => preg_match('~\Adocuments/(?:templates|generated)/'.$name.'\.docx\z~iD', $path) === 1,
            default => false,
        };
    }

    /** Build the inventory from the actual authenticated SQL rows, not directory scans. */
    public static function collectReference(array &$refs, string $table, array $row): void
    {
        if ($table === 'imports' && ($row['file_path'] ?? null) !== null && $row['file_path'] !== '') {
            throw new BackupSafetyException('Hay archivos de importaciones históricas; este formato inicial aún no los admite. No se creará una copia incompleta.');
        }
        if ($table === 'exports' && ($row['file_name'] ?? null) !== null && $row['file_name'] !== '') {
            throw new BackupSafetyException('Hay archivos de exportaciones históricas; este formato inicial aún no los admite. No se creará una copia incompleta.');
        }
        $spec = match ($table) {
            'members' => ['member_photos', 'photo_path'],
            'associations' => ['public', 'logo_path'],
            'document_templates' => ['local', 'file_path'],
            'document_generations' => ['local', 'output_path'],
            default => null,
        };
        if ($spec === null) {
            return;
        }
        [$disk, $field] = $spec;
        $path = $row[$field] ?? null;
        if ($path === null || $path === '') {
            if ($table === 'document_templates') {
                throw new BackupSafetyException('Una plantilla no tiene archivo asociado.');
            }

            return;
        }
        if (! is_string($path) || ! self::validAsset($disk, $path)
            || ($table === 'document_templates' && ! str_starts_with($path, 'documents/templates/'))
            || ($table === 'document_generations' && ! str_starts_with($path, 'documents/generated/'))) {
            throw new BackupSafetyException('Una referencia de archivo no pertenece al almacenamiento admitido.');
        }
        $refs['files/'.$disk.'/'.$path] = [$disk, $path];
        if (count($refs) > self::MAX_FILES - 3) {
            throw new BackupSafetyException('Demasiados archivos para esta versión de la copia ZIP.');
        }
    }

    public static function sourceFile(string $root, string $relative): string
    {
        $base = realpath($root);
        if ($base === false || ! is_dir($base) || is_link($root)) {
            throw new BackupSafetyException('Directorio de almacenamiento inexistente o inválido.');
        }
        $candidate = $base;
        foreach (explode('/', $relative) as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..' || str_contains($segment, '\\')) {
                throw new BackupSafetyException('Ruta de archivo inválida.');
            }
            $candidate .= '/'.$segment;
            if (is_link($candidate)) {
                throw new BackupSafetyException('No se admiten enlaces simbólicos en los archivos de la copia.');
            }
        }
        if (! is_file($candidate) || ! is_readable($candidate) || realpath($candidate) !== $candidate) {
            throw new BackupSafetyException('Falta un archivo referenciado o no se puede leer.');
        }

        return $candidate;
    }

    public static function entryName(string $name, string $sql): bool
    {
        if (! DatabaseBackup::validName($sql)) {
            return false;
        }
        if ($name === 'database/'.$sql || $name === 'database/'.$sql.'.json') {
            return true;
        }
        $parts = explode('/', $name, 3);

        return count($parts) === 3 && $parts[0] === 'files' && self::validAsset($parts[1], $parts[2]);
    }

    private static function signature(array $data, #[\SensitiveParameter] string $key): string
    {
        if ($key === '') {
            throw new BackupSafetyException('Falta la clave de firma.');
        }

        return hash_hmac('sha256', 'asovec-full-backup-v1:'.json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES), $key);
    }

    public static function seal(array $data, #[\SensitiveParameter] string $key): string
    {
        self::validate($data);

        return json_encode([...$data, 'hmac' => self::signature($data, $key)], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
    }

    public static function authenticate(string $json, #[\SensitiveParameter] string $key): array
    {
        if (strlen($json) > self::MAX_MANIFEST) {
            throw new BackupSafetyException('Manifiesto demasiado grande.');
        }
        $data = json_decode($json, true, 16, JSON_THROW_ON_ERROR);
        if (! is_array($data)) {
            throw new BackupSafetyException('Manifiesto ZIP inválido.');
        }
        $hmac = $data['hmac'] ?? null;
        unset($data['hmac']);
        if (! is_string($hmac) || ! hash_equals(self::signature($data, $key), $hmac)) {
            throw new BackupSafetyException('Firma ZIP incorrecta.');
        }
        self::validate($data);

        return $data;
    }

    private static function validate(array $data): void
    {
        if (array_keys($data) !== ['format', 'app_version', 'created_at', 'sql_name', 'entries']
            || $data['format'] !== 'asovec-full-v1' || ! is_string($data['app_version'])
            || ! preg_match('/\A\d{1,9}\.\d{1,9}\.\d{1,9}\z/D', $data['app_version'])
            || ! is_string($data['created_at']) || ! preg_match('/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\+00:00\z/D', $data['created_at'])
            || ! is_string($data['sql_name']) || ! DatabaseBackup::validName($data['sql_name'])
            || ! is_array($data['entries']) || count($data['entries']) > self::MAX_FILES - 1) {
            throw new BackupSafetyException('Formato de manifiesto ZIP no admitido.');
        }
        $total = 0;
        $seen = [];
        foreach ($data['entries'] as $name => $meta) {
            if (! is_string($name) || ! self::entryName($name, $data['sql_name']) || isset($seen[strtolower($name)])
                || ! is_array($meta) || array_keys($meta) !== ['bytes', 'sha256'] || ! is_int($meta['bytes'])
                || $meta['bytes'] <= 0 || $meta['bytes'] > self::MAX_ENTRY || ! is_string($meta['sha256'])
                || ! preg_match('/\A[a-f0-9]{64}\z/D', $meta['sha256'])) {
                throw new BackupSafetyException('Inventario ZIP inválido.');
            }
            $seen[strtolower($name)] = true;
            $total += $meta['bytes'];
            if ($total > self::MAX_TOTAL) {
                throw new BackupSafetyException('Copia ZIP demasiado grande.');
            }
        }
        if (! isset($data['entries']['database/'.$data['sql_name']], $data['entries']['database/'.$data['sql_name'].'.json'])
            || $data['entries']['database/'.$data['sql_name'].'.json']['bytes'] > 16384) {
            throw new BackupSafetyException('Faltan el SQL o su manifiesto.');
        }
    }

    /** Verify every byte without extraction; also reject duplicate, extra and non-regular entries. */
    public static function verify(string $path, #[\SensitiveParameter] string $key, int $maxTotal = self::MAX_TOTAL, int $maxFiles = self::MAX_FILES): array
    {
        if (! class_exists(ZipArchive::class)) {
            throw new BackupSafetyException('La extensión PHP zip no está disponible.');
        }
        if (is_link($path) || ! is_file($path) || filesize($path) > self::MAX_TOTAL + self::MAX_MANIFEST + 16777216) {
            throw new BackupSafetyException('Archivo ZIP inexistente o demasiado grande.');
        }
        $zip = new ZipArchive;
        if ($zip->open($path, ZipArchive::RDONLY | ZipArchive::CHECKCONS) !== true) {
            throw new BackupSafetyException('No se puede abrir el ZIP.');
        }
        try {
            if ($zip->numFiles < 3 || $zip->numFiles > min(self::MAX_FILES, $maxFiles)) {
                throw new BackupSafetyException('Número de entradas ZIP inválido.');
            }
            $names = [];
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $stat = $zip->statIndex($i, ZipArchive::FL_UNCHANGED);
                $name = $stat['name'] ?? '';
                $opsys = $attributes = 0;
                if (! $stat || $name === '' || isset($names[strtolower($name)])
                    || ! $zip->getExternalAttributesIndex($i, $opsys, $attributes)
                    || ($opsys === ZipArchive::OPSYS_UNIX && ! in_array(($attributes >> 16) & 0170000, [0, 0100000], true))
                    || ($opsys !== ZipArchive::OPSYS_UNIX && ($attributes & 0x10))
                    || ($stat['encryption_method'] ?? 0) !== 0) {
                    throw new BackupSafetyException('Entrada ZIP duplicada, cifrada o no regular.');
                }
                $names[strtolower($name)] = [$i, $stat];
            }
            $manifest = $names['manifest.json'] ?? null;
            if (! $manifest || $manifest[1]['name'] !== 'manifest.json' || $manifest[1]['size'] > self::MAX_MANIFEST) {
                throw new BackupSafetyException('Falta el manifiesto ZIP o supera el límite.');
            }
            $json = $zip->getFromIndex($manifest[0], self::MAX_MANIFEST + 1);
            if (! is_string($json) || strlen($json) !== $manifest[1]['size']) {
                throw new BackupSafetyException('Manifiesto ZIP ilegible.');
            }
            $data = self::authenticate($json, $key);
            if (array_sum(array_column($data['entries'], 'bytes')) > min(self::MAX_TOTAL, $maxTotal)) {
                throw new BackupSafetyException('La copia supera el límite de descompresión de esta operación.');
            }
            if (count($data['entries']) + 1 !== count($names)) {
                throw new BackupSafetyException('Hay entradas ZIP adicionales o ausentes.');
            }
            foreach ($data['entries'] as $name => $meta) {
                $entry = $names[strtolower($name)] ?? null;
                if (! $entry || $entry[1]['name'] !== $name || $entry[1]['size'] !== $meta['bytes']) {
                    throw new BackupSafetyException('El inventario ZIP no coincide.');
                }
                $stream = $zip->getStreamIndex($entry[0]);
                if (! is_resource($stream)) {
                    throw new BackupSafetyException('No se puede leer una entrada ZIP.');
                }
                try {
                    $hash = hash_init('sha256');
                    $bytes = 0;
                    while (! feof($stream)) {
                        $chunk = fread($stream, 65536);
                        if ($chunk === false || ($chunk === '' && ! feof($stream))) {
                            throw new BackupSafetyException('Lectura ZIP incompleta.');
                        }
                        $bytes += strlen($chunk);
                        if ($bytes > $meta['bytes']) {
                            throw new BackupSafetyException('Entrada descomprimida superior al límite firmado.');
                        }
                        hash_update($hash, $chunk);
                    }
                    if ($bytes !== $meta['bytes'] || ! hash_equals($meta['sha256'], hash_final($hash))) {
                        throw new BackupSafetyException('SHA-256 de una entrada ZIP incorrecto.');
                    }
                } finally {
                    fclose($stream);
                }
            }
            $sqlEntry = 'database/'.$data['sql_name'];
            $sidecar = $zip->getFromIndex($names[strtolower($sqlEntry.'.json')][0], 16385);
            $native = is_string($sidecar) ? json_decode($sidecar, true, 16, JSON_THROW_ON_ERROR) : null;
            if (! is_array($native)) {
                throw new BackupSafetyException('Manifiesto SQL ilegible.');
            }
            $nativeSignature = $native['hmac'] ?? null;
            unset($native['hmac']);
            if (! is_string($nativeSignature) || ! hash_equals(DatabaseBackupManifest::sign($native, $key), $nativeSignature)
                || ($native['format_version'] ?? null) !== 1 || ($native['name'] ?? null) !== $data['sql_name']
                || ($native['app_version'] ?? null) !== $data['app_version']
                || ($native['bytes'] ?? null) !== $data['entries'][$sqlEntry]['bytes']
                || ($native['sha256'] ?? null) !== $data['entries'][$sqlEntry]['sha256']
                || ($native['external_sql']['format'] ?? null) !== 1) {
                throw new BackupSafetyException('El manifiesto SQL interno no coincide con la copia ZIP.');
            }

            return $data;
        } finally {
            $zip->close();
        }
    }
}
