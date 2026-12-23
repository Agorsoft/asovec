<?php

/** Policy tests without a live network or Laravel installation. */
require __DIR__.'/../../app/Services/UpdatePackageUrl.php';
use App\Services\UpdatePackageUrl;

if (PHP_SAPI !== 'cli') {
    exit(1);
}
$count = 0;
$check = function (bool $ok, string $label) use (&$count): void {
    if (! $ok) {
        throw new RuntimeException('Fallo: '.$label);
    }
    $count++;
    echo "OK: {$label}\n";
};
$reject = function (callable $call, string $label) use ($check): void {
    try {
        $call();
    } catch (RuntimeException $e) {
        $check(true, $label);

        return;
    }
    $check(false, $label);
};
$sha = str_repeat('a', 64);
foreach (['https://updates.example.org/asovec.zip', 'HTTPS://UPDATES.EXAMPLE.ORG:443/releases/ASOVEC.ZIP'] as $url) {
    $check(UpdatePackageUrl::host($url, $sha) === 'updates.example.org', 'URL directa válida');
}
foreach ([null, '', str_repeat('a', 63), str_repeat('z', 64)] as $hash) {
    $reject(fn () => UpdatePackageUrl::host('https://updates.example.org/asovec.zip', $hash), 'SHA256 ausente o inválido');
}
foreach (['http://updates.example.org/asovec.zip', 'file:///tmp/fixture.zip', 'https://127.0.0.1/asovec.zip', 'https://[::1]/asovec.zip', 'https://localhost/asovec.zip', 'https://updates.example.org:8443/asovec.zip', 'https://user:pass@updates.example.org/asovec.zip', 'https://updates.example.org/asovec.zip?token=fixture', 'https://updates.example.org/asovec.zip#x', 'https://updates.example.org/asovec.php', 'https://updates.example.org\\a.zip', "https://updates.example.org/a\n.zip", 'https://updates.example.org./a.zip', 'https://%75pdates.example.org/a.zip'] as $url) {
    $reject(fn () => UpdatePackageUrl::host($url, $sha), 'URL inadmisible rechazada');
}
$check(UpdatePackageUrl::publicIpv4(['8.8.8.8', '1.1.1.1']) === '8.8.8.8', 'Selección de IPv4 pública');
foreach ([[], ['127.0.0.1'], ['10.1.2.3'], ['172.16.0.1'], ['192.168.1.1'], ['169.254.169.254'], ['100.64.0.1'], ['192.0.2.1'], ['198.18.0.1'], ['224.0.0.1'], ['255.255.255.255'], ['0.0.0.0'], ['::1'], ['8.8.8.8', '10.1.2.3']] as $answers) {
    $reject(fn () => UpdatePackageUrl::publicIpv4($answers), 'DNS vacío, reservado, privado o mixto rechazado');
}
$out = fopen('php://temp', 'w+b');
try {
    $reject(fn () => UpdatePackageUrl::download('https://updates.example.org/asovec.zip', null, $out, 1024), 'Descarga sin SHA rechazada antes de DNS');
    $check(ftell($out) === 0, 'No se escribió ningún byte');
} finally {
    fclose($out);
}
echo "OK: {$count} comprobaciones de política HTTPS, sin conexiones externas.\n";
