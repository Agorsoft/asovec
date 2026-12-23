<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;

/** A single, explicitly selected MySQL/MariaDB connection. */
final class DatabaseNativeConnection
{
    public const IDENTITY_SQL = 'SELECT JSON_ARRAY(DATABASE(), @@hostname, @@port, @@version, CURRENT_USER(), @@server_id, @@socket) AS backup_identity';

    public readonly array $config;

    public readonly string $driver;

    /** Actual SQL engine; keep driver unchanged for existing signed identities. */
    public readonly string $engine;

    public readonly string $path;

    private ?string $resolvedDump = null;

    private ?string $resolvedClient = null;

    public readonly string $fingerprint;

    private array $arguments;

    public function __construct(?string $searchPath = null)
    {
        $connection = DB::connection();
        $cfg = $this->config = $connection->getConfig();
        $this->driver = $connection->getDriverName();
        if (! in_array($this->driver, ['mysql', 'mariadb'], true)) {
            throw new BackupSafetyException('Esta versión de las copias manuales requiere MySQL o MariaDB.');
        }
        if (is_array($cfg['host'] ?? null) || isset($cfg['read']) || isset($cfg['write']) || ! empty($cfg['options']) || ! empty($cfg['prefix'])) {
            throw new BackupSafetyException('La conexión requiere opciones especiales. Solicite una copia al proveedor.');
        }
        if (! preg_match('/\A[A-Za-z0-9_$-]+\z/', (string) ($cfg['database'] ?? ''))) {
            throw new BackupSafetyException('Nombre de base de datos no admitido.');
        }
        $identity = json_decode((string) $connection->selectOne(self::IDENTITY_SQL)->backup_identity, true, 16, JSON_THROW_ON_ERROR);
        if (! is_array($identity) || count($identity) !== 7 || $identity[0] !== $cfg['database']) {
            throw new BackupSafetyException('No se pudo identificar la base de datos.');
        }
        $this->engine = stripos((string) $identity[3], 'mariadb') !== false ? 'mariadb' : 'mysql';
        $this->path = implode(PATH_SEPARATOR, [$searchPath ?? '', getenv('PATH') ?: '', '/usr/local/bin', '/usr/bin', '/bin', '/opt/homebrew/bin']);
        $host = (string) ($cfg['host'] ?? '127.0.0.1');
        $socket = (string) ($cfg['unix_socket'] ?? '');
        if ($socket === '' && $host === 'localhost') {
            $socket = (string) $identity[6];
        }
        $this->arguments = ['--user='.(string) $cfg['username']];
        if ($socket !== '') {
            array_push($this->arguments, '--protocol=SOCKET', '--socket='.$socket);
        } else {
            array_push($this->arguments, '--protocol=TCP', '--host='.$host, '--port='.($cfg['port'] ?? 3306));
        }
        $this->fingerprint = hash('sha256', json_encode([$this->driver, $this->arguments, $identity], JSON_THROW_ON_ERROR));
        $this->identity = $identity;
    }

    private array $identity;

    public function dumpBinary(): string
    {
        return $this->resolvedDump ??= DatabaseBackupBinary::resolve($this->engine, $this->path, ['mysql' => config('updates.mysqldump_binary')], fn (string $binary) => $this->matchingBinary($binary));
    }

    public function clientBinary(): string
    {
        return $this->resolvedClient ??= DatabaseBackupBinary::resolveClient($this->engine, $this->path, config('updates.mysql_binary'), $this->dumpBinary(), fn (string $binary) => $this->matchingBinary($binary));
    }

    private function matchingBinary(string $binary): bool
    {
        try {
            $probe = $this->process([$binary, '--version'], 10);
            $probe->run();

            return $probe->isSuccessful()
                && DatabaseBackupBinary::family($probe->getOutput().' '.$probe->getErrorOutput()) === $this->engine;
        } catch (\Throwable) {
            return false;
        }
    }

    public function process(array $command, int $timeout): Process
    {
        $process = new Process($command, base_path(), [
            'PATH' => $this->path,
            'MYSQL_PWD' => (string) ($this->config['password'] ?? ''),
            // Avoid inherited login-path credentials overriding MYSQL_PWD.
            'MYSQL_TEST_LOGIN_FILE' => storage_path('app/private/asovec-backups/.no-mysql-login-file'),
        ]);
        $process->setTimeout($timeout);

        return $process;
    }

    public function clientCommand(): array
    {
        return [$this->clientBinary(), '--no-defaults', '--batch', '--raw', '--skip-column-names', '--binary-mode', '--local-infile=0', '--skip-reconnect', '--default-character-set=utf8mb4', ...$this->arguments, '--database='.$this->config['database']];
    }

    public function assertClientTarget(): void
    {
        $process = $this->process([...$this->clientCommand(), '--execute='.self::IDENTITY_SQL], 15);
        $process->run();
        if (! $process->isSuccessful() || json_decode(trim($process->getOutput()), true) !== $this->identity) {
            throw new BackupSafetyException('El cliente SQL no coincide con la conexión de Laravel. No se realizará la operación.');
        }
    }

    public function dumpCommand(): array
    {
        $binary = $this->dumpBinary();
        $command = [$binary, '--no-defaults', '--single-transaction', '--quick', '--skip-lock-tables', '--skip-add-locks', '--add-drop-table', '--default-character-set=utf8mb4', '--hex-blob', '--complete-insert', '--tz-utc', ...$this->arguments];
        if (! $this->matchingBinary($binary)) {
            throw new BackupSafetyException('No se pudo confirmar el fabricante del ejecutable de copia.');
        }
        if ($this->engine === 'mysql') {
            array_push($command, '--no-tablespaces', '--set-gtid-purged=OFF');
        }

        return [...$command, '--', (string) $this->config['database']];
    }
}
