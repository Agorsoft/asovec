<?php

require __DIR__.'/../../app/Services/BackupSafetyException.php';
require __DIR__.'/../../app/Services/FullBackupPreviewTicket.php';
use App\Services\BackupSafetyException;
use App\Services\FullBackupPreviewTicket as Ticket;

$count = 0;
function ok(bool $result, string $message): void
{
    global $count;
    if (! $result) {
        throw new RuntimeException($message);
    } $count++;
    echo 'OK: '.$message.PHP_EOL;
}
function reject(callable $fn, string $message): void
{
    try {
        $fn();
    } catch (BackupSafetyException) {
        ok(true, $message);

        return;
    } throw new RuntimeException($message);
}
$key = 'fixture-key';
$owner = 'zip-web:17';
$session = 'fixture-session';
$target = str_repeat('a', 64);
$sha = str_repeat('b', 64);
$ticket = Ticket::issue($owner, $session, $target, $sha, $key);
$attempt = Ticket::verify($ticket, $owner, $session, $target, $sha, $key);
ok(preg_match('/\A[a-f0-9]{32}\z/', $attempt) === 1, 'ticket autenticado');
ok(Ticket::issue($owner, $session, $target, $sha, $key) !== $ticket, 'intentos independientes');
reject(fn () => Ticket::verify($ticket, 'zip-web:18', $session, $target, $sha, $key), 'otro administrador rechazado');
reject(fn () => Ticket::verify($ticket, $owner, 'other-session', $target, $sha, $key), 'otra sesión rechazada');
reject(fn () => Ticket::verify($ticket, $owner, $session, str_repeat('c', 64), $sha, $key), 'otro destino rechazado');
reject(fn () => Ticket::verify($ticket, $owner, $session, $target, str_repeat('d', 64), $key), 'ZIP diferente rechazado');
reject(fn () => Ticket::verify($ticket, $owner, $session, $target, $sha, 'wrong-key'), 'otra clave de destino rechazada');
reject(fn () => Ticket::verify(substr($ticket, 0, -1).($ticket[-1] === 'a' ? 'b' : 'a'), $owner, $session, $target, $sha, $key), 'firma alterada rechazada');
foreach ([time() - 1, time() + Ticket::TTL + 60] as $i => $expiry) {
    $header = $expiry.'.'.$attempt;
    $sig = hash_hmac('sha256', 'asovec-zip-preview-v1:'.json_encode([$header, $owner, $session, $target, $sha], JSON_THROW_ON_ERROR), $key);
    reject(fn () => Ticket::verify($header.'.'.$sig, $owner, $session, $target, $sha, $key), $i === 0 ? 'caducidad firmada rechazada' : 'vigencia excesiva rechazada');
}
reject(fn () => Ticket::verify('../'.$ticket, $owner, $session, $target, $sha, $key), 'formato inválido rechazado');
echo 'TOTAL: '.$count.' pruebas satisfactorias.'.PHP_EOL;
