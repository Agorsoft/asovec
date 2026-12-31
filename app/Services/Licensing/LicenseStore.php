<?php

namespace App\Services\Licensing;

/**
 * Installation-local state outside the public disk and portable business backups.
 * All reads and writes are coordinated by the caller through exclusive().
 */
final class LicenseStore
{
    private const IDENTITY = 'installation.id';

    private const TOKEN = 'license.txt';

    private const CLOCK = 'last-seen';

    public function __construct(private readonly string $directory) {}

    public function exclusive(callable $operation): mixed
    {
        $this->prepareDirectory();
        $path = $this->directory.'/license.lock';
        $this->assertRegularOrAbsent($path);
        $lock = @fopen($path, 'c+b');

        if (! is_resource($lock)) {
            throw new LicenseStorageException('No se pudo abrir el bloqueo de licencias.');
        }

        try {
            if (! @chmod($path, 0600) || ! flock($lock, LOCK_EX)) {
                throw new LicenseStorageException('No se pudo proteger o bloquear el almacenamiento.');
            }

            return $operation();
        } finally {
            fclose($lock);
        }
    }

    public function identity(): string
    {
        $id = $this->read(self::IDENTITY, 32);

        if ($id === null) {
            if ($this->read(self::TOKEN, LicenseVerifier::MAX_TOKEN_BYTES) !== null
                || $this->read(self::CLOCK, 12) !== null) {
                throw new LicenseStorageException('Falta el identificador de una instalación existente.');
            }

            $id = bin2hex(random_bytes(16));
            $this->write(self::IDENTITY, $id);
        }

        if (preg_match('/\A[0-9a-f]{32}\z/', $id) !== 1) {
            throw new LicenseStorageException('Identificador de instalación dañado.');
        }

        return $id;
    }

    public function token(): ?string
    {
        return $this->read(self::TOKEN, LicenseVerifier::MAX_TOKEN_BYTES);
    }

    public function saveToken(string $token): void
    {
        $this->write(self::TOKEN, $token);
    }

    public function lastSeen(): ?int
    {
        $value = $this->read(self::CLOCK, 12);

        if ($value === null) {
            return null;
        }

        if (preg_match('/\A[1-9][0-9]{0,11}\z/', $value) !== 1
            || (int) $value > 253402300799) {
            throw new LicenseStorageException('Registro de tiempo de licencia dañado.');
        }

        return (int) $value;
    }

    public function recordSeen(int $now): void
    {
        $previous = $this->lastSeen();

        // Avoid a disk write for every web request. Never move the marker back.
        if ($previous === null || $now >= $previous + 60) {
            $this->write(self::CLOCK, (string) $now);
        }
    }

    private function prepareDirectory(): void
    {
        if (is_link($this->directory)
            || (! is_dir($this->directory) && ! @mkdir($this->directory, 0700, true) && ! is_dir($this->directory))) {
            throw new LicenseStorageException('Directorio de licencias no disponible.');
        }

        if (is_link($this->directory) || ! @chmod($this->directory, 0700)) {
            throw new LicenseStorageException('No se pudieron proteger los permisos del directorio.');
        }
    }

    private function assertRegularOrAbsent(string $path): void
    {
        clearstatcache(true, $path);

        if (is_link($path) || (file_exists($path) && ! is_file($path))) {
            throw new LicenseStorageException('Archivo de licencias no regular.');
        }
    }

    private function read(string $name, int $max): ?string
    {
        $path = $this->directory.'/'.$name;
        $this->assertRegularOrAbsent($path);

        if (! file_exists($path)) {
            return null;
        }

        $data = @file_get_contents($path, false, null, 0, $max + 1);

        if (! is_string($data) || strlen($data) > $max) {
            throw new LicenseStorageException('Archivo de licencias no legible o demasiado grande.');
        }

        return $data;
    }

    private function write(string $name, string $data): void
    {
        $path = $this->directory.'/'.$name;
        $this->assertRegularOrAbsent($path);
        $partial = $this->directory.'/.partial-'.bin2hex(random_bytes(16));
        $handle = @fopen($partial, 'xb');

        if (! is_resource($handle)) {
            throw new LicenseStorageException('No se pudo reservar el archivo de licencia.');
        }

        try {
            if (! @chmod($partial, 0600)
                || fwrite($handle, $data) !== strlen($data)
                || ! fflush($handle)) {
                throw new LicenseStorageException('No se pudo guardar el archivo de licencia.');
            }

            fclose($handle);
            $handle = null;

            if (! @rename($partial, $path)) {
                throw new LicenseStorageException('No se pudo publicar el archivo de licencia.');
            }
        } finally {
            if (is_resource($handle)) {
                fclose($handle);
            }

            if (is_file($partial)) {
                @unlink($partial);
            }
        }
    }
}
