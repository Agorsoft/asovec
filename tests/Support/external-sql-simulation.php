<?php

// Real literal parsing, signature/SHA verification and imported authentication reset.
// This does not connect to a real SQL server or instantiate Laravel.
use App\Services\BackupSafetyException;
use App\Services\DatabaseBackup;
use App\Services\DatabaseBackupManifest;
use App\Services\ExternalSqlBackup;
use App\Services\ExternalSqlDumpReader;

foreach (['BackupSafetyException', 'DatabaseBackup', 'DatabaseBackupManifest', 'ExternalSqlDumpReader', 'ExternalSqlBackup'] as $name) {
    require dirname(__DIR__, 2).'/app/Services/'.$name.'.php';
}
function check(bool $ok, string $label): void
{
    if (! $ok) {
        throw new RuntimeException('FAIL '.$label);
    } echo 'OK '.$label.PHP_EOL;
}
function reject(callable $fn, string $label): void
{
    try {
        $fn();
    } catch (BackupSafetyException) {
        echo 'OK '.$label.PHP_EOL;

        return;
    } throw new RuntimeException('FAIL '.$label);
}
$schema = ['members' => ['id' => ['nullable' => false, 'auto_increment' => true], 'name' => ['nullable' => false], 'notes' => ['nullable' => true], 'amount' => ['nullable' => false]], 'migrations' => ['id' => ['nullable' => false, 'auto_increment' => true], 'migration' => ['nullable' => false]]];
$mysql = <<<'SQL'
-- MySQL dump 10.13
/*!40101 SET @OLD_CHARACTER_SET_CLIENT=@@CHARACTER_SET_CLIENT */;
DROP TABLE IF EXISTS `members`;
CREATE TABLE `members` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `name` varchar(255) NOT NULL,
  `notes` text,
  `amount` decimal(10,2) NOT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB AUTO_INCREMENT=40 DEFAULT CHARSET=utf8mb4;
/*!40000 ALTER TABLE `members` DISABLE KEYS */;
INSERT INTO `members` (`id`,`name`,`notes`,`amount`) VALUES (1,'García O\'Brien','uno\ndos\\tres\r\t\0\Z',30.00),(2,'Álvarez',NULL,-12.50);
/*!40000 ALTER TABLE `members` ENABLE KEYS */;
DROP TABLE IF EXISTS `migrations`;
CREATE TABLE `migrations` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `migration` varchar(255) NOT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB AUTO_INCREMENT=2 DEFAULT CHARSET=utf8mb4;
INSERT INTO `migrations` (`id`,`migration`) VALUES (1,'migration_one');
-- Dump completed
SQL;
function parse(string $sql, array $schema): array
{
    $file = tmpfile();
    fwrite($file, $sql);
    $rows = [];
    try {
        $result = (new ExternalSqlDumpReader)->read($file, $schema, function ($table, $row) use (&$rows) {
            $rows[$table][] = $row;
        });

        return [$result, $rows];
    } finally {
        fclose($file);
    }
}
[$result,$rows] = parse($mysql, $schema);
check($result['counts'] === ['members' => 2, 'migrations' => 1], 'MySQL-style complete INSERT row counts');
check($result['sequences'] === ['members' => '40', 'migrations' => '2'], 'auto-increment high-water marks');
check($rows['members'][0]['name'] === "García O'Brien", 'UTF-8 and quoted apostrophes');
check($rows['members'][0]['notes'] === "uno\ndos\\tres\r\t\0\x1a", 'native dump backslash/control escaping');
check($rows['members'][0]['amount'] === '30.00' && $rows['members'][1]['amount'] === '-12.50', 'exact decimal strings');
check($rows['members'][1]['notes'] === null, 'SQL NULL preserved');
$maria = "/*M!999999\\- enable the sandbox mode */\n".str_replace("VALUES (1,'García", "VALUES\n(1,'García", $mysql);
$maria = str_replace('30.00),(2,', "30.00),\n(2,", $maria);
check(parse($maria, $schema) === [$result, $rows], 'MariaDB-style sandbox comment and multiline values');
// MariaDB 11.8.9 dump envelope reported by a real hosting installation.
$mariaReal = str_replace('DROP TABLE IF EXISTS `members`;', "/*M!100616 SET @OLD_NOTE_VERBOSITY=@@NOTE_VERBOSITY, NOTE_VERBOSITY=0 */;\nDROP TABLE IF EXISTS `members`;", $maria);
$mariaReal = str_replace('INSERT INTO `members`', "SET @OLD_AUTOCOMMIT=@@AUTOCOMMIT, AUTOCOMMIT=0;\nINSERT INTO `members`", $mariaReal);
$mariaReal = str_replace('DROP TABLE IF EXISTS `migrations`;', "COMMIT;\nDROP TABLE IF EXISTS `migrations`;", $mariaReal);
$mariaReal .= "\nCOMMIT;\nSET AUTOCOMMIT=@OLD_AUTOCOMMIT;\n/*M!100616 SET NOTE_VERBOSITY=@OLD_NOTE_VERBOSITY */;\n-- Dump completed on 2026-12-09  0:10:41\n";
check(parse($mariaReal, $schema) === [$result, $rows], 'MariaDB 11.8 transaction wrapper and note verbosity ignored');
$mariaExact = str_replace('SET @OLD_AUTOCOMMIT=@@AUTOCOMMIT, AUTOCOMMIT=0;', 'SET @OLD_AUTOCOMMIT=@@AUTOCOMMIT, @@AUTOCOMMIT=0;', $mariaReal);
check(parse($mariaExact, $schema) === [$result, $rows], 'MariaDB real @@AUTOCOMMIT wrapper');
check(parse(str_replace('SET AUTOCOMMIT=@OLD_AUTOCOMMIT;', 'SET @@AUTOCOMMIT=@OLD_AUTOCOMMIT;', $mariaExact), $schema) === [$result, $rows], 'MariaDB qualified autocommit reset');
check(parse(str_replace('INSERT INTO `members` (', "INSERT INTO `members`\n(", $mariaExact), $schema) === [$result, $rows], 'multiline INSERT column header');
reject(fn () => parse($mariaExact."\nSET @@AUTOCOMMIT=0; DELETE FROM members;", $schema), 'qualified wrapper with extra SQL rejected');
reject(fn () => parse($mariaExact."\nSET @@AUTOCOMMIT=NOW();", $schema), 'qualified arbitrary expression rejected');
reject(fn () => parse(str_replace('INSERT INTO `members` (', 'INSERT INTO `members` SELECT (', $mariaExact), $schema), 'INSERT SELECT remains rejected');

check(parse(str_replace('SET @OLD_AUTOCOMMIT=@@AUTOCOMMIT, AUTOCOMMIT=0;', "SET @OLD_AUTOCOMMIT=@@AUTOCOMMIT;\nSET AUTOCOMMIT=0;", $mariaReal), $schema) === [$result, $rows], 'separate autocommit statements ignored');
reject(fn () => parse($mariaReal."\nCOMMIT; DELETE FROM members;", $schema), 'transaction wrapper with extra SQL rejected');
reject(fn () => parse($mariaReal."\nSET AUTOCOMMIT=NOW();", $schema), 'arbitrary autocommit expression rejected');
try {
    parse($mariaReal."\nSELECT private_secret;", $schema);
    throw new RuntimeException('FAIL missing error');
} catch (BackupSafetyException $e) {
    check(str_contains($e->getMessage(), 'línea aproximada') && ! str_contains($e->getMessage(), 'private_secret'), 'diagnostic line number without source contents');
}
$reordered = str_replace("(`id`,`migration`) VALUES (1,'migration_one')", "(`migration`,`id`) VALUES ('migration_one',1)", $mysql);
check(parse($reordered, $schema) === [$result, $rows], 'column order from complete INSERT respected');
$hex = str_replace("'Álvarez',NULL", "'Álvarez',0x686f6c61", $mysql);
check(parse($hex, $schema)[1]['members'][1]['notes'] === 'hola', 'hex literal decoded');
$inert = str_replace("'Álvarez',NULL", "'Álvarez','DROP TABLE members; SELECT 1; -- not SQL'", $mysql);
check(parse($inert, $schema)[1]['members'][1]['notes'] === 'DROP TABLE members; SELECT 1; -- not SQL', 'SQL-looking text remains a literal value');
$double = str_replace("'Álvarez',NULL", "'O''Brien',''", $mysql);
check(parse($double, $schema)[1]['members'][1]['name'] === "O'Brien" && parse($double, $schema)[1]['members'][1]['notes'] === '', 'doubled apostrophe and empty string');
$large = str_replace("(2,'Álvarez'", "(18446744073709551615,'Álvarez'", $mysql);
check(parse($large, $schema)[1]['members'][1]['id'] === '18446744073709551615', 'bigint not converted to float');
reject(fn () => parse(str_replace('`notes`,`amount`', '`unknown`,`amount`', $mysql), $schema), 'unknown column rejected');
reject(fn () => parse(str_replace('`notes`,`amount`', '`notes`,`notes`', $mysql), $schema), 'duplicate column rejected');
reject(fn () => parse(str_replace("'Álvarez',NULL", "'Álvarez',NOW()", $mysql), $schema), 'SQL function rejected');
reject(fn () => parse(str_replace("'Álvarez',NULL", 'NULL,NULL', $mysql), $schema), 'NULL in required column rejected');
reject(fn () => parse(str_replace("'Álvarez',NULL", "'Álvarez',0x1", $mysql), $schema), 'odd-length hex rejected');
reject(fn () => parse(str_replace("'Álvarez',NULL", "'Álvarez','bad\\q'", $mysql), $schema), 'unknown escape rejected');
reject(fn () => parse($mysql."\nDROP DATABASE another;", $schema), 'unexpected DDL rejected');
reject(fn () => parse(str_replace('`members`', '`other`', $mysql), $schema), 'unknown table rejected');
reject(fn () => parse(substr($mysql, 0, strpos($mysql, 'DROP TABLE IF EXISTS `migrations`')), $schema), 'missing table rejected');
reject(fn () => parse(str_replace(' AUTO_INCREMENT=40', ' AUTO_INCREMENT=18446744073709551616', $mysql), $schema), 'out-of-range sequence rejected');
reject(fn () => parse(str_replace('30.00),(2', '30.00); SELECT 1; (2', $mysql), $schema), 'trailing executable expression rejected');
reject(fn () => parse(str_replace('`id`,`name`,`notes`,`amount`', '`id`,`name`,`notes`,`amount`,`amount`', $mysql), $schema), 'extra field rejected');
reject(fn () => parse(str_replace("'Álvarez',NULL,-12.50);", "'Álvarez',NULL,-12.50)", $mysql), $schema), 'truncated insert rejected');
$user = ['id' => '1', 'password' => 'hash-original', 'is_admin' => '1', 'remember_token' => 'old-token', 'two_factor_secret' => 'invalid-ciphertext', 'two_factor_recovery_codes' => 'old-codes', 'two_factor_confirmed_at' => '2026-01-01'];
$reset = ExternalSqlBackup::resetImportedAuthentication($user);
foreach (['remember_token', 'two_factor_secret', 'two_factor_recovery_codes', 'two_factor_confirmed_at'] as $field) {
    check(array_key_exists($field, $reset) && $reset[$field] === null, 'import resets '.$field);
}
check($reset['password'] === $user['password'] && $reset['id'] === $user['id'] && $reset['is_admin'] === $user['is_admin'], 'password hash, ID and admin preserved');
check(ExternalSqlBackup::resetImportedAuthentication($reset) === $reset, 'authentication reset is idempotent');
$dir = sys_get_temp_dir().'/asovec-sql-fixture-'.bin2hex(random_bytes(6));
mkdir($dir, 0700);
try {
    $name = 'asovec-20261208-000000-0123456789abcdef.sql';
    $sql = $dir.'/'.$name;
    $manifest = $sql.'.json';
    file_put_contents($sql, $mysql);
    $data = ['format_version' => 1, 'app_version' => '1.6.1', 'name' => $name, 'bytes' => strlen($mysql), 'sha256' => hash('sha256', $mysql), 'external_sql' => ['format' => 1, 'engine' => 'MySQL']];
    $key = 'base64:'.base64_encode(random_bytes(32));
    DatabaseBackupManifest::write($manifest, [...$data, 'hmac' => DatabaseBackupManifest::sign($data, $key)]);
    check(DatabaseBackupManifest::readSigned($manifest, $key) === $data, 'external HMAC authenticated using original APP_KEY');
    reject(fn () => DatabaseBackupManifest::readSigned($manifest, 'wrong-key'), 'wrong origin key rejected');
    $file = DatabaseBackupManifest::verifiedInput($sql, $data);
    check(stream_get_contents($file) === $mysql, 'SHA-256 and length verified on open handle');
    fclose($file);
    file_put_contents($sql, $mysql.' ');
    reject(fn () => DatabaseBackupManifest::verifiedInput($sql, $data), 'modified SQL rejected');
    $tampered = $data;
    $tampered['external_sql']['engine'] = 'MariaDB';
    DatabaseBackupManifest::write($manifest, [...$tampered, 'hmac' => DatabaseBackupManifest::sign($data, $key)]);
    reject(fn () => DatabaseBackupManifest::readSigned($manifest, $key), 'tampered compatibility metadata rejected');
    check(! str_contains(file_get_contents($manifest), $key), 'source key not included in exported manifest');
} finally {
    foreach (glob($dir.'/*') ?: [] as $file) {
        unlink($file);
    }rmdir($dir);
}

// Initial web envelope does not affect the CLI reader limit.
$external = new ExternalSqlBackup(new DatabaseBackup);
$external->assertWebSize(['files' => [['bytes' => ExternalSqlBackup::MAX_WEB_STAGE]], 'counts' => [ExternalSqlBackup::MAX_WEB_ROWS]]);
check(true, 'direct web size limits accept their exact boundaries');
reject(fn () => $external->assertWebSize(['files' => [['bytes' => ExternalSqlBackup::MAX_WEB_STAGE + 1]], 'counts' => [1]]), 'web rejects excessive staged bytes');
reject(fn () => $external->assertWebSize(['files' => [['bytes' => 1]], 'counts' => [ExternalSqlBackup::MAX_WEB_ROWS + 1]]), 'web rejects excessive row count');
