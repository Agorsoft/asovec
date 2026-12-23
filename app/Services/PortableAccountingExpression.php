<?php

namespace App\Services;

/** Restricted SQL-expression reader for the four known generated accounting columns.
 * This is not a general SQL normalizer: unknown syntax is rejected, grouping and
 * string literals are preserved, and only associative AND is flattened. */
final class PortableAccountingExpression
{
    private int $position = 0;

    private function __construct(private array $tokens) {}

    public static function equivalent(string $actual, string $expected): bool
    {
        try {
            return self::parse($actual) === self::parse($expected);
        } catch (BackupSafetyException) {
            return false;
        }
    }

    private static function parse(string $sql): array
    {
        if (strlen($sql) > 1024) {
            self::invalid();
        }
        $tokens = [];
        $offset = 0;
        $sql = trim($sql);
        $pattern = <<<'REGEX'
~\G\s*(?:(?:_utf8mb4)?('(?:Manual|Cancelada)?')|`([a-z_]+)`|([a-z_]+)|(<>|=|\(|\)|1))~ix
REGEX;
        while ($offset < strlen($sql)) {
            if (! preg_match($pattern, $sql, $m, PREG_UNMATCHED_AS_NULL, $offset)) {
                self::invalid();
            }
            $offset += strlen($m[0]);
            if ($m[1] !== null) {
                $tokens[] = 'literal:'.$m[1];
            } elseif ($m[2] !== null || $m[3] !== null) {
                $word = strtolower($m[2] ?? $m[3]);
                if (in_array($word, ['status', 'source_type', 'parent_transaction_id', 'receipt_number'], true)) {
                    $tokens[] = 'column:'.$word;
                } elseif ($m[2] === null && in_array($word, ['case', 'when', 'then', 'else', 'end', 'and', 'is', 'not', 'null'], true)) {
                    $tokens[] = $word;
                } else {
                    self::invalid();
                }
            } else {
                $tokens[] = $m[4];
            }
        }
        if (count($tokens) > 100) {
            self::invalid();
        }
        $reader = new self($tokens);
        $tree = $reader->expression();
        if ($reader->peek() !== null) {
            self::invalid();
        }

        return $tree;
    }

    private function peek(): ?string
    {
        return $this->tokens[$this->position] ?? null;
    }

    private function take(string $token): bool
    {
        if ($this->peek() !== $token) {
            return false;
        }
        $this->position++;

        return true;
    }

    private function expect(string $token): void
    {
        if (! $this->take($token)) {
            self::invalid();
        }
    }

    private function expression(): array
    {
        $left = $this->predicate();
        while ($this->take('and')) {
            $right = $this->predicate();
            $left = ['and', ...($left[0] === 'and' ? array_slice($left, 1) : [$left]), ...($right[0] === 'and' ? array_slice($right, 1) : [$right])];
        }

        return $left;
    }

    private function predicate(): array
    {
        $left = $this->atom();
        if ($this->take('is')) {
            $not = $this->take('not');
            $this->expect('null');

            return [$not ? 'is not null' : 'is null', $left];
        }
        if ($this->take('=')) {
            return ['=', $left, $this->atom()];
        }
        if ($this->take('<>')) {
            return ['<>', $left, $this->atom()];
        }

        return $left;
    }

    private function atom(): array
    {
        if ($this->take('(')) {
            $tree = $this->expression();
            $this->expect(')');

            return $tree;
        }
        if ($this->take('case')) {
            $this->expect('when');
            $condition = $this->expression();
            $this->expect('then');
            $yes = $this->expression();
            $this->expect('else');
            $no = $this->expression();
            $this->expect('end');

            return ['case', $condition, $yes, $no];
        }
        $token = $this->peek();
        if ($token !== null && (str_starts_with($token, 'column:') || str_starts_with($token, 'literal:') || in_array($token, ['1', 'null'], true))) {
            $this->position++;

            return [$token];
        }
        self::invalid();
    }

    private static function invalid(): never
    {
        throw new BackupSafetyException('Expresión de columna contable no reconocida.');
    }
}
