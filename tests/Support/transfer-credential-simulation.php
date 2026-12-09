<?php

require dirname(__DIR__, 2).'/app/Services/BackupSafetyException.php';
require dirname(__DIR__, 2).'/app/Services/BackupTransferCredential.php';
use App\Services\BackupSafetyException;
use App\Services\BackupTransferCredential as C;

function check($ok, $label)
{
    if (! $ok) {
        throw new RuntimeException('FAIL '.$label);
    }echo 'OK '.$label.PHP_EOL;
}
function reject($f, $label)
{
    try {
        $f();
    } catch (BackupSafetyException) {
        check(true, $label);

        return;
    }throw new RuntimeException('FAIL '.$label);
}
$key = 'base64:'.base64_encode(random_bytes(32));
$hash = hash('sha256', 'manifest');
$c = C::issue($key, $hash);
check(C::unlock($c['credential'], $c['code'], $hash) === $key, 'roundtrip');
check(! str_contains($c['credential'], $key), 'no plaintext key');
check($c['expires'] > time() && $c['expires'] <= time() + C::TTL, 'expiration set');
check(C::issue($key, $hash)['credential'] !== $c['credential'], 'random envelope');
reject(fn () => C::unlock($c['credential'], bin2hex(random_bytes(32)), $hash), 'wrong code');
reject(fn () => C::unlock($c['credential'], $c['code'], hash('sha256', 'other')), 'wrong manifest');
$raw = base64_decode(substr($c['credential'], 8));
$raw[30] = chr(ord($raw[30]) ^ 1);
reject(fn () => C::unlock('ASOVEC1.'.base64_encode($raw), $c['code'], $hash), 'tamper');
reject(fn () => C::unlock('bad', $c['code'], $hash), 'malformed');
$nonce = random_bytes(12);
$tag = '';
$expired = openssl_encrypt(json_encode(['key' => $key, 'manifest' => $hash, 'expires' => time() - 1]), 'aes-256-gcm', hex2bin($c['code']), OPENSSL_RAW_DATA, $nonce, $tag, 'asovec-sql-transfer-v1', 16);
reject(fn () => C::unlock('ASOVEC1.'.base64_encode($nonce.$tag.$expired), $c['code'], $hash), 'expired');
