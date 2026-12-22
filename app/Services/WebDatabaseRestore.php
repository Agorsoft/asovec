<?php

namespace App\Services;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\Process\Process;

/** CLI local recovery plus fenced synchronous external web import. Status access is read-only. */
final class WebDatabaseRestore
{
    public function __construct(private DatabaseRestore $restore, private DatabaseBackup $backups) {}

    private static function statePath(string $id): string
    {
        if (! preg_match('/\A[a-f0-9]{32}\z/', $id)) {
            throw new BackupSafetyException('Identificador inválido.');
        }

        return WebRestoreGate::directory().'/.web-restore-'.$id.'.json';
    }

    private static function read(string $path): array
    {
        if (is_link($path) || ! is_file($path) || filesize($path) > 16384) {
            throw new BackupSafetyException('Registro inexistente o inválido.');
        }
        $data = json_decode(file_get_contents($path), true, 16, JSON_THROW_ON_ERROR);
        if (! is_array($data)) {
            throw new BackupSafetyException('Registro inválido.');
        }

        return $data;
    }

    private static function save(array $state, string $phase): array
    {
        $state['phase'] = $phase;
        $state['updated_at'] = time();
        DatabaseBackupManifest::write(self::statePath($state['id']), $state);

        return $state;
    }

    private static function activeId(): string
    {
        $id = self::read(WebRestoreGate::activePath())['id'] ?? '';
        if (! is_string($id) || ! preg_match('/\A[a-f0-9]{32}\z/', $id)) {
            throw new BackupSafetyException('Registro activo inválido.');
        }

        return $id;
    }

    private static function legacyName(string $name): bool
    {
        return preg_match('/\Aasovec-portable-import-[a-f0-9]{32}\.avp\z/', $name) === 1;
    }

    private static function exitPath(string $id): string
    {
        return self::statePath($id).'.exit';
    }

    private static function exitCode(string $id): ?int
    {
        $path = self::exitPath($id);
        clearstatcache(true, $path);
        if (is_link($path) || ! is_file($path) || filesize($path) > 8) {
            return null;
        }
        $code = trim((string) file_get_contents($path));

        return preg_match('/\A[0-9]{1,3}\z/', $code) ? (int) $code : null;
    }

    /** Only an unstarted request may expire. The worker must acquire this same HTTP lock
     * and recheck the active ID before it can enter maintenance or touch the database. */
    public static function expireQueued(): void
    {
        if (! WebRestoreGate::active()) {
            return;
        }
        $launch = null;
        $http = null;
        try {
            $launch = WebRestoreGate::lock('launch', LOCK_EX);
            if (! $launch) {
                return;
            }
            $http = WebRestoreGate::lock('http', LOCK_EX);
            if (! $http || ! WebRestoreGate::active()) {
                return;
            }
            $id = self::activeId();
            $state = self::read(self::statePath($id));
            if (($state['phase'] ?? '') !== 'queued' || isset($state['prior']) || app()->isDownForMaintenance() || (new DatabaseBackup)->hasPendingRestore()) {
                return;
            }
            $exit = self::exitCode($id);
            if ($exit === null && time() <= ($state['created_at'] ?? 0) + 300) {
                return;
            }
            $state['reason'] = $exit === null ? 'launch_timeout' : 'launch_exit';
            self::save($state, 'failed');
            if (! @unlink(WebRestoreGate::activePath())) {
                self::save($state, 'blocked');
            }
        } catch (\Throwable) { /* Leave the fence in place on any uncertain state. */
        } finally {
            WebRestoreGate::unlock($http);
            WebRestoreGate::unlock($launch);
        }
    }

    public static function status(string $capability): ?array
    {
        if (! preg_match('/\A([a-f0-9]{32})\.([a-f0-9]{64})\z/', $capability, $parts)) {
            return null;
        }
        try {
            $state = self::read(self::statePath($parts[1]));
            if (! hash_equals((string) ($state['token_hash'] ?? ''), hash('sha256', $parts[2])) || time() > ($state['created_at'] ?? 0) + 86400) {
                return null;
            }
            if ($state['phase'] === 'queued') {
                self::expireQueued();
                $state = self::read(self::statePath($parts[1]));
            }

            return ['phase' => $state['phase'], 'updated_at' => $state['updated_at'], 'reason' => $state['reason'] ?? null, 'exit_code' => self::exitCode($parts[1]), 'worker_pid' => $state['worker_pid'] ?? null, 'execution' => $state['execution'] ?? 'detached', 'prior' => isset($state['prior']) && DatabaseBackup::validName($state['prior']) ? $state['prior'] : null];
        } catch (\Throwable) {
            return null;
        }
    }

    public static function history(): array
    {
        $entries = [];
        foreach (glob(WebRestoreGate::directory().'/.web-restore-*.json') ?: [] as $path) {
            if (! preg_match('/\A\.web-restore-[a-f0-9]{32}\.json\z/', basename($path))) {
                continue;
            }
            try {
                $data = self::read($path);
                if ((! DatabaseBackup::validName($data['name'] ?? '') && ! ExternalSqlBackup::validStageName($data['name'] ?? '') && ! self::legacyName($data['name'] ?? '')) || ! is_int($data['updated_at'] ?? null)) {
                    continue;
                }
                $entries[] = ['name' => $data['name'], 'phase' => (string) $data['phase'], 'updated_at' => $data['updated_at'], 'prior' => isset($data['prior']) && DatabaseBackup::validName($data['prior']) ? $data['prior'] : null];
            } catch (\Throwable) {
            }
        }
        usort($entries, fn ($a, $b) => $b['updated_at'] <=> $a['updated_at']);

        return array_slice($entries, 0, 20);
    }

    public function php(): string
    {
        $branch = PHP_MAJOR_VERSION.'.'.PHP_MINOR_VERSION;
        $compact = PHP_MAJOR_VERSION.PHP_MINOR_VERSION;
        $override = config('updates.php_binary');
        $candidates = [];
        foreach (explode(PATH_SEPARATOR, getenv('PATH') ?: '') as $directory) {
            if (! str_starts_with($directory, '/')) {
                continue;
            }
            foreach (['php'.$branch, 'php'.$compact, 'php'] as $name) {
                $candidates[] = rtrim($directory, '/').'/'.$name;
            }
        }
        $paths = $override ? [$override] : [PHP_BINDIR.'/php', dirname(PHP_BINARY).'/php', PHP_BINARY,
            ...$candidates, '/usr/local/bin/php', '/usr/bin/php', '/opt/homebrew/bin/php',
            '/opt/alt/php'.$compact.'/usr/bin/php', '/opt/cpanel/ea-php'.$compact.'/root/usr/bin/php', '/opt/plesk/php/'.$branch.'/bin/php'];
        foreach (array_unique($paths) as $path) {
            if (! is_string($path) || ! str_starts_with($path, '/') || ! is_file($path) || ! is_executable($path)) {
                continue;
            }
            try {
                $probe = new Process([$path, '-r', 'echo PHP_SAPI."|".PHP_MAJOR_VERSION.".".PHP_MINOR_VERSION;'], base_path());
                $probe->setTimeout(10)->run();
                if ($probe->isSuccessful() && trim($probe->getOutput()) === 'cli|'.$branch) {
                    return $path;
                }
            } catch (\Throwable) {
            }
        }
        throw new BackupSafetyException('No se encontró PHP CLI compatible. Revise UPDATE_PHP_BINARY.');
    }

    /** Same launch mechanism for real workers and a non-mutating diagnostic probe. */
    public function launchDetached(string $php, array $arguments, string $exitPath): ?int
    {
        $darwin = PHP_OS_FAMILY === 'Darwin';
        $nohup = is_executable('/usr/bin/nohup') ? '/usr/bin/nohup' : (is_executable('/bin/nohup') ? '/bin/nohup' : null);
        if ((! $darwin && $nohup === null) || ! function_exists('proc_open') || ! is_executable('/bin/sh')) {
            throw new BackupSafetyException('No está disponible el lanzador Unix de procesos independientes.');
        }
        if (file_exists($exitPath) || is_link($exitPath)) {
            throw new BackupSafetyException('Registro de lanzamiento inválido.');
        }
        $worker = implode(' ', array_map('escapeshellarg', [$php, base_path('artisan'), ...$arguments]));
        // Record only the numeric exit code. Never retain native SQL errors or secrets.
        $wrapper = $worker.' >/dev/null 2>&1; code=$?; printf "%s\\n" "$code" > '.escapeshellarg($exitPath).'; exit "$code"';
        // Apple's nohup can abort while detaching from the console under PHP-FPM.
        // On Darwin, ignore HUP before spawning the background shell instead.
        // Preserve the established nohup path on Linux and other Unix hosts.
        $launcher = $darwin ? "trap '' HUP; /bin/sh -c " : escapeshellarg($nohup).' /bin/sh -c ';
        $command = 'umask 077; '.$launcher.escapeshellarg($wrapper).' </dev/null >/dev/null 2>&1 & printf "%s\\n" "$!"';
        // Do not propagate request-specific CGI variables to a new CLI process.
        // Preserve the actual application environment, including externally supplied configuration.
        $environment = [];
        foreach (array_keys(array_merge($_SERVER, $_ENV, getenv() ?: [])) as $variable) {
            if (preg_match('/\A(?:HTTP_|REQUEST_|REMOTE_|PHP_FCGI_|FCGI_)/', $variable) || in_array($variable, ['SCRIPT_FILENAME', 'SCRIPT_NAME', 'PHP_SELF', 'PATH_INFO', 'PATH_TRANSLATED', 'QUERY_STRING', 'CONTENT_TYPE', 'CONTENT_LENGTH', 'GATEWAY_INTERFACE', 'REDIRECT_STATUS', 'PHP_VALUE', 'PHP_ADMIN_VALUE'], true)) {
                $environment[$variable] = false;
            }
        }
        $launch = new Process(['/bin/sh', '-c', $command], base_path(), $environment);
        $launch->setTimeout(10)->run();
        if (! $launch->isSuccessful()) {
            throw new BackupSafetyException('No se pudo confirmar el lanzamiento del proceso independiente.');
        }
        $pid = trim($launch->getOutput());

        return preg_match('/\A[1-9][0-9]{0,9}\z/', $pid) ? (int) $pid : null;
    }

    public function probeLauncher(): string
    {
        $directory = WebRestoreGate::directory();
        foreach (glob($directory.'/.launch-probe-*.exit') ?: [] as $old) {
            if (preg_match('/\A\.launch-probe-[a-f0-9]{32}\.exit\z/', basename($old)) && ! is_link($old) && is_file($old) && filemtime($old) < time() - 600) {
                @unlink($old);
            }
        }
        $path = $directory.'/.launch-probe-'.bin2hex(random_bytes(16)).'.exit';
        $php = $this->php();
        try {
            $pid = $this->launchDetached($php, ['--version'], $path);
            if ($pid === null) {
                throw new BackupSafetyException('El lanzador no devolvió un PID válido.');
            }
            $deadline = microtime(true) + 12;
            do {
                clearstatcache(true, $path);
                if (! is_link($path) && is_file($path) && filesize($path) <= 8) {
                    $code = trim((string) file_get_contents($path));
                    if ($code === '0') {
                        return 'Proceso independiente Artisan --version finalizado correctamente.';
                    }
                    if (preg_match('/\A[0-9]{1,3}\z/', $code)) {
                        throw new BackupSafetyException('Artisan --version terminó con código '.$code.' (SAPI '.PHP_SAPI.').');
                    }
                }
                usleep(100000);
            } while (microtime(true) < $deadline);
            throw new BackupSafetyException('Sin código de salida tras 12 segundos (SAPI '.PHP_SAPI.', PID '.$pid.'). Compruebe permisos y restricciones del servidor web.');
        } finally {
            if (is_file($path) && ! is_link($path)) {
                @unlink($path);
            }
        }
    }

    public function checkEnvironment(): void
    {
        if (config('app.maintenance.driver', 'file') !== 'file') {
            throw new BackupSafetyException('Se requiere mantenimiento local basado en archivos.');
        }
        // Invalidate sessions in the restored database or the standard local file store.
        $session = config('session.driver');
        if ($session === 'database') {
            if ((config('session.connection') && config('session.connection') !== config('database.default')) || config('session.table') !== 'sessions' || ! Schema::hasTable('sessions')) {
                throw new BackupSafetyException('La tabla de sesiones no pertenece a la base que se va a restaurar.');
            }
        } elseif ($session === 'file') {
            $directory = storage_path('framework/sessions');
            if (config('session.files') !== $directory || is_link($directory) || ! is_dir($directory) || ! is_writable($directory)) {
                throw new BackupSafetyException('No se puede proteger el directorio local de sesiones.');
            }
        } else {
            throw new BackupSafetyException('La restauración web requiere sesiones database o file locales.');
        }
        if (! in_array(config('queue.default'), ['sync', 'database'], true)) {
            throw new BackupSafetyException('La restauración web solo admite colas sync o database detenidas.');
        }
        if (! Schema::hasColumn('users', 'remember_token')) {
            throw new BackupSafetyException('No se puede invalidar las sesiones de forma segura.');
        }
        if (config('queue.default') === 'database' && ((config('queue.connections.database.connection') && config('queue.connections.database.connection') !== config('database.default')) || config('queue.connections.database.table') !== 'jobs')) {
            throw new BackupSafetyException('La cola utiliza una configuración de base de datos no admitida.');
        }
        if (Schema::hasTable('jobs') && DB::table('jobs')->exists()) {
            throw new BackupSafetyException('Hay trabajos en cola. Procéselos y detenga los trabajadores antes de restaurar.');
        }
    }

    /** Called only by the authenticated POST controller, while its HTTP shared lock is held. */
    public function queue(string $name, string $confirmation): string
    {
        return $this->queueOperation($name, $confirmation, null);
    }

    public function queueExternal(string $name, string $confirmation, string $owner): string
    {
        return $this->queueOperation($name, $confirmation, $owner);
    }

    private function queueOperation(string $name, string $confirmation, ?string $owner): string
    {
        $isExternal = $owner !== null;
        if ($isExternal ? ! ExternalSqlBackup::validStageName($name) : ! DatabaseBackup::validName($name)) {
            throw new BackupSafetyException('Nombre de copia inválido.');
        }
        if (! function_exists('proc_open') || ! is_executable('/bin/sh')) {
            throw new BackupSafetyException('El alojamiento no permite iniciar un proceso independiente.');
        }
        $nohup = is_executable('/usr/bin/nohup') ? '/usr/bin/nohup' : (is_executable('/bin/nohup') ? '/bin/nohup' : null);
        if ($nohup === null) {
            throw new BackupSafetyException('No se encuentra el ejecutable nohup.');
        }
        $php = $this->php();
        $lock = WebRestoreGate::lock('launch', LOCK_EX);
        if (! $lock) {
            throw new BackupSafetyException('Ya se está iniciando otra restauración.');
        }
        try {
            if (WebRestoreGate::active() || $this->backups->hasPendingRestore() || app()->isDownForMaintenance()) {
                throw new BackupSafetyException('Hay una operación pendiente o mantenimiento activo.');
            }
            $this->checkEnvironment();
            $target = new DatabaseNativeConnection;
            if (! hash_equals('RESTAURAR '.$target->config['database'], $confirmation)) {
                throw new BackupSafetyException('Confirmación de destino incorrecta.');
            }
            // Avoid hashing/importing large files in the web request. The worker performs the full check.
            if ($isExternal) {
                app(ExternalSqlBackup::class)->stageMetadata($name, $target, $owner);
                app(ExternalSqlBackup::class)->checkRuntime();
            } else {
                $path = $this->backups->path($name);
                if ($path === null) {
                    throw new BackupSafetyException('Copia inexistente.');
                }
                DatabaseBackupManifest::read($path);
            }
            // Avoid leaving a restoration queued when the harmless detached probe already fails.
            $this->probeLauncher();
            $id = bin2hex(random_bytes(16));
            $token = bin2hex(random_bytes(32));
            self::save(['id' => $id, 'token_hash' => hash('sha256', $token), 'created_at' => time(), 'name' => $name, 'target' => $target->fingerprint], 'queued');
            DatabaseBackupManifest::write(WebRestoreGate::activePath(), ['id' => $id]);
            try {
                $pid = $this->launchDetached($php, ['asovec:restore-web', $id], self::exitPath($id));
                if ($pid !== null) {
                    DatabaseBackupManifest::write(self::statePath($id).'.launch', ['pid' => $pid, 'php' => $php, 'created_at' => time()]);
                }
            } catch (\Throwable) {
                // The worker might have started despite a lost acknowledgement. The fence
                // remains until the queued operation expires under the exclusive locks.
            }

            return $id.'.'.$token;
        } finally {
            WebRestoreGate::unlock($lock);
        }
    }

    /** A separate, unguessable read-only status link for each confirmation attempt. */
    public static function directCapability(string $name, string $owner, string $attempt): string
    {
        if (! ExternalSqlBackup::validStageName($name) || ! preg_match('/\A[a-f0-9]{32}\z/', $attempt) || $owner === '') {
            throw new BackupSafetyException('Confirmación de importación inválida.');
        }
        $context = $name.'|'.$owner.'|'.$attempt;
        $key = DatabaseBackupManifest::key();
        $id = substr(hash_hmac('sha256', 'asovec-direct-id:'.$context, $key), 0, 32);
        $token = hash_hmac('sha256', 'asovec-direct-status:'.$context, $key);

        return $id.'.'.$token;
    }

    /** The first middleware already holds LOCK_EX, including through session termination.
     * No detached worker, shell, or CLI Artisan subprocess is used for this operation. */
    public function runDirect(string $name, string $confirmation, string $owner, string $attempt, callable $endSession, ?callable $publishFullFiles = null): string
    {
        WebRestoreGate::assertDirectRequest();
        if (($publishFullFiles !== null) !== WebRestoreGate::directFullRequestLocked() || ($publishFullFiles !== null) !== str_starts_with($owner, 'zip-web:')) {
            throw new BackupSafetyException('La preparación no corresponde a esta ruta.');
        }
        $capability = self::directCapability($publishFullFiles === null ? $name : 'asovec-sql-import-'.$attempt, $owner, $attempt);
        [$id, $token] = explode('.', $capability, 2);
        $launch = WebRestoreGate::lock('launch', LOCK_EX);
        if (! $launch) {
            throw new BackupSafetyException('Ya se está iniciando otra restauración.');
        }
        try {
            if (WebRestoreGate::active() || $this->backups->hasPendingRestore() || app()->isDownForMaintenance()) {
                throw new BackupSafetyException('Hay una operación pendiente o mantenimiento activo.');
            }
            if (file_exists(self::statePath($id)) || is_link(self::statePath($id))) {
                throw new BackupSafetyException('Esta confirmación ya se utilizó. Consulte el estado o vuelva a verificar la copia.');
            }
            $this->checkEnvironment();
            $target = new DatabaseNativeConnection;
            if (! hash_equals('RESTAURAR '.$target->config['database'], $confirmation)) {
                throw new BackupSafetyException('Confirmación de destino incorrecta.');
            }
            $external = app(ExternalSqlBackup::class);
            $stage = $external->stageMetadata($name, $target, $owner);
            $external->assertWebSize($stage);
            $external->checkRuntime();
            // End the initiating login BEFORE replacing users. Session middleware may
            // persist an anonymous session on return, but must never resurrect the old login.
            $endSession();
            $state = self::save(['id' => $id, 'token_hash' => hash('sha256', $token), 'created_at' => time(), 'name' => $name, 'target' => $target->fingerprint, 'execution' => 'direct'], 'queued');
            try {
                DatabaseBackupManifest::write(WebRestoreGate::activePath(), ['id' => $id]);
            } catch (\Throwable $e) {
                if (! WebRestoreGate::active()) {
                    self::save($state, 'failed');
                } else {
                    return $capability;
                } // do not report an unstarted request if the fence is ambiguous
                throw $e;
            }
        } finally {
            WebRestoreGate::unlock($launch);
        }
        // A dropped browser connection must not deliberately abort this request. Hosting
        // limits can still terminate PHP; the durable recovery fence then remains in place.
        $previousAbort = function_exists('ignore_user_abort') ? ignore_user_abort(true) : null;
        try {
            $this->runLocked($id, true, $publishFullFiles);
        } catch (\Throwable) { /* Registered operation: consult its durable state, never retry blindly. */
        } finally {
            if ($previousAbort !== null) {
                ignore_user_abort((bool) $previousAbort);
            }
        }

        return $capability;
    }

    public function run(string $id): int
    {
        if (PHP_SAPI !== 'cli' || ! preg_match('/\A[a-f0-9]{32}\z/', $id)) {
            return 1;
        }
        // Drain HTTP requests (including the initiating POST) and known scheduled writers.
        $lock = null;
        $deadline = time() + 120;
        do {
            $lock = WebRestoreGate::lock('http', LOCK_EX);
            if ($lock) {
                break;
            }
            usleep(250000);
        } while (time() < $deadline);
        if (! $lock) {
            return 1;
        } // queued fence remains; never import while writers are active
        try {
            return $this->runLocked($id);
        } finally {
            WebRestoreGate::unlock($lock);
        }
    }

    private function runLocked(string $id, bool $directWeb = false, ?callable $publishFullFiles = null): int
    {
        if ($directWeb) {
            WebRestoreGate::assertDirectRequest();
        }
        $state = null;
        $entered = false;
        $mutationStarted = false;
        $reason = 'preflight';
        try {
            if (self::activeId() !== $id) {
                return 1;
            }
            $state = self::read(self::statePath($id));
            if (($state['phase'] ?? '') !== 'queued' || (($state['execution'] ?? 'detached') === 'direct') !== $directWeb) {
                return 1;
            }
            if (time() > ($state['created_at'] ?? 0) + 300) {
                throw new BackupSafetyException('Solicitud caducada.');
            }
            $state['worker_pid'] = getmypid();
            $state = self::save($state, 'checking');
            if (app()->isDownForMaintenance() || $this->backups->hasPendingRestore()) {
                throw new BackupSafetyException('Mantenimiento o recuperación pendiente.');
            }
            $this->checkEnvironment();
            $reason = 'target';
            $target = new DatabaseNativeConnection;
            if (! hash_equals($state['target'], $target->fingerprint)) {
                throw new BackupSafetyException('El destino ha cambiado.');
            }
            // This check also tests the updater lock before entering maintenance.
            $reason = 'verification';
            $external = ExternalSqlBackup::validStageName($state['name']) ? app(ExternalSqlBackup::class) : null;
            if ($directWeb && $external === null) {
                throw new BackupSafetyException('Solo se admite SQL externo en la importación web directa.');
            }
            if (self::legacyName($state['name'])) {
                throw new BackupSafetyException('El formato AVP ha sido retirado.');
            }
            if ($external !== null) {
                $external->check($state['name']);
            } else {
                $this->restore->check($state['name']);
            }
            $state = self::save($state, 'maintenance');
            $reason = 'maintenance';
            $entered = true; // if activation fails ambiguously, keep the fence
            if (Artisan::call('down') !== 0 || ! app()->isDownForMaintenance()) {
                throw new BackupSafetyException('No se pudo activar el mantenimiento.');
            }
            $reason = 'import';
            $state = self::save($state, 'backing_up');
            $progress = function (string $phase, ?string $prior = null) use (&$state, &$reason, &$mutationStarted): void {
                if ($phase === 'importing') {
                    $mutationStarted = true;
                }
                if ($prior !== null) {
                    $state['prior'] = $prior;
                }
                $reason = $phase === 'verifying' ? 'postcheck' : 'import';
                $state = self::save($state, $phase);
            };
            $afterImport = function () use ($external): void {
                // Still under the recovery journal and both service locks.
                $this->checkEnvironment();
                if ($external !== null) {
                    $external->clearFileCache();
                }
                $this->invalidateSessions();
            };
            $confirmation = 'RESTAURAR '.$target->config['database'];
            $result = $external !== null
                ? $this->restore->restoreExternal($state['name'], $confirmation, $external, $progress, $afterImport, $directWeb, $publishFullFiles)
                : $this->restore->restore($state['name'], $confirmation, $progress, $afterImport);
            $state['prior'] = $result['prior'];
            if (! in_array($result['status'], ['restored', 'rolled_back'], true) || $this->backups->hasPendingRestore()) {
                throw new BackupSafetyException('Recuperación pendiente.');
            }
            if ($external !== null) {
                try {
                    $external->discard($state['name'], null, true);
                } catch (\Throwable) {
                }
            }
            // No queued historical work may be resumed automatically.
            $reason = 'finalization';
            if (Artisan::call('up') !== 0 || app()->isDownForMaintenance()) {
                throw new BackupSafetyException('No se pudo finalizar el mantenimiento.');
            }
            self::save($state, $result['status']);
            if (! unlink(WebRestoreGate::activePath())) {
                throw new BackupSafetyException('No se pudo retirar el bloqueo web.');
            }

            return $result['status'] === 'restored' ? 0 : 1;
        } catch (\Throwable) {
            // Fail closed after maintenance or if another operation is already in maintenance.
            // Never disclose native SQL errors, credentials, or personal data in status files.
            if ($state) {
                try {
                    // For a direct request, a normal exception before the first data mutation
                    // can safely unwind maintenance, provided the recovery journal was never created.
                    if ($directWeb && $entered && ! $mutationStarted && ! $this->backups->hasPendingRestore() && app()->isDownForMaintenance()) {
                        if (Artisan::call('up') === 0 && ! app()->isDownForMaintenance()) {
                            $entered = false;
                        }
                    }
                    $safe = ! $entered && ! app()->isDownForMaintenance() && ! $this->backups->hasPendingRestore();
                    $state['reason'] = $reason;
                    if ($safe && ! @unlink(WebRestoreGate::activePath())) {
                        $safe = false;
                    }
                    self::save($state, $safe ? 'failed' : 'blocked');
                } catch (\Throwable) {
                }
            }

            return 1;
        }
    }

    public function invalidateSessions(): void
    {
        DB::transaction(function (): void {
            if (config('session.driver') === 'database') {
                DB::table('sessions')->delete();
            }
            DB::table('users')->update(['remember_token' => null]);
        });
        if (config('session.driver') === 'file') {
            // Laravel uses 40-character alphanumeric session identifiers. Never recurse or follow links.
            foreach (new \FilesystemIterator(storage_path('framework/sessions'), \FilesystemIterator::SKIP_DOTS) as $file) {
                if (! preg_match('/\A[a-zA-Z0-9]{40}\z/', $file->getFilename())) {
                    continue;
                }
                if ($file->isLink() || ! $file->isFile() || ! unlink($file->getPathname())) {
                    throw new BackupSafetyException('No se pudieron invalidar todas las sesiones locales.');
                }
            }
        }
    }

    /** Emergency release only after a human has verified the database and completed any recovery. */
    public function release(string $confirmation): void
    {
        $lock = WebRestoreGate::lock('http', LOCK_EX);
        if (! $lock) {
            throw new BackupSafetyException('Todavía hay un proceso activo.');
        }
        try {
            if (! WebRestoreGate::active() || $this->backups->hasPendingRestore()) {
                throw new BackupSafetyException('No hay bloqueo web o todavía existe una recuperación pendiente.');
            }
            $target = new DatabaseNativeConnection;
            if (! hash_equals('LIBERAR '.$target->config['database'], $confirmation)) {
                throw new BackupSafetyException('Confirmación incorrecta.');
            }
            $target->assertClientTarget();
            $state = self::read(self::statePath(self::activeId()));
            if (! hash_equals($state['target'], $target->fingerprint)) {
                throw new BackupSafetyException('El destino ha cambiado.');
            }
            $this->checkEnvironment();
            if (ExternalSqlBackup::validStageName($state['name']) || self::legacyName($state['name'])) {
                app(ExternalSqlBackup::class)->clearFileCache();
            }
            $this->invalidateSessions();
            self::save($state, 'released');
            if (! unlink(WebRestoreGate::activePath())) {
                throw new BackupSafetyException('No se pudo retirar el bloqueo web.');
            }
            // Never run artisan up here: the operator must do so after verifying the data.
        } finally {
            WebRestoreGate::unlock($lock);
        }
    }
}
