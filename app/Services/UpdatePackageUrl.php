<?php

namespace App\Services;

use RuntimeException;

/** Downloads only directly addressed public HTTPS packages; no credentials or redirects. */
final class UpdatePackageUrl
{
    public static function host(string $url, ?string $checksum): string
    {
        if (! is_string($checksum) || ! preg_match('/\A[0-9a-f]{64}\z/i', $checksum)) {
            throw new RuntimeException('La descarga HTTPS requiere el SHA256 facilitado por el distribuidor.');
        }
        if (strlen($url) > 2048 || preg_match('/[\x00-\x20\x7f\\\\]/', $url) || ! preg_match('~\Ahttps://~i', $url)) {
            throw new RuntimeException('Se requiere una URL HTTPS pública directa.');
        }
        $parts = parse_url($url);
        $host = strtolower($parts['host'] ?? '');
        if (! is_array($parts) || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment']) || ($parts['port'] ?? 443) !== 443
            || ! preg_match('/\A(?=.{1,253}\z)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z](?:[a-z0-9-]{0,61}[a-z0-9])?\z/', $host)
            || ! str_ends_with(strtolower($parts['path'] ?? ''), '.zip')) {
            throw new RuntimeException('Use una URL HTTPS pública directa a un ZIP, sin credenciales, parámetros ni redirecciones.');
        }

        return $host;
    }

    /** Fail closed on mixed public/private DNS answers. IPv4 only, deliberately. */
    public static function publicIpv4(array $addresses): string
    {
        if ($addresses === []) {
            throw new RuntimeException('No se pudo resolver el servidor público de actualización.');
        }
        foreach ($addresses as $address) {
            if (! is_string($address) || ! filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_GLOBAL_RANGE)
                || (int) explode('.', $address)[0] >= 224) {
                throw new RuntimeException('La URL de actualización no puede apuntar a una red privada o reservada.');
            }
        }

        return $addresses[0];
    }

    /** The caller owns a private empty stream and removes it on failure. */
    public static function download(string $url, ?string $checksum, $out, int $maxBytes): void
    {
        $host = self::host($url, $checksum);
        if (! extension_loaded('curl') || ! is_resource($out) || $maxBytes < 1) {
            throw new RuntimeException('La descarga requiere cURL de PHP y un destino privado válido.');
        }
        // Pin the validated DNS answer to the TLS connection, preventing a second
        // lookup from switching the destination to a private address. Do not use proxies.
        $ip = self::publicIpv4(gethostbynamel($host) ?: []);
        $curl = curl_init($url);
        if ($curl === false) {
            throw new RuntimeException('No se pudo iniciar la descarga HTTPS.');
        }
        $bytes = 0;
        $tooLarge = false;
        $hash = hash_init('sha256');
        try {
            $options = [
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_MAXREDIRS => 0,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_PROXY => '',
                CURLOPT_NOPROXY => '*',
                CURLOPT_RESOLVE => [$host.':443:'.$ip],
                CURLOPT_IPRESOLVE => CURL_IPRESOLVE_V4,
                CURLOPT_CONNECTTIMEOUT => 15,
                CURLOPT_TIMEOUT => 300,
                CURLOPT_NOSIGNAL => true,
                CURLOPT_MAXFILESIZE => $maxBytes,
                CURLOPT_FAILONERROR => true,
                CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use ($out, $maxBytes, &$bytes, &$tooLarge, $hash): int {
                    $length = strlen($chunk);
                    if ($length > $maxBytes - $bytes) {
                        $tooLarge = true;

                        return 0;
                    }
                    if (fwrite($out, $chunk) !== $length) {
                        return 0;
                    }
                    hash_update($hash, $chunk);
                    $bytes += $length;

                    return $length;
                },
            ];
            if (defined('CURLOPT_PROTOCOLS_STR')) {
                $options[CURLOPT_PROTOCOLS_STR] = 'HTTPS';
            } else {
                $options[CURLOPT_PROTOCOLS] = CURLPROTO_HTTPS;
            }
            if (! curl_setopt_array($curl, $options)) {
                throw new RuntimeException('No se pudo configurar la descarga HTTPS segura.');
            }
            $ok = curl_exec($curl);
            $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
            if ($tooLarge || curl_errno($curl) === CURLE_FILESIZE_EXCEEDED) {
                throw new RuntimeException('Paquete superior al límite de descarga.');
            }
            if ($status >= 300 && $status < 400) {
                throw new RuntimeException('No se permiten redirecciones. Use la URL HTTPS final del ZIP.');
            }
            if ($ok === false || $status !== 200 || curl_getinfo($curl, CURLINFO_PRIMARY_IP) !== $ip || $bytes < 1 || ! fflush($out)) {
                throw new RuntimeException('Descarga HTTPS no completada o no verificada.');
            }
            if (! hash_equals(strtolower($checksum), hash_final($hash))) {
                throw new RuntimeException('Checksum SHA256 incorrecto.');
            }
        } finally {
            curl_close($curl);
        }
    }
}
