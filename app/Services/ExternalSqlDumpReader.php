<?php

namespace App\Services;

/** Read literal rows from native, complete-INSERT dumps. Never executes source SQL. */
final class ExternalSqlDumpReader
{
    public const MAX_BYTES = 134217728;

    private const MAX_STATEMENT = 16777216;

    // MariaDB 12.3 native complete INSERT dumps may name these generated
    // columns. They are never part of the portable row or trusted as data.
    private const MARIA_HELPERS = [
        'quotas' => ['_uq_active_period'],
        'transactions' => ['_uq_manual_receipt', '_uq_automatic_root', '_uq_automatic_child'],
    ];

    private int $lineNumber = 0;

    /** @param resource $input  The signed SQL, opened and verified by the caller. */
    public function read($input, array $columns, callable $row, ?string $sourceEngine = null): array
    {
        $this->lineNumber = 0;
        if (! rewind($input)) {
            $this->invalid();
        }
        $tables = [];
        $counts = array_fill_keys(array_keys($columns), 0);
        $sequences = [];
        $ddl = null;
        $total = 0;
        while (($line = fgets($input, self::MAX_STATEMENT + 1)) !== false) {
            $this->lineNumber++;
            if (strlen($line) >= self::MAX_STATEMENT) {
                $this->invalid();
            }
            $line = trim($line, " \r\n\t");
            if ($line === '') {
                continue;
            }
            if ($ddl !== null) {
                // DDL is only metadata; never run it or extract executable expressions.
                if (preg_match('/\A\) ENGINE=InnoDB\b.*;\z/i', $line)) {
                    if (isset($columns[$ddl]['id']) && $columns[$ddl]['id']['auto_increment']) {
                        $next = preg_match('/\bAUTO_INCREMENT=(\d+)\b/', $line, $m) ? $m[1] : '1';
                        if (! preg_match('/\A[1-9][0-9]{0,19}\z/', $next) || self::compareInteger($next, '18446744073709551615') > 0) {
                            $this->invalid();
                        }
                        $sequences[$ddl] = $next;
                    }
                    $ddl = null;
                } elseif (! preg_match('/\A(?:`[a-z_][a-z0-9_]*`\s|(?:PRIMARY KEY|UNIQUE KEY|KEY|CONSTRAINT|CHECK|FOREIGN KEY)\b)/i', $line)) {
                    $this->invalid();
                }

                continue;
            }
            if (str_starts_with($line, '-- ') || $line === '--' || (str_starts_with($line, '/*') && preg_match('~\*/;?\z~', $line))) {
                continue;
            }
            // MariaDB dump --no-autocommit wrappers: inert metadata, never executed.
            if (preg_match('/\A(?:COMMIT|SET\s+@OLD_AUTOCOMMIT\s*=\s*@@AUTOCOMMIT\s*,\s*(?:@@)?AUTOCOMMIT\s*=\s*0|SET\s+@OLD_AUTOCOMMIT\s*=\s*@@AUTOCOMMIT|SET\s+(?:@@)?AUTOCOMMIT\s*=\s*(?:0|@OLD_AUTOCOMMIT))\s*;\z/i', $line)) {
                continue;
            }
            if (preg_match('/\ADROP TABLE IF EXISTS `([a-z_][a-z0-9_]*)`;\z/i', $line, $m)) {
                if (! isset($columns[$m[1]])) {
                    $this->invalid();
                }

                continue;
            }
            if (preg_match('/\ACREATE TABLE `([a-z_][a-z0-9_]*)` \(\z/i', $line, $m)) {
                if (! isset($columns[$m[1]]) || isset($tables[$m[1]])) {
                    $this->invalid();
                }
                $ddl = $m[1];
                $tables[$ddl] = true;

                continue;
            }
            if (! preg_match('/\AINSERT INTO `([a-z_][a-z0-9_]*)`(?=\s|\(|$)/i', $line, $m)) {
                $this->invalid();
            }
            $table = $m[1];
            if (! isset($tables[$table])) {
                $this->invalid();
            }
            // Native dumps escape embedded line breaks. MariaDB may put value tuples on separate lines.
            while (! str_ends_with($line, ';')) {
                $more = fgets($input, self::MAX_STATEMENT + 1);
                if ($more === false || strlen($line) + strlen($more) + 1 >= self::MAX_STATEMENT) {
                    $this->invalid();
                }
                $this->lineNumber++;
                $line .= "\n".rtrim($more, "\r\n\t ");
            }
            foreach ($this->insert($line, $table, $columns[$table], $sourceEngine) as $values) {
                if (++$total > 1000000) {
                    throw new BackupSafetyException('La copia supera el límite inicial de un millón de filas.');
                }
                $counts[$table]++;
                $row($table, $values);
            }
        }
        if (! feof($input) || $ddl !== null || array_diff_key($columns, $tables) !== []) {
            $this->invalid();
        }
        ksort($sequences, SORT_STRING);

        return ['counts' => $counts, 'sequences' => $sequences];
    }

    private function insert(string $sql, string $table, array $schema, ?string $sourceEngine): \Generator
    {
        if (! preg_match('/\AINSERT INTO `'.preg_quote($table, '/').'`\s*\(\s*(`(?:[a-z_][a-z0-9_]*)`(?:\s*,\s*`[a-z_][a-z0-9_]*`)*)\s*\)\s+VALUES\s*/i', $sql, $m)) {
            $this->invalid();
        }
        preg_match_all('/`([a-z_][a-z0-9_]*)`/', $m[1], $fields);
        $names = $fields[1];
        $sorted = $names;
        sort($sorted, SORT_STRING);
        $expected = array_keys($schema);
        sort($expected, SORT_STRING);
        $helpers = [];
        if ($sorted !== $expected) {
            // Source engine comes from the signed, verified external manifest,
            // never from SQL comments or the destination connection.
            $helpers = $sourceEngine === 'MariaDB' ? (self::MARIA_HELPERS[$table] ?? []) : [];
            $expanded = [...$expected, ...$helpers];
            sort($expanded, SORT_STRING);
            if ($helpers === [] || $sorted !== $expanded || array_intersect($expected, $helpers) !== []) {
                $this->invalid();
            }
        }
        $offset = strlen($m[0]);
        do {
            $this->expect($sql, $offset, '(');
            $values = [];
            $derived = [];
            foreach ($names as $i => $name) {
                if ($i > 0) {
                    $this->expect($sql, $offset, ',');
                }
                $value = $this->value($sql, $offset);
                if (in_array($name, $helpers, true)) {
                    $derived[$name] = $value;

                    continue;
                }
                if ($value === null && ! $schema[$name]['nullable']) {
                    $this->invalid();
                }
                $values[$name] = $value;
            }
            $this->expect($sql, $offset, ')');
            // Only literal values in the known domains are accepted; the
            // destination recomputes every rule using its own SQL semantics.
            foreach ($derived as $name => $value) {
                if ($value !== null && ($name === '_uq_manual_receipt'
                    ? (! isset($values['receipt_number']) || $value !== $values['receipt_number'])
                    : $value !== '1')) {
                    $this->invalid();
                }
            }
            ksort($values, SORT_STRING);
            yield $values;
            $this->spaces($sql, $offset);
            $next = $sql[$offset] ?? '';
            $offset++;
            if ($next === ';') {
                $this->spaces($sql, $offset);
                if ($offset !== strlen($sql)) {
                    $this->invalid();
                }

                return;
            }
            if ($next !== ',') {
                $this->invalid();
            }
        } while (true);
    }

    private function spaces(string $sql, int &$offset): void
    {
        $offset += strspn($sql, " \r\n\t", $offset);
    }

    private function expect(string $sql, int &$offset, string $char): void
    {
        $this->spaces($sql, $offset);
        if (($sql[$offset] ?? '') !== $char) {
            $this->invalid();
        }
        $offset++;
    }

    private function value(string $sql, int &$offset): ?string
    {
        $this->spaces($sql, $offset);
        if (($sql[$offset] ?? '') === "'") {
            $offset++;
            $result = '';
            while ($offset < strlen($sql)) {
                $length = strcspn($sql, "'\\", $offset);
                $result .= substr($sql, $offset, $length);
                $offset += $length;
                $char = $sql[$offset++] ?? '';
                if ($char === "'") {
                    if (($sql[$offset] ?? '') === "'") {
                        $offset++;
                        $result .= "'";

                        continue;
                    }

                    return $result;
                }
                if ($char !== '\\') {
                    $this->invalid();
                }
                $escape = $sql[$offset++] ?? '';
                $result .= match ($escape) {
                    '0' => "\0", 'n' => "\n", 'r' => "\r", 't' => "\t", 'b' => "\x08", 'Z' => "\x1a", '\\' => '\\', "'" => "'", '"' => '"',
                    default => throw new BackupSafetyException('Escape SQL no admitido en la copia externa.'),
                };
            }
            $this->invalid();
        }
        if (preg_match('/\G(NULL|0x[0-9a-fA-F]+|-?[0-9]+(?:\.[0-9]+)?)(?=[\s,)])/A', $sql, $m, 0, $offset)) {
            $offset += strlen($m[0]);
            if ($m[0] === 'NULL') {
                return null;
            }
            if (str_starts_with($m[0], '0x')) {
                $hex = substr($m[0], 2);
                if (strlen($hex) % 2 !== 0) {
                    $this->invalid();
                }

                return hex2bin($hex);
            }

            return $m[0];
        }
        $this->invalid();
    }

    public static function compareInteger(string $a, string $b): int
    {
        return strlen($a) <=> strlen($b) ?: strcmp($a, $b);
    }

    private function invalid(): never
    {
        throw new BackupSafetyException('Formato SQL no admitido o incompleto (línea aproximada '.$this->lineNumber.'). Genere una nueva copia SQL con esta versión de Asovec. No se ha ejecutado el SQL.');
    }
}
