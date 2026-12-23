<?php

// Standalone service-flow simulation. No Laravel, native SQL clients or real database.
// Execute directly with PHP, not through Pest.

namespace Illuminate\Support\Facades {
    class DB
    {
        public static function connection()
        {
            return new \FakeConnection;
        }

        public static function purge() {}

        public static function transaction($fn)
        {
            return $fn();
        }

        public static function table($name)
        {
            return new class($name)
            {
                public function __construct(private string $name) {}

                public function exists()
                {
                    return $this->name === 'jobs' && $GLOBALS['jobs'];
                }

                public function delete()
                {
                    if ($this->name === 'sessions') {
                        $GLOBALS['sessions_cleared']++;
                    }
                }

                public function update($data)
                {
                    if ($this->name === 'users' && array_key_exists('remember_token', $data)) {
                        $GLOBALS['tokens_cleared']++;
                    }
                }
            };
        }
    }
    class Schema
    {
        public static function hasTable($table)
        {
            return true;
        }

        public static function hasColumn($table, $column)
        {
            return true;
        }
    }
    class Artisan
    {
        public static function call($command)
        {
            if ($command === 'down') {
                $GLOBALS['down'] = true;
            } elseif ($command === 'up') {
                $GLOBALS['down'] = false;
            } else {
                throw new \Exception('Unexpected command');
            }

            return 0;
        }
    }
}

namespace Symfony\Component\Process {
    class Process
    {
        public const OUT = 'out';

        private $input;

        private string $output = '';

        private bool $success = true;

        public function __construct(private array $args, ...$rest) {}

        public function setTimeout($t)
        {
            return $this;
        }

        public function setInput($in)
        {
            $this->input = $in;
        }

        public function run($cb = null)
        {
            if (in_array('-r', $this->args, true)) {
                $this->output = in_array('echo PHP_VERSION;', $this->args, true) ? PHP_VERSION : 'cli|'.PHP_MAJOR_VERSION.'.'.PHP_MINOR_VERSION;
            } elseif ($this->args[0] === '/bin/sh') {
                $GLOBALS['detachedLaunches'] = ($GLOBALS['detachedLaunches'] ?? 0) + 1;
                $this->output = '1234'; // simulate detached launch; worker run() is invoked explicitly below
                if (preg_match('/\.launch-probe-[a-f0-9]{32}\.exit/', implode(' ', $this->args), $match)) {
                    file_put_contents(storage_path('app/private/asovec-backups/'.$match[0]), "0\n");
                }
            } elseif (in_array('--version', $this->args, true)) {
                $this->output = in_array($GLOBALS['storage'].'/composer.php', $this->args, true) ? 'Composer version 2.8.0' : 'mysqldump MySQL 8.4';
            } elseif (str_contains(implode(' ', $this->args), '--execute=')) {
                $this->output = json_encode($GLOBALS['identity']);
            } elseif (basename($this->args[0]) === 'mysqldump') {
                $this->output = 'FAKE_STATE:'.$GLOBALS['state'];
                if ($GLOBALS['failDump'] ?? false) {
                    $this->success = false;
                }
            } else {
                $GLOBALS['imports']++;
                $sql = stream_get_contents($this->input);
                if ($GLOBALS['failImports'] > 0) {
                    $GLOBALS['failImports']--;
                    $GLOBALS['state'] = 'partial';
                    $this->success = false;
                } else {
                    $GLOBALS['state'] = substr($sql, strlen('FAKE_STATE:'));
                    $GLOBALS['jobs'] = $GLOBALS['state'] === 'old with jobs';
                    if (isset($GLOBALS['schemaAfterImport'])) {
                        $GLOBALS['schemaDDL'] = $GLOBALS['schemaAfterImport'];
                    }
                }
            }
            if ($cb && $this->output !== '') {
                $cb(self::OUT, $this->output);
            }

            return $this->success ? 0 : 1;
        }

        public function getOutput()
        {
            return $this->output;
        }

        public function getErrorOutput()
        {
            return '';
        }

        public function clearOutput()
        {
            $this->output = '';
        }

        public function clearErrorOutput() {}

        public function isSuccessful()
        {
            return $this->success;
        }

        public function isRunning()
        {
            return false;
        }

        public function stop($t) {}
    }
}

namespace App\Services {
    // Simulates the data importer only; the journal, native rollback and web gate are real services.
    class ExternalSqlBackup
    {
        public function __construct($backups = null) {}

        public static function validStageName(string $name): bool
        {
            return preg_match('/\Aasovec-sql-import-[a-f0-9]{32}\z/', $name) === 1;
        }

        public function checkRuntime(): void {}

        public function assertWebSize(array $stage): void
        {
            if ($GLOBALS['stage_too_large'] ?? false) {
                throw new BackupSafetyException('web size limit');
            }
        }

        public function stageMetadata($name, $target, $owner = null): array
        {
            if ($owner !== null && $owner !== ($GLOBALS['stage_owner'] ?? 'test-admin')) {
                throw new BackupSafetyException('wrong owner');
            }

            return ['owner' => $GLOBALS['stage_owner'] ?? 'test-admin'];
        }

        public function check($name): void
        {
            if (! ($GLOBALS['portable_valid'] ?? true)) {
                throw new BackupSafetyException('invalid stage');
            }
        }

        public function openStage($name, $target): array
        {
            $this->check($name);

            return [['owner' => $GLOBALS['stage_owner'] ?? 'test-admin'], [tmpfile()], []];
        }

        public function apply($stage, $input, $schema, $direct = false): void
        {
            if ($direct) {
                WebRestoreGate::assertDirectRequest();
                $status = WebDatabaseRestore::status($GLOBALS['direct_status_token']);
                if (($status['phase'] ?? null) !== 'importing' || empty($status['prior'])) {
                    throw new BackupSafetyException('missing preventive status');
                }
            } if (! $GLOBALS['down']) {
                throw new BackupSafetyException('maintenance required');
            } if ($GLOBALS['portable_fail'] ?? false) {
                $GLOBALS['state'] = 'partial portable';
                throw new BackupSafetyException('simulated portable failure');
            } $GLOBALS['state'] = 'portable data';
        }

        public function clearFileCache(): void
        {
            $GLOBALS['portable_cache_clears'] = ($GLOBALS['portable_cache_clears'] ?? 0) + 1;
        }

        public function discard($name, $owner = null, $worker = false): void {}
    }
}

namespace {
    use App\Services\BackupSafetyException;
    use App\Services\DatabaseBackup;
    use App\Services\DatabaseBackupManifest;
    use App\Services\DatabaseRestore;
    use App\Services\EnvironmentDiagnostics;
    use App\Services\ExternalSqlBackup;
    use App\Services\WebDatabaseRestore;
    use App\Services\WebRestoreGate;

    $GLOBALS['storage'] = sys_get_temp_dir().'/asovec-harness-'.bin2hex(random_bytes(6));
    mkdir($GLOBALS['storage'], 0700);
    $GLOBALS['identity'] = ['isolated_test', 'localhost', 3306, '8.4.2', 'tester@localhost', 1, '/tmp/test.sock'];
    $GLOBALS['state'] = 'original';
    $GLOBALS['failImports'] = 0;
    $GLOBALS['imports'] = 0;
    $GLOBALS['down'] = false;
    $GLOBALS['jobs'] = false;
    $GLOBALS['sessions_cleared'] = 0;
    $GLOBALS['tokens_cleared'] = 0;
    function config($k, $d = null)
    {
        return match ($k) {
            'app.key' => 'test-key','app.maintenance.driver' => 'file','session.driver' => 'database','session.table' => 'sessions','database.default' => 'mysql','queue.default' => 'sync','updates.php_binary' => PHP_BINARY,'updates.composer_binary' => $GLOBALS['storage'].'/composer.php','updates.mysqldump_binary' => $GLOBALS['storage'].'/mysqldump','updates.mysql_binary' => $GLOBALS['storage'].'/mysql',default => $d
        };
    }
    function storage_path($p = '')
    {
        return $GLOBALS['storage'].'/'.$p;
    }
    function base_path($p = '')
    {
        return dirname(__DIR__, 2).($p ? '/'.$p : '');
    }
    function app_path($p = '')
    {
        return base_path('app/'.$p);
    }
    function config_path($p = '')
    {
        return base_path('config/'.$p);
    }
    function public_path($p = '')
    {
        return base_path('public/'.$p);
    }
    class FakeRequest
    {
        public object $attributes;

        public bool $direct = false;

        public string $route = 'asovec/sql/restaurar';

        public function __construct()
        {
            $this->attributes = new class
            {
                private array $values = [];

                public function get($key)
                {
                    return $this->values[$key] ?? null;
                }

                public function set($key, $value)
                {
                    $this->values[$key] = $value;
                }
            };
        }

        public function isSecure()
        {
            return true;
        }

        public function isMethod($method)
        {
            return $this->direct && $method === 'POST';
        }

        public function is(...$paths)
        {
            return $this->direct && in_array($this->route, $paths, true);
        }
    }
    function request()
    {
        return $GLOBALS['fakeRequest'] ??= new FakeRequest;
    }
    function app($abstract = null)
    {
        if ($abstract === ExternalSqlBackup::class) {
            return new ExternalSqlBackup;
        }

        return new class
        {
            public function isDownForMaintenance()
            {
                return $GLOBALS['down'];
            }
        };
    }
    class FakeConnection
    {
        public function getConfig()
        {
            return ['host' => '127.0.0.1', 'port' => 3306, 'database' => 'isolated_test', 'username' => 'tester', 'password' => 'fake', 'prefix' => '', 'options' => []];
        }

        public function getDriverName()
        {
            return 'mysql';
        }

        public function selectOne($sql, $args = [])
        {
            if (str_contains($sql, 'VERSION() AS version')) {
                return (object) ['version' => '8.4.2', 'comment' => 'MySQL Community Server'];
            }if (str_contains($sql, 'JSON_ARRAY')) {
                return (object) ['backup_identity' => json_encode($GLOBALS['identity'])];
            } if (str_contains($sql, 'SHOW CREATE TABLE')) {
                return (object) ['Create Table' => $GLOBALS['schemaDDL'] ?? 'CREATE TABLE `migrations` (`id` int) ENGINE=InnoDB AUTO_INCREMENT=2 DEFAULT CHARSET=utf8mb4'];
            }

            return (object) ['n' => 0];
        }

        public function select($sql, $args = [])
        {
            return [(object) ['name' => 'migrations', 'type' => 'BASE TABLE', 'engine' => 'InnoDB']];
        }

        public function table($t)
        {
            return new class
            {
                public function orderBy($k)
                {
                    return $this;
                }

                public function get()
                {
                    return $this;
                }

                public function all()
                {
                    return [(object) ['id' => 1, 'migration' => 'test', 'batch' => 1]];
                }
            };
        }
    }
    foreach (['BackupSafetyException', 'DatabaseBackupBinary', 'AppVersion', 'DatabaseNativeConnection', 'DatabaseBackupManifest', 'DatabaseBackup', 'WebRestoreGate', 'DatabaseRestore', 'WebDatabaseRestore', 'PortableBackupSchema', 'EnvironmentDiagnostics'] as $name) {
        require base_path('app/Services/'.$name.'.php');
    }
    foreach (['mysql', 'mysqldump', 'composer.php'] as $file) {
        file_put_contents($GLOBALS['storage'].'/'.$file, '');
        chmod($GLOBALS['storage'].'/'.$file, 0700);
    }
    function check($condition, $name)
    {
        if (! $condition) {
            throw new Exception('FAIL '.$name);
        }echo "OK $name\n";
    }
    function reject($fn, $name)
    {
        try {
            $fn();
        } catch (BackupSafetyException $e) {
            echo "OK $name: {$e->getMessage()}\n";

            return;
        }throw new Exception('FAIL '.$name);
    }
    try {
        $b = new DatabaseBackup;
        $r = new DatabaseRestore($b);
        $diagnostic = new EnvironmentDiagnostics(new WebDatabaseRestore($r, $b));
        $report = $diagnostic->report();
        $statuses = array_column($report, 'status', 'label');
        check($statuses['Conexión SQL'] === 'ok' && $statuses['PHP CLI compatible'] === 'ok' && $statuses['Composer 2'] === 'ok' && $statuses['Ejecutable de volcado'] === 'ok' && $statuses['Cliente SQL y destino'] === 'ok' && $statuses['Estructura SQL restaurable'] === 'ok' && $statuses['Arranque independiente efectivo'] === 'ok', 'diagnostics reports successful simulated native probes');
        check($GLOBALS['imports'] === 0 && ! $GLOBALS['down'] && count(glob(storage_path('app/private/asovec-backups/.launch-probe-*.exit')) ?: []) === 0 && $GLOBALS['state'] === 'original', 'diagnostics does not import, dump or enable maintenance');
        check(! str_contains(json_encode($report), 'test-key') && ! str_contains(json_encode($report), 'isolated_test') && ! str_contains(json_encode($report), 'tester@localhost'), 'diagnostics omits connection and key secrets');
        $GLOBALS['jobs'] = true;
        check(array_column($diagnostic->report(), 'status', 'label')['Sesiones, mantenimiento y colas'] === 'error', 'diagnostics flags pending jobs');
        $GLOBALS['jobs'] = false;
        $name = $b->create();
        check(count($b->listing()) === 1, 'create manifest and dump');
        $r->check($name);
        check($GLOBALS['imports'] === 0, 'check does not import');
        $path = $b->path($name);
        $original = file_get_contents($path);
        file_put_contents($path, 'changed');
        reject(fn () => $r->check($name), 'reject tampering');
        file_put_contents($path, $original);
        reject(fn () => $r->restore($name, 'RESTAURAR isolated_test'), 'maintenance required');
        $GLOBALS['down'] = true;
        $GLOBALS['state'] = 'newer';
        reject(fn () => $r->restore($name, 'wrong'), 'confirmation required');
        $result = $r->restore($name, 'RESTAURAR isolated_test');
        check($result['status'] === 'restored' && $GLOBALS['state'] === 'original' && ! $b->hasPendingRestore() && count($b->listing()) === 2, 'restore and preserve prior copy');
        $GLOBALS['state'] = 'changed again';
        $GLOBALS['failImports'] = 1;
        $result = $r->restore($name, 'RESTAURAR isolated_test');
        check($result['status'] === 'rolled_back' && $GLOBALS['state'] === 'changed again' && ! $b->hasPendingRestore(), 'automatic rollback');
        $GLOBALS['state'] = 'before interruption';
        $GLOBALS['failImports'] = 2;
        reject(fn () => $r->restore($name, 'RESTAURAR isolated_test'), 'failed rollback retains pending marker');
        check($b->hasPendingRestore() && $GLOBALS['state'] === 'partial', 'pending marker retained');
        reject(fn () => $b->create(), 'pending blocks new backup');
        reject(fn () => $b->delete($name), 'pending blocks deletion');
        $result = $r->recover('RESTAURAR isolated_test');
        check($result['status'] === 'recovered' && $GLOBALS['state'] === 'before interruption' && ! $b->hasPendingRestore(), 'explicit recovery');
        check($GLOBALS['down'], 'maintenance stays enabled');

        // Reproduce a legacy authenticated manifest with implicit charset and a native
        // restore that returns an explicit, equivalent charset in SHOW CREATE TABLE.
        $ddlImplicit = "CREATE TABLE `migrations` (\n  `id` int,\n  `migration` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL\n) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";
        $ddlExplicit = str_replace(' COLLATE utf8mb4_unicode_ci NOT NULL', ' CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL', $ddlImplicit);
        $GLOBALS['schemaDDL'] = $ddlImplicit;
        $GLOBALS['state'] = 'charset original';
        $charsetName = $b->create();
        $GLOBALS['schemaDDL'] = $ddlExplicit;
        $r->check($charsetName);
        check(true, 'legacy signed implicit schema accepted against equivalent explicit representation');
        $GLOBALS['schemaDDL'] = str_replace('varchar(255)', 'varchar(254)', $ddlExplicit);
        reject(fn () => $r->check($charsetName), 'real column length change still rejected');
        $GLOBALS['schemaDDL'] = str_replace('COLLATE utf8mb4_unicode_ci NOT NULL', 'COLLATE utf8mb4_bin NOT NULL', $ddlExplicit);
        reject(fn () => $r->check($charsetName), 'real column collation change still rejected');
        $GLOBALS['schemaDDL'] = $ddlImplicit;
        $GLOBALS['schemaAfterImport'] = $ddlExplicit;
        $GLOBALS['state'] = 'charset rollback original';
        $GLOBALS['failImports'] = 1;
        $result = $r->restore($charsetName, 'RESTAURAR isolated_test');
        check($result['status'] === 'rolled_back' && $GLOBALS['state'] === 'charset rollback original' && ! $b->hasPendingRestore(), 'native automatic recovery accepts equivalent charset representation');
        $GLOBALS['schemaDDL'] = $ddlImplicit;
        $GLOBALS['state'] = 'charset recovery original';
        $GLOBALS['failImports'] = 2;
        reject(fn () => $r->restore($charsetName, 'RESTAURAR isolated_test'), 'failed recovery keeps pending with charset fixture');
        $result = $r->recover('RESTAURAR isolated_test');
        check($result['status'] === 'recovered' && $GLOBALS['state'] === 'charset recovery original' && ! $b->hasPendingRestore(), 'legacy pending recovery accepts equivalent charset representation');
        $explicitName = $b->create();
        $GLOBALS['schemaDDL'] = $ddlImplicit;
        $r->check($explicitName);
        check(true, 'explicit signed schema accepted against implicit representation');
        unset($GLOBALS['schemaDDL'],$GLOBALS['schemaAfterImport']);

        // Web flow: simulated detached child, no real HTTP, database or native SQL client.
        $GLOBALS['down'] = false;
        $web = new WebDatabaseRestore($r, $b);
        $gate = WebRestoreGate::class;
        $manifest = DatabaseBackupManifest::class;
        $restoreClass = DatabaseRestore::class;
        check($restoreClass::compatibleVersion('1.5.0', '1.5.1') && ! $restoreClass::compatibleVersion('1.4.0', '1.5.1') && ! $restoreClass::compatibleVersion('1.5.1', '1.5.0'), 'explicit patch compatibility only');
        check($restoreClass::compatibleVersion('1.5.0', '1.6.0') && $restoreClass::compatibleVersion('1.5.1', '1.6.0') && ! $restoreClass::compatibleVersion('1.4.0', '1.6.0') && ! $restoreClass::compatibleVersion('1.6.0', '1.5.1'), '1.6.0 compatibility allowlist');
        // Seal a real simulated 1.5.0 manifest with same target and schema, without changing SQL.
        $data = $manifest::read($path);
        $data['app_version'] = '1.5.0';
        $data['hmac'] = $manifest::sign($data, $manifest::key());
        $manifest::write($path.'.json', $data);
        $r->check($name);
        check(true, 'signed 1.5.0 backup accepted on current version');
        reject(fn () => $web->queue($name, 'wrong'), 'web rejects wrong destination');
        $GLOBALS['jobs'] = true;
        reject(fn () => $web->queue($name, 'RESTAURAR isolated_test'), 'web rejects pending jobs');
        $GLOBALS['jobs'] = false;
        $http = $gate::lock('http', LOCK_SH);
        check(is_resource($http), 'HTTP holds shared lock');
        $token = $web->queue($name, 'RESTAURAR isolated_test');
        $id = explode('.', $token)[0];
        check($gate::active() && $web::status($token)['phase'] === 'queued', 'private queue and status created');
        check($web::status($id.'.'.str_repeat('0', 64)) === null, 'wrong status capability rejected');
        check($gate::lock('http', LOCK_EX) === null, 'worker cannot enter during active HTTP request');
        reject(fn () => $gate::writer(fn () => null), 'scheduled writer blocked');
        reject(fn () => $web->queue($name, 'RESTAURAR isolated_test'), 'duplicate web request blocked');
        reject(fn () => $b->create(), 'new manual backup blocked during web restore');
        reject(fn () => $b->delete($name), 'delete blocked during web restore');
        $gate::unlock($http);
        $GLOBALS['state'] = 'newer web';
        check($web->run($id) === 0 && $GLOBALS['state'] === 'original' && ! $GLOBALS['down'] && ! $gate::active() && $web::status($token)['phase'] === 'restored', 'web worker restores and releases maintenance');
        check($GLOBALS['sessions_cleared'] === 1 && $GLOBALS['tokens_cleared'] === 1, 'old sessions and remember tokens invalidated');
        check($web->run($id) === 1, 'completed request cannot be replayed');
        $token = $web->queue($name, 'RESTAURAR isolated_test');
        $id = explode('.', $token)[0];
        file_put_contents($path, 'altered');
        $imports = $GLOBALS['imports'];
        check($web->run($id) === 1 && $web::status($token)['phase'] === 'failed' && ! $gate::active() && ! $GLOBALS['down'] && $GLOBALS['imports'] === $imports, 'web rejects changed SQL before maintenance/import');
        file_put_contents($path, $original);
        $GLOBALS['state'] = 'web prior';
        $GLOBALS['failImports'] = 1;
        $token = $web->queue($name, 'RESTAURAR isolated_test');
        $id = explode('.', $token)[0];
        check($web->run($id) === 1 && $web::status($token)['phase'] === 'rolled_back' && $GLOBALS['state'] === 'web prior' && ! $GLOBALS['down'] && ! $gate::active(), 'web rollback returns prior data and reopens application');
        $GLOBALS['state'] = 'web prior after double failure';
        $GLOBALS['failImports'] = 2;
        $token = $web->queue($name, 'RESTAURAR isolated_test');
        $id = explode('.', $token)[0];
        check($web->run($id) === 1 && $web::status($token)['phase'] === 'blocked' && $GLOBALS['down'] && $gate::active() && $b->hasPendingRestore(), 'double failure remains blocked');
        reject(fn () => $web->release('LIBERAR isolated_test'), 'cannot release while recovery pending');
        $r->recover('RESTAURAR isolated_test');
        reject(fn () => $web->release('wrong'), 'wrong emergency confirmation rejected');
        $web->release('LIBERAR isolated_test');
        check($GLOBALS['down'] && ! $gate::active() && ! $b->hasPendingRestore() && $GLOBALS['state'] === 'web prior after double failure' && $web::status($token)['phase'] === 'released', 'manual recovery and explicit release keep maintenance');
        $GLOBALS['down'] = false;
        $GLOBALS['state'] = 'old with jobs';
        $GLOBALS['jobs'] = true;
        $jobCopy = $b->create();
        $GLOBALS['state'] = 'newer without jobs';
        $GLOBALS['jobs'] = false;
        $token = $web->queue($jobCopy, 'RESTAURAR isolated_test');
        $id = explode('.', $token)[0];
        check($web->run($id) === 1 && $web::status($token)['phase'] === 'rolled_back' && $GLOBALS['state'] === 'newer without jobs' && ! $GLOBALS['jobs'] && ! $gate::active() && ! $GLOBALS['down'], 'historical queued work triggers rollback before maintenance release');
        check(count($web::history()) === 5 && ! array_key_exists('token_hash', $web::history()[0]), 'history omits status secret');

        check($restoreClass::compatibleVersion('1.6.0', '1.6.1') && $restoreClass::compatibleVersion('1.5.0', '1.6.1') && ! $restoreClass::compatibleVersion('1.6.1', '1.6.0'), '1.6.1 local compatibility');
        $stage = 'asovec-sql-import-'.str_repeat('a', 32);
        reject(fn () => $web->queueExternal($stage, 'RESTAURAR isolated_test', 'other-admin'), 'portable owner checked');
        $token = $web->queueExternal($stage, 'RESTAURAR isolated_test', 'test-admin');
        $GLOBALS['portable_valid'] = false;
        check($web->run(explode('.', $token)[0]) === 1 && ! $GLOBALS['down'] && ! $gate::active(), 'invalid portable rejected before maintenance');
        $GLOBALS['portable_valid'] = true;
        $token = $web->queueExternal($stage, 'RESTAURAR isolated_test', 'test-admin');
        check($web->run(explode('.', $token)[0]) === 0 && $GLOBALS['state'] === 'portable data' && ! $GLOBALS['down'] && $GLOBALS['portable_cache_clears'] === 1, 'portable shares web recovery and verification flow');
        $GLOBALS['portable_fail'] = true;
        $GLOBALS['state'] = 'prior portable';
        $token = $web->queueExternal($stage, 'RESTAURAR isolated_test', 'test-admin');
        check($web->run(explode('.', $token)[0]) === 1 && $web::status($token)['phase'] === 'rolled_back' && $GLOBALS['state'] === 'prior portable' && ! $GLOBALS['down'], 'portable failure restores native prior copy');

        // Expiration and worker-exit recovery must never unlock an active writer or import.
        $GLOBALS['portable_fail'] = false;
        $token = $web->queue($name, 'RESTAURAR isolated_test');
        $id = explode('.', $token)[0];
        $statePath = $gate::directory().'/.web-restore-'.$id.'.json';
        $state = json_decode(file_get_contents($statePath), true);
        $state['created_at'] = time() - 301;
        $manifest::write($statePath, $state);
        $http = $gate::lock('http', LOCK_SH);
        $imports = $GLOBALS['imports'];
        check($web::status($token)['phase'] === 'queued' && $gate::active(), 'expired request cannot release while HTTP lock held');
        $gate::unlock($http);
        check($web::status($token)['phase'] === 'failed' && ! $gate::active() && ! $GLOBALS['down'] && $GLOBALS['imports'] === $imports, 'expired unstarted request safely releases without imports');
        check($web->run($id) === 1 && $GLOBALS['imports'] === $imports, 'late worker cannot replay expired request');
        $token = $web->queue($name, 'RESTAURAR isolated_test');
        $id = explode('.', $token)[0];
        $statePath = $gate::directory().'/.web-restore-'.$id.'.json';
        file_put_contents($statePath.'.exit', "127\n");
        check($web::status($token)['phase'] === 'failed' && $web::status($token)['exit_code'] === 127 && ! $gate::active(), 'worker exit code retained and unstarted fence safely released');
        $token = $web->queue($name, 'RESTAURAR isolated_test');
        $id = explode('.', $token)[0];
        $statePath = $gate::directory().'/.web-restore-'.$id.'.json';
        $state = json_decode(file_get_contents($statePath), true);
        $state['created_at'] = time() - 301;
        $state['phase'] = 'importing';
        $manifest::write($statePath, $state);
        $web::expireQueued();
        check($gate::active() && $web::status($token)['phase'] === 'importing', 'an importing phase is never auto-released');
        $web->release('LIBERAR isolated_test');

        // Direct web route: exclusive fence comes from the first HTTP middleware, not a detached launcher.
        $GLOBALS['down'] = false;
        $GLOBALS['portable_valid'] = true;
        $GLOBALS['portable_fail'] = false;
        $endSession = function () {
            $GLOBALS['direct_end_session'] = ($GLOBALS['direct_end_session'] ?? 0) + 1;
        };
        $attempt = bin2hex(random_bytes(16));
        $initialLaunches = $GLOBALS['detachedLaunches'];
        reject(fn () => $web->runDirect($stage, 'RESTAURAR isolated_test', 'test-admin', $attempt, $endSession), 'direct import rejects missing exclusive request fence');
        $shared = $gate::lock('http', LOCK_SH);
        check($gate::lock('http', LOCK_EX) === null, 'direct request cannot enter while shared HTTP writer holds fence');
        $gate::unlock($shared);
        $directLock = $gate::lock('http', LOCK_EX);
        request()->direct = true;
        request()->attributes->set($gate::DIRECT_LOCK_ATTRIBUTE, $directLock);
        try {
            $cap = $web::directCapability($stage, 'test-admin', $attempt);
            check($cap !== $web::directCapability($stage, 'other-admin', $attempt) && $cap !== $web::directCapability($stage, 'test-admin', bin2hex(random_bytes(16))), 'direct status link bound to owner and attempt');
            reject(fn () => $web->runDirect($stage, 'RESTAURAR isolated_test', 'other-admin', $attempt, $endSession), 'direct import rejects another owner');
            reject(fn () => $web->runDirect($stage, 'wrong', 'test-admin', $attempt, $endSession), 'direct import rejects wrong destination confirmation');
            $GLOBALS['stage_too_large'] = true;
            reject(fn () => $web->runDirect($stage, 'RESTAURAR isolated_test', 'test-admin', $attempt, $endSession), 'oversized stage rejected before maintenance and copy');
            $GLOBALS['stage_too_large'] = false;
            check(! $gate::active() && ! $GLOBALS['down'] && ($GLOBALS['direct_end_session'] ?? 0) === 0, 'direct preflight rejection does not invalidate login or alter database');
            $GLOBALS['state'] = 'direct prior';
            $GLOBALS['direct_status_token'] = $cap;
            $token = $web->runDirect($stage, 'RESTAURAR isolated_test', 'test-admin', $attempt, $endSession);
            $status = $web::status($token);
            check($token === $cap && $status['phase'] === 'restored' && $status['execution'] === 'direct' && $GLOBALS['state'] === 'portable data' && ! $GLOBALS['down'] && ! $gate::active() && ! $b->hasPendingRestore(), 'direct import completes in current request with durable status');
            check($GLOBALS['direct_end_session'] === 1 && $GLOBALS['detachedLaunches'] === $initialLaunches, 'initiating session invalidated and no detached launch used');
            $prior = $b->path($status['prior']);
            check($prior !== null && $manifest::read($prior)['purpose'] === 'preventive' && in_array($status['prior'], array_column(array_filter($b->listing(), fn ($entry) => $entry['preventive']), 'name')), 'preventive backup identified by authenticated manifest and listing');
            check($gate::lock('http', LOCK_SH) === null, 'exclusive request fence retained through response termination');
            reject(fn () => $web->runDirect($stage, 'RESTAURAR isolated_test', 'test-admin', $attempt, $endSession), 'direct confirmation replay rejected');
            $GLOBALS['state'] = 'prior before bad stage';
            $GLOBALS['portable_valid'] = false;
            $token = $web->runDirect($stage, 'RESTAURAR isolated_test', 'test-admin', bin2hex(random_bytes(16)), $endSession);
            check($web::status($token)['phase'] === 'failed' && $GLOBALS['state'] === 'prior before bad stage' && ! $GLOBALS['down'] && ! $gate::active(), 'stage rechecked before entering maintenance');
            $GLOBALS['portable_valid'] = true;
            $GLOBALS['failDump'] = true;
            $GLOBALS['state'] = 'prior before bad dump';
            $token = $web->runDirect($stage, 'RESTAURAR isolated_test', 'test-admin', bin2hex(random_bytes(16)), $endSession);
            check($web::status($token)['phase'] === 'failed' && $GLOBALS['state'] === 'prior before bad dump' && ! $GLOBALS['down'] && ! $gate::active() && ! $b->hasPendingRestore(), 'failed preventive dump safely reopens without importing');
            $GLOBALS['failDump'] = false;
            $GLOBALS['portable_fail'] = true;
            $attempt = bin2hex(random_bytes(16));
            $GLOBALS['direct_status_token'] = $web::directCapability($stage, 'test-admin', $attempt);
            $GLOBALS['state'] = 'direct rollback prior';
            $token = $web->runDirect($stage, 'RESTAURAR isolated_test', 'test-admin', $attempt, $endSession);
            check($web::status($token)['phase'] === 'rolled_back' && $GLOBALS['state'] === 'direct rollback prior' && ! $GLOBALS['down'] && ! $gate::active(), 'direct import failure recovers preventive copy');
            $attempt = bin2hex(random_bytes(16));
            $GLOBALS['direct_status_token'] = $web::directCapability($stage, 'test-admin', $attempt);
            $GLOBALS['state'] = 'direct recovery prior';
            $GLOBALS['failImports'] = 1;
            $token = $web->runDirect($stage, 'RESTAURAR isolated_test', 'test-admin', $attempt, $endSession);
            check($web::status($token)['phase'] === 'blocked' && $web::status($token)['prior'] !== null && $GLOBALS['down'] && $gate::active() && $b->hasPendingRestore(), 'direct double failure keeps recovery fence and preventive name');
        } finally {
            request()->direct = false;
            $gate::unlock($directLock);
        }
        $r->recover('RESTAURAR isolated_test');
        $web->release('LIBERAR isolated_test');
        check($GLOBALS['state'] === 'direct recovery prior' && ! $b->hasPendingRestore() && ! $gate::active() && $GLOBALS['down'], 'direct interruption can use existing explicit CLI recovery');
        $GLOBALS['down'] = false;
        // A web ZIP stage must not be usable from the SQL route; publication runs under
        // the same native journal as the SQL mutation, with the exclusive HTTP fence.
        $GLOBALS['portable_fail'] = false;
        $GLOBALS['stage_owner'] = 'zip-web:test-admin';
        $directLock = $gate::lock('http', LOCK_EX);
        request()->direct = true;
        request()->attributes->set($gate::DIRECT_LOCK_ATTRIBUTE, $directLock);
        $publish = function () use ($b, $gate): void {
            check($b->hasPendingRestore() && $gate::active() && $gate::lock('http', LOCK_SH) === null && $GLOBALS['down'], 'ZIP publication inside preventive journal and exclusive fence');
            $GLOBALS['zip_published'] = true;
        };
        try {
            $attempt = bin2hex(random_bytes(16));
            reject(fn () => $web->runDirect($stage, 'RESTAURAR isolated_test', 'zip-web:test-admin', $attempt, $endSession, $publish), 'SQL route cannot publish ZIP assets');
            reject(fn () => $web->runDirect($stage, 'RESTAURAR isolated_test', 'test-admin', $attempt, $endSession), 'SQL route cannot use ZIP stage owner');
            request()->route = 'asovec/zip/restaurar';
            reject(fn () => $web->runDirect($stage, 'RESTAURAR isolated_test', 'zip-web:test-admin', $attempt, $endSession), 'ZIP route requires publication callback');
            $GLOBALS['state'] = 'ZIP prior';
            $GLOBALS['direct_status_token'] = $web::directCapability('asovec-sql-import-'.$attempt, 'zip-web:test-admin', $attempt);
            $token = $web->runDirect($stage, 'RESTAURAR isolated_test', 'zip-web:test-admin', $attempt, $endSession, $publish);
            check($token === $GLOBALS['direct_status_token'] && $web::status($token)['phase'] === 'restored' && $GLOBALS['zip_published'] && $GLOBALS['state'] === 'portable data' && ! $b->hasPendingRestore() && ! $gate::active(), 'ZIP direct import publishes assets and keeps precomputed status');
            reject(fn () => $web->runDirect('asovec-sql-import-'.bin2hex(random_bytes(16)), 'RESTAURAR isolated_test', 'zip-web:test-admin', $attempt, $endSession, $publish), 'ZIP attempt replay rejected even with a different stage name');
            $attempt = bin2hex(random_bytes(16));
            $GLOBALS['state'] = 'ZIP prior before publication failure';
            $GLOBALS['direct_status_token'] = $web::directCapability('asovec-sql-import-'.$attempt, 'zip-web:test-admin', $attempt);
            $token = $web->runDirect($stage, 'RESTAURAR isolated_test', 'zip-web:test-admin', $attempt, $endSession, function () {
                throw new BackupSafetyException('simulated file publication failure');
            });
            check($web::status($token)['phase'] === 'rolled_back' && $GLOBALS['state'] === 'ZIP prior before publication failure' && ! $b->hasPendingRestore() && ! $gate::active(), 'ZIP publication failure recovers preventive SQL');
        } finally {
            unset($GLOBALS['stage_owner']);
            request()->direct = false;
            request()->route = 'asovec/sql/restaurar';
            $gate::unlock($directLock);
        }
        check($GLOBALS['detachedLaunches'] === $initialLaunches, 'all direct paths avoided detached launcher');
    } finally {
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($GLOBALS['storage'], FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }rmdir($GLOBALS['storage']);
    }
}
