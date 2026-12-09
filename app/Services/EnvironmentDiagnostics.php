<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;

/** Advisory checks, including a non-mutating detached Artisan --version probe. */
class EnvironmentDiagnostics
{
    public function __construct(private WebDatabaseRestore $restore) {}

    public function report(): array
    {
        $rows = [];
        $add = function (string $group, string $label, string $status, string $detail) use (&$rows): void {
            $rows[] = compact('group', 'label', 'status', 'detail');
        };
        $probe = function (string $group, string $label, callable $check, string $failure) use ($add): bool {
            try {
                $detail = $check();
                $add($group, $label, 'ok', $detail);

                return true;
            } catch (\Throwable) {
                // Native errors may contain paths, credentials or other sensitive information.
                $add($group, $label, 'error', $failure);

                return false;
            }
        };
        $general = 'Aplicación';
        $backup = 'Copias y restauración';
        $update = 'Actualizador';
        $limits = 'Límites y almacenamiento';
        $add($general, 'Sistema operativo', 'info', PHP_OS_FAMILY);
        $add($general, 'Servidor web', 'info', substr((string) ($_SERVER['SERVER_SOFTWARE'] ?? 'No identificado'), 0, 120));
        $add($general, 'PHP web', version_compare(PHP_VERSION, '8.4.0', '>=') && PHP_MAJOR_VERSION === 8 ? 'ok' : 'error', PHP_VERSION.' (dependencias actuales: PHP 8.4 o 8.5 recomendado)');
        $extensions = ['bcmath', 'ctype', 'curl', 'date', 'dom', 'fileinfo', 'filter', 'gd', 'hash', 'iconv', 'intl', 'json', 'libxml', 'mbstring', 'openssl', 'pcre', 'session', 'tokenizer', 'xml', 'xmlreader', 'zip', 'zlib', 'pdo'];
        $missing = array_values(array_filter($extensions, fn (string $ext): bool => ! extension_loaded($ext)));
        $add($general, 'Extensiones PHP', $missing === [] ? 'ok' : 'error', $missing === [] ? 'Extensiones requeridas detectadas.' : 'Faltan: '.implode(', ', $missing));
        $add($general, 'HTTPS', request()->isSecure() ? 'ok' : 'warning', request()->isSecure() ? 'Conexión HTTPS detectada.' : 'Utilice HTTPS en instalaciones públicas; revise el proxy si procede.');
        $dbOk = $probe($general, 'Conexión SQL', function (): string {
            $db = DB::connection();
            $driver = $db->getDriverName();
            $db->selectOne('SELECT 1');

            return 'Controlador Laravel: '.$driver;
        }, 'No se pudo consultar la conexión configurada.');
        if ($dbOk) {
            try {
                $server = PortableBackupSchema::server();
                $add($general, 'Motor SQL real', $server['engine'] === 'Desconocido' ? 'warning' : 'ok', $server['engine'].' · '.$server['version']);
            } catch (\Throwable) {
                $add($general, 'Motor SQL real', 'warning', 'No se pudo identificar el motor.');
            }
            try {
                $size = DB::connection()->selectOne('SELECT COALESCE(SUM(DATA_LENGTH + INDEX_LENGTH), 0) AS bytes FROM information_schema.TABLES WHERE TABLE_SCHEMA = ?', [DB::connection()->getDatabaseName()]);
                $add($limits, 'Tamaño SQL estimado', 'info', number_format((float) $size->bytes / 1048576, 2, ',', '.').' MiB (datos e índices; no equivale al tamaño de la copia).');
            } catch (\Throwable) {
                $add($limits, 'Tamaño SQL estimado', 'info', 'No disponible.');
            }
        }
        foreach (['storage' => storage_path(), 'storage/app/private' => storage_path('app/private'), 'storage/framework' => storage_path('framework'), 'public/storage' => public_path('storage'), 'bootstrap/cache' => base_path('bootstrap/cache'), 'app' => app_path(), 'config' => config_path()] as $label => $path) {
            $add($limits, $label, is_dir($path) && is_readable($path) && is_writable($path) ? 'ok' : 'warning', 'Lectura y escritura del proceso web: '.(is_dir($path) && is_readable($path) && is_writable($path) ? 'detectadas' : 'no confirmadas').'. No se han escrito archivos.');
        }
        foreach (['storage' => storage_path(), 'aplicación' => base_path(), 'temporales' => sys_get_temp_dir()] as $label => $path) {
            $free = function_exists('disk_free_space') ? @disk_free_space($path) : false;
            $add($limits, 'Espacio libre: '.$label, $free === false ? 'warning' : 'info', $free === false ? 'No disponible.' : number_format($free / 1048576, 0, ',', '.').' MiB (puede no reflejar la cuota del alojamiento).');
        }
        foreach (['upload_max_filesize', 'post_max_size', 'memory_limit', 'max_execution_time', 'max_input_time'] as $setting) {
            $value = ini_get($setting);
            $add($limits, $setting, 'info', $value === false ? 'No disponible' : (string) $value);
        }
        $process = function_exists('proc_open');
        $add($update, 'proc_open', $process ? 'ok' : 'error', $process ? 'Función disponible; no garantiza procesos independientes.' : 'Actualización automática y copias SQL no disponibles mediante procesos nativos.');
        $php = null;
        $phpOk = $probe($update, 'PHP CLI compatible', function () use (&$php, $process): string {
            if (! $process) {
                throw new \RuntimeException;
            }
            $php = $this->restore->php();
            $probe = new Process([$php, '-r', 'echo PHP_VERSION;'], base_path());
            $probe->setTimeout(10)->run();
            if (! $probe->isSuccessful() || ! preg_match('/\A[0-9]+\.[0-9]+\.[0-9]+(?:[a-zA-Z0-9.+-]*)\z/', trim($probe->getOutput()))) {
                throw new \RuntimeException;
            }

            return trim($probe->getOutput()).' · '.$php;
        }, 'No se encontró PHP CLI compatible. Revise UPDATE_PHP_BINARY.');
        $probe($update, 'Composer 2', function () use ($phpOk, $php): string {
            if (! $phpOk) {
                throw new \RuntimeException;
            }

            return $this->composer($php);
        }, 'No se pudo ejecutar Composer 2. Revise UPDATE_COMPOSER_BINARY. Se necesita para instalar o reparar dependencias.');
        $add($update, 'ZIP', class_exists(\ZipArchive::class) ? 'ok' : 'error', 'Extensión utilizada por el actualizador.');
        $localMaintenance = config('app.maintenance.driver', 'file') === 'file';
        $add($update, 'Mantenimiento local', $localMaintenance ? 'ok' : 'error', $localMaintenance ? 'Configuración por archivos detectada.' : 'El actualizador integrado requiere mantenimiento por archivos en un servidor único.');
        $locks = function_exists('flock') && function_exists('fopen') && function_exists('chmod');
        $add($backup, 'Bloqueos y permisos privados', $locks ? 'ok' : 'error', $locks ? 'Funciones PHP disponibles; no se ha probado la adquisición del bloqueo.' : 'Faltan funciones necesarias para bloquear operaciones y proteger los archivos.');
        $target = null;
        $nativeOk = $probe($backup, 'Conexión compatible con copias SQL', function () use (&$target, $dbOk): string {
            if (! $dbOk) {
                throw new \RuntimeException;
            }
            $target = new DatabaseNativeConnection;

            return 'Conexión MySQL/MariaDB identificada.';
        }, 'La conexión no se pudo identificar o utiliza opciones no admitidas por las copias actuales.');
        $dumpOk = $probe($backup, 'Ejecutable de volcado', function () use ($target, $nativeOk, $process): string {
            if (! $nativeOk || ! $process) {
                throw new \RuntimeException;
            }
            $target->dumpCommand(); // only invokes --version, never a dump

            return 'Ejecutable localizado: '.$this->nativeVersion($target, $target->dumpBinary());
        }, 'Revise UPDATE_MYSQLDUMP_BINARY y las restricciones del alojamiento.');
        $clientOk = $probe($backup, 'Cliente SQL y destino', function () use ($target, $nativeOk, $process): string {
            if (! $nativeOk || ! $process) {
                throw new \RuntimeException;
            }
            $target->assertClientTarget();

            return $this->nativeVersion($target, $target->clientBinary()).'. Coincide con la conexión Laravel (consulta de lectura).';
        }, 'Revise BACKUP_MYSQL_BINARY, permisos y conexión del cliente nativo.');
        $structureOk = $probe($backup, 'Estructura SQL restaurable', function () use ($nativeOk, $target): string {
            if (! $nativeOk || ! DatabaseBackupManifest::schema($target)['supported']) {
                throw new \RuntimeException;
            }

            return 'Estructura admitida por las comprobaciones actuales de restauración.';
        }, 'No se pudo confirmar la estructura admitida (tablas InnoDB, migraciones y ausencia de vistas, rutinas, eventos y disparadores).');
        $probe($backup, 'Firma de copias', function (): string {
            DatabaseBackupManifest::key();

            return 'Clave local disponible; no se muestra su valor.';
        }, 'La clave de firma no está disponible.');
        $shell = $process && function_exists('is_executable') && is_executable('/bin/sh') && (is_executable('/usr/bin/nohup') || is_executable('/bin/nohup'));
        $add($backup, 'Lanzador de restauración web', $shell && $phpOk ? 'ok' : 'error', $shell && $phpOk ? 'PHP CLI, /bin/sh y nohup detectados. Solo para restauración local de copias.' : 'Faltan requisitos del lanzador Unix de restauración local. No bloquea la importación SQL externa directa.');
        $sessionOk = $probe($backup, 'Sesiones, mantenimiento y colas', function (): string {
            $this->restore->checkEnvironment();

            return 'La configuración y las colas cumplen las comprobaciones actuales de restauración web.';
        }, 'Revise mantenimiento por archivos, sesiones locales, colas sync/database y trabajos pendientes.');
        $add($backup, 'Prueba efectiva de copia y restauración', 'info', 'No realizada. Los indicadores no garantizan una restauración: compruebe permisos SQL, espacio, tareas externas y compatibilidad en un entorno de pruebas.');
        try {
            $add($backup, 'Arranque independiente efectivo', 'ok', $this->restore->probeLauncher());
        } catch (BackupSafetyException $e) {
            $add($backup, 'Arranque independiente efectivo', 'error', $e->getMessage().' Solo afecta a la restauración local en segundo plano; la importación SQL externa directa no usa este lanzador.');
        } catch (\Throwable) {
            $add($backup, 'Arranque independiente efectivo', 'error', 'No se pudo ejecutar la prueba independiente de restauración local. No bloquea la importación SQL externa directa.');
        }
        $externalSchemaOk = false;
        if ($nativeOk) {
            try {
                $portableSchema = PortableBackupSchema::inspect($target);
                $externalSchemaOk = true;
                $add($backup, 'Esquema de importación SQL externa', 'ok', 'Estructura lógica y migraciones identificadas. Huella lógica: '.$portableSchema['logical_sha256']);
            } catch (BackupSafetyException $e) {
                $add($backup, 'Esquema de importación SQL externa', 'warning', $e->getMessage());
            } catch (\Throwable) {
                $add($backup, 'Esquema de importación SQL externa', 'warning', 'No se pudo identificar la estructura lógica para importación SQL.');
            }
        }
        $cacheOk = $probe($backup, 'Caché para importación SQL', function (): string {
            (new ExternalSqlBackup(new DatabaseBackup))->checkRuntime();

            return 'Configuración de caché local admitida.';
        }, 'La importación SQL requiere caché local database o file.');
        $directOk = $nativeOk && $dumpOk && $clientOk && $structureOk && $sessionOk && $externalSchemaOk && $cacheOk && $locks;
        $add($backup, 'Importación SQL externa web directa', $directOk ? 'ok' : 'warning', $directOk ? 'Requisitos previos detectados. No requiere el lanzador independiente. Copia preventiva nativa y transacción Laravel; faltan las pruebas reales de importación.' : 'Revise los requisitos de copia nativa, estructura, sesiones, caché y bloqueos. El lanzador independiente no es un requisito de este modo.');
        $add($backup, 'Traslados entre motores', 'info', 'MySQL y MariaDB admitidos con la misma versión, estructura lógica y migraciones compatibles.');
        $add($backup, 'Límite de SQL externo', 'info', 'Verificación: 128 MiB por SQL; importación web: hasta 32 MiB de registros preparados y 50.000 registros. Sujeto a los límites de PHP y del servidor.');
        $add($backup, 'Copias integrales', 'info', 'Pendientes. Las copias SQL actuales no contienen archivos físicos.');

        return $rows;
    }

    private function nativeVersion(DatabaseNativeConnection $target, string $binary): string
    {
        $process = $target->process([$binary, '--version'], 10);
        $process->run();
        if (! $process->isSuccessful()) {
            throw new \RuntimeException;
        }
        $output = $process->getOutput().' '.$process->getErrorOutput();
        $vendor = stripos($output, 'mariadb') !== false ? 'MariaDB' : (stripos($output, 'mysql') !== false ? 'MySQL' : 'Fabricante no identificado');
        $version = preg_match('/\bDistrib\s+(\d+(?:\.\d+){1,2})/i', $output, $match) || preg_match('/\bVer\s+(\d+(?:\.\d+){1,2})/i', $output, $match) || preg_match('/\b(\d+\.\d+(?:\.\d+)?)\b/', $output, $match) ? $match[1] : 'versión no identificada';

        return $vendor.' · '.$version;
    }

    private function composer(string $php): string
    {
        $override = config('updates.composer_binary');
        $paths = [];
        $dirs = array_unique([...explode(PATH_SEPARATOR, getenv('PATH') ?: ''), PHP_BINDIR, dirname($php), '/usr/local/bin', '/usr/bin', '/bin', '/opt/homebrew/bin']);
        foreach ($dirs as $dir) {
            if (! str_starts_with($dir, '/')) {
                continue;
            }
            foreach (['composer2', 'composer', 'composer.phar'] as $name) {
                $paths[] = rtrim($dir, '/').'/'.$name;
            }
        }
        $paths[] = base_path('composer.phar');
        foreach ($override ? [$override] : array_unique($paths) as $path) {
            if (! is_string($path) || ! str_starts_with($path, '/') || ! is_file($path) || ! is_readable($path)) {
                continue;
            }
            try {
                $p = new Process([$php, $path, '--version', '--no-ansi'], base_path(), ['COMPOSER_NO_INTERACTION' => '1']);
                $p->setTimeout(10)->run();
                if ($p->isSuccessful() && preg_match('/Composer version 2\./i', $p->getOutput().$p->getErrorOutput())) {
                    return 'Composer 2 ejecutado con PHP CLI compatible.';
                }
            } catch (\Throwable) {
            }
        }
        throw new \RuntimeException;
    }
}
