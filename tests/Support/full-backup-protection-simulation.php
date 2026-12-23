<?php

/** Real libsodium tests, independent of Laravel and ZIP. */
declare(strict_types=1);
use App\Services\BackupSafetyException;
use App\Services\FullBackupProtection as P;

require __DIR__.'/../../app/Services/BackupSafetyException.php';
require __DIR__.'/../../app/Services/FullBackupProtection.php';
ini_set('zend.exception_ignore_args', '1');
umask(0077);
$root = sys_get_temp_dir().'/asovec-crypto-test-'.bin2hex(random_bytes(16));
if (! mkdir($root, 0700)) {
    throw new RuntimeException('Directorio temporal no disponible');
}
$n = 0;
function ok(bool $v, string $m): void
{
    global $n;
    if (! $v) {
        throw new RuntimeException($m);
    }$n++;
    echo "OK: $m\n";
}
function reject(callable $f, string $m): void
{
    try {
        $f();
    } catch (BackupSafetyException) {
        ok(true, $m);

        return;
    }throw new RuntimeException('No rechazado: '.$m);
}
try {
    $code = P::newCode();
    $other = P::newCode();
    ok(strlen($code) === 64 && ctype_xdigit($code) && $other !== $code, 'códigos aleatorios independientes');
    ok(P::signingKey($code) === P::signingKey(strtoupper($code)) && P::signingKey($code) !== P::signingKey($other) && P::signingKey($code) !== $code, 'derivación de firma separada y estable');
    reject(fn () => P::signingKey('mal'), 'código de formato incorrecto');
    $plain = $root.'/plain';
    $enc = $root.'/enc';
    $out = $root.'/out';
    $bad = $root.'/bad';
    foreach ([1, P::CHUNK, P::CHUNK + 1, 2 * P::CHUNK, 3 * P::CHUNK + 17] as $len) {
        file_put_contents($plain, random_bytes($len));
        P::encrypt($plain, $enc, $code);
        P::decrypt($enc, $out, $code);
        ok(hash_file('sha256', $plain) === hash_file('sha256', $out), 'ida y vuelta de '.$len.' bytes');
        ok(P::isProtected($enc) && ! P::isProtected($plain) && (fileperms($out) & 0777) === 0600 && (fileperms($enc) & 0777) === 0600, 'cabecera y permisos privados '.$len);
        unlink($enc);
        unlink($out);
    }
    $payload = 'DATOS FICTICIOS CONFIDENCIALES'.random_bytes(P::CHUNK * 2 + 10);
    file_put_contents($plain, $payload);
    P::encrypt($plain, $enc, $code);
    $raw = file_get_contents($enc);
    ok(! str_contains($raw, 'DATOS FICTICIOS CONFIDENCIALES') && ! str_contains($raw, $code), 'contenido y código no visibles');
    P::encrypt($plain, $bad, $code);
    ok(hash_file('sha256', $enc) !== hash_file('sha256', $bad), 'cifrados distintos con el mismo código');
    unlink($bad);
    reject(fn () => P::decrypt($enc, $out, $other), 'código incorrecto rechazado');
    ok(! file_exists($out), 'sin salida tras clave incorrecta');
    reject(fn () => P::decrypt($enc, $out, $code, 1024), 'límite de descifrado aplicado');
    ok(! file_exists($out), 'sin salida por límite');
    $mutations = ['cabecera alterada' => substr_replace($raw, chr(ord($raw[15]) ^ 1), 15, 1), 'longitud alterada' => substr_replace($raw, chr(ord($raw[11]) ^ 1), 11, 1), 'primer bloque alterado' => substr_replace($raw, chr(ord($raw[50]) ^ 1), 50, 1), 'último bloque alterado' => substr_replace($raw, chr(ord(substr($raw, -1)) ^ 1), strlen($raw) - 1, 1), 'truncado' => substr($raw, 0, -1), 'datos añadidos' => $raw.'x', 'bloques intercambiados' => substr($raw, 0, 36).substr($raw, 36 + P::CHUNK + 17, P::CHUNK + 17).substr($raw, 36, P::CHUNK + 17).substr($raw, 36 + 2 * (P::CHUNK + 17))];
    foreach ($mutations as $label => $bytes) {
        file_put_contents($bad, $bytes);
        reject(fn () => P::decrypt($bad, $out, $code), $label.' rechazado');
        ok(! file_exists($out), 'sin salida parcial: '.$label);
    }
    file_put_contents($out, 'destino previo');
    reject(fn () => P::decrypt($enc, $out, $code), 'no sobrescribe destino');
    ok(file_get_contents($out) === 'destino previo', 'destino intacto');
    unlink($out);
    reject(fn () => P::encrypt($plain, $enc, $code), 'no sobrescribe cifrado');
    ok(file_get_contents($enc) === $raw, 'cifrado previo intacto');
    symlink($plain, $root.'/link');
    reject(fn () => P::encrypt($root.'/link', $out, $code), 'entrada simbólica rechazada');
    symlink($plain, $out);
    reject(fn () => P::decrypt($enc, $out, $code), 'salida simbólica rechazada');
    ok(file_get_contents($plain) === $payload, 'original intacto');
    unlink($out);
    unlink($enc);
    unset($raw,$payload,$mutations,$bytes);
    $f = fopen($plain, 'wb');
    for ($i = 0; $i < 40; $i++) {
        fwrite($f, random_bytes(P::CHUNK));
    }fclose($f);
    P::encrypt($plain, $enc, $code);
    P::decrypt($enc, $out, $code);
    ok(hash_file('sha256', $plain) === hash_file('sha256', $out), 'cifrado real de 40 MiB por bloques');
    ok(memory_get_peak_usage(true) < 96 * 1048576, 'consumo acotado de memoria');
    echo 'Pico memoria PHP: '.round(memory_get_peak_usage(true) / 1048576, 1)." MiB\n";
    echo "TOTAL: $n pruebas satisfactorias.\n";
} finally {
    foreach (new FilesystemIterator($root, FilesystemIterator::SKIP_DOTS) as $e) {
        unlink($e->getPathname());
    }rmdir($root);
}
