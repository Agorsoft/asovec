<?php

namespace App\Services;

/** Canonical JSON comparison: preserves numeric lexemes and rejects duplicate object keys. */
final class PortableBackupJson
{
    public static function canonical(string $json): string
    {
        try {
            // First validate syntax, Unicode and depth using the native parser.
            json_decode($json, false, 128, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
            $offset = 0;
            $result = self::value($json, $offset, 0);
            if (trim(substr($json, $offset), " \r\n\t") !== '') {
                throw new \RuntimeException;
            }

            return $result;
        } catch (\Throwable) {
            throw new BackupSafetyException('Valor JSON no compatible o con claves duplicadas.');
        }
    }

    private static function token(string $json, int &$offset): string
    {
        if (! preg_match('~\G[ \r\n\t]*("(?:[^"\\\\]|\\\\.)*"|[{}\[\]:,]|true|false|null|-?(?:0|[1-9][0-9]*)(?:\.[0-9]+)?(?:[eE][+-]?[0-9]+)?)~s', $json, $match, 0, $offset)) {
            throw new \RuntimeException;
        }
        $offset += strlen($match[0]);

        return $match[1];
    }

    private static function value(string $json, int &$offset, int $depth): string
    {
        if ($depth >= 128) {
            throw new \RuntimeException;
        }
        $token = self::token($json, $offset);
        if ($token === '{') {
            $parts = [];
            $key = self::token($json, $offset);
            if ($key === '}') {
                return '{}';
            }
            while (true) {
                if (! str_starts_with($key, '"')) {
                    throw new \RuntimeException;
                }
                $key = self::string($key);
                if (array_key_exists($key, $parts) || self::token($json, $offset) !== ':') {
                    throw new \RuntimeException;
                }
                $parts[$key] = self::value($json, $offset, $depth + 1);
                $separator = self::token($json, $offset);
                if ($separator === '}') {
                    break;
                }
                if ($separator !== ',') {
                    throw new \RuntimeException;
                }
                $key = self::token($json, $offset);
            }
            ksort($parts, SORT_STRING);
            $items = [];
            foreach ($parts as $key => $value) {
                $items[] = $key.':'.$value;
            }

            return '{'.implode(',', $items).'}';
        }
        if ($token === '[') {
            $parts = [];
            $saved = $offset;
            if (self::token($json, $offset) === ']') {
                return '[]';
            }
            $offset = $saved;
            while (true) {
                $parts[] = self::value($json, $offset, $depth + 1);
                $separator = self::token($json, $offset);
                if ($separator === ']') {
                    break;
                }
                if ($separator !== ',') {
                    throw new \RuntimeException;
                }
            }

            return '['.implode(',', $parts).']';
        }
        if (str_starts_with($token, '"')) {
            return self::string($token);
        }
        if (in_array($token, ['}', ']', ':', ','], true)) {
            throw new \RuntimeException;
        }

        return $token;
    }

    private static function string(string $token): string
    {
        return json_encode(json_decode($token, true, 16, JSON_THROW_ON_ERROR), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
