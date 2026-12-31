<?php

namespace App\Services\Licensing;

final class LicenseDomain
{
    /**
     * A license covers one exact DNS hostname, not a URL, IP or wildcard.
     * ASCII (including IDNA/Punycode) is the portable on-disk representation.
     */
    public static function normalize(string $host): ?string
    {
        $host = strtolower($host);

        if (str_ends_with($host, '.')) {
            $host = substr($host, 0, -1);
        }

        if (strlen($host) > 253
            || filter_var($host, FILTER_VALIDATE_IP) !== false
            || ! str_contains($host, '.')) {
            return null;
        }

        $labels = explode('.', $host);

        if (ctype_digit($labels[count($labels) - 1])) {
            return null;
        }

        foreach ($labels as $label) {
            if (preg_match('/\A[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\z/', $label) !== 1) {
                return null;
            }
        }

        return $host;
    }

    public static function fromUrl(string $url): ?string
    {
        $parts = parse_url($url);

        if (! is_array($parts)
            || ! in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true)
            || ! isset($parts['host'])
            || isset($parts['user'])
            || isset($parts['pass'])
            || isset($parts['query'])
            || isset($parts['fragment'])) {
            return null;
        }

        return self::normalize($parts['host']);
    }
}
