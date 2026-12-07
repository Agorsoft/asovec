<?php

namespace App\Services;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\Process\Process;

/** Only the local CLI worker may import SQL. The browser has a read-only status capability. */
final class WebDatabaseRestore
{
    public function __construct(private DatabaseRestore $restore, private DatabaseBackup $backups) {}

    private static function statePath(string $id): string
    {
        if (! preg_match('/\A[a-f0-9]{32}\z/', $id)) throw new BackupSafetyException('Identificador inválido.');
        return WebRestoreGate::directory().'/.web-restore-'.$id.'.json';
    }

    private static function read(string $path): array
    {
        if (is_link($path) || ! is_file($path) || filesize($path) > 16384) throw new BackupSafetyException('Registro inexistente o inválido.');
        $data = json_decode(file_get_contents($path), true, 16, JSON_THROW_ON_ERROR);
        if (! is_array($data)) throw new BackupSafetyException('Registro inválido.');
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
        if (! is_string($id) || ! preg_match('/\A[a-f0-9]{32}\z/', $id)) throw new BackupSafetyException('Registro activo inválido.');
        return $id;
    }

    public static function status(string $capability): ?array
    {
        if (! preg_match('/\A([a-f0-9]{32})\.([a-f0-9]{64})\z/', $capability, $parts)) return null;
        try {
            $state = self::read(self::statePath($parts[1]));
            if (! hash_equals((string) ($state['token_hash'] ?? ''), hash('sha256', $parts[2])) || time() > ($state['created_at'] ?? 0) + 86400) return null;
            return ['phase' => $state['phase'], 'updated_at' => $state['updated_at'], 'reason' => $state['reason'] ?? null];
        } catch (\Throwable) { return null; }
    }

    public static function history(): array
    {
        $entries = [];
        foreach (glob(WebRestoreGate::directory().'/.web-restore-*.json') ?: [] as $path) {
            if (! preg_match('/\A\.web-restore-[a-f0-9]{32}\.json\z/', basename($path))) continue;
            try {
                $data = self::read($path);
                if (! DatabaseBackup::validName($data['name'] ?? '') || ! is_int($data['updated_at'] ?? null)) continue;
                $entries[] = ['name' => $data['name'], 'phase' => (string) $data['phase'], 'updated_at' => $data['updated_at'], 'prior' => isset($data['prior']) && DatabaseBackup::validName($data['prior']) ? $data['prior'] : null];
            } catch (\Throwable) {}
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
            if (! str_starts_with($directory, '/')) continue;
            foreach (['php'.$branch, 'php'.$compact, 'php'] as $name) {
                $candidates[] = rtrim($directory, '/').'/'.$name;
            }
        }
        $paths = $override ? [$override] : [PHP_BINDIR.'/php', dirname(PHP_BINARY).'/php', PHP_BINARY,
            ...$candidates, '/usr/local/bin/php', '/usr/bin/php', '/opt/homebrew/bin/php',
            '/opt/alt/php'.$compact.'/usr/bin/php', '/opt/cpanel/ea-php'.$compact.'/root/usr/bin/php', '/opt/plesk/php/'.$branch.'/bin/php'];
        foreach (array_unique($paths) as $path) {
            if (! is_string($path) || ! str_starts_with($path, '/') || ! is_file($path) || ! is_executable($path)) continue;
            try {
                $probe = new Process([$path, '-r', 'echo PHP_SAPI."|".PHP_MAJOR_VERSION.".".PHP_MINOR_VERSION;'], base_path());
                $probe->setTimeout(10)->run();
                if ($probe->isSuccessful() && trim($probe->getOutput()) === 'cli|'.$branch) return $path;
            } catch (\Throwable) {}
        }
        throw new BackupSafetyException('No se encontró PHP CLI compatible. Revise UPDATE_PHP_BINARY.');
    }

    public function checkEnvironment(): void
    {
        if (config('app.maintenance.driver', 'file') !== 'file') throw new BackupSafetyException('Se requiere mantenimiento local basado en archivos.');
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
        if (! in_array(config('queue.default'), ['sync', 'database'], true)) throw new BackupSafetyException('La restauración web solo admite colas sync o database detenidas.');
        if (! Schema::hasColumn('users', 'remember_token')) throw new BackupSafetyException('No se puede invalidar las sesiones de forma segura.');
        if (config('queue.default') === 'database' && ((config('queue.connections.database.connection') && config('queue.connections.database.connection') !== config('database.default')) || config('queue.connections.database.table') !== 'jobs')) throw new BackupSafetyException('La cola utiliza una configuración de base de datos no admitida.');
        if (Schema::hasTable('jobs') && DB::table('jobs')->exists()) throw new BackupSafetyException('Hay trabajos en cola. Procéselos y detenga los trabajadores antes de restaurar.');
    }

    /** Called only by the authenticated POST controller, while its HTTP shared lock is held. */
    public function queue(string $name, string $confirmation): string
    {
        if (! DatabaseBackup::validName($name)) throw new BackupSafetyException('Nombre de copia inválido.');
        if (! function_exists('proc_open') || ! is_executable('/bin/sh')) throw new BackupSafetyException('El alojamiento no permite iniciar un proceso independiente.');
        $nohup = is_executable('/usr/bin/nohup') ? '/usr/bin/nohup' : (is_executable('/bin/nohup') ? '/bin/nohup' : null);
        if ($nohup === null) throw new BackupSafetyException('No se encuentra el ejecutable nohup.');
        $php = $this->php();
        $lock = WebRestoreGate::lock('launch', LOCK_EX);
        if (! $lock) throw new BackupSafetyException('Ya se está iniciando otra restauración.');
        try {
            if (WebRestoreGate::active() || $this->backups->hasPendingRestore() || app()->isDownForMaintenance()) throw new BackupSafetyException('Hay una operación pendiente o mantenimiento activo.');
            $this->checkEnvironment();
            $target = new DatabaseNativeConnection();
            if (! hash_equals('RESTAURAR '.$target->config['database'], $confirmation)) throw new BackupSafetyException('Confirmación de destino incorrecta.');
            // Avoid hashing/importing large files in the web request. The worker performs the full check.
            $path = $this->backups->path($name);
            if ($path === null) throw new BackupSafetyException('Copia inexistente.');
            DatabaseBackupManifest::read($path);
            $id = bin2hex(random_bytes(16));
            $token = bin2hex(random_bytes(32));
            self::save(['id' => $id, 'token_hash' => hash('sha256', $token), 'created_at' => time(), 'name' => $name, 'target' => $target->fingerprint], 'queued');
            DatabaseBackupManifest::write(WebRestoreGate::activePath(), ['id' => $id]);
            // No user-controlled SQL, password or confirmation is put into a shell command.
            // The one-time ID is generated above; all path arguments are shell escaped.
            $command = escapeshellarg($nohup).' '.escapeshellarg($php).' '.escapeshellarg(base_path('artisan')).' asovec:restore-web '.escapeshellarg($id).' </dev/null >/dev/null 2>&1 &';
            try {
                $launch = new Process(['/bin/sh', '-c', $command], base_path());
                $launch->setTimeout(10)->run();
                // If launch is uncertain, keep the fence. The status page explains recovery.
                if (! $launch->isSuccessful()) throw new \RuntimeException();
            } catch (\Throwable) {
                // Do not change the queued state: the child may already have started.
            }
            return $id.'.'.$token;
        } finally { WebRestoreGate::unlock($lock); }
    }

    public function run(string $id): int
    {
        if (PHP_SAPI !== 'cli' || ! preg_match('/\A[a-f0-9]{32}\z/', $id)) return 1;
        // Drain HTTP requests (including the initiating POST) and known scheduled writers.
        $lock = null;
        $deadline = time() + 120;
        do {
            $lock = WebRestoreGate::lock('http', LOCK_EX);
            if ($lock) break;
            usleep(250000);
        } while (time() < $deadline);
        if (! $lock) return 1; // queued fence remains; never import while writers are active
        $state = null;
        $entered = false;
        $reason = 'preflight';
        try {
            if (self::activeId() !== $id) return 1;
            $state = self::read(self::statePath($id));
            if (($state['phase'] ?? '') !== 'queued') return 1;
            if (time() > ($state['created_at'] ?? 0) + 300) throw new BackupSafetyException('Solicitud caducada.');
            $state = self::save($state, 'checking');
            if (app()->isDownForMaintenance() || $this->backups->hasPendingRestore()) throw new BackupSafetyException('Mantenimiento o recuperación pendiente.');
            $this->checkEnvironment();
            $reason = 'target';
            $target = new DatabaseNativeConnection();
            if (! hash_equals($state['target'], $target->fingerprint)) throw new BackupSafetyException('El destino ha cambiado.');
            // This check also tests the updater lock before entering maintenance.
            $reason = 'verification';
            $this->restore->check($state['name']);
            $state = self::save($state, 'maintenance');
            $reason = 'maintenance';
            $entered = true; // if activation fails ambiguously, keep the fence
            if (Artisan::call('down') !== 0 || ! app()->isDownForMaintenance()) throw new BackupSafetyException('No se pudo activar el mantenimiento.');
            $reason = 'import';
            $state = self::save($state, 'backing_up');
            $result = $this->restore->restore(
                $state['name'],
                'RESTAURAR '.$target->config['database'],
                function (string $phase) use (&$state, &$reason): void {
                    $reason = $phase === 'verifying' ? 'postcheck' : 'import';
                    $state = self::save($state, $phase);
                },
                function (): void {
                    // Still under the restore journal and both service locks: if a postcheck fails,
                    // the service rolls back before the maintenance gate is allowed to reopen.
                    $this->checkEnvironment();
                    $this->invalidateSessions();
                },
            );
            $state['prior'] = $result['prior'];
            if (! in_array($result['status'], ['restored', 'rolled_back'], true) || $this->backups->hasPendingRestore()) throw new BackupSafetyException('Recuperación pendiente.');
            // No queued historical work may be resumed automatically.
            $reason = 'finalization';
            if (Artisan::call('up') !== 0 || app()->isDownForMaintenance()) throw new BackupSafetyException('No se pudo finalizar el mantenimiento.');
            self::save($state, $result['status']);
            if (! unlink(WebRestoreGate::activePath())) throw new BackupSafetyException('No se pudo retirar el bloqueo web.');
            return $result['status'] === 'restored' ? 0 : 1;
        } catch (\Throwable) {
            // Fail closed after maintenance or if another operation is already in maintenance.
            // Never disclose native SQL errors, credentials, or personal data in status files.
            if ($state) {
                try {
                    $safe = ! $entered && ! app()->isDownForMaintenance() && ! $this->backups->hasPendingRestore();
                    $state['reason'] = $reason;
                    if ($safe && ! @unlink(WebRestoreGate::activePath())) $safe = false;
                    self::save($state, $safe ? 'failed' : 'blocked');
                } catch (\Throwable) {}
            }
            return 1;
        } finally { WebRestoreGate::unlock($lock); }
    }

    private function invalidateSessions(): void
    {
        DB::transaction(function (): void {
            if (config('session.driver') === 'database') DB::table('sessions')->delete();
            DB::table('users')->update(['remember_token' => null]);
        });
        if (config('session.driver') === 'file') {
            // Laravel uses 40-character alphanumeric session identifiers. Never recurse or follow links.
            foreach (new \FilesystemIterator(storage_path('framework/sessions'), \FilesystemIterator::SKIP_DOTS) as $file) {
                if (! preg_match('/\A[a-zA-Z0-9]{40}\z/', $file->getFilename())) continue;
                if ($file->isLink() || ! $file->isFile() || ! unlink($file->getPathname())) throw new BackupSafetyException('No se pudieron invalidar todas las sesiones locales.');
            }
        }
    }

    /** Emergency release only after a human has verified the database and completed any recovery. */
    public function release(string $confirmation): void
    {
        $lock = WebRestoreGate::lock('http', LOCK_EX);
        if (! $lock) throw new BackupSafetyException('Todavía hay un proceso activo.');
        try {
            if (! WebRestoreGate::active() || $this->backups->hasPendingRestore()) throw new BackupSafetyException('No hay bloqueo web o todavía existe una recuperación pendiente.');
            $target = new DatabaseNativeConnection();
            if (! hash_equals('LIBERAR '.$target->config['database'], $confirmation)) throw new BackupSafetyException('Confirmación incorrecta.');
            $target->assertClientTarget();
            $state = self::read(self::statePath(self::activeId()));
            if (! hash_equals($state['target'], $target->fingerprint)) throw new BackupSafetyException('El destino ha cambiado.');
            $this->checkEnvironment();
            $this->invalidateSessions();
            self::save($state, 'released');
            if (! unlink(WebRestoreGate::activePath())) throw new BackupSafetyException('No se pudo retirar el bloqueo web.');
            // Never run artisan up here: the operator must do so after verifying the data.
        } finally { WebRestoreGate::unlock($lock); }
    }
}
