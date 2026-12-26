<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Tests\Integration;

use DrevOps\Sanitizer\Command\ExportDbCommand;
use DrevOps\Sanitizer\Database\DatabaseExporter;
use DrevOps\Sanitizer\Database\Rule\ReplacementFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests what each rule writes to a real database.
 */
#[CoversClass(ExportDbCommand::class)]
#[CoversClass(DatabaseExporter::class)]
#[CoversClass(ReplacementFactory::class)]
#[Group('database')]
final class ExportDbRulesDatabaseTest extends DatabaseTestCase {

  protected function setUp(): void {
    parent::setUp();

    $this->databaseExecute($this->databaseSource, <<<'SQL'
      CREATE TABLE member (
        id INT UNSIGNED PRIMARY KEY,
        name VARCHAR(60),
        mail VARCHAR(254),
        phone VARCHAR(30),
        code TINYINT UNSIGNED,
        balance DECIMAL(8, 2),
        big BIGINT UNSIGNED,
        born DATE,
        kind ENUM('staff', 'guest'),
        document BLOB,
        token VARBINARY(20),
        profile JSON,
        place POINT,
        initials VARCHAR(2),
        name_length INT AS (CHAR_LENGTH(name)) VIRTUAL
      ) CHARACTER SET utf8mb4;
      INSERT INTO member VALUES
        (1, 'Real Žluťoučký', 'real-one@mail.example', '+61 491 570 006', 200, -120.50, 18446744073709551615, '1980-01-31', 'staff', '{"phone":"real-phone","tags":["real"]}', x'00ff7265616c', '{"contact": {"email": "real@mail.example", "phone": "real"}, "n": 5}', POINT(1, 2), 'RZ', DEFAULT),
        (2, '', '', '', 0, 0, 0, '1990-06-01', 'guest', '', '', '{}', POINT(3, 4), '', DEFAULT),
        (3, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, DEFAULT);
      SQL);
  }

  #[DataProvider('dataProviderRule')]
  public function testRule(string $column, string $rule, string $expression, array $expected): void {
    $this->exportAndLoad(sprintf('tables: {member: {columns: {%s: %s}}}', $column, $rule));

    $this->assertSame($expected, array_column($this->databaseFetch($this->databaseTarget, sprintf('SELECT %s AS result FROM member ORDER BY id', $expression)), 'result'));

    // Nothing else changes.
    $others = implode(', ', array_diff(['id', 'name', 'mail', 'phone', 'code', 'balance', 'big', 'born', 'kind', 'HEX(document)', 'HEX(token)', 'profile', 'ST_AsText(place)', 'initials'], [$column, 'HEX(' . $column . ')', 'ST_AsText(' . $column . ')']));
    $query = 'SELECT ' . $others . ' FROM member ORDER BY id';
    $this->assertSame($this->databaseFetch($this->databaseSource, $query), $this->databaseFetch($this->databaseTarget, $query));
  }

  public static function dataProviderRule(): \Iterator {
    yield 'keep' => ['initials', 'keep', 'initials', ['RZ', '', NULL]];
    yield 'null' => ['name', 'setNull', 'name', [NULL, NULL, NULL]];
    yield 'null in a spatial column' => ['place', 'setNull', 'place', [NULL, NULL, NULL]];
    yield 'fixed text' => ['name', '{replace: setValue, value: "It\'s \\\\ 🎉"}', 'name', ["It's \\ 🎉", "It's \\ 🎉", NULL]];
    yield 'fixed number' => ['balance', '{replace: setValue, value: 1.5}', 'CONCAT(balance)', ['1.50', '1.50', NULL]];
    yield 'fixed member of a list' => ['kind', '{replace: setValue, value: guest}', 'kind', ['guest', 'guest', NULL]];
    yield 'fixed bytes' => ['token', '{replace: setValue, value: new}', 'HEX(token)', ['6E6577', '6E6577', NULL]];
    yield 'template' => ['mail', '{replace: template, text: "{{{id}}}+{initials}@example.com"}', 'mail', ['{1}+RZ@example.com', '{2}+@example.com', NULL]];
    yield 'random text' => ['name', 'randomizeText', "name REGEXP '^[0-9a-z]{14}$'", [1, 0, NULL]];
    yield 'random text in a short column' => ['initials', 'randomizeText', "initials REGEXP '^[0-9a-z]{2}$'", [1, 0, NULL]];
    yield 'random text in a binary column' => ['token', 'randomizeText', "CONVERT(token USING utf8mb4) REGEXP '^[0-9a-z]{6}$'", [1, 0, NULL]];
    yield 'random email' => ['mail', 'randomizeEmail', "mail REGEXP '^[0-9a-z]{8}@example.(com|net|org)$'", [1, 0, NULL]];
    yield 'random number in a text' => ['phone', 'randomizeNumber', "phone REGEXP '^[+][0-9]{2} [0-9]{3} [0-9]{3} [0-9]{3}$'", [1, 0, NULL]];
    yield 'random number in range' => ['code', 'randomizeNumber', 'code BETWEEN 0 AND 255', [1, 1, NULL]];
    yield 'random decimal' => ['balance', 'randomizeNumber', 'balance BETWEEN -999.99 AND 9.99', [1, 1, NULL]];
    yield 'random large number' => ['big', 'randomizeNumber', 'big >= 0', [1, 1, NULL]];
    yield 'faker' => ['born', "{replace: faker, formatter: date, arguments: ['Y-m-d', '2005-12-31']}", "born BETWEEN '1970-01-01' AND '2005-12-31'", [1, 1, NULL]];
    yield 'json in a binary column' => ['document', '{replace: jsonData, values: {phone: {replace: setValue, value: new}, tags: setNull}}', 'CONVERT(document USING utf8mb4)', ['{"phone":"new","tags":[null]}', '', NULL]];
    yield 'json column' => ['profile', '{replace: jsonData, values: {contact: setNull, contact.phone: {replace: setValue, value: new}}}', "CONCAT(JSON_EXTRACT(profile, '$.contact.phone'), JSON_EXTRACT(profile, '$.contact.email'), JSON_EXTRACT(profile, '$.n'))", ['"new"null5', NULL, NULL]];
    yield 'only some rows' => ['name', '[{replace: keep, when: {kind: staff, code: 200.0}}, {replace: setValue, value: new, when: {born: ["1990-06-01", "2000-01-01"]}}, setNull]', 'name', ['Real Žluťoučký', 'new', NULL]];
  }

  public function testBinaryValuesDoNotLeak(): void {
    $dump = $this->exportAndLoad('tables: {member: {columns: {token: randomizeText, document: randomizeText, name: setNull, mail: randomizeEmail, profile: {replace: jsonData, values: {contact: randomizeText}}}}}');

    foreach (['real', 'Real'] as $value) {
      $this->assertStringNotContainsString($value, $dump);
      $this->assertStringNotContainsStringIgnoringCase(bin2hex($value), $dump);
    }
  }

  public function testCondition(): void {
    $this->exportAndLoad("tables: {member: {where: \"kind = 'guest' OR id = (SELECT MAX(id) FROM member) -- comment\"}}");

    $this->assertSame([2, 3], array_column($this->databaseFetch($this->databaseTarget, 'SELECT id FROM member ORDER BY id'), 'id'));
  }

  #[DataProvider('dataProviderRefusedRule')]
  public function testRefusedRule(string $column, string $rule, string $expected_error): void {
    $this->runExport(sprintf('tables: {member: {columns: {%s: %s}}}', $column, $rule));

    $this->assertSame(2, $this->processGet()->getExitCode());
    $this->assertSame('', $this->processGet()->getOutput());
    $this->assertProcessErrorOutputContains($expected_error);
  }

  public static function dataProviderRefusedRule(): \Iterator {
    yield 'generated column' => ['name_length', 'randomizeNumber', 'uses the generated column "name_length"'];
    yield 'required column' => ['id', 'setNull', 'the column cannot be NULL'];
    yield 'long text' => ['initials', '{replace: setValue, value: ABC}', 'is too long for the column'];
    yield 'number out of range' => ['code', '{replace: setValue, value: 256}', 'is out of the range of the column'];
    yield 'missing member of a list' => ['kind', '{replace: setValue, value: other}', 'is not in the list of the column'];
    yield 'spatial column' => ['place', 'randomizeText', 'can have only "setNull" or "keep"'];
    yield 'binary column in a condition' => ['name', '[{replace: setNull, when: {document: a}}, keep]', 'has the binary column "document" in "when"'];
  }

  /**
   * Export the source database and load the dump into the target one.
   */
  protected function exportAndLoad(string $rules): string {
    $this->runExport($rules);
    $this->assertProcessSuccessful();
    $dump = $this->processGet()->getOutput();
    $this->assertDump($dump);
    $this->databaseLoad($this->databaseTarget, $dump);

    return $dump;
  }

}
