<?php

namespace App\Services;

use RuntimeException;

final class AppVersion
{
    public const MANIFEST = 'config/asovec-version.json';

    /** Read data only, never execute PHP from an update package. */
    public static function read(string $path): ?string
    {
        if (! file_exists($path)) {
            return null;
        }

        $data = json_decode(file_get_contents($path), true, 16, JSON_THROW_ON_ERROR);
        $version = is_array($data) ? ($data['version'] ?? null) : null;
        if (! is_string($version) || ! preg_match('/\A(0|[1-9][0-9]{0,8})\.(0|[1-9][0-9]{0,8})\.(0|[1-9][0-9]{0,8})\z/', $version)) {
            throw new RuntimeException('Manifiesto de versión inválido: se espera X.Y.Z.');
        }

        return $version;
    }

    public static function installed(): ?string
    {
        return self::read(base_path(self::MANIFEST));
    }
}
