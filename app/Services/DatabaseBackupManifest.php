<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/** Authenticates locally generated dumps. Never executes contents of the sidecar. */
final class DatabaseBackupManifest
{
    public static function schema(DatabaseNativeConnection $target, bool $includeEquivalentHashes = false): array
    {
        $db = DB::connection();
        $name = $target->config['database'];
        $tables = $db->select('SELECT TABLE_NAME AS name, TABLE_TYPE AS type, ENGINE AS engine FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? ORDER BY TABLE_NAME', [$name]);
        $definitions = [];
        $supported = true;
        foreach ($tables as $table) {
            if ($table->type !== 'BASE TABLE') {
                $supported = false;

                continue;
            }
            if (strcasecmp((string) $table->engine, 'InnoDB') !== 0) {
                throw new BackupSafetyException('Hay tablas no InnoDB. Se requiere una copia con la aplicación detenida.');
            }
            $quoted = '`'.str_replace('`', '``', $table->name).'`';
            $row = (array) $db->selectOne('SHOW CREATE TABLE '.$quoted);
            $definition = $row['Create Table'] ?? null;
            if (! is_string($definition)) {
                throw new BackupSafetyException('No se pudo identificar la estructura de las tablas.');
            }
            // AUTO_INCREMENT is data state, not schema. Restrict removal to table options.
            $end = strrpos($definition, ') ENGINE=');
            if ($end !== false) {
                $definition = substr($definition, 0, $end).preg_replace('/ AUTO_INCREMENT=\d+(?=\s|$)/', '', substr($definition, $end));
            }
            $definitions[$table->name] = $definition;
        }
        foreach (['TRIGGERS' => 'TRIGGER_SCHEMA', 'ROUTINES' => 'ROUTINE_SCHEMA', 'EVENTS' => 'EVENT_SCHEMA'] as $table => $column) {
            if ((int) $db->selectOne("SELECT COUNT(*) AS n FROM information_schema.$table WHERE $column = ?", [$name])->n !== 0) {
                $supported = false;
            }
        }
        if (! isset($definitions['migrations'])) {
            $supported = false;
        }
        $migrations = isset($definitions['migrations']) ? $db->table('migrations')->orderBy('id')->get()->all() : [];
        $result = [
            'supported' => $supported,
            'schema_sha256' => hash('sha256', json_encode($definitions, JSON_THROW_ON_ERROR)),
            'migrations_sha256' => hash('sha256', json_encode($migrations, JSON_THROW_ON_ERROR)),
        ];
        if ($includeEquivalentHashes) {
            $result['equivalent_schema_sha256'] = self::equivalentSchemaHashes($definitions);
        }

        return $result;
    }

    /** Keep legacy hashes unchanged. Only reproduce the two equivalent SHOW CREATE
     * representations of an explicitly collated utf8mb4 text column. Never change
     * types, collations, defaults, indexes, constraints or the signed manifest. */
    public static function equivalentSchemaHashes(array $definitions): array
    {
        $implicit = $explicit = [];
        // Skip quoted strings, identifiers and comments; match only column declarations.
        $pattern = <<<'REGEX'
~'(?:''|[^'])*'(*SKIP)(*F)|"(?:""|[^"])*"(*SKIP)(*F)|`(?:``|[^`])*`(*SKIP)(*F)|/\*.*?\*/(*SKIP)(*F)|--[ \t][^\r\n]*(*SKIP)(*F)|\#[^\r\n]*(*SKIP)(*F)|^(  `(?:``|[^`\r\n])+` (?:varchar\(\d+\)|char\(\d+\)|tinytext|text|mediumtext|longtext)) (?:CHARACTER SET utf8mb4 )?COLLATE utf8mb4_unicode_ci(?=[ ,\r\n]|$)~ms
REGEX;
        foreach ($definitions as $name => $definition) {
            // Avoid ambiguous escaping under different SQL modes. Exact hashes still work.
            if (str_contains($definition, '\\') || ! preg_match('/DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci(?=\s|$)/', $definition)) {
                $implicit[$name] = $explicit[$name] = $definition;

                continue;
            }
            $implicit[$name] = preg_replace_callback($pattern, static fn ($m) => $m[1].' COLLATE utf8mb4_unicode_ci', $definition) ?? $definition;
            $explicit[$name] = preg_replace_callback($pattern, static fn ($m) => $m[1].' CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci', $definition) ?? $definition;
        }

        return array_values(array_unique(array_map(static fn ($v) => hash('sha256', json_encode($v, JSON_THROW_ON_ERROR)), [$implicit, $explicit])));
    }

    public static function seal(string $path, string $name, DatabaseNativeConnection $target, array $schema, string $purpose = 'manual'): void
    {
        if (! in_array($purpose, ['manual', 'preventive'], true)) {
            throw new BackupSafetyException('Finalidad de copia inválida.');
        }
        clearstatcache(true, $path);
        $data = [
            'format_version' => 1,
            'app_version' => AppVersion::installed(),
            'created_at' => gmdate(DATE_ATOM),
            'purpose' => $purpose,
            'name' => $name,
            'driver' => $target->driver,
            'target_sha256' => $target->fingerprint,
            'bytes' => filesize($path),
            'sha256' => hash_file('sha256', $path),
            ...$schema,
        ];
        if (! is_int($data['bytes']) || $data['bytes'] <= 0 || ! is_string($data['sha256']) || ! is_string($data['app_version'])) {
            throw new BackupSafetyException('No se pudo identificar íntegramente la copia.');
        }
        // Optional external compatibility metadata. Local recovery must remain available
        // even for an installation that does not qualify for external import.
        if (class_exists(PortableBackupSchema::class)) {
            try {
                $logical = PortableBackupSchema::inspect($target);
                if ($logical['native_sha256'] === $schema['schema_sha256']) {
                    $data['external_sql'] = [
                        'format' => 1, 'engine' => $logical['engine'], 'version' => $logical['version'],
                        'logical_sha256' => $logical['logical_sha256'], 'migrations_sha256' => $logical['migrations_sha256'],
                        'cipher' => config('app.cipher'),
                    ];
                }
            } catch (\Throwable) { /* No external eligibility; native copy remains valid. */
            }
        }
        $data['hmac'] = self::sign($data, self::key());
        self::write($path.'.json', $data);
    }

    public static function key(): string
    {
        $key = config('app.key');
        if (! is_string($key) || $key === '') {
            throw new BackupSafetyException('No se puede firmar la copia: APP_KEY no está configurada.');
        }

        return $key;
    }

    public static function sign(array $data, #[\SensitiveParameter] string $key): string
    {
        return hash_hmac('sha256', 'asovec-backup-v1:'.json_encode($data, JSON_THROW_ON_ERROR), $key);
    }

    public static function read(string $path): array
    {
        $data = self::readSigned($path.'.json', self::key());
        if (($data['name'] ?? null) !== basename($path)) {
            throw new BackupSafetyException('Nombre de copia inválido.');
        }

        return $data;
    }

    /** The source key is supplied privately; never replace the local APP_KEY. */
    public static function readSigned(string $sidecar, #[\SensitiveParameter] string $key): array
    {
        if (is_link($sidecar) || ! is_file($sidecar) || filesize($sidecar) > 16384) {
            throw new BackupSafetyException('Copia antigua o sin manifiesto verificable. No se puede restaurar automáticamente.');
        }
        $data = json_decode(file_get_contents($sidecar), true, 16, JSON_THROW_ON_ERROR);
        if (! is_array($data)) {
            throw new BackupSafetyException('Manifiesto inválido.');
        }
        $signature = $data['hmac'] ?? null;
        unset($data['hmac']);
        if ($key === '' || ! is_string($signature) || ! hash_equals(self::sign($data, $key), $signature) || ($data['format_version'] ?? null) !== 1 || ! is_string($data['name'] ?? null) || ! DatabaseBackup::validName($data['name'])) {
            throw new BackupSafetyException('Firma del manifiesto inválida. Compruebe la clave de origen y los archivos.');
        }

        return $data;
    }

    /** Keep an open file handle from verification to import. */
    public static function verifiedInput(string $path, array $data)
    {
        if (is_link($path)) {
            throw new BackupSafetyException('Ruta de copia inválida.');
        }
        $file = @fopen($path, 'rb');
        if (! is_resource($file)) {
            throw new BackupSafetyException('No se pudo abrir la copia.');
        }
        try {
            $hash = hash_init('sha256');
            $bytes = hash_update_stream($hash, $file);
            if ($bytes <= 0 || $bytes !== ($data['bytes'] ?? null) || ! is_string($data['sha256'] ?? null) || ! hash_equals($data['sha256'], hash_final($hash)) || ! rewind($file)) {
                throw new BackupSafetyException('La copia no coincide con su SHA-256 o tamaño.');
            }

            return $file;
        } catch (\Throwable $e) {
            fclose($file);
            throw $e;
        }
    }

    public static function write(string $path, array $data): void
    {
        $temporary = $path.'.'.bin2hex(random_bytes(8)).'.partial';
        $file = @fopen($temporary, 'xb');
        if (! is_resource($file)) {
            throw new BackupSafetyException('No se pudo abrir el registro privado.');
        }
        try {
            $json = json_encode($data, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT);
            if (! chmod($temporary, 0600) || fwrite($file, $json) !== strlen($json) || ! fflush($file) || (function_exists('fsync') && ! fsync($file))) {
                throw new BackupSafetyException('No se pudo guardar el registro privado.');
            }
            fclose($file);
            $file = null;
            if (! rename($temporary, $path)) {
                throw new BackupSafetyException('No se pudo publicar el registro privado.');
            }
        } finally {
            if (is_resource($file)) {
                fclose($file);
            }
            if (is_file($temporary)) {
                @unlink($temporary);
            }
        }
    }
}
