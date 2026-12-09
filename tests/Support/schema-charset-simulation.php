<?php

// Autonomous test of the narrow SHOW CREATE TABLE equivalence; no database required.
require dirname(__DIR__, 2).'/app/Services/DatabaseBackupManifest.php';
use App\Services\DatabaseBackupManifest as Manifest;

function check(bool $ok, string $label): void
{
    if (! $ok) {
        throw new RuntimeException('FAIL '.$label);
    } echo 'OK '.$label.PHP_EOL;
}
function digest(string $ddl): string
{
    return hash('sha256', json_encode(['example' => $ddl], JSON_THROW_ON_ERROR));
}
function equivalent(string $a, string $b): bool
{
    return in_array(digest($a), Manifest::equivalentSchemaHashes(['example' => $b]), true);
}
$implicit = <<<'DDL'
CREATE TABLE `example` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `name` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'España',
  `description` longtext COLLATE utf8mb4_unicode_ci,
  PRIMARY KEY (`id`),
  UNIQUE KEY `name` (`name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
DDL;
$explicit = str_replace(['varchar(255) COLLATE', 'longtext COLLATE'], ['varchar(255) CHARACTER SET utf8mb4 COLLATE', 'longtext CHARACTER SET utf8mb4 COLLATE'], $implicit);
check(equivalent($implicit, $explicit), 'implicit signed hash reproduced');
check(equivalent($explicit, $implicit), 'explicit signed hash reproduced');
check(! equivalent($implicit, str_replace('varchar(255)', 'varchar(254)', $explicit)), 'length changes rejected');
check(! equivalent($implicit, str_replace('COLLATE utf8mb4_unicode_ci NOT NULL', 'COLLATE utf8mb4_bin NOT NULL', $explicit)), 'collation changes rejected');
check(! equivalent($implicit, str_replace("DEFAULT 'España'", "DEFAULT 'Otro'", $explicit)), 'default changes rejected');
check(! equivalent($implicit, str_replace('NOT NULL DEFAULT', 'NULL DEFAULT', $explicit)), 'nullability changes rejected');
check(! equivalent($implicit, str_replace('UNIQUE KEY', 'KEY', $explicit)), 'index changes rejected');
check(! equivalent($implicit, str_replace('ENGINE=InnoDB', 'ENGINE=MyISAM', $explicit)), 'engine changes rejected');
$literalImplicit = str_replace("'España'", "'start\n  `fake` varchar(255) COLLATE utf8mb4_unicode_ci end'", $implicit);
$literalExplicit = str_replace("'España'", "'start\n  `fake` varchar(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci end'", $explicit);
check(! equivalent($literalImplicit, $literalExplicit), 'quoted multiline literal not normalized');
$commentImplicit = str_replace('PRIMARY KEY', "/* note\n  `fake` varchar(255) COLLATE utf8mb4_unicode_ci */\n  PRIMARY KEY", $implicit);
$commentExplicit = str_replace('PRIMARY KEY', "/* note\n  `fake` varchar(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci */\n  PRIMARY KEY", $explicit);
check(! equivalent($commentImplicit, $commentExplicit), 'comment text not normalized');
$escape = str_replace("'España'", "'a\\b'", $explicit);
check(! equivalent(str_replace("'España'", "'a\\b'", $implicit), $escape), 'ambiguous escaping fails closed');
