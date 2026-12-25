<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/** A data-only interchange schema, not a translator for arbitrary SQL. */
final class PortableBackupSchema
{
    // Parents precede children. The one nullable self-reference is filled in a second pass.
    public const TABLES = ['users', 'associations', 'members', 'quota_types', 'events', 'quotas', 'registrations', 'transactions', 'notifications', 'imports', 'exports', 'failed_import_rows', 'label_templates', 'document_templates', 'document_generations', 'email_templates', 'whatsapp_templates'];

    public const RUNTIME = [
        'sessions',
        'password_reset_tokens',
        'cache',
        'cache_locks',
        'jobs',
        'job_batches',
        'failed_jobs',
        'event_code_locks',
    ];

    public const JSON_COLUMNS = ['associations.payment_methods', 'associations.role_permissions', 'failed_import_rows.data', 'document_templates.detected_variables'];

    private const EXPECTED_COLUMNS = [
        'associations' => 'address bank_address bank_branch bank_city bank_country bank_name bank_postal_code bank_province bic city country created_at creditor_identifier email iban id installed_at last_member_number last_receipt_number logo_path mail_encryption mail_from_address mail_from_name mail_host mail_mailer mail_password mail_port mail_username name observations payment_methods payment_period phone postal_code province receipt_number_mask registration_entity registration_number role_permissions tax_id timezone updated_at use_email website',
        'cache' => 'expiration key value',
        'cache_locks' => 'expiration key owner',
        'document_generations' => 'created_at error_message generated_by id member_id output_path status template_id updated_at',
        'document_templates' => 'created_at description detected_variables file_path id name preview_generated_at preview_hash preview_html type updated_at',
        'email_templates' => 'body_html created_at description id is_active name subject type updated_at',
        'event_code_locks' => 'id',
        'events' => 'base_price cancellation_reason companion_discount companion_surcharge created_at description end_date event_code event_type id is_active last_registration_sequence max_companion_units max_companions_per_member max_member_units member_discount name non_member_surcharge notes registration_deadline start_date status updated_at',
        'exports' => 'completed_at created_at exporter file_disk file_name id processed_rows successful_rows total_rows updated_at user_id',
        'failed_import_rows' => 'created_at data id import_id updated_at validation_error',
        'failed_jobs' => 'connection exception failed_at id payload queue uuid',
        'imports' => 'completed_at created_at file_name file_path id importer processed_rows successful_rows total_rows updated_at user_id',
        'job_batches' => 'cancelled_at created_at failed_job_ids failed_jobs finished_at id name options pending_jobs total_jobs',
        'jobs' => 'attempts available_at created_at id payload queue reserved_at',
        'label_templates' => 'brand brand_code columns created_at description font_size horizontal_gap_mm id inner_padding_mm label_height_mm label_width_mm line_height margin_left_mm margin_top_mm name page_height_mm page_width_mm rows updated_at vertical_gap_mm',
        'members' => 'address bank_account_holder bank_bic bank_iban birth_date city created_at dni email email_opt_in first_name gender id joined_at last_name left_at member_number member_type notes payment_method_id phone photo_path postal_code province sepa_mandate_reference sepa_mandate_signed_at sepa_mandate_status sepa_sequence_type sms_opt_in status updated_at whatsapp_opt_in',
        'migrations' => 'batch id migration',
        'notifications' => 'created_at data id notifiable_id notifiable_type read_at type updated_at',
        'password_reset_tokens' => 'created_at email token',
        'quota_types' => 'align_period_start created_at default_amount description grace_days id name period_reference_date period_type refund_days sort_order updated_at',
        'quotas' => 'amount created_at due_date id member_id notes paid_at payment_method period_end period_start quota_type_id receipt_number status updated_at',
        'registrations' => 'amount companion_quantity created_at discount_amount event_id id invitation_reason invited_by is_invitation member_id member_quantity non_member_quantity notes paid_at payment_method registration_number registration_sequence registration_type sponsor_member_id status surcharge_amount unit_base_price unit_companion_discount unit_companion_surcharge unit_member_discount unit_non_member_surcharge updated_at',
        'sessions' => 'id ip_address last_activity payload user_agent user_id',
        'transactions' => 'amount category_id created_at date description id notes parent_transaction_id payment_method receipt_number reference_id reference_type source_type type updated_at',
        'users' => 'created_at email email_verified_at id is_admin name password remember_token two_factor_confirmed_at two_factor_recovery_codes two_factor_secret updated_at user_type',
        'whatsapp_templates' => 'created_at id is_active message name updated_at',
    ];

    private const EXPECTED_FUNCTIONAL_INDEXES = [
        'quotas' => [
            'quotas_active_member_period_unique' => [
                'member_id',
                'period_start',
                'period_end',
                [
                    'expression' => "(case when (`status` <> _utf8mb4'Cancelada') then 1 else NULL end)",
                ],
            ],
        ],

        'transactions' => [
            'transactions_manual_receipt_unique' => [
                [
                    'expression' => "(case when ((`parent_transaction_id` is null) and (`source_type` = _utf8mb4'Manual') and (`receipt_number` is not null) and (`receipt_number` <> _utf8mb4'')) then `receipt_number` else NULL end)",
                ],
            ],

            'transactions_automatic_root_unique' => [
                'reference_type',
                'reference_id',
                'type',
                [
                    'expression' => "(case when ((`parent_transaction_id` is null) and (`source_type` <> _utf8mb4'Manual')) then 1 else NULL end)",
                ],
            ],

            'transactions_automatic_child_unique' => [
                'parent_transaction_id',
                'source_type',
                'type',
                [
                    'expression' => "(case when ((`parent_transaction_id` is not null) and (`source_type` <> _utf8mb4'Manual')) then 1 else NULL end)",
                ],
            ],
        ],
    ];

    // Only the four MariaDB columns replacing MySQL's hidden index expressions.
    private const MARIA_COLUMNS = [
        'quotas' => ['_uq_active_period' => 'quotas_active_member_period_unique'],
        'transactions' => [
            '_uq_manual_receipt' => 'transactions_manual_receipt_unique',
            '_uq_automatic_root' => 'transactions_automatic_root_unique',
            '_uq_automatic_child' => 'transactions_automatic_child_unique',
        ],
    ];

    // Exact fingerprints of the complete 26-file migration sets reviewed here.
    private const LEGACY_MIGRATIONS = '055bf0c5613e18239bae3271ae5ef963fba1ea9170fd569b703bc8feda03c46f';

    private const ADAPTED_MIGRATIONS = 'e8e68e482521c03be5ffd46dd2f6d65cb84196e3748dc42b33ac33d8b9e4ca9f';

    public static function compatibleMigrationsHash(mixed $source, string $destination): bool
    {
        return is_string($source) && (hash_equals($destination, $source)
            || (hash_equals(self::ADAPTED_MIGRATIONS, $destination)
                && hash_equals(self::LEGACY_MIGRATIONS, $source)));
    }

    /** Verify type, attributes and expression before excluding a helper from row data. */
    public static function mariaAccountingColumn(string $table, string $field, array $column): array
    {
        $index = self::MARIA_COLUMNS[$table][$field] ?? null;
        if ($index === null) {
            throw new BackupSafetyException('Columna auxiliar contable no reconocida.');
        }
        $expected = self::EXPECTED_FUNCTIONAL_INDEXES[$table][$index];
        $component = $expected[count($expected) - 1];
        $extra = array_map('trim', explode(',', strtolower((string) ($column['extra'] ?? ''))));
        sort($extra, SORT_STRING);
        $type = strtolower((string) ($column['data_type'] ?? ''));
        $columnType = strtolower((string) ($column['column_type'] ?? ''));
        $receipt = $field === '_uq_manual_receipt';
        $validType = $receipt
            ? $type === 'varchar' && $columnType === 'varchar(255)'
                && (int) ($column['char_length'] ?? 0) === 255
                && ($column['charset'] ?? null) === 'utf8mb4'
                && ($column['collation'] ?? null) === 'utf8mb4_unicode_ci'
            : $type === 'tinyint' && preg_match('/\Atinyint(?:\(\d+\))?\z/', $columnType);
        if (! $validType || ($column['nullable'] ?? null) !== 'YES'
            || $extra !== ['invisible', 'virtual generated']
            || ! PortableAccountingExpression::equivalent((string) ($column['generation_expression'] ?? ''), $component['expression'])) {
            throw new BackupSafetyException('Columna contable incompatible: '.$table.'.'.$field);
        }

        return ['index' => $index, 'position' => count($expected), 'component' => $component];
    }

    public static function identify(string $version, string $comment = ''): string
    {
        if (stripos($version.' '.$comment, 'mariadb') !== false) {
            return 'MariaDB';
        }
        if (preg_match('/\A(?:8\.0|8\.4|9\.\d+)\.\d+(?:[-+][\w. -]+)?\z/', $version) && preg_match('/mysql|ubuntu|debian|homebrew|source distribution/i', $comment)) {
            return 'MySQL';
        }

        return 'Desconocido';
    }

    public static function server(): array
    {
        $db = DB::connection();
        $row = $db->selectOne('SELECT VERSION() AS version, @@version_comment AS version_comment');
        $version = (string) $row->version;

        return ['engine' => self::identify($version, (string) ($row->version_comment ?? '')), 'version' => $version];
    }

    public static function inspect(DatabaseNativeConnection $target): array
    {
        $db = DB::connection();
        $name = $target->config['database'];
        $server = self::server();
        if (! in_array($server['engine'], ['MySQL', 'MariaDB'], true)) {
            throw new BackupSafetyException('Motor SQL no identificado como MySQL o MariaDB compatible.');
        }
        $native = DatabaseBackupManifest::schema($target, true);
        if (! $native['supported']) {
            throw new BackupSafetyException('La estructura SQL contiene objetos no admitidos por las copias portables.');
        }
        $expected = [...self::TABLES, ...self::RUNTIME, 'migrations'];
        sort($expected, SORT_STRING);
        $actual = array_map(fn ($r) => (string) $r->table_name, $db->select('SELECT TABLE_NAME AS table_name FROM information_schema.TABLES WHERE TABLE_SCHEMA = ?', [$name]));
        sort($actual, SORT_STRING);
        if ($actual !== $expected) {
            throw new BackupSafetyException('La lista de tablas no coincide con la estructura conocida de Asovec.');
        }

        $columns = [];
        $jsonAliases = [];
        $auxiliary = [];
        foreach ($db->select('SELECT TABLE_NAME AS table_name, COLUMN_NAME AS column_name, DATA_TYPE AS data_type, COLUMN_TYPE AS column_type, IS_NULLABLE AS nullable, CHARACTER_MAXIMUM_LENGTH AS char_length, NUMERIC_PRECISION AS num_precision, NUMERIC_SCALE AS num_scale, DATETIME_PRECISION AS date_precision, CHARACTER_SET_NAME AS charset, COLLATION_NAME AS collation, EXTRA AS extra, GENERATION_EXPRESSION AS generation_expression FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = ?', [$name]) as $column) {
            $table = (string) $column->table_name;
            $field = (string) $column->column_name;
            if ($server['engine'] === 'MariaDB' && isset(self::MARIA_COLUMNS[$table][$field])) {
                $auxiliary[$table][$field] = self::mariaAccountingColumn($table, $field, (array) $column);

                continue;
            }
            $json = in_array($table.'.'.$field, self::JSON_COLUMNS, true);
            if ($json && strtolower((string) $column->data_type) === 'longtext' && $server['engine'] === 'MariaDB') {
                $jsonAliases[$table][] = $field;
            }
            try {
                $columns[$table][$field] = self::columnSignature((array) $column, $json, $server['engine']);
            } catch (BackupSafetyException $e) {
                throw new BackupSafetyException($table.'.'.$field.' ('.$column->data_type.'): '.$e->getMessage());
            }
        }
        if ($server['engine'] === 'MariaDB' && array_sum(array_map('count', $auxiliary)) !== 4) {
            throw new BackupSafetyException('Faltan columnas contables de MariaDB.');
        }
        foreach ($columns as &$fields) {
            ksort($fields, SORT_STRING);
        }
        unset($fields);
        ksort($columns, SORT_STRING);
        if (array_keys($columns) !== $expected) {
            throw new BackupSafetyException('No se pudieron identificar todas las columnas.');
        }
        foreach (self::EXPECTED_COLUMNS as $table => $names) {
            if (array_keys($columns[$table]) !== explode(' ', $names)) {
                $actual = array_keys($columns[$table]);
                $expectedFields = explode(' ', $names);
                throw new BackupSafetyException('Columnas incompatibles en '.$table.'. Adicionales: '.implode(', ', array_diff($actual, $expectedFields)).'; ausentes: '.implode(', ', array_diff($expectedFields, $actual)).'.');
            }
        }
        if ((int) $db->selectOne('SELECT COUNT(*) AS n FROM information_schema.KEY_COLUMN_USAGE WHERE REFERENCED_TABLE_SCHEMA = ? AND TABLE_SCHEMA <> ?', [$name, $name])->n !== 0) {
            throw new BackupSafetyException('Hay dependencias externas hacia esta base de datos. Se requiere una base exclusiva de Asovec.');
        }

        // MariaDB implements JSON as LONGTEXT with JSON_VALID. Reject other checks in this format.
        $checks = [];
        foreach ($db->select("SELECT TABLE_NAME AS table_name, COUNT(*) AS n FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = ? AND CONSTRAINT_TYPE = 'CHECK' GROUP BY TABLE_NAME", [$name]) as $row) {
            $checks[$row->table_name] = (int) $row->n;
        }
        foreach ($expected as $table) {
            $aliases = $jsonAliases[$table] ?? [];
            if (($checks[$table] ?? 0) !== count($aliases)) {
                throw new BackupSafetyException('Hay restricciones CHECK no previstas en la estructura portable.');
            }
            if ($aliases !== []) {
                $ddl = (array) $db->selectOne('SHOW CREATE TABLE `'.$table.'`');
                foreach ($aliases as $field) {
                    if (! preg_match('/CHECK\s*\(\s*json_valid\s*\(\s*`?'.preg_quote($field, '/').'`?\s*\)\s*\)/i', (string) ($ddl['Create Table'] ?? ''))) {
                        throw new BackupSafetyException('No se pudo confirmar una columna JSON de MariaDB.');
                    }
                }
            }
        }

        $indices = [];

        $expressionColumn = $server['engine'] === 'MySQL'
            ? 'EXPRESSION'
            : 'NULL';

        $sql = "SELECT
            TABLE_NAME AS table_name,
            INDEX_NAME AS index_name,
            COLUMN_NAME AS column_name,
            SEQ_IN_INDEX AS position,
            SUB_PART AS prefix_length,
            INDEX_TYPE AS index_type,
            {$expressionColumn} AS index_expression
        FROM information_schema.STATISTICS
        WHERE TABLE_SCHEMA = ?
            AND NON_UNIQUE = 0
        ORDER BY TABLE_NAME, INDEX_NAME, SEQ_IN_INDEX";

        foreach ($db->select($sql, [$name]) as $index) {
            $table = (string) $index->table_name;
            $indexName = (string) $index->index_name;

            if (
                $index->prefix_length !== null
                || strtoupper($index->index_type) !== 'BTREE'
            ) {
                throw new BackupSafetyException(
                    'Índice único no admitido en una copia portable.'
                );
            }

            if (
                is_string($index->column_name)
                && $index->index_expression === null
                && isset($columns[$table][$index->column_name])
            ) {
                $component = $index->column_name;

            } elseif (
                $server['engine'] === 'MariaDB'
                && is_string($index->column_name)
                && $index->index_expression === null
                && isset($auxiliary[$table][$index->column_name])
            ) {
                $helper = $auxiliary[$table][$index->column_name];
                if ($helper['index'] !== $indexName || $helper['position'] !== (int) $index->position) {
                    throw new BackupSafetyException('Columna auxiliar en un índice no previsto: '.$table.'.'.$indexName);
                }
                $component = $helper['component'];

            } elseif (
                $server['engine'] === 'MySQL'
                && $index->column_name === null
                && is_string($index->index_expression)
                && isset(
                    self::EXPECTED_FUNCTIONAL_INDEXES[$table][$indexName]
                )
            ) {

                $expectedComponent =
                    self::EXPECTED_FUNCTIONAL_INDEXES[$table][$indexName][(int) $index->position - 1]
                    ?? null;

                $expectedExpression = is_array($expectedComponent)
                    ? ($expectedComponent['expression'] ?? null)
                    : null;

                $actualExpression = $index->index_expression;

                if (
                    ! is_string($expectedExpression)
                    || (
                        $actualExpression !== $expectedExpression
                        && $actualExpression !== str_replace(
                            "'",
                            "\\'",
                            $expectedExpression
                        )
                    )
                ) {
                    throw new BackupSafetyException(
                        'Expresión de índice contable incompatible: '.
                        $table.'.'.$indexName
                    );
                }

                // Utilizar una representación canónica ya verificada.
                $component = [
                    'expression' => $expectedExpression,
                ];

            } else {
                throw new BackupSafetyException(
                    'Índice único funcional no reconocido: '.
                    $table.'.'.$indexName
                );
            }

            $indices[$table][$indexName][] = $component;

            if (
                count($indices[$table][$indexName])
                !== (int) $index->position
            ) {
                throw new BackupSafetyException(
                    'Posición de índice incompatible: '.
                    $table.'.'.$indexName
                );
            }
        }

        foreach (
            self::EXPECTED_FUNCTIONAL_INDEXES as $table => $expectedIndexes
        ) {
            foreach ($expectedIndexes as $indexName => $components) {
                if (
                    ($indices[$table][$indexName] ?? null)
                    !== $components
                ) {
                    throw new BackupSafetyException(
                        'Índice contable ausente o incompatible: '.
                        $table.'.'.$indexName
                    );
                }
            }
        }

        $unique = [];
        foreach ($expected as $table) {
            $primary = $indices[$table]['PRIMARY'] ?? [];
            if (in_array($table, self::TABLES, true) && $primary !== ['id']) {
                throw new BackupSafetyException('Clave primaria de datos no admitida.');
            }
            $list = $indices[$table] ?? [];
            unset($list['PRIMARY']);
            $list = array_values($list);
            usort($list, fn ($a, $b) => strcmp(json_encode($a), json_encode($b)));
            $unique[$table] = ['primary' => $primary, 'unique' => $list];
        }

        $foreign = [];
        $rank = array_flip(self::TABLES);
        $sql = 'SELECT k.TABLE_NAME AS table_name, k.COLUMN_NAME AS column_name, k.CONSTRAINT_NAME AS constraint_name, k.REFERENCED_TABLE_SCHEMA AS ref_schema, k.REFERENCED_TABLE_NAME AS ref_table, k.REFERENCED_COLUMN_NAME AS ref_column, r.UPDATE_RULE AS update_rule, r.DELETE_RULE AS delete_rule FROM information_schema.KEY_COLUMN_USAGE k JOIN information_schema.REFERENTIAL_CONSTRAINTS r ON r.CONSTRAINT_SCHEMA = k.CONSTRAINT_SCHEMA AND r.CONSTRAINT_NAME = k.CONSTRAINT_NAME AND r.TABLE_NAME = k.TABLE_NAME WHERE k.TABLE_SCHEMA = ? AND k.REFERENCED_TABLE_NAME IS NOT NULL ORDER BY k.TABLE_NAME, k.CONSTRAINT_NAME, k.ORDINAL_POSITION';
        foreach ($db->select($sql, [$name]) as $fk) {
            $table = $fk->table_name;
            $parent = $fk->ref_table;
            $self = $table === 'transactions' && $parent === $table && $fk->column_name === 'parent_transaction_id' && $fk->ref_column === 'id';
            if ($fk->ref_schema !== $name || ! isset($rank[$table], $rank[$parent]) || (! $self && $rank[$parent] >= $rank[$table])) {
                throw new BackupSafetyException('Dependencia entre tablas no admitida por la restauración portable.');
            }
            if ($self && ($columns[$table][$fk->column_name]['nullable'] ?? false) !== true) {
                throw new BackupSafetyException('Referencia interna no anulable.');
            }
            $foreign[$table][$fk->constraint_name][] = [$fk->column_name, $parent, $fk->ref_column, self::rule($fk->update_rule), self::rule($fk->delete_rule)];
        }
        foreach ($foreign as &$constraints) {
            $constraints = array_values($constraints);
            usort($constraints, fn ($a, $b) => strcmp(json_encode($a), json_encode($b)));
        }
        unset($constraints);
        ksort($foreign, SORT_STRING);

        $files = [];
        foreach (glob(database_path('migrations/*.php')) ?: [] as $file) {
            $files[basename($file, '.php')] = hash_file('sha256', $file);
        }
        ksort($files, SORT_STRING);
        $migrations = $db->table('migrations')->orderBy('migration')->pluck('migration')->all();
        if (array_keys($files) !== $migrations) {
            $missing = array_values(array_diff(array_keys($files), $migrations));
            $extra = array_values(array_diff($migrations, array_keys($files)));
            $duplicates = array_keys(array_filter(array_count_values($migrations), fn ($n) => $n > 1));
            $details = [];
            foreach (['Pendientes' => $missing, 'Sin archivo' => $extra, 'Duplicadas' => $duplicates] as $label => $names) {
                if ($names !== []) {
                    $details[] = $label.': '.implode(', ', array_slice($names, 0, 5)).(count($names) > 5 ? '…' : '');
                }
            }
            throw new BackupSafetyException('Las migraciones aplicadas no coinciden con el código. '.implode(' · ', $details));
        }
        $logical = hash('sha256', json_encode([$columns, $unique, $foreign], JSON_THROW_ON_ERROR));

        return [...$server, 'native_sha256' => $native['schema_sha256'], 'native_equivalent_sha256' => $native['equivalent_schema_sha256'], 'logical_sha256' => $logical, 'migrations_sha256' => hash('sha256', json_encode($files, JSON_THROW_ON_ERROR)), 'columns' => $columns];
    }

    /** Normalizes integer display widths and the MariaDB JSON alias, not arbitrary type differences. */
    public static function columnSignature(array $c, bool $json, string $engine): array
    {
        $type = strtolower((string) $c['data_type']);
        $extra = strtolower(trim((string) ($c['extra'] ?? '')));
        if (! in_array($extra, ['', 'auto_increment', 'default_generated'], true) || trim((string) ($c['generation_expression'] ?? '')) !== '') {
            throw new BackupSafetyException('Columna generada o con comportamiento automático no admitido.');
        }
        $signature = ['type' => $type, 'nullable' => $c['nullable'] === 'YES', 'auto_increment' => $extra === 'auto_increment'];
        if ($json) {
            if ($type !== 'json' && ! ($engine === 'MariaDB' && $type === 'longtext')) {
                throw new BackupSafetyException('Tipo JSON incompatible.');
            }
            $signature['type'] = 'json';

            return $signature;
        }
        if (in_array($type, ['tinyint', 'smallint', 'mediumint', 'int', 'bigint'], true)) {
            if (! preg_match('/\A(?:tinyint|smallint|mediumint|int|bigint)(?:\(\d+\))?(?: unsigned)?\z/i', (string) $c['column_type'])) {
                throw new BackupSafetyException('Tipo entero no admitido.');
            }
            $signature['unsigned'] = str_contains(strtolower($c['column_type']), 'unsigned');
        } elseif ($type === 'decimal') {
            $signature['precision'] = (int) $c['num_precision'];
            $signature['scale'] = (int) $c['num_scale'];
            $signature['unsigned'] = str_contains(strtolower($c['column_type']), 'unsigned');
        } elseif (in_array($type, ['varchar', 'char', 'tinytext', 'text', 'mediumtext', 'longtext'], true)) {
            if (in_array($type, ['varchar', 'char'], true)) {
                $signature['length'] = (int) $c['char_length'];
            }
            $signature['charset'] = strtolower((string) $c['charset']);
            $signature['collation'] = strtolower((string) $c['collation']);
            if ($signature['charset'] !== 'utf8mb4') {
                throw new BackupSafetyException('Juego de caracteres no admitido en el formato portable inicial.');
            }
        } elseif (in_array($type, ['date', 'datetime', 'timestamp', 'time'], true)) {
            $signature['precision'] = (int) ($c['date_precision'] ?? 0);
        } else {
            throw new BackupSafetyException('Tipo de columna no admitido por el formato portable inicial.');
        }

        return $signature;
    }

    private static function rule(string $rule): string
    {
        return in_array($rule, ['NO ACTION', 'RESTRICT'], true) ? 'RESTRICT' : $rule;
    }
}
