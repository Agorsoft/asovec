<?php

namespace App\Services;

use RuntimeException;

final class UpdateHistory
{
    public function __construct(private string $directory) {}

    public function save(array $entry): void
    {
        $id = $entry['run_id'] ?? '';
        if (! is_string($id) || ! preg_match('/\A[a-zA-Z0-9_-]{1,80}\z/', $id)) {
            throw new RuntimeException('Identificador de historial inválido.');
        }
        if (! is_dir($this->directory) && ! mkdir($this->directory, 0700, true) && ! is_dir($this->directory)) {
            throw new RuntimeException('No se pudo crear el historial de actualizaciones.');
        }
        $path = $this->directory.'/'.$id.'.json';
        $temp = tempnam($this->directory, '.history-');
        if ($temp === false) {
            throw new RuntimeException('No se pudo preparar el registro de historial.');
        }
        try {
            $json = json_encode($entry, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR);
            if (file_put_contents($temp, $json, LOCK_EX) !== strlen($json) || ! rename($temp, $path)) {
                throw new RuntimeException('No se pudo guardar el historial.');
            }
        } finally {
            if (is_file($temp)) {
                unlink($temp);
            }
        }
    }

    public function recent(int $limit = 20): array
    {
        $entries = [];
        foreach (glob($this->directory.'/*.json') ?: [] as $path) {
            try {
                $entry = json_decode(file_get_contents($path), true, 16, JSON_THROW_ON_ERROR);
                if (is_array($entry) && is_string($entry['run_id'] ?? null)
                    && is_string($entry['started_at'] ?? null) && is_string($entry['status'] ?? null)
                    && is_string($entry['previous_version'] ?? '') && is_string($entry['package_version'] ?? '')) {
                    $entries[] = $entry;
                }
            } catch (\Throwable) {
                // A damaged record must not prevent the administration page from loading.
            }
        }
        usort($entries, fn (array $a, array $b): int => strcmp($b['started_at'], $a['started_at']));

        return array_slice($entries, 0, max(0, $limit));
    }
}
