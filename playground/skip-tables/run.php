<?php

/**
 * @file
 * Skips tables with the "--structure-tables" and "--exclude-tables" options.
 */

declare(strict_types=1);

use DrevOps\Sanitizer\Playground\Scenario;

require_once __DIR__ . '/../../vendor/autoload.php';

$sql = <<<'SQL'
CREATE TABLE member (id INT UNSIGNED NOT NULL PRIMARY KEY, email VARCHAR(254) NOT NULL);
INSERT INTO member VALUES (1, 'grace@mail.example'), (2, 'oscar@mail.example');

CREATE TABLE access_log (id INT UNSIGNED NOT NULL PRIMARY KEY, ip VARCHAR(45) NOT NULL, path VARCHAR(255) NOT NULL);
INSERT INTO access_log VALUES (1, '192.0.2.30', '/account'), (2, '192.0.2.40', '/login');

CREATE TABLE cache_page (cid VARCHAR(100) NOT NULL PRIMARY KEY, data TEXT NOT NULL);
INSERT INTO cache_page VALUES ('/account', 'Hello, grace@mail.example');

CREATE TABLE cache_menu (cid VARCHAR(100) NOT NULL PRIMARY KEY, data TEXT NOT NULL);
INSERT INTO cache_menu VALUES ('main', 'Home, Account');

CREATE TABLE legacy_member (id INT UNSIGNED NOT NULL PRIMARY KEY, email VARCHAR(254) NOT NULL);
INSERT INTO legacy_member VALUES (1, 'grace@old.example');
SQL;

$tables = [
  'member' => ['id', 'email'],
  'access_log' => ['id', 'ip', 'path'],
  'cache_page' => ['cid', 'data'],
  'cache_menu' => ['cid', 'data'],
  'legacy_member' => ['id', 'email'],
];

$scenario = new Scenario(__DIR__, 'Tables to skip', 'Skips tables in 1 run without a change to the configuration file. The --structure-tables option leaves out the rows, and --exclude-tables leaves out the whole table.');

$scenario->play(static function (Scenario $scenario) use ($sql, $tables): void {
  $scenario->fill('members', $sql, $tables);
  $scenario->showRules();
  $scenario->sanitize('members', $tables, ['--structure-tables=access_log,cache_*', '--exclude-tables=legacy_*']);
});
