<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Tests\Integration;

use AlexSkrypnyk\File\File;
use DrevOps\Sanitizer\Command\ExportDbCommand;
use DrevOps\Sanitizer\Database\DatabaseExporter;
use DrevOps\Sanitizer\Database\TypeAdapter;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests that a dump changes only what the rules name.
 */
#[CoversClass(ExportDbCommand::class)]
#[CoversClass(DatabaseExporter::class)]
#[CoversClass(TypeAdapter::class)]
#[Group('database')]
final class ExportDbFaithfulTest extends FaithfulTestCase {

  #[DataProvider('dataProviderSameDumpAsGdprDump')]
  public function testSameDumpAsGdprDump(string $rules): void {
    $this->databaseExecute($this->databaseSource, <<<'SQL'
      CREATE TABLE customer (id INT PRIMARY KEY, email VARCHAR(255), name VARCHAR(255), details JSON, picture BLOB) CHARACTER SET utf8mb4;
      INSERT INTO customer VALUES (1, 'one@example.com', 'Name 🎉', '{"phone": "111", "city": "A"}', 0x00FF), (2, NULL, '', NULL, NULL), (3, 'three@example.com', 'Admin', '{"phone": "333"}', '');
      CREATE TABLE customer_order (id INT PRIMARY KEY, customer_id INT, total DECIMAL(10, 2), FOREIGN KEY (customer_id) REFERENCES customer (id));
      INSERT INTO customer_order VALUES (1, 1, 10.50), (2, 3, 0.00);
      CREATE TABLE log (id INT PRIMARY KEY, message TEXT);
      INSERT INTO log VALUES (1, 'First'), (2, 'Second'), (3, 'Third');
      CREATE VIEW customer_name AS SELECT id, name FROM customer;
      SQL);

    $dump_settings = 'dump: {complete_insert: true, default_character_set: utf8mb4, hex_blob: true, single_transaction: true, skip_definer: true, skip_dump_date: true}';
    $rules = $dump_settings . "\n" . $rules;

    $this->runExport($rules);
    $this->assertProcessSuccessful();
    $dump = $this->processGet()->getOutput();
    $this->assertStringEndsWith("-- Dump completed\n", $dump);

    $file = self::$sut . '/gdpr-dump.yml';
    File::dump($file, $rules . "\n" . sprintf("database: {host: '%s', port: '%s', user: '%s', password: '%s', name: '%s'}\n", $this->databaseHost, $this->databasePort, $this->databaseUser, $this->databasePassword, $this->databaseSource));
    $this->processRun('./vendor/bin/gdpr-dump', [$file]);
    $this->assertProcessSuccessful();

    $this->assertSame($this->processGet()->getOutput(), $dump);
  }

  public static function dataProviderSameDumpAsGdprDump(): \Iterator {
    yield 'no rules' => [''];
    yield 'converters' => ['tables: {"customer": {converters: {email: {converter: setValue, parameters: {value: new@example.com}}, name: {converter: chain, parameters: {converters: [{converter: anonymizeText}, {converter: prependText, parameters: {value: "user-"}}]}}, details: {converter: jsonData, parameters: {converters: {phone: {converter: setValue, parameters: {value: "000"}}}}}, picture: {converter: setNull}}}}'];
    yield 'conditions' => ['tables: {customer: {skip_conversion_if: "{{name}} === \'Admin\'", converters: {email: {converter: setNull, condition: "{{id}} > 1"}, name: {converter: setValue, parameters: {value: "New"}}}}}'];
    yield 'fewer rows' => ['tables: {customer: {where: "id = 3"}, log: {limit: 2, order_by: "id desc"}}'];
    yield 'fewer tables' => ["tables: {customer_order: {truncate: true}}\ntables_blacklist: [\"lo*\"]"];
  }

  public function testProfilesStayApart(): void {
    $names = ['site' => $this->databaseSource, 'migration' => $this->databaseCreateReadable()];

    foreach ($names as $profile => $name) {
      $this->databaseExecute($name, sprintf("CREATE TABLE member (id INT PRIMARY KEY, email VARCHAR(255), name VARCHAR(255)); INSERT INTO member VALUES (1, '%s@example.com', 'Name of %s')", $profile, $profile));
    }

    File::dump(self::$sut . '/sanitizer.yml', <<<'YAML'
      sanitizer: {profile: site}
      profiles:
        site:
          db: {gdpr_dump: {tables: {member: {converters: {email: {converter: setValue, parameters: {value: site-rule}}}}}}}
        migration:
          db: {gdpr_dump: {tables: {member: {converters: {name: {converter: setValue, parameters: {value: migration-rule}}}}}}}
      YAML);

    $expected = [
      'site' => ['id' => 1, 'email' => 'site-rule', 'name' => 'Name of site'],
      'migration' => ['id' => 1, 'email' => 'migration@example.com', 'name' => 'migration-rule'],
    ];

    foreach ($expected as $profile => $row) {
      $this->processRun('./bin/sanitizer', ['export', 'db', '--config=' . self::$sut . '/sanitizer.yml', '--profile=' . $profile, '--database=' . $names[$profile]], [], $this->getVariables());
      $this->assertProcessSuccessful();

      $this->databaseExecute($this->databaseTarget, 'DROP TABLE IF EXISTS member');
      $this->databaseLoad($this->databaseTarget, $this->processGet()->getOutput());
      $this->assertSame([$row], $this->databaseFetch($this->databaseTarget, 'SELECT * FROM member'));
    }
  }

  /**
   * {@inheritdoc}
   */
  protected function exportCopy(?string $file = NULL): string {
    $this->runExport('{}', $file === NULL ? [] : [$file]);
    $this->assertProcessSuccessful();
    $dump = $file === NULL ? $this->processGet()->getOutput() : File::read($file);
    $this->assertDump($dump);

    return $dump;
  }

}
