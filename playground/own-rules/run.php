<?php

/**
 * @file
 * Sanitizes tables that aren't Drupal's with a project's own rules.
 */

declare(strict_types=1);

use DrevOps\Sanitizer\Playground\Scenario;

require_once __DIR__ . '/../../vendor/autoload.php';

$sql = <<<'SQL'
CREATE TABLE customer (id INT UNSIGNED NOT NULL PRIMARY KEY, name VARCHAR(100) NOT NULL, email VARCHAR(254) NOT NULL, phone VARCHAR(30), notes TEXT, city VARCHAR(100));
INSERT INTO customer VALUES
  (1, 'Ava Lindström', 'ava@mail.example', '+61 491 570 006', 'Call after 5 pm', 'Melbourne'),
  (2, 'Noah Park', 'noah@mail.example', '+61 491 570 156', NULL, 'Hobart');

CREATE TABLE payment (id INT UNSIGNED NOT NULL PRIMARY KEY, customer_id INT UNSIGNED NOT NULL, card_holder VARCHAR(100) NOT NULL, amount DECIMAL(8, 2) NOT NULL, status VARCHAR(20) NOT NULL);
INSERT INTO payment VALUES
  (1, 1, 'A LINDSTROM', 49.90, 'paid'),
  (2, 2, 'N PARK', 120.00, 'failed'),
  (3, 2, 'N PARK', 120.00, 'paid');
SQL;

$tables = [
  'customer' => ['id', 'name', 'email', 'phone', 'notes', 'city'],
  'payment' => ['id', 'card_holder', 'amount', 'status'],
];

$scenario = new Scenario(__DIR__, "A project's own rules", 'Sanitizes the customers and payments of a web shop. There is no preset, so the project writes a rule for each column that has personal data.');

$scenario->play(static function (Scenario $scenario) use ($sql, $tables): void {
  $scenario->fill('shop', $sql, $tables);
  $scenario->showRules();
  $scenario->sanitize('shop', $tables);
});
