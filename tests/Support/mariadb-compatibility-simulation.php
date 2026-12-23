<?php

// Autonomous tests: no Laravel bootstrap, credentials, database or native dump.
use App\Services\BackupSafetyException;
use App\Services\DatabaseBackupBinary;
use App\Services\PortableAccountingExpression;
use App\Services\PortableBackupSchema;

foreach (['BackupSafetyException', 'DatabaseBackupBinary', 'PortableAccountingExpression', 'PortableBackupSchema'] as $name) {
    require dirname(__DIR__, 2).'/app/Services/'.$name.'.php';
}
function check(bool $ok, string $label): void
{
    if (! $ok) {
        throw new RuntimeException('FAIL '.$label);
    }
    echo 'OK '.$label.PHP_EOL;
}
function reject(callable $fn, string $label): void
{
    try {
        $fn();
    } catch (BackupSafetyException) {
        check(true, $label);

        return;
    }
    check(false, $label);
}
$fixtures = [
    ['quotas', '_uq_active_period', 'quotas_active_member_period_unique', 4,
        "case when `status` <> 'Cancelada' then 1 else NULL end"],
    ['transactions', '_uq_automatic_root', 'transactions_automatic_root_unique', 4,
        "case when `parent_transaction_id` is null and `source_type` <> 'Manual' then 1 else NULL end"],
    ['transactions', '_uq_automatic_child', 'transactions_automatic_child_unique', 4,
        "case when `parent_transaction_id` is not null and `source_type` <> 'Manual' then 1 else NULL end"],
    ['transactions', '_uq_manual_receipt', 'transactions_manual_receipt_unique', 1,
        "case when `parent_transaction_id` is null and (`source_type` = 'Manual' and `receipt_number` is not null) and `receipt_number` <> '' then `receipt_number` else NULL end"],
];
foreach ($fixtures as [$table, $field, $index, $position, $expression]) {
    $receipt = $field === '_uq_manual_receipt';
    $metadata = ['data_type' => $receipt ? 'varchar' : 'tinyint',
        'column_type' => $receipt ? 'varchar(255)' : 'tinyint(4)',
        'char_length' => $receipt ? 255 : null, 'charset' => $receipt ? 'utf8mb4' : null,
        'collation' => $receipt ? 'utf8mb4_unicode_ci' : null,
        'nullable' => 'YES', 'extra' => 'VIRTUAL GENERATED, INVISIBLE', 'generation_expression' => $expression];
    $actual = PortableBackupSchema::mariaAccountingColumn($table, $field, $metadata);
    check($actual['index'] === $index && $actual['position'] === $position, $field.' maps to exact index and position');
    reject(fn () => PortableBackupSchema::mariaAccountingColumn($table, $field, [...$metadata, 'extra' => 'VIRTUAL GENERATED']), $field.' visible rejected');
    reject(fn () => PortableBackupSchema::mariaAccountingColumn($table, $field, [...$metadata, 'extra' => 'STORED GENERATED, INVISIBLE']), $field.' stored rejected');
    reject(fn () => PortableBackupSchema::mariaAccountingColumn($table, $field, [...$metadata, 'nullable' => 'NO']), $field.' not nullable rejected');
    reject(fn () => PortableBackupSchema::mariaAccountingColumn($table, $field, [...$metadata, 'generation_expression' => '1']), $field.' altered rule rejected');
    reject(fn () => PortableBackupSchema::mariaAccountingColumn($table, $field, [...$metadata, 'column_type' => $receipt ? 'varchar(254)' : 'tinyint(4) unsigned']), $field.' altered type rejected');
}
reject(fn () => PortableBackupSchema::mariaAccountingColumn('quotas', '_unknown', []), 'unknown helper rejected');
reject(fn () => PortableBackupSchema::mariaAccountingColumn('transactions', '_uq_manual_receipt', [...$metadata, 'collation' => 'utf8mb4_bin']), 'receipt binary collation rejected');
$expected = $fixtures[1][4];
check(PortableAccountingExpression::equivalent("(CASE WHEN ((parent_transaction_id IS NULL) AND (`source_type` <> _utf8mb4'Manual')) THEN (1) ELSE NULL END)", $expected), 'equivalent parentheses and charset introducer accepted');
check(! PortableAccountingExpression::equivalent("CASE WHEN parent_transaction_id IS NULL AND source_type <> 'manual' THEN 1 ELSE NULL END", $expected), 'literal case not normalized');
check(! PortableAccountingExpression::equivalent("CASE WHEN parent_transaction_id IS NOT NULL AND source_type <> 'Manual' THEN 1 ELSE NULL END", $expected), 'reversed NULL condition rejected');
check(! PortableAccountingExpression::equivalent("CASE WHEN parent_transaction_id IS NULL OR source_type <> 'Manual' THEN 1 ELSE NULL END", $expected), 'OR rejected');
check(! PortableAccountingExpression::equivalent("CASE WHEN (parent_transaction_id IS NULL AND source_type) <> 'Manual' THEN 1 ELSE NULL END", $expected), 'changed grouping rejected');
check(! PortableAccountingExpression::equivalent("CASE WHEN parent_transaction_id IS NULL AND source_type <> 'Manual' THEN 1 ELSE NULL END /* comment */", $expected), 'comment rejected');
check(! PortableAccountingExpression::equivalent("CASE WHEN parent_transaction_id IS NULL AND source_type <> _latin1'Manual' THEN 1 ELSE NULL END", $expected), 'unknown charset rejected');
$legacy = '055bf0c5613e18239bae3271ae5ef963fba1ea9170fd569b703bc8feda03c46f';
$adapted = 'e8e68e482521c03be5ffd46dd2f6d65cb84196e3748dc42b33ac33d8b9e4ca9f';
check(PortableBackupSchema::compatibleMigrationsHash($legacy, $adapted), 'exact reviewed legacy migration set accepted by adapted code');
check(PortableBackupSchema::compatibleMigrationsHash($adapted, $adapted), 'same migration set accepted');
check(! PortableBackupSchema::compatibleMigrationsHash($adapted, $legacy), 'reverse exception not granted');
check(! PortableBackupSchema::compatibleMigrationsHash('82980a275299fe02176ffcb59fb8b5d345c14326277a91dd1e70fc40755d43cd', $adapted), 'uninstalled candidate v1 not accepted as legacy');
check(! PortableBackupSchema::compatibleMigrationsHash(str_repeat('a', 64), $adapted), 'unknown legacy set rejected');
check(! PortableBackupSchema::compatibleMigrationsHash($legacy, str_repeat('b', 64)), 'unknown destination set rejected');
check(DatabaseBackupBinary::family('mysqldump Ver 8.4.2 (MySQL Community Server - GPL)') === 'mysql', 'MySQL version identified');
check(DatabaseBackupBinary::family('mysqldump from 12.3.4-MariaDB, client 10.20') === 'mariadb', 'MariaDB alias identified');
check(DatabaseBackupBinary::family('unidentified executable') === null, 'unknown vendor rejected');
$root = sys_get_temp_dir().'/asovec-binary-simulation-'.bin2hex(random_bytes(6));
mkdir($root, 0700);
try {
    foreach (['mysqldump', 'mariadb-dump', 'mysql', 'mariadb'] as $file) {
        file_put_contents($root.'/'.$file, '');
        chmod($root.'/'.$file, 0700);
    }
    $accept = fn (string $file): bool => in_array(basename($file), ['mariadb-dump', 'mariadb'], true);
    check(DatabaseBackupBinary::resolve('mariadb', $root, [], $accept) === $root.'/mariadb-dump', 'matching MariaDB dump selected');
    check(DatabaseBackupBinary::resolve('mysql', $root, [], $accept) === $root.'/mariadb-dump', 'candidate filter skips mismatching alias');
    reject(fn () => DatabaseBackupBinary::resolve('mariadb', $root, ['mysql' => $root.'/mysqldump'], $accept), 'incorrect explicit dump override rejected');
    check(DatabaseBackupBinary::resolveClient('mariadb', $root, null, $root.'/mariadb-dump', $accept) === $root.'/mariadb', 'matching client selected');
    reject(fn () => DatabaseBackupBinary::resolveClient('mariadb', $root, $root.'/mysql', $root.'/mariadb-dump', $accept), 'incorrect explicit client override rejected');
} finally {
    foreach (glob($root.'/*') ?: [] as $file) {
        unlink($file);
    }
    rmdir($root);
}
