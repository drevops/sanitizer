<?php

/**
 * @file
 * Sanitizes 2 databases with the 2 profiles of 1 configuration file.
 */

declare(strict_types=1);

use DrevOps\Sanitizer\Playground\Scenario;

require_once __DIR__ . '/../../vendor/autoload.php';

$newsletter_sql = <<<'SQL'
CREATE TABLE subscriber (id INT UNSIGNED NOT NULL PRIMARY KEY, email VARCHAR(254) NOT NULL, topic VARCHAR(50) NOT NULL);
INSERT INTO subscriber VALUES (1, 'zoe@mail.example', 'Gardening'), (2, 'ethan@mail.example', 'Cooking');
SQL;

$helpdesk_sql = <<<'SQL'
CREATE TABLE ticket (id INT UNSIGNED NOT NULL PRIMARY KEY, requester VARCHAR(100) NOT NULL, message TEXT NOT NULL, status VARCHAR(20) NOT NULL);
INSERT INTO ticket VALUES (1, 'Isla Novak', 'My order never arrived', 'open'), (2, 'Leo Marsh', 'Please delete my account', 'closed');
SQL;

$newsletter_tables = ['subscriber' => ['id', 'email', 'topic']];
$helpdesk_tables = ['ticket' => ['id', 'requester', 'message', 'status']];

$scenario = new Scenario(__DIR__, '2 profiles in 1 configuration file', 'Sanitizes 2 databases that have different tables. Both use the same configuration file, and the --profile option chooses the rules.');

$scenario->play(static function (Scenario $scenario) use ($newsletter_sql, $newsletter_tables, $helpdesk_sql, $helpdesk_tables): void {
  $scenario->fill('newsletter', $newsletter_sql, $newsletter_tables);
  $scenario->fill('helpdesk', $helpdesk_sql, $helpdesk_tables);
  $scenario->showRules();
  $scenario->sanitize('newsletter', $newsletter_tables, ['--profile=newsletter']);
  $scenario->sanitize('helpdesk', $helpdesk_tables, ['--profile=helpdesk']);
});
