<?php

// Real Unix shell/nohup launch with a fake harmless Artisan. No Laravel or database.

namespace Symfony\Component\Process {
    final class Process
    {
        private string $output = '';

        private int $exit = 1;

        public function __construct(private array $args, private string $cwd) {}

        public function setTimeout($timeout): self
        {
            return $this;
        }

        public function run(): int
        {
            $process = proc_open($this->args, [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $this->cwd);
            if (! is_resource($process)) {
                throw new \RuntimeException('proc_open');
            }
            $this->output = stream_get_contents($pipes[1]);
            stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);

            return $this->exit = proc_close($process);
        }

        public function isSuccessful(): bool
        {
            return $this->exit === 0;
        }

        public function getOutput(): string
        {
            return $this->output;
        }
    }
}

namespace App\Services {
    final class DatabaseRestore {}
    final class DatabaseBackup {}
    final class WebRestoreGate
    {
        public static function directory(): string
        {
            return $GLOBALS['probe_dir'];
        }
    }
}

namespace {
    use App\Services\BackupSafetyException;
    use App\Services\DatabaseBackup;
    use App\Services\DatabaseRestore;
    use App\Services\WebDatabaseRestore;

    require dirname(__DIR__, 2).'/app/Services/BackupSafetyException.php';
    require dirname(__DIR__, 2).'/app/Services/WebDatabaseRestore.php';
    $GLOBALS['probe_dir'] = sys_get_temp_dir().'/asovec launcher test '.bin2hex(random_bytes(5));
    mkdir($GLOBALS['probe_dir'], 0700);
    function config($k, $d = null)
    {
        return $k === 'updates.php_binary' ? PHP_BINARY : $d;
    }
    function base_path($p = '')
    {
        return $GLOBALS['probe_dir'].($p ? '/'.$p : '');
    }
    function check($ok, $label)
    {
        if (! $ok) {
            throw new RuntimeException('FAIL '.$label);
        }echo 'OK '.$label.PHP_EOL;
    }
    try {
        file_put_contents(base_path('artisan'), '<?php exit(($argv[1]??null)==="--version" ? 0 : 17);');
        $web = new WebDatabaseRestore(new DatabaseRestore, new DatabaseBackup);
        check(str_contains($web->probeLauncher(), 'correctamente'), 'real detached Artisan probe, including installation path with spaces');
        check(count(glob(base_path('.launch-probe-*.exit')) ?: []) === 0, 'probe exit marker removed');
        $launch = new ReflectionMethod($web, 'launchDetached');
        $path = base_path('worker result.exit');
        $pid = $launch->invoke($web, PHP_BINARY, ['failure'], $path);
        check(is_int($pid) && $pid > 0, 'real launcher PID returned');
        $until = microtime(true) + 4;
        do {
            clearstatcache(true, $path);
            if (is_file($path) && trim(file_get_contents($path)) !== '') {
                break;
            }usleep(50000);
        } while (microtime(true) < $until);
        check(is_file($path) && trim(file_get_contents($path)) === '17', 'real nonzero CLI exit code recorded');
        check((fileperms($path) & 0777) === 0600, 'exit record has private permissions');
        file_put_contents(base_path('artisan'), '<?php exit(19);');
        try {
            $web->probeLauncher();
            throw new RuntimeException('FAIL failing probe accepted');
        } catch (BackupSafetyException) {
            echo 'OK failed detached probe reported'.PHP_EOL;
        }
    } finally {
        foreach (scandir($GLOBALS['probe_dir']) as $file) {
            if (! in_array($file, ['.', '..'], true)) {
                unlink(base_path($file));
            }
        }rmdir($GLOBALS['probe_dir']);
    }
}
