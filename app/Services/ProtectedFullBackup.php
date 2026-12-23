<?php

namespace App\Services;

use ZipArchive;

/** Protect an existing verified local ZIP without sharing the installation key. */
final class ProtectedFullBackup
{
    public function __construct(private DatabaseBackup $backups, private FullBackup $full) {}

    public static function validName(string $name): bool
    {
        return preg_match('/\Aasovec-completa-[0-9]{8}-[0-9]{6}-[a-f0-9]{16}-[a-f0-9]{16}\.asovec\z/D', $name) === 1;
    }

    /** Listing is not cryptographic verification: the recovery code is not retained. */
    public function path(string $name): ?string
    {
        if (! self::validName($name)) {
            return null;
        }
        $path = $this->backups->directory().'/'.$name;
        clearstatcache(true, $path);
        if (is_link($path) || ! is_file($path) || (fileperms($path) & 0777) !== 0600
            || filesize($path) <= 36 || filesize($path) > FullBackupProtection::MAX_ENVELOPE) {
            return null;
        }
        try {
            return FullBackupProtection::isProtected($path) ? $path : null;
        } catch (\Throwable) {
            return null;
        }
    }

    public function listing(): array
    {
        $files = [];
        foreach (glob($this->backups->directory().'/asovec-completa-*.asovec') ?: [] as $path) {
            $name = basename($path);
            if ($this->path($name) !== null) {
                $files[] = ['name' => $name, 'bytes' => filesize($path), 'date' => filemtime($path)];
            }
        }
        usort($files, fn ($a, $b) => [$b['date'], $b['name']] <=> [$a['date'], $a['name']]);

        return $files;
    }

    public function delete(string $name): bool
    {
        return $this->backups->exclusive(function () use ($name): bool {
            $path = $this->path($name);

            return $path !== null && unlink($path);
        });
    }

    public function protect(string $name, #[\SensitiveParameter] string $code): string
    {
        $signingKey = FullBackupProtection::signingKey($code);

        return $this->backups->exclusive(function () use ($name, $code, $signingKey): string {
            $source = $this->full->path($name);
            if ($source === null) {
                throw new BackupSafetyException('Copia ZIP local inexistente.');
            }
            $localKey = DatabaseBackupManifest::key();
            $directory = $this->backups->directory();
            $scratch = $directory.'/.full-protect-'.bin2hex(random_bytes(16));
            if (! mkdir($scratch, 0700)) {
                throw new BackupSafetyException('No se pudo preparar el espacio privado de protección.');
            }
            $copy = $scratch.'/resigned.zip';
            $encrypted = $scratch.'/protected.partial';
            $check = $scratch.'/check.zip';
            $zip = null;
            try {
                $input = @fopen($source, 'rb');
                if (! is_resource($input)) {
                    throw new BackupSafetyException('No se pudo leer el ZIP local.');
                }
                try {
                    $size = fstat($input)['size'] ?? 0;
                    $hash = hash_file('sha256', $source);
                    if ($size <= 0 || $size > FullBackupProtection::MAX_PLAIN || ! is_string($hash)) {
                        throw new BackupSafetyException('Tamaño o huella ZIP inválidos.');
                    }
                    FullBackupImportFiles::copyVerified($input, $copy, ['bytes' => $size, 'sha256' => $hash]);
                } finally {
                    fclose($input);
                }
                $manifest = FullBackupArchive::verify($copy, $localKey);
                $zip = new ZipArchive;
                if ($zip->open($copy, ZipArchive::CHECKCONS) !== true) {
                    $zip = null;
                    throw new BackupSafetyException('No se pudo preparar el ZIP protegido.');
                }
                $sidecar = 'database/'.$manifest['sql_name'].'.json';
                $data = json_decode($zip->getFromName($sidecar, 16385), true, 16, JSON_THROW_ON_ERROR);
                $old = $data['hmac'] ?? null;
                unset($data['hmac']);
                if (! is_string($old) || ! hash_equals(DatabaseBackupManifest::sign($data, $localKey), $old)) {
                    throw new BackupSafetyException('Manifiesto SQL local no autenticado.');
                }
                $data['hmac'] = DatabaseBackupManifest::sign($data, $signingKey);
                $new = json_encode($data, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT);
                $manifest['entries'][$sidecar] = ['bytes' => strlen($new), 'sha256' => hash('sha256', $new)];
                foreach ([$sidecar => $new, 'manifest.json' => FullBackupArchive::seal($manifest, $signingKey)] as $entry => $bytes) {
                    if (! $zip->addFromString($entry, $bytes) || ! $zip->setExternalAttributesName($entry, ZipArchive::OPSYS_UNIX, 0100600 << 16)) {
                        throw new BackupSafetyException('No se pudieron firmar los manifiestos con la clave independiente.');
                    }
                }
                $closed = $zip->close();
                $zip = null;
                if (! $closed || ! chmod($copy, 0600) || FullBackupArchive::verify($copy, $signingKey) !== $manifest) {
                    throw new BackupSafetyException('No se pudo verificar el ZIP con firma independiente.');
                }
                FullBackupProtection::encrypt($copy, $encrypted, $code);
                FullBackupProtection::decrypt($encrypted, $check, $code);
                if (! hash_equals(hash_file('sha256', $copy), hash_file('sha256', $check))) {
                    throw new BackupSafetyException('No se pudo verificar el cifrado completo.');
                }
                $output = $directory.'/'.substr($name, 0, -4).'-'.bin2hex(random_bytes(8)).'.asovec';
                if (! @link($encrypted, $output)) {
                    throw new BackupSafetyException('No se pudo publicar la copia protegida sin sobrescribir.');
                }

                return $output;
            } finally {
                if ($zip instanceof ZipArchive) {
                    $zip->close();
                }
                foreach ([$copy, $encrypted, $check] as $path) {
                    if (is_file($path) || is_link($path)) {
                        @unlink($path);
                    }
                }
                @rmdir($scratch);
            }
        });
    }
}
