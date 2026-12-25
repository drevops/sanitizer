<?php

/**
 * @file
 * Sanitizes the users, comments and sessions of a Drupal site.
 */

declare(strict_types=1);

use DrevOps\Sanitizer\Playground\Scenario;

require_once __DIR__ . '/../../vendor/autoload.php';

$sql = <<<'SQL'
CREATE TABLE users_field_data (uid INT UNSIGNED NOT NULL PRIMARY KEY, name VARCHAR(60) NOT NULL, mail VARCHAR(254), init VARCHAR(254), pass VARCHAR(255));
INSERT INTO users_field_data VALUES
  (0, '', NULL, NULL, NULL),
  (1, 'admin', 'olivia.stone@mail.example', 'olivia@old.example', '$2y$10$invented-hash-of-olivia'),
  (2, 'liam', 'liam.reed@mail.example', 'liam.reed@mail.example', '$2y$10$invented-hash-of-liam');

CREATE TABLE comment_field_data (cid INT UNSIGNED NOT NULL PRIMARY KEY, uid INT UNSIGNED NOT NULL, subject VARCHAR(64), name VARCHAR(60), mail VARCHAR(254), homepage VARCHAR(255));
INSERT INTO comment_field_data VALUES
  (1, 0, 'Great article', 'Mia Visitor', 'mia@mail.example', 'https://mia.example'),
  (2, 2, 'I agree', 'liam', NULL, NULL);

CREATE TABLE sessions (sid VARCHAR(128) NOT NULL PRIMARY KEY, uid INT UNSIGNED NOT NULL, hostname VARCHAR(128) NOT NULL);
INSERT INTO sessions VALUES ('invented-session-1', 1, '192.0.2.10'), ('invented-session-2', 2, '192.0.2.20');
SQL;

$tables = [
  'users_field_data' => ['uid', 'name', 'mail', 'init', 'pass'],
  'comment_field_data' => ['cid', 'uid', 'subject', 'name', 'mail', 'homepage'],
  'sessions' => ['sid', 'uid', 'hostname'],
];

$scenario = new Scenario(__DIR__, 'The Drupal preset', 'Sanitizes the users, comments and sessions of a small Drupal site. The configuration has no rules of its own: they all come from the preset.');

$scenario->play(static function (Scenario $scenario) use ($sql, $tables): void {
  $scenario->fill('drupal', $sql, $tables);
  $scenario->showRules();
  $scenario->sanitize('drupal', $tables);
});
