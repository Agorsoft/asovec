<?php

/** Standalone subprocess tests: real PHP processes and flock, simulated Laravel container only. */

namespace App\Services {
    class DatabaseBackup
    {
        public function directory(): string
        {
            return \storage_path('locks');
        }
    }
    class WebDatabaseRestore
    {
        public static bool $fail = false;

        public static array $processes = [];

        public function php(): string
        {
            return PHP_BINARY;
        }

        public function launchDetached(string $php, array $arguments, string $exitPath): ?int
        {
            if (self::$fail) {
                throw new \RuntimeException('Fallo de lanzamiento ficticio.');
            }
            $process = proc_open([$php, __FILE__, 'child', $GLOBALS['fixture'], $arguments[1], $exitPath], [0 => ['file', '/dev/null', 'r'], 1 => ['file', $GLOBALS['fixture'].'/child.log', 'a'], 2 => ['redirect', 1]], $pipes, null, null, ['bypass_shell' => true]);
            if (! is_resource($process)) {
                throw new \RuntimeException('No se pudo iniciar hijo.');
            }
            self::$processes[] = $process;

            return proc_get_status($process)['pid'];
        }
    }
}

namespace {
    use App\Services\WebAppUpdate;
    use App\Services\WebDatabaseRestore;
    use App\Services\WebRestoreGate;

    function storage_path($p = ''): string
    {
        return $GLOBALS['fixture'].'/'.$p;
    }
    class TestApp
    {
        public array $callbacks = [];

        public function terminating($cb)
        {
            $this->callbacks[] = $cb;
        }

        public function finish()
        {
            foreach ($this->callbacks as $cb) {
                $cb();
            }$this->callbacks = [];
        }
    }
    function app($class = null)
    {
        return $class === null ? $GLOBALS['app'] : new $class;
    }
    function check($ok, $msg): void
    {
        if (! $ok) {
            throw new RuntimeException($msg);
        } echo "OK: $msg\n";
    }
    function rmTree($p): void
    {
        if (is_dir($p) && ! is_link($p)) {
            foreach (new FilesystemIterator($p, FilesystemIterator::SKIP_DOTS) as $e) {
                rmTree($e->getPathname());
            }rmdir($p);
        } else {
            unlink($p);
        }
    }
    function waitFile($p): void
    {
        for ($i = 0; $i < 100; $i++) {
            clearstatcache(true, $p);
            if (is_file($p)) {
                return;
            }usleep(100000);
        }throw new RuntimeException('Timeout: '.$p);
    }
    require __DIR__.'/../../app/Services/DatabaseBackupManifest.php';
    require __DIR__.'/../../app/Services/WebRestoreGate.php';
    require __DIR__.'/../../app/Services/WebAppUpdate.php';
    if (($argv[1] ?? null) === 'child') {
        $GLOBALS['fixture'] = $argv[2];
        $GLOBALS['app'] = new TestApp;
        $code = (new WebAppUpdate)->run($argv[3], function ($source, $checksum) {
            file_put_contents(storage_path('executed'), $checksum);
            if (file_exists(storage_path('fail-execute'))) {
                throw new RuntimeException('Fallo hijo ficticio');
            }

            return hash_file('sha256', $source) === $checksum ? 0 : 1;
        });
        file_put_contents($argv[4], (string) $code);
        exit($code);
    }
    if (PHP_SAPI !== 'cli') {
        exit(1);
    }
    $GLOBALS['fixture'] = sys_get_temp_dir().'/asovec-web-update-'.bin2hex(random_bytes(8));
    $GLOBALS['app'] = new TestApp;
    mkdir($GLOBALS['fixture'], 0700);
    mkdir(storage_path('locks'), 0700);
    mkdir(storage_path('app/private/updates/uploads'), 0700, true);
    $upload = function () {
        $p = storage_path('app/private/updates/uploads/'.bin2hex(random_bytes(12)).'.zip');
        file_put_contents($p, 'fixture');

        return $p;
    };
    $service = new WebAppUpdate;
    try {
        $lock = WebRestoreGate::lock('http', LOCK_SH);
        check(is_resource($lock), 'Bloqueo HTTP compartido adquirido');
        $id = $service->queue($upload(), null);
        $dir = storage_path('app/updates/runs/run_'.$id);
        check(WebAppUpdate::activeId() === $id, 'Reserva privada activa');
        waitFile($dir.'/web-claimed');
        check(! file_exists(storage_path('executed')), 'Hijo no ejecuta antes del fin de la solicitud');
        $duplicate = $upload();
        try {
            $service->queue($duplicate, null);
            throw new LogicException('Duplicado admitido');
        } catch (RuntimeException $e) {
            check(str_contains($e->getMessage(), 'pendiente'), 'Rechazo de solicitud web duplicada');
        }unlink($duplicate);
        $GLOBALS['app']->finish();
        usleep(500000);
        check(! file_exists(storage_path('executed')), 'Incluso con marca de entrega, espera bloqueo HTTP');
        WebRestoreGate::unlock($lock);
        waitFile($dir.'/web-exit');
        check(trim(file_get_contents($dir.'/web-exit')) === '0', 'Proceso independiente finaliza correctamente');
        check(file_get_contents(storage_path('executed')) === hash('sha256', 'fixture'), 'SHA256 de subida entregado al proceso');
        check(WebAppUpdate::status($id)['status'] === 'completed', 'Estado final correcto');
        check(WebAppUpdate::activeId() === null && ! file_exists($dir.'/web-upload.zip') && ! file_exists($dir.'/web-request.json'), 'Reserva y subida retiradas tras terminar');
        check($service->run($id, fn () => throw new LogicException('Reejecutado')) === 1, 'Repetición de solicitud rechazada');
        unlink(storage_path('executed'));
        file_put_contents(storage_path('fail-execute'), '1');
        $id = $service->queue($upload(), null);
        $GLOBALS['app']->finish();
        $dir = storage_path('app/updates/runs/run_'.$id);
        waitFile($dir.'/web-exit');
        check(WebAppUpdate::status($id)['status'] === 'recovery_required', 'Excepción del ejecutor se distingue de rechazo previo');
        check(WebAppUpdate::activeId() === $id, 'Reserva conservada tras ejecución no confirmada');
        // Test fixture only: simulate explicit review and release before next scenario.
        unlink(storage_path('app/updates/.web-update-active'));
        WebDatabaseRestore::$fail = true;
        try {
            $service->queue($upload(), null);
            throw new LogicException('Fallo no propagado');
        } catch (RuntimeException $e) {
            check(str_contains($e->getMessage(), 'lanzamiento ficticio'), 'Fallo de lanzamiento rechazado');
        }
        check(WebAppUpdate::activeId() === null && count($GLOBALS['app']->callbacks) === 0, 'Fallo de lanzamiento sin entrega ni reserva activa');
        echo "OK: 14 comprobaciones de traspaso web.\n";
    } finally {
        foreach (WebDatabaseRestore::$processes as $p) {
            if (proc_get_status($p)['running']) {
                proc_terminate($p);
            }proc_close($p);
        }rmTree($GLOBALS['fixture']);
    }
}
