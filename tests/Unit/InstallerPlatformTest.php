<?php

use Symfony\Component\Process\Process;

it('the standalone installer fails before preparing files when Ed25519 is unavailable', function () {
    $dir = sys_get_temp_dir().'/asovec-install-sodium-'.bin2hex(random_bytes(8));
    mkdir($dir, 0700);
    $script = $dir.'/install.php';
    try {
        expect(copy(dirname(__DIR__, 2).'/install.php', $script))->toBeTrue();
        $process = new Process([PHP_BINARY, '-d', 'disable_functions=sodium_crypto_sign_verify_detached', $script], $dir);
        $process->run();
        expect($process->getExitCode())->toBe(1)
            ->and($process->getErrorOutput())->toContain('Sodium con soporte Ed25519')
            ->and(file_exists($dir.'/.env'))->toBeFalse()
            ->and(is_dir($dir.'/storage'))->toBeFalse();
    } finally {
        unlink($script);
        rmdir($dir);
    }
});
