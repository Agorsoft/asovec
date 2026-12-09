<?php

namespace App\Services;

/** A short-lived encrypted envelope for the existing manifest authentication key.
 * The independently transported random code is the encryption key. No server state.
 */
final class BackupTransferCredential
{
    public const TTL = 3600;

    private const PREFIX = 'ASOVEC1.';

    private const AAD = 'asovec-sql-transfer-v1';

    public static function issue(#[\SensitiveParameter] string $key, string $manifestHash): array
    {
        if ($key === '' || strlen($key) > 256 || ! preg_match('/\A[a-f0-9]{64}\z/', $manifestHash)) {
            throw new BackupSafetyException('No se puede preparar la credencial de traslado.');
        }
        $code = random_bytes(32);
        $nonce = random_bytes(12);
        $expires = time() + self::TTL;
        $payload = json_encode(['key' => $key, 'manifest' => $manifestHash, 'expires' => $expires], JSON_THROW_ON_ERROR);
        $tag = '';
        $ciphertext = openssl_encrypt($payload, 'aes-256-gcm', $code, OPENSSL_RAW_DATA, $nonce, $tag, self::AAD, 16);
        if ($ciphertext === false || strlen($tag) !== 16) {
            throw new BackupSafetyException('No se pudo cifrar la credencial de traslado.');
        }

        return ['credential' => self::PREFIX.base64_encode($nonce.$tag.$ciphertext), 'code' => bin2hex($code), 'expires' => $expires];
    }

    public static function unlock(#[\SensitiveParameter] string $credential, #[\SensitiveParameter] string $code, string $manifestHash): string
    {
        $failure = 'Credencial de traslado incorrecta, caducada o no correspondiente a este manifiesto.';
        $credential = trim($credential);
        $code = trim($code);
        if (! str_starts_with($credential, self::PREFIX) || strlen($credential) > 1024 || ! preg_match('/\A[a-fA-F0-9]{64}\z/', $code)) {
            throw new BackupSafetyException($failure);
        }
        $raw = base64_decode(substr($credential, strlen(self::PREFIX)), true);
        if ($raw === false || strlen($raw) <= 28) {
            throw new BackupSafetyException($failure);
        }
        $payload = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', hex2bin($code), OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16), self::AAD);
        if ($payload === false) {
            throw new BackupSafetyException($failure);
        }
        try {
            $data = json_decode($payload, true, 4, JSON_THROW_ON_ERROR);
        } catch (\Throwable) {
            throw new BackupSafetyException($failure);
        }
        if (! is_array($data) || ! is_int($data['expires'] ?? null) || $data['expires'] <= time() || $data['expires'] > time() + self::TTL || ! is_string($data['manifest'] ?? null) || ! hash_equals($data['manifest'], $manifestHash) || ! is_string($data['key'] ?? null) || $data['key'] === '' || strlen($data['key']) > 256) {
            throw new BackupSafetyException($failure);
        }

        return $data['key'];
    }

    public static function manifestHash(string $path): string
    {
        if (is_link($path) || ! is_file($path) || filesize($path) > 16384 || ! is_string($hash = hash_file('sha256', $path))) {
            throw new BackupSafetyException('No se pudo identificar el manifiesto de la copia.');
        }

        return $hash;
    }
}
