<?php

/** Standalone tests: no Laravel bootstrap, database, network or real data. */
$project = dirname(__DIR__, 2);
foreach (['app/Services/BackupSafetyException.php', 'app/Services/DatabaseBackup.php', 'app/Services/DatabaseBackupManifest.php', 'app/Support/MemberPhoto.php', 'app/Services/FullBackupArchive.php'] as $file) {
    require $project.'/'.$file;
}
use App\Services\BackupSafetyException;
use App\Services\DatabaseBackupManifest as M;
use App\Services\FullBackupArchive as A;

$passed = 0;
function test(string $title, callable $fn): void
{
    global $passed;
    if ($fn() !== true) {
        throw new RuntimeException('FALLO: '.$title);
    }
    $passed++;
    echo 'OK: '.$title.PHP_EOL;
}
function rejects(callable $fn): bool
{
    try {
        $fn();
    } catch (BackupSafetyException|JsonException) {
        return true;
    }

    return false;
}
$key = 'clave-de-prueba-sin-valor-real';
$sql = 'asovec-20261220-120000-0123456789abcdef.sql';
$photo = 'members/photos/private-'.str_repeat('a', 32).'.jpg';
$asset = 'files/member_photos/'.$photo;
$meta = static fn (string $s): array => ['bytes' => strlen($s), 'sha256' => hash('sha256', $s)];
$sqlBytes = 'SQL ficticio para probar integridad; no se ejecuta.';
$native = ['format_version' => 1, 'app_version' => '1.6.1', 'name' => $sql, ...$meta($sqlBytes), 'external_sql' => ['format' => 1]];
$sidecar = json_encode([...$native, 'hmac' => M::sign($native, $key)], JSON_THROW_ON_ERROR);
$payloads = ['database/'.$sql => $sqlBytes, 'database/'.$sql.'.json' => $sidecar, $asset => 'foto-ficticia'];
$data = ['format' => 'asovec-full-v1', 'app_version' => '1.6.1', 'created_at' => '2026-12-20T12:00:00+00:00', 'sql_name' => $sql, 'entries' => array_map($meta, $payloads)];
$json = A::seal($data, $key);
test('nombre ZIP válido', fn () => A::validName('asovec-completa-20261220-120000-0123456789abcdef.zip'));
test('nombre ZIP con recorrido rechazado', fn () => ! A::validName('../asovec-completa-20261220-120000-0123456789abcdef.zip'));
test('fotografía privada de 32 hex', fn () => A::validAsset('member_photos', $photo));
test('fotografía privada de 64 hex', fn () => A::validAsset('member_photos', 'members/photos/private-'.str_repeat('b', 64).'.png'));
test('foto pública antigua rechazada', fn () => ! A::validAsset('member_photos', 'members/photos/socio.jpg'));
test('foto en disco público rechazada', fn () => ! A::validAsset('public', $photo));
test('logo admitido', fn () => A::validAsset('public', 'associations/logos/logo-1.png'));
test('plantilla admitida', fn () => A::validAsset('local', 'documents/templates/ABC.docx'));
test('documento generado admitido', fn () => A::validAsset('local', 'documents/generated/ejemplo_1.docx'));
foreach (['../logo.jpg', 'associations/logos/../logo.jpg', 'associations/logos/x.php', 'associations/logos/.env', 'associations/logos/x\\logo.jpg', '/associations/logos/x.jpg', 'associations/logos/x.jpg/', 'associations/logos/x%2f.jpg'] as $i => $bad) {
    test('ruta de logo inválida '.($i + 1), fn () => ! A::validAsset('public', $bad));
}
$refs = [];
A::collectReference($refs, 'members', ['photo_path' => $photo]);
A::collectReference($refs, 'members', ['photo_path' => $photo]);
A::collectReference($refs, 'members', ['photo_path' => null]);
A::collectReference($refs, 'associations', ['logo_path' => 'associations/logos/logo.png']);
A::collectReference($refs, 'document_templates', ['file_path' => 'documents/templates/ABC.docx']);
A::collectReference($refs, 'document_generations', ['output_path' => null]);
test('inventario exacto, deduplicado y referencias nulas omitidas', fn () => count($refs) === 3 && isset($refs[$asset]));
test('referencia plantilla sin archivo rechazada', fn () => rejects(function () {
    $r = [];
    A::collectReference($r, 'document_templates', ['file_path' => null]);
}));
test('plantilla que apunta a documento generado rechazada', fn () => rejects(function () {
    $r = [];
    A::collectReference($r, 'document_templates', ['file_path' => 'documents/generated/x.docx']);
}));
test('historial de importaciones no admitido bloquea copia incompleta', fn () => rejects(function () {
    $r = [];
    A::collectReference($r, 'imports', ['file_path' => 'imports/x.csv']);
}));
test('historial de exportaciones no admitido bloquea copia incompleta', fn () => rejects(function () {
    $r = [];
    A::collectReference($r, 'exports', ['file_name' => 'x.csv']);
}));
test('manifiesto firmado autenticado', fn () => A::authenticate($json, $key) === $data);
test('clave incorrecta rechazada', fn () => rejects(fn () => A::authenticate($json, 'otra')));
test('manifiesto alterado rechazado', fn () => rejects(fn () => A::authenticate(str_replace('1.6.1', '1.6.2', $json), $key)));
test('manifiesto sin firma rechazado', fn () => rejects(fn () => A::authenticate(json_encode($data), $key)));
test('SQL ausente rechazado', fn () => rejects(function () use ($data, $key, $sql) {
    unset($data['entries']['database/'.$sql]);
    A::seal($data, $key);
}));
test('ruta extra .env rechazada', fn () => rejects(function () use ($data, $key, $meta) {
    $data['entries']['.env'] = $meta('x');
    A::seal($data, $key);
}));
test('tamaño negativo rechazado', fn () => rejects(function () use ($data, $key, $asset) {
    $data['entries'][$asset]['bytes'] = -1;
    A::seal($data, $key);
}));
test('entrada mayor que 128 MiB rechazada', fn () => rejects(function () use ($data, $key, $asset) {
    $data['entries'][$asset]['bytes'] = A::MAX_ENTRY + 1;
    A::seal($data, $key);
}));
test('hash inválido rechazado', fn () => rejects(function () use ($data, $key, $asset) {
    $data['entries'][$asset]['sha256'] = 'x';
    A::seal($data, $key);
}));
test('colisión por mayúsculas rechazada', fn () => rejects(function () use ($data, $key, $meta) {
    $data['entries']['files/local/documents/templates/A.docx'] = $meta('a');
    $data['entries']['files/local/documents/templates/a.docx'] = $meta('b');
    A::seal($data, $key);
}));
test('límite acumulado rechazado', fn () => rejects(function () use ($data, $key) {
    for ($i = 0; $i < 9; $i++) {
        $data['entries']['files/local/documents/templates/'.$i.'.docx'] = ['bytes' => A::MAX_ENTRY, 'sha256' => str_repeat('a', 64)];
    } A::seal($data, $key);
}));
$dir = sys_get_temp_dir().'/asovec-zip-simulation-'.bin2hex(random_bytes(8));
mkdir($dir, 0700);
try {
    mkdir($dir.'/a');
    file_put_contents($dir.'/a/file', 'abc');
    test('archivo referenciado localizado', fn () => A::sourceFile($dir, 'a/file') === realpath($dir.'/a/file'));
    test('archivo ausente rechazado', fn () => rejects(fn () => A::sourceFile($dir, 'a/ausente')));
    test('ruta con .. rechazada', fn () => rejects(fn () => A::sourceFile($dir, 'a/../a/file')));
    symlink($dir.'/a/file', $dir.'/link');
    symlink($dir.'/a', $dir.'/dirlink');
    test('enlace simbólico de archivo rechazado', fn () => rejects(fn () => A::sourceFile($dir, 'link')));
    test('enlace simbólico de directorio rechazado', fn () => rejects(fn () => A::sourceFile($dir, 'dirlink/file')));
    if (! class_exists(ZipArchive::class)) {
        echo 'OMITIDO: pruebas físicas ZIP; falta ext-zip en este PHP.'.PHP_EOL;
    } else {
        $zipPath = $dir.'/fixture.zip';
        $write = function (array $files, ?string $symlink = null) use ($zipPath): void {
            if (is_file($zipPath)) {
                unlink($zipPath);
            }
            $z = new ZipArchive;
            if ($z->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
                throw new RuntimeException('No se pudo crear fixture ZIP');
            }
            foreach ($files as $name => $content) {
                if (! $z->addFromString($name, $content) || ! $z->setExternalAttributesName($name, ZipArchive::OPSYS_UNIX, ($name === $symlink ? 0120777 : 0100600) << 16)) {
                    throw new RuntimeException('No se pudo crear entrada');
                }
            }
            if (! $z->close()) {
                throw new RuntimeException('No se pudo cerrar fixture ZIP');
            }
        };
        $files = [...$payloads, 'manifest.json' => $json];
        $write($files);
        test('ZIP real íntegro y firmado', fn () => A::verify($zipPath, $key) === $data);
        test('límite web de entradas aplicado', fn () => rejects(fn () => A::verify($zipPath, $key, A::MAX_TOTAL, 3)));
        test('límite web descomprimido aplicado', fn () => rejects(fn () => A::verify($zipPath, $key, 1, A::MAX_FILES)));
        test('ZIP real admite límites web suficientes', fn () => A::verify($zipPath, $key, 67108864, 1000) === $data);
        test('ZIP real clave errónea rechazado', fn () => rejects(fn () => A::verify($zipPath, 'wrong')));
        $write([...$files, $asset => 'FOTo-ficticia']);
        test('ZIP real contenido modificado rechazado', fn () => rejects(fn () => A::verify($zipPath, $key)));
        $write([...$files, '../escape' => 'x']);
        test('ZIP real entrada adicional y recorrido rechazados', fn () => rejects(fn () => A::verify($zipPath, $key)));
        $write($files, $asset);
        test('ZIP real enlace simbólico rechazado', fn () => rejects(fn () => A::verify($zipPath, $key)));
        $write(array_diff_key($files, [$asset => true]));
        test('ZIP real entrada ausente rechazada', fn () => rejects(fn () => A::verify($zipPath, $key)));
        $badNative = $native;
        $badNative['sha256'] = str_repeat('a', 64);
        $wrongSidecar = json_encode([...$badNative, 'hmac' => M::sign($badNative, $key)]);
        $badPayloads = [...$payloads, 'database/'.$sql.'.json' => $wrongSidecar];
        $badData = [...$data, 'entries' => array_map($meta, $badPayloads)];
        $write([...$badPayloads, 'manifest.json' => A::seal($badData, $key)]);
        test('ZIP firmado pero manifiesto SQL incompatible rechazado', fn () => rejects(fn () => A::verify($zipPath, $key)));
    }
} finally {
    foreach ([$dir.'/link', $dir.'/dirlink', $dir.'/a/file', $dir.'/fixture.zip'] as $p) {
        if (is_file($p) || is_link($p)) {
            unlink($p);
        }
    }
    rmdir($dir.'/a');
    rmdir($dir);
}
echo "TOTAL: $passed pruebas satisfactorias.".PHP_EOL;
