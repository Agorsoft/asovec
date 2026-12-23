<?php

namespace App\Console\Commands;

use App\Services\WebRestoreGate;
use App\Support\MemberPhoto;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

class PrivatizeMemberPhotos extends Command
{
    protected $signature = 'asovec:photos-private {--apply : Realizar el traslado (requiere mantenimiento)}';

    protected $description = 'Verificar y trasladar las fotos públicas de socios al almacenamiento privado';

    public function handle(): int
    {
        $apply = (bool) $this->option('apply');
        if ($apply && ! app()->isDownForMaintenance()) {
            $this->error('Active el mantenimiento (php artisan down) antes del traslado.');

            return self::FAILURE;
        }

        $lock = null;
        $webLock = null;
        try {
            $disk = Storage::disk(MemberPhoto::DISK);
            $root = $disk->path('');
            if ($apply) {
                $webLock = WebRestoreGate::lock('http', LOCK_EX);
                if (! $webLock || WebRestoreGate::active() || is_file(storage_path('app/private/asovec-backups/.restore-pending.json')) || ! app()->isDownForMaintenance()) {
                    throw new RuntimeException('Hay peticiones, una restauración o un cambio de mantenimiento en curso.');
                }
                if (is_link(rtrim($root, DIRECTORY_SEPARATOR)) || (! is_dir($root) && ! mkdir($root, 0700, true) && ! is_dir($root))) {
                    throw new RuntimeException('No se pudo crear el directorio privado.');
                }
                $lock = fopen($root.'/.migration.lock', 'c');
                if (! $lock || ! flock($lock, LOCK_EX | LOCK_NB)) {
                    throw new RuntimeException('Ya hay un traslado en curso.');
                }
            }

            $files = $this->publicFiles();
            $references = [];
            $errors = 0;
            $already = 0;
            foreach (DB::table('members')->whereNotNull('photo_path')->orderBy('id')->get(['id', 'photo_path']) as $row) {
                $path = $row->photo_path;
                if ($path === '') {
                    continue;
                }
                if (MemberPhoto::validPath($path) && $disk->exists($path)) {
                    $privateFile = $disk->path($path);
                    if (is_file($privateFile) && ! is_link($privateFile) && MemberPhoto::mime($privateFile)) {
                        $already++;

                        continue;
                    }
                    $this->error('Referencia privada no válida: socio ID '.$row->id);
                    $errors++;

                    continue;
                }
                if (! isset($files[$path])) {
                    $this->error('Referencia sin archivo válido: socio ID '.$row->id);
                    $errors++;

                    continue;
                }
                $references[$path][] = $row->id;
            }

            $linked = 0;
            $orphans = 0;
            foreach ($files as $old => $sources) {
                try {
                    $source = $sources[0];
                    $hash = hash_file('sha256', $source);
                    if ($hash === false) {
                        throw new RuntimeException('No se pudo calcular SHA-256.');
                    }
                    foreach ($sources as $copy) {
                        if (hash_file('sha256', $copy) !== $hash) {
                            throw new RuntimeException('Copias públicas diferentes para una misma ruta.');
                        }
                    }
                    $mime = MemberPhoto::mime($source);
                    $extension = $mime ? MemberPhoto::extension($mime) : null;
                    $ids = $references[$old] ?? [];
                    $key = hash('sha256', $old.'|'.$hash);
                    $target = $extension ? MemberPhoto::DIRECTORY.'/private-'.$key.'.'.$extension : null;
                    $recovered = $target && $disk->exists($target) && hash_file('sha256', $disk->path($target)) === $hash && DB::table('members')->where('photo_path', $target)->exists();
                    if ($ids && ! $target) {
                        throw new RuntimeException('El archivo vinculado no tiene un formato de imagen reconocido.');
                    }
                    if ($ids || $recovered) {
                        $linked++;
                    } else {
                        $orphans++;
                        $target = 'orphans/'.$key.'/'.basename($old);
                    }
                    if (! $apply) {
                        continue;
                    }
                    $this->copyVerified($source, $disk->path($target), $hash);
                    if ($ids) {
                        DB::transaction(function () use ($ids, $old, $target): void {
                            $count = DB::table('members')->whereIn('id', $ids)->where('photo_path', $old)->update(['photo_path' => $target]);
                            if ($count !== count($ids)) {
                                throw new RuntimeException('Las referencias cambiaron durante el traslado.');
                            }
                        });
                    }
                    if (DB::table('members')->where('photo_path', $old)->exists()) {
                        throw new RuntimeException('Todavía existen referencias a la ruta pública.');
                    }
                    foreach ($sources as $copy) {
                        if (hash_file('sha256', $copy) !== $hash || hash_file('sha256', $disk->path($target)) !== $hash || ! unlink($copy)) {
                            throw new RuntimeException('No se pudo retirar una copia pública de forma segura.');
                        }
                    }
                } catch (Throwable $exception) {
                    $this->error('Archivo no completado: '.basename($old).' — '.$exception->getMessage());
                    $errors++;
                }
            }

            $this->info(($apply ? 'Traslado' : 'Diagnóstico (sin cambios)').':');
            $this->line('Archivos vinculados: '.$linked);
            $this->line('Archivos huérfanos: '.$orphans);
            $this->line('Referencias ya privadas: '.$already);
            $this->line('Errores: '.$errors);

            return $errors ? self::FAILURE : self::SUCCESS;
        } catch (Throwable $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        } finally {
            if (is_resource($lock)) {
                fclose($lock);
            }
            WebRestoreGate::unlock($webLock);
        }
    }

    private function publicFiles(): array
    {
        $roots = [Storage::disk('public')->path(MemberPhoto::DIRECTORY), public_path('storage/'.MemberPhoto::DIRECTORY)];
        $files = [];
        foreach ($roots as $root) {
            if (! file_exists($root) && ! is_link($root)) {
                continue;
            }
            if (! is_dir($root) || is_link($root)) {
                throw new RuntimeException('Directorio de fotos público inesperado: '.$root);
            }
            foreach (new \FilesystemIterator($root) as $entry) {
                if ($entry->isLink() || ! $entry->isFile()) {
                    throw new RuntimeException('Entrada pública no regular: '.$entry->getFilename());
                }
                $path = MemberPhoto::DIRECTORY.'/'.$entry->getFilename();
                $real = $entry->getRealPath();
                if ($real === false) {
                    throw new RuntimeException('No se pudo resolver una foto pública.');
                }
                if (! in_array($real, $files[$path] ?? [], true)) {
                    $files[$path][] = $real;
                }
            }
        }

        return $files;
    }

    private function copyVerified(string $source, string $target, string $hash): void
    {
        if (is_file($target)) {
            if (is_link($target) || hash_file('sha256', $target) !== $hash) {
                throw new RuntimeException('El destino existente no coincide con la fotografía.');
            }

            return;
        }
        $directory = dirname($target);
        if (! is_dir($directory) && ! mkdir($directory, 0700, true) && ! is_dir($directory)) {
            throw new RuntimeException('No se pudo crear el directorio de destino.');
        }
        $temp = tempnam($directory, '.photo-');
        if ($temp === false) {
            throw new RuntimeException('No se pudo crear el archivo temporal.');
        }
        try {
            if (! copy($source, $temp) || ! chmod($temp, 0600) || hash_file('sha256', $temp) !== $hash || ! rename($temp, $target)) {
                throw new RuntimeException('La copia privada no se pudo verificar.');
            }
        } finally {
            if (is_file($temp)) {
                unlink($temp);
            }
        }
    }
}
