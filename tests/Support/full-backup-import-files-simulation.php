<?php

/** Standalone import-file safety checks. No application, database, or real files. */
$project = dirname(__DIR__, 2);
foreach (['app/Services/BackupSafetyException.php', 'app/Services/DatabaseBackup.php', 'app/Support/MemberPhoto.php', 'app/Services/FullBackupArchive.php', 'app/Services/FullBackupImportFiles.php'] as $file) {
    require $project.'/'.$file;
}
use App\Services\BackupSafetyException;
use App\Services\FullBackupImportFiles as F;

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
    } catch (BackupSafetyException) {
        return true;
    }

    return false;
}
function removeTree(string $path): void
{
    if (is_link($path) || ! is_dir($path)) {
        unlink($path);

        return;
    }
    foreach (scandir($path) as $name) {
        if ($name !== '.' && $name !== '..') {
            removeTree($path.'/'.$name);
        }
    }
    rmdir($path);
}
$dir = realpath(sys_get_temp_dir()).'/asovec-import-files-'.bin2hex(random_bytes(16));
mkdir($dir, 0700);
try {
    $base = $dir.'/storage';
    mkdir($base, 0700);
    $sql = 'asovec-20261220-120000-0123456789abcdef.sql';
    $rel = 'members/photos/private-'.str_repeat('a', 32).'.jpg';
    $entry = 'files/member_photos/'.$rel;
    $meta = ['bytes' => 3, 'sha256' => hash('sha256', 'abc')];
    $entries = ['database/'.$sql => $meta, 'database/'.$sql.'.json' => $meta, $entry => $meta];
    $refs = [$entry => ['member_photos', $rel]];
    test('inventario exacto independiente del orden', function () use ($entries, $sql, $refs) {
        F::assertInventory(array_reverse($entries, true), $sql, $refs);

        return true;
    });
    test('archivo referenciado ausente rechazado', fn () => rejects(fn () => F::assertInventory(array_slice($entries, 0, 2, true), $sql, $refs)));
    test('archivo no referenciado rechazado', fn () => rejects(fn () => F::assertInventory($entries, $sql, [])));
    test('ruta de archivo público para fotografía rechazada', fn () => rejects(fn () => F::destination($base, 'public', $rel)));
    test('recorrido rechazado', fn () => rejects(fn () => F::destination($base, 'local', 'documents/templates/../x.docx')));
    $dest = F::destination($base, 'member_photos', $rel);
    test('previsualización no crea directorios', fn () => ! file_exists($base.'/member-photos-private') && F::needsFile($dest, $meta));
    $input = fopen('php://temp', 'w+b');
    fwrite($input, 'abc');
    rewind($input);
    $source = $dir.'/staged';
    test('copia exacta, permisos privados', function () use ($input, $source, $meta) {
        F::copyVerified($input, $source, $meta);

        return F::matches($source, $meta) && (fileperms($source) & 0777) === 0600;
    });
    rewind($input);
    test('no reemplaza el archivo de preparación', fn () => rejects(fn () => F::copyVerified($input, $source, $meta)) && F::matches($source, $meta));
    rewind($input);
    test('hash incorrecto elimina solo copia incompleta', fn () => rejects(fn () => F::copyVerified($input, $dir.'/bad', ['bytes' => 3, 'sha256' => str_repeat('0', 64)])) && ! file_exists($dir.'/bad'));
    rewind($input);
    test('tamaño desbordado rechazado', fn () => rejects(fn () => F::copyVerified($input, $dir.'/bad', ['bytes' => 2, 'sha256' => $meta['sha256']])) && ! file_exists($dir.'/bad'));
    rewind($input);
    test('tamaño insuficiente rechazado', fn () => rejects(fn () => F::copyVerified($input, $dir.'/bad', ['bytes' => 4, 'sha256' => $meta['sha256']])) && ! file_exists($dir.'/bad'));
    fclose($input);
    test('publicación privada sin sobrescritura', function () use ($base, $rel, $source, $dest, $meta) {
        return F::destination($base, 'member_photos', $rel, true) === $dest && F::publish($source, $dest, $meta, false) && F::matches($dest, $meta) && (fileperms($dest) & 0777) === 0600;
    });
    test('reutiliza archivo idéntico', fn () => ! F::publish($source, $dest, $meta, false) && F::matches($dest, $meta));
    $other = ['bytes' => 3, 'sha256' => hash('sha256', 'xyz')];
    test('colisión rechazada conserva archivo previo', fn () => rejects(fn () => F::publish($source, $dest, $other, false)) && F::matches($dest, $meta));
    $link = dirname($dest).'/private-'.str_repeat('b', 32).'.jpg';
    symlink($dest, $link);
    test('enlace simbólico de archivo rechazado', fn () => rejects(fn () => F::destination($base, 'member_photos', substr($link, strlen($base.'/member-photos-private/')))));
    mkdir($base.'/private');
    symlink(dirname($dest), $base.'/private/documents');
    test('enlace simbólico de directorio rechazado', fn () => rejects(fn () => F::destination($base, 'local', 'documents/templates/A.docx', true)));
    unlink($base.'/private/documents');
    mkdir($base.'/private/documents');
    mkdir($base.'/private/documents/templates');
    file_put_contents($base.'/private/documents/templates/A.docx', 'old');
    test('colisión por mayúsculas rechazada', fn () => rejects(fn () => F::destination($base, 'local', 'documents/templates/a.docx')));
    $newRel = 'members/photos/private-'.str_repeat('c', 32).'.jpg';
    $newDest = F::destination($base, 'member_photos', $newRel);
    test('preparación manipulada no publica nada', fn () => rejects(fn () => F::publish($source, $newDest, $other, false)) && ! file_exists($newDest));
    $pub = F::destination($base, 'public', 'associations/logos/logo.png', true);
    test('archivo público mantiene permisos de lectura', fn () => F::publish($source, $pub, $meta, true) && F::matches($pub, $meta) && (fileperms($pub) & 0777) === 0644);
    test('no altera archivos previos al publicar otros nuevos', fn () => file_get_contents($base.'/private/documents/templates/A.docx') === 'old' && F::matches($dest, $meta));
    test('no deja archivos parciales en publicación correcta', fn () => glob(dirname($dest).'/.asovec-import-*') === [] && glob(dirname($pub).'/.asovec-import-*') === []);
} finally {
    removeTree($dir);
}
echo 'TOTAL: '.$passed.' pruebas satisfactorias.'.PHP_EOL;
