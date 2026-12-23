<?php

namespace App\Services;

/** A short-lived confirmation bound to the exact uploaded bytes, owner, session and destination. */
final class FullBackupPreviewTicket
{
    public const TTL = 900;

    private static function signature(string $header, string $owner, string $session, string $target, string $sha, #[\SensitiveParameter] string $key): string
    {
        return hash_hmac('sha256', 'asovec-zip-preview-v1:'.json_encode([$header, $owner, $session, $target, $sha], JSON_THROW_ON_ERROR), $key);
    }

    public static function issue(string $owner, string $session, string $target, string $sha, #[\SensitiveParameter] string $key): string
    {
        $header = (time() + self::TTL).'.'.bin2hex(random_bytes(16));

        return $header.'.'.self::signature($header, $owner, $session, $target, $sha, $key);
    }

    public static function verify(string $ticket, string $owner, string $session, string $target, string $sha, #[\SensitiveParameter] string $key): string
    {
        if (! preg_match('/\A([0-9]{10})\.([a-f0-9]{32})\.([a-f0-9]{64})\z/', $ticket, $parts)
            || (int) $parts[1] < time() || (int) $parts[1] > time() + self::TTL
            || ! hash_equals(self::signature($parts[1].'.'.$parts[2], $owner, $session, $target, $sha, $key), $parts[3])) {
            throw new BackupSafetyException('Vista previa ZIP inválida, caducada o no correspondiente a este archivo, sesión o destino. Vuelva a verificar.');
        }

        return $parts[2];
    }
}
