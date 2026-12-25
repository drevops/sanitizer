<?php

/**
 * @file
 * Checks good rules, then rules with a mistake.
 */

declare(strict_types=1);

use DrevOps\Sanitizer\Playground\Scenario;
use Symfony\Component\Console\Command\Command;

require_once __DIR__ . '/../../vendor/autoload.php';

$sql = <<<'SQL'
CREATE TABLE patient (id INT UNSIGNED NOT NULL PRIMARY KEY, email VARCHAR(254) NOT NULL, ward VARCHAR(50) NOT NULL);
INSERT INTO patient VALUES (1, 'ruby@mail.example', 'East'), (2, 'felix@mail.example', 'West');
SQL;

$tables = ['patient' => ['id', 'email', 'ward']];

$scenario = new Scenario(__DIR__, 'Check the rules', 'Checks good rules, then rules with a mistake in the name of a column. A check writes no dump, so the last steps export the database with the good rules.');

$scenario->play(static function (Scenario $scenario) use ($sql, $tables): void {
  $scenario->fill('clinic', $sql, $tables);
  $scenario->showRules();
  $scenario->check('Check the good rules', 'clinic', ['--profile=good']);
  $scenario->check('Check the rules with a mistake, which must fail with exit code 2', 'clinic', ['--profile=mistake'], Command::INVALID);
  $scenario->sanitize('clinic', $tables, ['--profile=good']);
});
