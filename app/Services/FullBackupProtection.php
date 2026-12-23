<?php

namespace App\Services;

/** Authenticated streaming envelope around a complete ZIP. No APP_KEY in the envelope.
 * v1: magic (8), plaintext length (uint32 big-endian), secretstream header,
 * then fixed 1 MiB plaintext records (+17 bytes authentication overhead).
 * All records authenticate the complete header; the last must have FINAL tag.
 */
final class FullBackupProtection
{
    public const MAGIC = 'ASOVECZ1';

    public const CHUNK = 1048576;

    public const MAX_PLAIN = 1094713344; // ZIP archive limit, including metadata/overhead.

    public const MAX_ENVELOPE = self::MAX_PLAIN + 65536;

    public static function newCode(): string
    {
        return bin2hex(random_bytes(32));
    }

    private static function raw(#[\SensitiveParameter] string $code): string
    {
        if (! preg_match('/\A[a-fA-F0-9]{64}\z/D', $code)) {
            throw new BackupSafetyException('Introduzca el código de recuperación de 64 caracteres hexadecimales.');
        }

        return hex2bin($code);
    }

    public static function signingKey(#[\SensitiveParameter] string $code): string
    {
        return hash_hmac('sha256', 'asovec-protected-signing-v1', self::raw($code));
    }

    private static function encryptionKey(#[\SensitiveParameter] string $code): string
    {
        if (! function_exists('sodium_crypto_secretstream_xchacha20poly1305_init_push')) {
            throw new BackupSafetyException('La extensión PHP sodium es necesaria para las copias protegidas.');
        }

        return hash_hmac('sha256', 'asovec-protected-encryption-v1', self::raw($code), true);
    }

    public static function isProtected(string $path): bool
    {
        $f = self::input($path);
        try {
            return fread($f, strlen(self::MAGIC)) === self::MAGIC;
        } finally {
            fclose($f);
        }
    }

    private static function input(string $path)
    {
        if (is_link($path) || ! is_file($path) || ! is_resource($f = @fopen($path, 'rb'))) {
            throw new BackupSafetyException('Archivo de copia no regular o inaccesible.');
        }

        return $f;
    }

    private static function read($f, int $n): string
    {
        $data = '';
        while (strlen($data) < $n) {
            $chunk = fread($f, $n - strlen($data));
            if ($chunk === false || $chunk === '') {
                throw new BackupSafetyException('Copia protegida truncada o ilegible.');
            }
            $data .= $chunk;
        }

        return $data;
    }

    private static function write($f, string $data): void
    {
        while ($data !== '') {
            $n = fwrite($f, $data);
            if (! is_int($n) || $n <= 0) {
                throw new BackupSafetyException('No se pudo escribir la copia protegida.');
            }
            $data = substr($data, $n);
        }
    }

    private static function eof($f): void
    {
        if (fread($f, 1) !== '' || ! feof($f)) {
            throw new BackupSafetyException('La copia contiene datos adicionales o cambió durante la lectura.');
        }
    }

    private static function output(string $path, callable $operation): void
    {
        $mask = umask(0077);
        try {
            $f = @fopen($path, 'xb');
        } finally {
            umask($mask);
        }
        if (! is_resource($f)) {
            throw new BackupSafetyException('No se pudo reservar el archivo privado sin sobrescribir.');
        }
        $ok = false;
        try {
            if (! chmod($path, 0600)) {
                throw new BackupSafetyException('No se pudieron proteger los permisos del archivo.');
            }
            $operation($f);
            if (! fflush($f) || (function_exists('fsync') && ! fsync($f))) {
                throw new BackupSafetyException('No se pudo guardar íntegramente el archivo.');
            }
            $ok = true;
        } finally {
            fclose($f);
            if (! $ok) {
                @unlink($path);
            }
        }
    }

    public static function encrypt(string $source, string $output, #[\SensitiveParameter] string $code): void
    {
        $key = self::encryptionKey($code);
        $in = self::input($source);
        try {
            $size = fstat($in)['size'] ?? 0;
            if ($size <= 0 || $size > self::MAX_PLAIN) {
                throw new BackupSafetyException('Tamaño ZIP fuera de los límites de protección.');
            }
            [$state, $header] = sodium_crypto_secretstream_xchacha20poly1305_init_push($key);
            $aad = self::MAGIC.pack('N', $size).$header;
            self::output($output, static function ($out) use ($in, $size, $aad, &$state): void {
                self::write($out, $aad);
                for ($remaining = $size; $remaining > 0; $remaining -= $n) {
                    $n = min(self::CHUNK, $remaining);
                    $tag = $n === $remaining ? SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL : SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_MESSAGE;
                    self::write($out, sodium_crypto_secretstream_xchacha20poly1305_push($state, self::read($in, $n), $aad, $tag));
                }
                self::eof($in);
            });
        } finally {
            fclose($in);
            sodium_memzero($key);
            if (isset($state)) {
                sodium_memzero($state);
            }
        }
    }

    public static function decrypt(string $source, string $output, #[\SensitiveParameter] string $code, int $maxPlain = self::MAX_PLAIN): void
    {
        $key = self::encryptionKey($code);
        $in = self::input($source);
        try {
            $aad = self::read($in, 12 + SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_HEADERBYTES);
            $size = unpack('Nsize', substr($aad, 8, 4))['size'];
            if (substr($aad, 0, 8) !== self::MAGIC || $size <= 0 || $size > min(self::MAX_PLAIN, $maxPlain)) {
                throw new BackupSafetyException('Formato o tamaño de copia protegida no admitido.');
            }
            $overhead = SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_ABYTES;
            $records = intdiv($size + self::CHUNK - 1, self::CHUNK);
            if ((fstat($in)['size'] ?? 0) !== strlen($aad) + $size + $records * $overhead) {
                throw new BackupSafetyException('Longitud de copia protegida incorrecta.');
            }
            $state = sodium_crypto_secretstream_xchacha20poly1305_init_pull(substr($aad, 12), $key);
            self::output($output, static function ($out) use ($in, $size, $aad, $overhead, &$state): void {
                for ($remaining = $size; $remaining > 0; $remaining -= $n) {
                    $n = min(self::CHUNK, $remaining);
                    $result = sodium_crypto_secretstream_xchacha20poly1305_pull($state, self::read($in, $n + $overhead), $aad);
                    $expected = $n === $remaining ? SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL : SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_MESSAGE;
                    if ($result === false || strlen($result[0]) !== $n || $result[1] !== $expected) {
                        throw new BackupSafetyException('Código incorrecto o copia protegida manipulada.');
                    }
                    self::write($out, $result[0]);
                }
                self::eof($in);
            });
        } finally {
            fclose($in);
            sodium_memzero($key);
            if (isset($state)) {
                sodium_memzero($state);
            }
        }
    }
}
