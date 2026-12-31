<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/** External input is authenticated SQL; only literal row values enter the existing schema. */
final class ExternalSqlBackup
{
    private const SMTP = ['mail_mailer', 'mail_host', 'mail_port', 'mail_encryption', 'mail_username', 'mail_password', 'mail_from_address', 'mail_from_name'];

    private const TWO_FACTOR = ['two_factor_secret', 'two_factor_recovery_codes', 'two_factor_confirmed_at'];

    private const TTL = 1800;

    private const MAX_ROW = 16777216;

    private const MAX_STAGE = 268435456;

    // Conservative initial web envelope; these limits do not guarantee a host timeout budget.
    public const MAX_WEB_STAGE = 33554432;

    public const MAX_WEB_ROWS = 50000;

    public function assertWebSize(array $stage): void
    {
        $bytes = array_sum(array_column($stage['files'], 'bytes'));
        if ($bytes > self::MAX_WEB_STAGE || array_sum($stage['counts']) > self::MAX_WEB_ROWS) {
            throw new BackupSafetyException('La copia supera el límite inicial de importación web (32 MiB de datos preparados o 50.000 registros). Utilice la alternativa de terminal.');
        }
    }

    public function __construct(private DatabaseBackup $backups) {}

    public static function validStageName(string $name): bool
    {
        return preg_match('/\Aasovec-sql-import-[a-f0-9]{32}\z/', $name) === 1;
    }

    private function root(): string
    {
        $path = $this->backups->directory().'/external-sql';
        if (is_link($path) || (! is_dir($path) && ! @mkdir($path, 0700, true) && ! is_dir($path)) || ! chmod($path, 0700)) {
            throw new BackupSafetyException('No se pudo proteger el directorio de importación SQL.');
        }

        return $path;
    }

    private function path(string $name): string
    {
        if (! self::validStageName($name)) {
            throw new BackupSafetyException('Identificador de importación inválido.');
        }
        $path = $this->root().'/'.$name;
        if (is_link($path)) {
            throw new BackupSafetyException('Ruta de importación inválida.');
        }

        return $path;
    }

    private function remove(string $name): void
    {
        $path = $this->path($name);
        foreach ([...PortableBackupSchema::TABLES, 'manifest'] as $file) {
            $item = $path.'/'.$file.($file === 'manifest' ? '.json' : '.jsonl');
            if ((is_file($item) || is_link($item)) && ! @unlink($item)) {
                throw new BackupSafetyException('No se pudo retirar la vista previa privada.');
            }
        }
        if (is_dir($path) && ! @rmdir($path)) {
            throw new BackupSafetyException('No se pudo retirar el directorio de vista previa.');
        }
    }

    private function purge(): void
    {
        foreach (glob($this->root().'/asovec-sql-import-*') ?: [] as $path) {
            if (! self::validStageName(basename($path)) || is_link($path) || ! is_dir($path)) {
                continue;
            }
            if (filemtime($path) < time() - self::TTL - 300) {
                try {
                    $this->remove(basename($path));
                } catch (\Throwable) {
                }
            }
        }
    }

    /** Known forward upgrades without changes to the logical schema. */
    public static function compatibleVersion(?string $backup, ?string $installed): bool
    {
        return $backup !== null && ($backup === $installed
            || ($backup === '1.6.1' && $installed === '1.6.2')
            || ($backup === '1.7.0' && $installed === '1.8.0'));
    }

    private function compatible(array $data, array $schema): array
    {
        $external = $data['external_sql'] ?? null;
        $sourceVersion = $data['app_version'] ?? null;
        $installedVersion = AppVersion::installed();
        $compatibleVersion = is_string($sourceVersion) && self::compatibleVersion($sourceVersion, $installedVersion);
        if (($data['supported'] ?? false) !== true || ! $compatibleVersion || ! is_array($external) || ($external['format'] ?? null) !== 1) {
            throw new BackupSafetyException('Se requiere una copia SQL de una versión compatible de AsoVec y su manifiesto de compatibilidad externa. Las copias anteriores conservan su restauración local.');
        }
        if (! in_array($external['engine'] ?? null, ['MySQL', 'MariaDB'], true) || ! is_string($external['version'] ?? null) || strlen($external['version']) > 128 || ($external['logical_sha256'] ?? null) !== $schema['logical_sha256'] || ! PortableBackupSchema::compatibleMigrationsHash($external['migrations_sha256'] ?? null, $schema['migrations_sha256'])) {
            throw new BackupSafetyException('Las estructuras lógicas o las migraciones de origen y destino no coinciden.');
        }
        if ($external['engine'] === $schema['engine'] && ! in_array($data['schema_sha256'] ?? null, [$schema['native_sha256'], ...($schema['native_equivalent_sha256'] ?? [])], true)) {
            throw new BackupSafetyException('La estructura SQL del mismo motor no coincide exactamente.');
        }

        return $external;
    }

    private function assertDestinationSmtp(): void
    {
        $db = DB::connection();
        if ($db->table('associations')->count() > 1) {
            throw new BackupSafetyException('Hay más de una asociación en destino.');
        }
        $smtp = $db->table('associations')->value('mail_password');
        if ($smtp !== null) {
            try {
                Crypt::decryptString($smtp);
            } catch (\Throwable) {
                throw new BackupSafetyException('La contraseña SMTP actual del destino no se puede descifrar. Restablézcala antes de importar.');
            }
        }
    }

    /** The original APP_KEY is used only in this request, not stored in any staged file. */
    public function stage(string $sql, string $manifest, #[\SensitiveParameter] string $sourceKey, string $owner): array
    {
        if ($sourceKey === '' || strlen($sourceKey) > 256) {
            throw new BackupSafetyException('Indique la clave APP_KEY de origen.');
        }

        return $this->backups->exclusive(function () use ($sql, $manifest, $sourceKey, $owner): array {
            $this->purge();
            $this->checkRuntime();
            $target = new DatabaseNativeConnection;
            $target->assertClientTarget();
            $schema = PortableBackupSchema::inspect($target);
            $this->assertDestinationSmtp();
            if (! is_file($sql) || is_link($sql) || filesize($sql) > ExternalSqlDumpReader::MAX_BYTES) {
                throw new BackupSafetyException('SQL inexistente o superior a 128 MiB.');
            }
            $data = DatabaseBackupManifest::readSigned($manifest, $sourceKey);
            $external = $this->compatible($data, $schema);
            $input = DatabaseBackupManifest::verifiedInput($sql, $data);
            $name = 'asovec-sql-import-'.bin2hex(random_bytes(16));
            $path = $this->path($name);
            $outputs = [];
            $published = false;
            $created = false;
            try {
                if (! mkdir($path, 0700)) {
                    throw new BackupSafetyException('No se pudo crear la vista previa privada.');
                }
                $created = true;
                foreach (PortableBackupSchema::TABLES as $table) {
                    $file = $path.'/'.$table.'.jsonl';
                    $handle = fopen($file, 'xb');
                    if (! is_resource($handle)) {
                        throw new BackupSafetyException('No se pudo preparar una tabla de la vista previa.');
                    }
                    $outputs[$table] = $handle;
                    if (! chmod($file, 0600)) {
                        throw new BackupSafetyException('No se pudo proteger una tabla de la vista previa.');
                    }
                }
                $admin = false;
                $migrations = [];
                $bytes = 0;
                $parsed = (new ExternalSqlDumpReader)->read($input, $schema['columns'], function (string $table, array $row) use ($outputs, &$admin, &$migrations, &$bytes): void {
                    if ($table === 'migrations') {
                        $migrations[] = $row['migration'];

                        return;
                    }
                    if (! isset($outputs[$table])) {
                        return;
                    } // Runtime is intentionally not transferred.
                    $id = $row['id'] ?? null;
                    if (! is_string($id) || ($table === 'notifications' ? ! preg_match('/\A[0-9a-fA-F]{8}(?:-[0-9a-fA-F]{4}){3}-[0-9a-fA-F]{12}\z/', $id) : (! preg_match('/\A[1-9][0-9]{0,19}\z/', $id) || ExternalSqlDumpReader::compareInteger($id, '18446744073709551615') > 0))) {
                        throw new BackupSafetyException('Identificador de fila inválido.');
                    }
                    if ($table === 'users') {
                        $row = self::resetImportedAuthentication($row);
                        if ($row['is_admin'] === '1' && $row['password'] !== '') {
                            $admin = true;
                        }
                    } elseif ($table === 'associations') {
                        // Always keep destination SMTP; never use the imported SMTP password.
                        foreach (self::SMTP as $field) {
                            $row[$field] = null;
                        }
                        $row['use_email'] = '0';
                    } elseif ($table === 'transactions' && $row['parent_transaction_id'] === $row['id']) {
                        throw new BackupSafetyException('Movimiento contable con referencia a sí mismo.');
                    }
                    foreach (PortableBackupSchema::JSON_COLUMNS as $field) {
                        [$t, $c] = explode('.', $field, 2);
                        if ($table === $t && $row[$c] !== null) {
                            PortableBackupJson::canonical($row[$c]);
                        }
                    }
                    $line = json_encode($row, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n";
                    $bytes += strlen($line);
                    if (strlen($line) >= self::MAX_ROW || $bytes > self::MAX_STAGE || fwrite($outputs[$table], $line) !== strlen($line)) {
                        throw new BackupSafetyException('Vista previa demasiado grande o sin espacio suficiente.');
                    }
                }, $external['engine']);
                $expected = array_map(fn ($file) => basename($file, '.php'), glob(database_path('migrations/*.php')) ?: []);
                sort($expected, SORT_STRING);
                sort($migrations, SORT_STRING);
                if ($expected !== $migrations || ! $admin || $parsed['counts']['associations'] !== 1) {
                    throw new BackupSafetyException('La copia no contiene las migraciones esperadas, una asociación y un administrador válido.');
                }
                if (! rewind($input) || hash_update_stream($hash = hash_init('sha256'), $input) !== $data['bytes'] || ! hash_equals($data['sha256'], hash_final($hash))) {
                    throw new BackupSafetyException('El SQL cambió durante la lectura.');
                }
                $files = [];
                foreach ($outputs as $table => $handle) {
                    if (! fflush($handle) || (function_exists('fsync') && ! fsync($handle))) {
                        throw new BackupSafetyException('No se pudo guardar la vista previa.');
                    }
                    fclose($handle);
                    unset($outputs[$table]);
                    $file = $path.'/'.$table.'.jsonl';
                    $files[$table] = ['bytes' => filesize($file), 'sha256' => hash_file('sha256', $file)];
                }
                $counts = array_intersect_key($parsed['counts'], array_flip(PortableBackupSchema::TABLES));
                $sequences = array_intersect_key($parsed['sequences'], $counts);
                $stage = ['name' => $name, 'owner' => $owner, 'created_at' => time(), 'target' => $target->fingerprint,
                    'app_version' => AppVersion::installed(), 'auth_policy' => 'reset-2fa-v1', 'source_name' => $data['name'], 'source_sha256' => $data['sha256'],
                    'source_engine' => $external['engine'], 'source_version' => $external['version'], 'destination_engine' => $schema['engine'],
                    'destination_version' => $schema['version'], 'native_sha256' => $schema['native_sha256'], 'logical_sha256' => $schema['logical_sha256'],
                    'migrations_sha256' => $schema['migrations_sha256'], 'counts' => $counts, 'sequences' => $sequences, 'files' => $files];
                DatabaseBackupManifest::write($path.'/manifest.json', [...$stage, 'hmac' => DatabaseBackupManifest::sign($stage, DatabaseBackupManifest::key())]);
                $published = true;

                return $stage;
            } finally {
                fclose($input);
                foreach ($outputs as $handle) {
                    if (is_resource($handle)) {
                        fclose($handle);
                    }
                }
                if ($created && ! $published) {
                    try {
                        $this->remove($name);
                    } catch (\Throwable) {
                    }
                }
            }
        });
    }

    /** Imported users keep password hashes, never authentication secrets or remember tokens. */
    public static function resetImportedAuthentication(array $row): array
    {
        $row['remember_token'] = null;
        foreach (self::TWO_FACTOR as $field) {
            $row[$field] = null;
        }

        return $row;
    }

    public function stageMetadata(string $name, DatabaseNativeConnection $target, ?string $owner = null): array
    {
        $path = $this->path($name).'/manifest.json';
        if (is_link($path) || ! is_file($path) || filesize($path) > 16384) {
            throw new BackupSafetyException('Vista previa inexistente.');
        }
        $stage = json_decode(file_get_contents($path), true, 16, JSON_THROW_ON_ERROR);
        if (! is_array($stage)) {
            throw new BackupSafetyException('Vista previa inválida.');
        }
        $signature = $stage['hmac'] ?? null;
        unset($stage['hmac']);
        if (! is_string($signature) || ! hash_equals(DatabaseBackupManifest::sign($stage, DatabaseBackupManifest::key()), $signature) || ($stage['name'] ?? null) !== $name || ($stage['target'] ?? null) !== $target->fingerprint || ($stage['app_version'] ?? null) !== AppVersion::installed() || time() > ($stage['created_at'] ?? 0) + self::TTL || ($owner !== null && ($stage['owner'] ?? null) !== $owner)) {
            throw new BackupSafetyException('Vista previa caducada, no autenticada o perteneciente a otra instalación o usuario.');
        }
        if (($stage['auth_policy'] ?? null) !== 'reset-2fa-v1' || array_key_exists('mode', $stage)) {
            throw new BackupSafetyException('Vista previa de una revisión anterior. Vuelva a verificar la copia externa.');
        }

        return $stage;
    }

    /** Return authenticated open handles, one per business table. */
    public function openStage(string $name, DatabaseNativeConnection $target): array
    {
        $stage = $this->stageMetadata($name, $target);
        $schema = PortableBackupSchema::inspect($target);
        foreach (['native_sha256', 'logical_sha256', 'migrations_sha256'] as $field) {
            if ($stage[$field] !== $schema[$field]) {
                throw new BackupSafetyException('La estructura del destino ha cambiado.');
            }
        }
        $files = [];
        try {
            foreach (PortableBackupSchema::TABLES as $table) {
                $path = $this->path($name).'/'.$table.'.jsonl';
                if (is_link($path) || ! is_file($path)) {
                    throw new BackupSafetyException('Vista previa incompleta.');
                }
                $file = @fopen($path, 'rb');
                if (! is_resource($file)) {
                    throw new BackupSafetyException('No se pudo leer la vista previa.');
                }
                $files[$table] = $file;
                $hash = hash_init('sha256');
                if (hash_update_stream($hash, $file) !== $stage['files'][$table]['bytes'] || ! hash_equals($stage['files'][$table]['sha256'], hash_final($hash)) || ! rewind($file)) {
                    throw new BackupSafetyException('Vista previa alterada o incompleta.');
                }
            }

            return [$stage, $files, $schema];
        } catch (\Throwable $e) {
            foreach ($files as $file) {
                fclose($file);
            } throw $e;
        }
    }

    public function check(string $name): void
    {
        $this->backups->exclusive(function () use ($name): void {
            if ($this->backups->hasPendingRestore()) {
                throw new BackupSafetyException('Hay una recuperación pendiente.');
            }
            $target = new DatabaseNativeConnection;
            $target->assertClientTarget();
            [, $files] = $this->openStage($name, $target);
            foreach ($files as $file) {
                fclose($file);
            }
            $this->checkRuntime();
            $this->assertDestinationSmtp();
        }, true);
    }

    private function rows($file, string $table, array $schema, int $count): \Generator
    {
        if (! rewind($file)) {
            throw new BackupSafetyException('No se pudo leer la vista previa.');
        }
        $read = 0;
        while (($line = fgets($file, self::MAX_ROW + 1)) !== false) {
            if (strlen($line) >= self::MAX_ROW || ! str_ends_with($line, "\n")) {
                throw new BackupSafetyException('Fila de vista previa inválida.');
            }
            $row = json_decode($line, true, 128, JSON_THROW_ON_ERROR);
            if (! is_array($row) || array_keys($row) !== array_keys($schema['columns'][$table]) || ++$read > $count) {
                throw new BackupSafetyException('Columnas o recuento de vista previa inválidos.');
            }
            foreach ($row as $value) {
                if ($value !== null && ! is_string($value)) {
                    throw new BackupSafetyException('Valor de vista previa inválido.');
                }
            }
            yield $row;
        }
        if (! feof($file) || $read !== $count) {
            throw new BackupSafetyException('Vista previa incompleta.');
        }
    }

    /** Called under the native preventive-backup journal, maintenance and web fence. */
    public function apply(array $stage, array $files, array $schema, bool $directWeb = false): void
    {
        if ($directWeb) {
            WebRestoreGate::assertDirectRequest();
            if (! WebRestoreGate::active()) {
                throw new BackupSafetyException('Falta el registro activo de importación web.');
            }
            $this->assertWebSize($stage);
        }
        if ((! $directWeb && PHP_SAPI !== 'cli') || ! app()->isDownForMaintenance()) {
            throw new BackupSafetyException('La importación SQL externa requiere mantenimiento y terminal o solicitud web protegida.');
        }
        $this->checkRuntime();
        $db = DB::connection();
        if ($db->transactionLevel() !== 0) {
            throw new BackupSafetyException('No se admite una transacción SQL previa.');
        }
        $timezone = (string) $db->selectOne('SELECT @@session.time_zone AS tz')->tz;
        $db->statement("SET SESSION time_zone = '+00:00'");
        try {
            $settings = $db->selectOne('SELECT @@session.sql_mode AS mode, @@session.foreign_key_checks AS fk, @@session.unique_checks AS uq');
            if (! preg_match('/(?:^|,)STRICT_(?:TRANS|ALL)_TABLES(?:,|$)/', $settings->mode) || (int) $settings->fk !== 1 || (int) $settings->uq !== 1) {
                throw new BackupSafetyException('Se requiere SQL estricto y restricciones de integridad activas.');
            }
            $db->transaction(function () use ($db, $stage, $files, $schema): void {
                if ($db->table('jobs')->exists() || $db->table('job_batches')->where('pending_jobs', '>', 0)->whereNull('cancelled_at')->exists()) {
                    throw new BackupSafetyException('Hay trabajos pendientes en destino.');
                }
                if ($db->table('associations')->count() > 1) {
                    throw new BackupSafetyException('Hay más de una asociación en destino.');
                }
                $smtp = (array) $db->table('associations')->first();
                // Verify the destination SMTP password is readable; do not carry a previously broken cipher forward.
                if (($smtp['mail_password'] ?? null) !== null) {
                    try {
                        Crypt::decryptString($smtp['mail_password']);
                    } catch (\Throwable) {
                        throw new BackupSafetyException('La contraseña SMTP actual del destino no se puede descifrar. Restablézcala antes de importar.');
                    }
                }

                // Comprobar la jerarquía antes de eliminar datos.
                $this->assertTransactionHierarchy($db);

                foreach (PortableBackupSchema::RUNTIME as $table) {
                    $db->table($table)->delete();
                }

                // Eliminar respetando las dependencias entre tablas.
                foreach (array_reverse(PortableBackupSchema::TABLES) as $table) {
                    if ($table === 'transactions') {
                        // Primero las partidas secundarias.
                        $db->table($table)
                            ->whereNotNull('parent_transaction_id')
                            ->delete();
                    }

                    $db->table($table)->delete();
                }

                // Restaurar respetando las dependencias.
                foreach (PortableBackupSchema::TABLES as $table) {
                    $passes = $table === 'transactions'
                        ? ['roots', 'children']
                        : ['all'];

                    foreach ($passes as $pass) {
                        $batch = [];
                        $size = 0;

                        foreach (
                            $this->rows(
                                $files[$table],
                                $table,
                                $schema,
                                $stage['counts'][$table]
                            ) as $row
                        ) {
                            if ($table === 'transactions') {
                                $isChild =
                                    $row['parent_transaction_id'] !== null;

                                if ($pass === 'roots' && $isChild) {
                                    continue;
                                }

                                if ($pass === 'children' && ! $isChild) {
                                    continue;
                                }

                                // Conservar la relación original.
                                // Nunca convertir temporalmente una
                                // partida en movimiento principal.
                            }

                            if ($table === 'associations') {
                                foreach (self::SMTP as $field) {
                                    $row[$field] = isset($smtp[$field])
                                        ? (string) $smtp[$field]
                                        : null;
                                }

                                $row['use_email'] = '0';
                            }

                            $rowSize = strlen(
                                json_encode($row, JSON_THROW_ON_ERROR)
                            );

                            if (
                                $batch !== []
                                && (
                                    count($batch) >= 100
                                    || $size + $rowSize > 1048576
                                )
                            ) {
                                $this->insertAndVerify(
                                    $db,
                                    $table,
                                    $batch
                                );

                                $batch = [];
                                $size = 0;
                            }

                            $batch[] = $row;
                            $size += $rowSize;
                        }

                        if ($batch !== []) {
                            $this->insertAndVerify(
                                $db,
                                $table,
                                $batch
                            );
                        }
                    }
                }

                // Comprobar las relaciones restauradas antes de confirmar.
                $this->assertTransactionHierarchy($db);

                foreach ($stage['counts'] as $table => $count) {
                    if ($db->table($table)->count() !== $count) {
                        throw new BackupSafetyException('El recuento final de registros no coincide.');
                    }
                }
                foreach (PortableBackupSchema::RUNTIME as $table) {
                    if ($db->table($table)->exists()) {
                        throw new BackupSafetyException('Se encontraron datos temporales tras importar.');
                    }
                }
                if (! $db->table('users')->where('is_admin', true)->exists()) {
                    throw new BackupSafetyException('No existe un administrador restaurado.');
                }
            });
            // Preserve source high-water marks; never decrease the current destination sequence.
            foreach ($stage['sequences'] as $table => $next) {
                if (! in_array($table, PortableBackupSchema::TABLES, true) || ! $schema['columns'][$table]['id']['auto_increment'] || ! preg_match('/\A[1-9][0-9]{0,19}\z/', $next) || ExternalSqlDumpReader::compareInteger($next, '18446744073709551615') > 0) {
                    throw new BackupSafetyException('Secuencia de identificador inválida.');
                }
                if (ExternalSqlDumpReader::compareInteger($this->sequence($db, $table), $next) < 0) {
                    $db->statement('ALTER TABLE `'.$table.'` AUTO_INCREMENT = '.$next);
                }
                if (ExternalSqlDumpReader::compareInteger($this->sequence($db, $table), $next) < 0) {
                    throw new BackupSafetyException('No se pudo conservar una secuencia de identificadores.');
                }
            }
        } finally {
            $db->statement('SET SESSION time_zone = ?', [$timezone]);
        }
        if (PortableBackupSchema::inspect(new DatabaseNativeConnection) !== $schema) {
            throw new BackupSafetyException('La estructura del destino cambió durante la importación.');
        }
    }

    private function sequence($db, string $table): string
    {
        $row = (array) $db->selectOne('SHOW CREATE TABLE `'.$table.'`');
        $ddl = (string) ($row['Create Table'] ?? '');
        $options = strrpos($ddl, ') ENGINE=');
        if ($options === false) {
            throw new BackupSafetyException('No se pudo identificar la secuencia de una tabla.');
        }

        return preg_match('/ AUTO_INCREMENT=([0-9]+)(?=\s|$)/', substr($ddl, $options), $match) ? $match[1] : '1';
    }

    private function assertTransactionHierarchy($db): void
    {
        $invalid = $db->table('transactions as c')
            ->leftJoin(
                'transactions as p',
                'c.parent_transaction_id',
                '=',
                'p.id'
            )
            ->whereNotNull('c.parent_transaction_id')
            ->where(function ($query): void {
                $query
                    ->whereNull('p.id')
                    ->orWhereNotNull('p.parent_transaction_id');
            })
            ->exists();

        if ($invalid) {
            throw new BackupSafetyException(
                'Existen partidas contables huérfanas o desgloses de varios niveles.'
            );
        }
    }

    private function insertAndVerify($db, string $table, array $batch): void
    {
        $db->table($table)->insert($batch);
        $actual = [];
        foreach ($db->table($table)->whereIn('id', array_column($batch, 'id'))->get() as $record) {
            $row = (array) $record;
            foreach ($row as &$value) {
                if ($value === null || is_string($value)) {
                    continue;
                }
                if (is_int($value) || is_bool($value)) {
                    $value = (string) (int) $value;
                } else {
                    throw new BackupSafetyException('Tipo de dato SQL no admitido.');
                }
            }
            unset($value);
            $actual[$row['id']] = $row;
        }
        if (count($actual) !== count($batch)) {
            throw new BackupSafetyException('No se pudieron verificar los registros insertados.');
        }
        foreach ($batch as $expected) {
            $row = $actual[$expected['id']] ?? null;
            if ($row === null) {
                throw new BackupSafetyException('Identificador insertado no encontrado.');
            }
            foreach ($expected as $field => $value) {
                $got = $row[$field] ?? null;
                if ($value !== null && $got !== null && in_array($table.'.'.$field, PortableBackupSchema::JSON_COLUMNS, true)) {
                    $value = PortableBackupJson::canonical($value);
                    $got = PortableBackupJson::canonical($got);
                }
                if ($value !== $got) {
                    throw new BackupSafetyException('Un valor no se conservó exactamente al importar.');
                }
            }
        }
    }

    public function checkRuntime(): void
    {
        $cache = config('cache.default');
        if ($cache === 'database') {
            foreach (['connection', 'lock_connection'] as $setting) {
                $connection = config('cache.stores.database.'.$setting);
                if ($connection && $connection !== config('database.default')) {
                    throw new BackupSafetyException('La caché utiliza otra base de datos.');
                }
            }
            if (config('cache.stores.database.table') !== 'cache' || ! in_array(config('cache.stores.database.lock_table'), [null, 'cache_locks'], true)) {
                throw new BackupSafetyException('Tablas de caché no admitidas.');
            }
        } elseif ($cache === 'file') {
            $path = storage_path('framework/cache/data');
            if (config('cache.stores.file.path') !== $path || config('cache.stores.file.lock_path') !== $path || is_link($path) || ! is_dir($path) || ! is_writable($path)) {
                throw new BackupSafetyException('Directorio de caché local no admitido.');
            }
        } else {
            throw new BackupSafetyException('La importación externa requiere caché local database o file.');
        }
    }

    public function clearFileCache(): void
    {
        $this->checkRuntime();
        if (config('cache.default') === 'file' && ! Cache::store('file')->flush()) {
            throw new BackupSafetyException('No se pudo limpiar la caché local.');
        }
    }

    public function discard(string $name, ?string $owner = null, bool $worker = false): void
    {
        $this->backups->exclusive(function () use ($name, $owner): void {
            if ($owner !== null) {
                $this->stageMetadata($name, new DatabaseNativeConnection, $owner);
            }
            $this->remove($name);
        }, $worker);
    }
}
