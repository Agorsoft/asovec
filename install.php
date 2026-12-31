<?php

/** Preparación de una instalación nueva de Asovec. No ejecuta migraciones. */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

function stop(string $message): never
{
    fwrite(STDERR, "\nERROR: {$message}\n");
    exit(1);
}

function step(string $message): void
{
    echo "\n==> {$message}\n";
}

function runCommand(array $command): void
{
    $process = proc_open($command, [0 => STDIN, 1 => STDOUT, 2 => STDERR], $pipes, __DIR__);
    if (! is_resource($process) || proc_close($process) !== 0) {
        stop('Falló '.$command[0].'. Revise la salida anterior y vuelva a ejecutar el instalador.');
    }
}

/** Resolve a PHP Composer entry point, not a shell wrapper. */
function composerCommand(?string $requested): array
{
    $candidates = [];
    if ($requested !== null && str_contains($requested, '/')) {
        $candidates[] = $requested;
    } else {
        foreach ($requested === null ? ['composer', 'composer2', 'composer.phar'] : [$requested] as $name) {
            foreach (explode(PATH_SEPARATOR, (string) getenv('PATH')) as $directory) {
                if ($directory !== '') {
                    $candidates[] = $directory.'/'.$name;
                }
            }
        }
        if ($requested === null) {
            $candidates[] = __DIR__.'/composer.phar';
        }
    }

    foreach ($candidates as $candidate) {
        $path = realpath($candidate);
        if ($path === false || ! is_file($path) || ! is_readable($path)) {
            continue;
        }
        $header = file_get_contents($path, false, null, 0, 4096);
        if (! is_string($header) || ! preg_match('/\A(?:#![^\r\n]*\r?\n)?<\?php\b/', $header)) {
            continue;
        }
        $command = [PHP_BINARY, $path];
        $process = proc_open([...$command, '--version'], [0 => STDIN, 1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes, __DIR__);
        if (! is_resource($process)) {
            continue;
        }
        $output = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        if (proc_close($process) === 0 && is_string($output) && preg_match('/\bComposer version 2\./i', $output)) {
            echo $output;

            return $command;
        }
    }

    stop('No se encontró Composer 2 ejecutable con este PHP. Indique --composer=/ruta/al/composer.phar o al archivo PHP de Composer (no un script de shell).');
}

function jsonFile(string $path): array
{
    $data = json_decode((string) file_get_contents($path), true);
    if (! is_array($data)) {
        stop('JSON inválido: '.$path);
    }

    return $data;
}

function envValue(string $contents, string $key): ?string
{
    preg_match_all('/^\h*(?:export\h+)?'.preg_quote($key, '/').'\h*=\h*([^\r\n]*)/m', $contents, $matches);
    if (count($matches[1]) > 1) {
        stop('Variable duplicada en .env: '.$key);
    }

    return isset($matches[1][0]) ? trim(trim($matches[1][0]), "\"'") : null;
}

function assetsReady(): bool
{
    $root = __DIR__.'/public/build';
    if (! is_file($root.'/manifest.json')) {
        return false;
    }

    $manifest = json_decode((string) file_get_contents($root.'/manifest.json'), true);
    if (! is_array($manifest)) {
        return false;
    }

    foreach (['resources/css/app.css', 'resources/js/app.js', 'resources/css/filament/admin/theme.css'] as $entry) {
        if (! isset($manifest[$entry]['file'])) {
            return false;
        }
    }

    foreach ($manifest as $entry) {
        if (! is_array($entry) || ! is_array($entry['css'] ?? []) || ! is_array($entry['assets'] ?? [])) {
            return false;
        }

        foreach (array_merge([$entry['file'] ?? ''], $entry['css'] ?? [], $entry['assets'] ?? []) as $file) {
            if (! is_string($file) || ! preg_match('~^assets/[A-Za-z0-9_./-]+$~D', $file) || str_contains($file, '..') || ! is_file($root.'/'.$file)) {
                return false;
            }
        }
    }

    return true;
}

$options = array_slice($argv, 1);
if (in_array('--help', $options, true)) {
    echo "Uso: php install.php [--resume] [--build-assets] [--composer=/ruta/composer]\n";
    exit(0);
}
$composer = null;
foreach ($options as $option) {
    if (str_starts_with($option, '--composer=')) {
        $composer = substr($option, 11);
        if ($composer === '') {
            stop('Indique una ruta válida en --composer.');
        }
    } elseif (! in_array($option, ['--resume', '--build-assets'], true)) {
        stop('Opción desconocida. Use --help.');
    }
}
if (PHP_VERSION_ID < 80400 || PHP_VERSION_ID >= 80600) {
    stop('Use PHP 8.4 o 8.5 para esta versión de Asovec.');
}
if (PHP_OS_FAMILY === 'Windows') {
    stop('Esta edición del instalador requiere Linux o macOS (también WSL con su propio PHP).');
}
if (! function_exists('proc_open')) {
    stop('PHP CLI necesita proc_open habilitado.');
}
if (! extension_loaded('sodium') || ! function_exists('sodium_crypto_sign_verify_detached')) {
    stop('PHP CLI necesita Sodium con soporte Ed25519 para validar las licencias de AsoVec.');
}
chdir(__DIR__);
foreach (['artisan', 'composer.json', 'composer.lock', '.env.example', 'config/asovec-version.json', 'public/index.php'] as $file) {
    if (! is_file($file)) {
        stop('Falta '.$file.'. Descomprima el ZIP completo de Asovec.');
    }
}
step('Asovec '.(jsonFile('config/asovec-version.json')['version'] ?? 'desconocida').' — comprobación de instalación nueva');
foreach (['bootstrap/cache/config.php', 'storage/framework/down', 'storage/framework/maintenance.php', 'storage/app/private/asovec-backups/.restore-pending.json', 'storage/app/private/asovec-backups/.web-restore-active.json', 'public/hot'] as $file) {
    if (file_exists($file) || is_link($file)) {
        stop('Existe '.$file.'. No se modificará una instalación con estado previo.');
    }
}
foreach (['APP_INSTALLED', 'APP_INSTALED', 'APP_KEY', 'APP_PREVIOUS_KEYS', 'APP_ENV', 'SESSION_DRIVER', 'CACHE_STORE', 'DB_CONNECTION', 'DB_DATABASE', 'DB_URL', 'APP_CONFIG_CACHE', 'APP_DEBUG', 'APP_URL', 'APP_MAINTENANCE_DRIVER', 'DB_HOST', 'DB_PORT', 'DB_USERNAME', 'DB_PASSWORD', 'QUEUE_CONNECTION'] as $name) {
    if (getenv($name) !== false || isset($_ENV[$name]) || isset($_SERVER[$name])) {
        stop('Variable externa '.$name.' definida. Use una terminal sin variables de otra instalación.');
    }
}
$template = (string) file_get_contents('.env.example');
foreach (['APP_INSTALLED' => 'false', 'APP_ENV' => 'production', 'APP_DEBUG' => 'false', 'SESSION_DRIVER' => 'file', 'CACHE_STORE' => 'file', 'QUEUE_CONNECTION' => 'sync'] as $name => $value) {
    if (envValue($template, $name) !== $value) {
        stop('La plantilla no contiene el valor inicial esperado: '.$name);
    }
}
if (envValue($template, 'APP_KEY') !== '') {
    stop('La plantilla debe contener APP_KEY vacía.');
}
$existing = file_exists('.env') || is_link('.env');
if ($existing) {
    if (is_link('.env') || ! is_file('.env') || ! in_array('--resume', $options, true)) {
        stop('Ya existe .env. No se sobrescribirá. Use --resume solo para una instalación nueva aún sin completar.');
    }
    $env = (string) file_get_contents('.env');
    if (envValue($env, 'APP_INSTALLED') !== 'false' || envValue($env, 'SESSION_DRIVER') !== 'file' || envValue($env, 'CACHE_STORE') !== 'file') {
        stop('El entorno existente no corresponde a una preparación nueva segura.');
    }
} else {
    $env = $template;
}
$key = envValue($env, 'APP_KEY');
if ($key !== '' && (! is_string($key) || ! str_starts_with($key, 'base64:') || strlen((string) base64_decode(substr($key, 7), true)) !== 32)) {
    stop('APP_KEY no válida. No se sustituirá automáticamente.');
}
if ($existing) {
    if ($key === '') {
        stop('El .env existente carece de clave. No se modificará automáticamente.');
    }

    $expected = preg_replace('/^APP_KEY=\h*(?=\r?$)/m', 'APP_KEY='.$key, $template, 1);
    if ($env !== $expected) {
        stop('El .env ya fue modificado desde la preparación inicial. No se puede reanudar automáticamente; revise el wizard y la base de datos.');
    }
}
step('PHP '.PHP_VERSION.' y extensiones de producción');
$extensions = ['pdo_mysql', 'openssl', 'mbstring', 'fileinfo', 'sodium'];
$lock = jsonFile('composer.lock');
foreach ($lock['packages'] ?? [] as $package) {
    foreach ($package['require'] ?? [] as $name => $constraint) {
        if (str_starts_with($name, 'ext-')) {
            $extensions[] = substr($name, 4);
        }
    }
}
$missing = array_filter(array_unique($extensions), fn ($ext) => ! extension_loaded($ext));
if ($missing) {
    stop('Extensiones PHP ausentes: '.implode(', ', $missing));
}
step('Composer');
// Keep PHP subprocesses consistent even when the hosting default is older.
if (! putenv('PATH='.dirname(PHP_BINARY).PATH_SEPARATOR.(string) getenv('PATH'))) {
    stop('No se pudo preparar PATH para los procesos de Composer.');
}
$composerCommand = composerCommand($composer);
$build = in_array('--build-assets', $options, true) || ! assetsReady();
if ($build) {
    step('Node.js y npm (necesarios para compilar)');
    runCommand(['node', '--version']);
    runCommand(['npm', '--version']);
    if (! is_file('package-lock.json')) {
        stop('Falta package-lock.json.');
    }
}
step('Preparación de directorios');
foreach (['storage/app/private', 'storage/framework/cache/data', 'storage/framework/sessions', 'storage/framework/views', 'storage/logs', 'bootstrap/cache'] as $dir) {
    if (is_link($dir) || (! is_dir($dir) && ! mkdir($dir, 0755, true)) || ! is_writable($dir)) {
        stop('Directorio no escribible: '.$dir);
    }
}
if (! $existing) {
    step('Creación de .env con clave única');
    $env = preg_replace('/^APP_KEY=\h*(?=\r?$)/m', 'APP_KEY=base64:'.base64_encode(random_bytes(32)), $env, 1, $count);
    if ($count !== 1) {
        stop('No se pudo preparar APP_KEY en la plantilla.');
    }
    $oldMask = umask(0077);
    $handle = fopen('.env', 'x');
    umask($oldMask);
    if (! $handle) {
        stop('No se pudo crear .env sin sobrescribir.');
    }
    $written = fwrite($handle, $env);
    fclose($handle);
    if ($written !== strlen($env)) {
        stop('Escritura incompleta de .env. Revíselo antes de continuar.');
    }
}
step('Dependencias de producción (sin actualizar composer.lock)');
runCommand([...$composerCommand, 'install', '--no-dev', '--prefer-dist', '--optimize-autoloader', '--no-interaction']);
runCommand([...$composerCommand, 'check-platform-reqs', '--no-dev']);
if ($build) {
    step('Compilación de recursos frontend');
    runCommand(['npm', 'ci', '--include=dev']);
    runCommand(['npm', 'run', 'build']);
} else {
    step('Recursos frontend precompilados presentes');
}
if (! assetsReady()) {
    stop('Los recursos frontend no están completos.');
}
if (file_exists('public/hot') || is_link('public/hot')) {
    stop('Se detectó public/hot. Revise el modo de desarrollo de Vite antes de abrir el navegador.');
}
step('Comprobación de Laravel');
runCommand([PHP_BINARY, 'artisan', 'config:clear']);
runCommand([PHP_BINARY, 'artisan', '--version']);
if (file_get_contents('.env') !== $env) {
    stop('El archivo .env cambió durante la preparación. Revíselo antes de abrir el navegador.');
}
echo "\nPREPARACIÓN COMPLETADA\nConfigure el dominio con raíz pública en public/.\nAbra el dominio (por ejemplo asovec.test; no localhost ni una IP) y complete el asistente con una base de datos vacía.\nActive la licencia desde la cuenta de administrador antes de configurar la asociación.\nNo se han ejecutado migraciones desde este script.\n";
