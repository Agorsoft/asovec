<?php

// Autonomous literal-reader regression tests: no Laravel bootstrap or SQL server.
use App\Services\BackupSafetyException;
use App\Services\ExternalSqlDumpReader;

require dirname(__DIR__, 2).'/app/Services/BackupSafetyException.php';
require dirname(__DIR__, 2).'/app/Services/ExternalSqlDumpReader.php';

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
    } catch (BackupSafetyException $e) {
        check(true, $label);

        return;
    }
    throw new RuntimeException('FAIL '.$label);
}
function parse(string $sql, array $schema, ?string $engine = null): array
{
    $file = tmpfile();
    if (! is_resource($file)) {
        throw new RuntimeException('No temp file');
    }
    try {
        fwrite($file, $sql);
        $rows = [];
        $metadata = (new ExternalSqlDumpReader)->read($file, $schema, function ($table, $row) use (&$rows) {
            $rows[$table][] = $row;
        }, $engine);

        return [$metadata, $rows];
    } finally {
        fclose($file);
    }
}
$id = ['nullable' => false, 'auto_increment' => true];
$required = ['nullable' => false];
$optional = ['nullable' => true];
$schema = [
    'quotas' => ['id' => $id, 'status' => $required],
    'transactions' => ['id' => $id, 'receipt_number' => $optional, 'amount' => $required],
];
// Reduced DDL and literal rows model the exact dump envelope from 12.3.4.
$sql = <<<'SQL'
/*M!999999\- enable the sandbox mode */
CREATE TABLE `quotas` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `status` varchar(20) NOT NULL,
  `_uq_active_period` tinyint GENERATED ALWAYS AS (case when `status` <> 'Cancelada' then 1 else NULL end) VIRTUAL INVISIBLE,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB AUTO_INCREMENT=10 DEFAULT CHARSET=utf8mb4;
SET @OLD_AUTOCOMMIT=@@AUTOCOMMIT, @@AUTOCOMMIT=0;
/*!40000 ALTER TABLE `quotas` DISABLE KEYS */;
INSERT INTO `quotas` (`id`,`status`,`_uq_active_period`) VALUES (1,'Pendiente',1),
(2,'Cancelada',NULL);
/*!40000 ALTER TABLE `quotas` ENABLE KEYS */;
COMMIT;
SET AUTOCOMMIT=@OLD_AUTOCOMMIT;
CREATE TABLE `transactions` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `receipt_number` varchar(255),
  `amount` decimal(10,2) NOT NULL,
  `_uq_manual_receipt` varchar(255) GENERATED ALWAYS AS (`receipt_number`) VIRTUAL INVISIBLE,
  `_uq_automatic_root` tinyint GENERATED ALWAYS AS (1) VIRTUAL INVISIBLE,
  `_uq_automatic_child` tinyint GENERATED ALWAYS AS (1) VIRTUAL INVISIBLE,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB AUTO_INCREMENT=100 DEFAULT CHARSET=utf8mb4;
SET @OLD_AUTOCOMMIT=@@AUTOCOMMIT, @@AUTOCOMMIT=0;
/*!40000 ALTER TABLE `transactions` DISABLE KEYS */;
INSERT INTO `transactions` (`id`, `receipt_number`, `amount`, `_uq_manual_receipt`, `_uq_automatic_root`, `_uq_automatic_child`) VALUES (1,'TEST-ñ\'001',456.78,'TEST-ñ\'001',NULL,NULL),
(2,NULL,12.34,NULL,1,NULL),
(3,NULL,1.00,NULL,NULL,1),
(4,NULL,2.00,NULL,NULL,NULL);
/*!40000 ALTER TABLE `transactions` ENABLE KEYS */;
COMMIT;
SET AUTOCOMMIT=@OLD_AUTOCOMMIT;
SQL;
[$meta, $rows] = parse($sql, $schema, 'MariaDB');
check($meta['counts'] === ['quotas' => 2, 'transactions' => 4], 'MariaDB multiline INSERTs with all four helpers');
check($meta['sequences'] === ['quotas' => '10', 'transactions' => '100'], 'sequences preserved');
check($rows['quotas'] === [['id' => '1', 'status' => 'Pendiente'], ['id' => '2', 'status' => 'Cancelada']], 'quota helper never staged');
check($rows['transactions'][0] === ['amount' => '456.78', 'id' => '1', 'receipt_number' => "TEST-ñ'001"], 'escaped Unicode receipt and exact decimal retained');
check($rows['transactions'][1] === ['amount' => '12.34', 'id' => '2', 'receipt_number' => null], 'root helper never staged');
check($rows['transactions'][2] === ['amount' => '1.00', 'id' => '3', 'receipt_number' => null], 'child helper never staged');
check($rows['transactions'][3] === ['amount' => '2.00', 'id' => '4', 'receipt_number' => null], 'all NULL helpers accepted');
$ordinary = str_replace(['`id`,`status`,`_uq_active_period`', "(1,'Pendiente',1)", "(2,'Cancelada',NULL)", ', `_uq_manual_receipt`, `_uq_automatic_root`, `_uq_automatic_child`', ",'TEST-ñ\\'001',NULL,NULL)", ',NULL,1,NULL)', ',NULL,NULL,1)', ',NULL,NULL,NULL)'], ['`id`,`status`', "(1,'Pendiente')", "(2,'Cancelada')", '', ')', ')', ')', ')'], $sql);
check(parse($ordinary, $schema, 'MariaDB') === [$meta, $rows], 'MariaDB dump omitting generated columns unchanged');
check(parse($ordinary, $schema, 'MySQL') === [$meta, $rows], 'MySQL logical INSERTs unchanged');
check(parse($ordinary, $schema) === [$meta, $rows], 'legacy caller unchanged');
reject(fn () => parse($sql, $schema, 'MySQL'), 'helpers forbidden for MySQL manifest');
reject(fn () => parse($sql, $schema), 'helpers forbidden without verified engine');
reject(fn () => parse($sql, $schema, 'unknown'), 'helpers forbidden for unknown engine');
reject(fn () => parse(str_replace('`id`,`status`,`_uq_active_period`', '`id`,`status`,`_uq_unknown`', $sql), $schema, 'MariaDB'), 'unknown helper rejected');
reject(fn () => parse(str_replace('`id`,`status`,`_uq_active_period`', '`id`,`status`,`_uq_automatic_root`', $sql), $schema, 'MariaDB'), 'helper on wrong table rejected');
reject(fn () => parse(str_replace('`id`,`status`,`_uq_active_period`', '`id`,`_uq_active_period`', $sql), $schema, 'MariaDB'), 'missing logical column rejected');
reject(fn () => parse(str_replace('`id`,`status`,`_uq_active_period`', '`id`,`status`,`status`,`_uq_active_period`', $sql), $schema, 'MariaDB'), 'duplicate logical column rejected');
reject(fn () => parse(str_replace('`id`,`status`,`_uq_active_period`', '`id`,`status`,`_uq_active_period`,`_uq_active_period`', $sql), $schema, 'MariaDB'), 'duplicate helper rejected');
reject(fn () => parse(str_replace(', `_uq_automatic_child`) VALUES', ') VALUES', $sql), $schema, 'MariaDB'), 'partial helper set rejected');
reject(fn () => parse(str_replace("(1,'Pendiente',1)", '(1,NULL,1)', $sql), $schema, 'MariaDB'), 'NULL in required logical column rejected');
reject(fn () => parse(str_replace("(1,'Pendiente',1)", "(1,'Pendiente',2)", $sql), $schema, 'MariaDB'), 'invalid generated flag rejected');
reject(fn () => parse(str_replace("(1,'Pendiente',1)", "(1,'Pendiente',NOW())", $sql), $schema, 'MariaDB'), 'arbitrary helper expression rejected');
reject(fn () => parse(str_replace("456.78,'TEST-ñ\\'001',NULL,NULL", "456.78,'OTRO',NULL,NULL", $sql), $schema, 'MariaDB'), 'inconsistent derived receipt rejected');
reject(fn () => parse(str_replace("(1,'Pendiente',1)", "(1,'Pendiente')", $sql), $schema, 'MariaDB'), 'missing tuple value rejected');
reject(fn () => parse(str_replace("(1,'Pendiente',1)", "(1,'Pendiente',1,1)", $sql), $schema, 'MariaDB'), 'extra tuple value rejected');
reject(fn () => parse(str_replace("(1,'Pendiente',1)", "(1,'Pendiente',1); DELETE FROM quotas;", $sql), $schema, 'MariaDB'), 'trailing SQL rejected');
reject(fn () => parse($sql."\nDELETE FROM quotas;", $schema, 'MariaDB'), 'unknown SQL rejected');
$reordered = str_replace(['`id`,`status`,`_uq_active_period`', "(1,'Pendiente',1)", "(2,'Cancelada',NULL)"], ['`_uq_active_period`,`status`,`id`', "(1,'Pendiente',1)", "(NULL,'Cancelada',2)"], $sql);
check(parse($reordered, $schema, 'MariaDB') === [$meta, $rows], 'reordered helper parsed by column name');
