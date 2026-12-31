<?php

namespace App\Services\Licensing;

use JsonException;

final class LicenseVerifier
{
    public const PREFIX = 'AV1';

    public const SIGNATURE_CONTEXT = "AsoVec-License-V1\0";

    public const MAX_TOKEN_BYTES = 4096;

    public const CLOCK_TOLERANCE = 300;

    private const MAX_TIMESTAMP = 253402300799;

    private const FIELDS = [
        'version', 'product', 'key_id', 'license_id', 'holder', 'domain',
        'installation_id', 'type', 'issued_at', 'expires_at',
    ];

    public function __construct(private readonly array $publicKeys) {}

    public static function supported(): bool
    {
        return extension_loaded('sodium')
            && function_exists('sodium_crypto_sign_verify_detached');
    }

    public static function keyId(string $rawPublicKey): string
    {
        return substr(hash('sha256', $rawPublicKey), 0, 16);
    }

    public static function encode(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    private static function decode(string $part): ?string
    {
        if (preg_match('/\A[A-Za-z0-9_-]+\z/', $part) !== 1) {
            return null;
        }

        $bytes = base64_decode(strtr($part, '-_', '+/'), true);

        return is_string($bytes) && self::encode($bytes) === $part ? $bytes : null;
    }

    public function verify(
        string $token,
        string $domain,
        string $installationId,
        int $now,
        ?int $lastSeen = null,
    ): LicenseResult {
        if (! self::supported()) {
            return new LicenseResult(LicenseStatus::Unsupported);
        }

        if (LicenseDomain::normalize($domain) !== $domain
            || preg_match('/\A[0-9a-f]{32}\z/', $installationId) !== 1) {
            return new LicenseResult(LicenseStatus::ConfigurationError);
        }

        if (strlen($token) > self::MAX_TOKEN_BYTES) {
            return new LicenseResult(LicenseStatus::Invalid);
        }

        $parts = explode('.', trim($token, " \t\r\n"));

        if (count($parts) !== 3 || $parts[0] !== self::PREFIX) {
            return new LicenseResult(LicenseStatus::Invalid);
        }

        $payload = self::decode($parts[1]);
        $signature = self::decode($parts[2]);

        if ($payload === null || strlen($payload) > 2048
            || $signature === null || strlen($signature) !== SODIUM_CRYPTO_SIGN_BYTES) {
            return new LicenseResult(LicenseStatus::Invalid);
        }

        try {
            $claims = json_decode($payload, true, 8, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return new LicenseResult(LicenseStatus::Invalid);
        }

        // Unverified data is used only to select a trusted public key.
        $keyId = is_array($claims) ? ($claims['key_id'] ?? null) : null;

        if (! is_string($keyId) || preg_match('/\A[0-9a-f]{16}\z/', $keyId) !== 1) {
            return new LicenseResult(LicenseStatus::Invalid);
        }

        if (! array_key_exists($keyId, $this->publicKeys)) {
            return new LicenseResult(LicenseStatus::Untrusted);
        }

        $hex = $this->publicKeys[$keyId];

        if (! is_string($hex) || preg_match('/\A[0-9a-f]{64}\z/', $hex) !== 1) {
            return new LicenseResult(LicenseStatus::ConfigurationError);
        }

        $publicKey = hex2bin($hex);

        if ($publicKey === false || self::keyId($publicKey) !== $keyId) {
            return new LicenseResult(LicenseStatus::ConfigurationError);
        }

        if (! sodium_crypto_sign_verify_detached($signature, self::SIGNATURE_CONTEXT.$parts[1], $publicKey)
            || ! self::validClaims($claims)) {
            return new LicenseResult(LicenseStatus::Invalid);
        }

        if (! hash_equals($domain, $claims['domain'])) {
            return new LicenseResult(LicenseStatus::DomainMismatch, $claims);
        }

        if (! hash_equals($installationId, $claims['installation_id'])) {
            return new LicenseResult(LicenseStatus::InstallationMismatch, $claims);
        }

        if ($claims['issued_at'] > $now + self::CLOCK_TOLERANCE) {
            return new LicenseResult(LicenseStatus::NotYetValid, $claims);
        }

        if ($claims['type'] === 'trial') {
            if ($lastSeen !== null && $now < $lastSeen - self::CLOCK_TOLERANCE) {
                return new LicenseResult(LicenseStatus::ClockRollback, $claims);
            }

            if ($now >= $claims['expires_at']) {
                return new LicenseResult(LicenseStatus::Expired, $claims);
            }
        }

        return new LicenseResult(LicenseStatus::Valid, $claims);
    }

    private static function validClaims(array $claims): bool
    {
        if (count($claims) !== count(self::FIELDS)
            || array_diff(self::FIELDS, array_keys($claims)) !== []
            || $claims['version'] !== 1
            || $claims['product'] !== 'AsoVec'
            || ! is_string($claims['license_id'])
            || preg_match('/\AAV-[A-Z0-9][A-Z0-9-]{2,60}\z/', $claims['license_id']) !== 1
            || ! is_string($claims['holder'])
            || strlen($claims['holder']) > 200
            || trim($claims['holder']) !== $claims['holder']
            || $claims['holder'] === ''
            || preg_match('/\p{C}/u', $claims['holder']) !== 0
            || ! is_string($claims['domain'])
            || LicenseDomain::normalize($claims['domain']) !== $claims['domain']
            || ! is_string($claims['installation_id'])
            || preg_match('/\A[0-9a-f]{32}\z/', $claims['installation_id']) !== 1
            || ! self::validTimestamp($claims['issued_at'])) {
            return false;
        }

        return match ($claims['type']) {
            'permanent' => $claims['expires_at'] === null,
            'trial' => self::validTimestamp($claims['expires_at'])
                && $claims['expires_at'] > $claims['issued_at'],
            default => false,
        };
    }

    private static function validTimestamp(mixed $value): bool
    {
        return is_int($value) && $value > 0 && $value <= self::MAX_TIMESTAMP;
    }
}
