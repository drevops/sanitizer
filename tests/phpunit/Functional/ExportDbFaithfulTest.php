<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Tests\Functional;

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
final class ExportDbFaithfulTest extends DatabaseTestCase {

  public function testCopyWithoutRules(): void {
    $this->createTables();
    $this->databaseAdmin->exec(sprintf("GRANT TRIGGER ON `%s`.* TO '%s'@'%%'", $this->databaseSource, $this->databaseUser));
    $original = $this->getContent($this->databaseSource);

    $file = self::$sut . '/dump.sql';
    $this->runExport('{}', [$file]);
    $this->assertProcessSuccessful();
    $dump = File::read($file);
    $this->assertDump($dump);

    $this->databaseLoad($this->databaseTarget, $dump);
    $copy = $this->getContent($this->databaseTarget);

    $this->assertSame(array_keys($original), array_keys($copy));

    foreach ($original as $name => $content) {
      $this->assertSame($content, $copy[$name], sprintf('The copy of "%s" is the same as the original.', $name));
    }

    $this->assertSame($original, $this->getContent($this->databaseSource), 'The export does not change the original.');
  }

  public function testReadOnlyUser(): void {
    $this->createTables();
    $original = $this->getContent($this->databaseSource);

    $grants = implode("\n", array_merge(...array_map(array_values(...), $this->databaseFetch($this->databaseSource, sprintf("SHOW GRANTS FOR '%s'@'%%'", $this->databaseUser)))));
    $this->assertSame(1, preg_match_all('/^GRANT (?!USAGE )(.+) ON /m', $grants, $matches));
    $this->assertSame(['SELECT, SHOW VIEW'], $matches[1]);

    $this->runExport('{}');
    $this->assertProcessSuccessful();
    $this->databaseLoad($this->databaseTarget, $this->processGet()->getOutput());

    // The server hides the triggers from a user without the TRIGGER privilege.
    $this->assertSame(['triggers' => []] + $original, $this->getContent($this->databaseTarget));
    $this->assertSame($original, $this->getContent($this->databaseSource), 'The export does not change the original.');
  }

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
   * Fill the source database with values and structures that are easy to break.
   */
  protected function createTables(): void {
    $this->databaseExecute($this->databaseSource, <<<'SQL'
      SET SESSION sql_mode = 'NO_AUTO_VALUE_ON_ZERO';
      SET SESSION time_zone = '+05:30';
      CREATE TABLE text_value (id INT PRIMARY KEY AUTO_INCREMENT, short VARCHAR(255), long_text LONGTEXT, latin VARCHAR(255) CHARACTER SET latin1, fixed CHAR(10), choice ENUM('a', 'b''c', ''), choices SET('x', 'y')) CHARACTER SET utf8mb4;
      INSERT INTO text_value VALUES
        (0, 'Party 🎉 👩‍👩‍👧', 'Ünïcödé 漢字 العربية', 'café', 'a', 'a', 'x,y'),
        (1, '', '', '', '', '', ''),
        (2, NULL, NULL, NULL, NULL, NULL, NULL),
        (3, 'NULL', 'it''s "quoted" `name` \\ \' %_ ; -- # /* */', '\\', '0', 'b''c', 'y'),
        (4, ' spaces  ', 'line\nline\r\nline\ttab\0nul\Z', '0x41', '1e3', NULL, NULL),
        (9, 'DELIMITER ;;', '\nDELIMITER ;;\n', '', '', 'a', 'x');
      CREATE TABLE number_value (id INT PRIMARY KEY, tiny TINYINT(1), big BIGINT UNSIGNED, negative BIGINT, exact DECIMAL(65, 30), approximate DOUBLE, small_approximate FLOAT, padded INT(8) ZEROFILL);
      INSERT INTO number_value VALUES
        (1, 1, 18446744073709551615, -9223372036854775808, 12345678901234567890123456789012345.123456789012345678901234567890, 0.1234567890123456789, 1.5, 42),
        (2, 0, 0, 0, 0, -1.7976931348623157e308, -0.1, 0),
        (3, NULL, NULL, NULL, NULL, NULL, NULL, NULL);
      CREATE TABLE binary_value (id INT PRIMARY KEY, fixed BINARY(4), short VARBINARY(255), picture LONGBLOB, flag BIT(1), flags BIT(16), many_flags BIT(64));
      INSERT INTO binary_value VALUES
        (1, 0x00FF, 0x00275C220A0D1A, 0xF09F8E89FF00, b'1', b'111111111', 0xFEDCBA9876543210),
        (2, '', '', '', b'0', 0, 0),
        (3, NULL, NULL, NULL, NULL, NULL, NULL);
      CREATE TABLE date_value (id INT PRIMARY KEY, day DATE, moment DATETIME(6), changed TIMESTAMP(6) NULL, span TIME(3), year_only YEAR);
      INSERT INTO date_value VALUES (1, '2026-02-28', '2026-12-31 23:59:59.123456', '2026-12-31 23:59:59.654321', '-838:59:58.500', 2026), (2, '0000-00-00', '0000-00-00 00:00:00', '1970-01-02 00:00:00', '00:00:00', 0), (3, NULL, NULL, NULL, NULL, NULL);
      CREATE TABLE json_value (id INT PRIMARY KEY, data JSON) CHARACTER SET utf8mb4;
      INSERT INTO json_value VALUES (1, '{"emoji": "🎉", "quote": "it''s \\"fine\\"", "path": "C:\\\\dir", "line": "a\\nb", "list": [1, 1.0, null, true, {}]}'), (2, 'null'), (3, '""'), (4, NULL);
      CREATE TABLE generated_value (id INT PRIMARY KEY, price INT, virtual_total INT AS (price + 1) VIRTUAL, stored_total INT AS (price * 2) STORED, note VARCHAR(20) DEFAULT 'none', UNIQUE KEY (stored_total));
      INSERT INTO generated_value (id, price, note) VALUES (1, 5, 'five'), (2, NULL, NULL);
      CREATE TABLE hidden_value (id INT PRIMARY KEY, secret INT DEFAULT 5 INVISIBLE, note VARCHAR(20));
      INSERT INTO hidden_value (id, secret, note) VALUES (1, 7, 'seven'), (2, NULL, NULL);
      CREATE TABLE place (id INT PRIMARY KEY, position POINT, path GEOMETRY);
      INSERT INTO place VALUES (1, ST_GeomFromText('POINT(1.5 -2)'), ST_GeomFromText('LINESTRING(0 0, 1 1)', 4326)), (2, NULL, NULL);
      SET SESSION foreign_key_checks = 0;
      CREATE TABLE child (id INT PRIMARY KEY, parent_id INT, CONSTRAINT child_parent FOREIGN KEY (parent_id) REFERENCES parent (id) ON DELETE CASCADE);
      CREATE TABLE parent (id INT PRIMARY KEY);
      SET SESSION foreign_key_checks = 1;
      INSERT INTO parent VALUES (1);
      INSERT INTO child VALUES (1, 1), (2, NULL);
      CREATE TABLE large_value (id INT PRIMARY KEY, data LONGTEXT);
      INSERT INTO large_value VALUES (1, REPEAT('a''', 400000)), (2, REPEAT('é', 400000)), (3, 'last');
      CREATE TABLE `order-by ünusual` (`select` INT PRIMARY KEY, `two words` VARCHAR(20) COMMENT 'It''s; a "comment"');
      INSERT INTO `order-by ünusual` VALUES (1, 'one');
      CREATE TABLE empty_table (id INT PRIMARY KEY);
      CREATE TABLE trigger_log (id INT PRIMARY KEY AUTO_INCREMENT, message VARCHAR(255));
      SET SESSION sql_mode = 'STRICT_ALL_TABLES,ANSI_QUOTES';
      SQL);

    // In a query of several statements, MySQL adds the separator to the trigger.
    $this->databaseExecute($this->databaseSource, <<<'SQL'
      CREATE TRIGGER parent_insert AFTER INSERT ON parent FOR EACH ROW BEGIN
        -- A comment; with a semicolon.
        IF NEW.id > 0 THEN
          INSERT INTO "trigger_log" (message) VALUES (CONCAT('Added 🎉 ', NEW.id));
        END IF;
      END
      SQL);
    $this->databaseExecute($this->databaseSource, 'SET SESSION sql_mode = DEFAULT');
    $this->databaseExecute($this->databaseSource, "CREATE TRIGGER parent_delete BEFORE DELETE ON parent FOR EACH ROW INSERT INTO trigger_log (message) VALUES ('Deleted')");

    $this->databaseExecute($this->databaseSource, <<<'SQL'
      INSERT INTO parent VALUES (2);
      CREATE VIEW view_base AS SELECT id, short, 'it''s 🎉' AS label FROM text_value WHERE short <> '';
      CREATE SQL SECURITY INVOKER VIEW a_view_of_view AS SELECT id, label FROM view_base;
      SQL);

    $version = $this->databaseAdmin->getAttribute(\PDO::ATTR_SERVER_VERSION);
    $this->assertIsString($version);
    $is_mariadb = str_contains($version, 'MariaDB');

    if (version_compare($version, $is_mariadb ? '11.7' : '9.0', '>=')) {
      $this->databaseExecute($this->databaseSource, sprintf("CREATE TABLE vector_value (id INT PRIMARY KEY, position VECTOR(3) NOT NULL); INSERT INTO vector_value VALUES (1, %s('[1.5,-2.25,300]'))", $is_mariadb ? 'VEC_FromText' : 'STRING_TO_VECTOR'));
    }

    if ($is_mariadb && version_compare($version, '10.7', '>=')) {
      $this->databaseExecute($this->databaseSource, "CREATE TABLE uuid_value (id INT PRIMARY KEY, code UUID, address INET6); INSERT INTO uuid_value VALUES (1, '123e4567-e89b-12d3-a456-426614174000', '::1'), (2, NULL, NULL)");
    }
  }

  /**
   * Get the structure and the rows of everything in a database.
   *
   * @return array<string, mixed>
   *   The triggers, then each table and view by its name.
   */
  protected function getContent(string $database): array {
    $content = [
      'triggers' => $this->databaseFetch($database, 'SELECT TRIGGER_NAME, EVENT_MANIPULATION, EVENT_OBJECT_TABLE, ACTION_ORDER, ACTION_TIMING, ACTION_STATEMENT, SQL_MODE FROM INFORMATION_SCHEMA.TRIGGERS WHERE TRIGGER_SCHEMA = DATABASE() ORDER BY TRIGGER_NAME'),
    ];

    foreach ($this->databaseFetch($database, 'SELECT TABLE_NAME AS name, TABLE_TYPE AS type FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = DATABASE() ORDER BY TABLE_NAME') as ['name' => $name, 'type' => $type]) {
      // "SELECT *" leaves out the invisible columns.
      $columns = array_column($this->databaseFetch($database, sprintf("SELECT COLUMN_NAME AS name FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '%s' ORDER BY ORDINAL_POSITION", $name)), 'name');
      $structure = array_values($this->databaseFetch($database, sprintf('SHOW CREATE TABLE `%s`', $name))[0])[1];

      $content[$name] = [
        'type' => $type,
        'structure' => str_replace($database, '{database}', $structure),
        'rows' => $this->databaseFetch($database, sprintf('SELECT `%s` FROM `%s` ORDER BY 1', implode('`, `', $columns), $name)),
        // The checksum covers what the text form of a value doesn't show.
        'checksum' => $type === 'VIEW' ? NULL : $this->databaseFetch($database, sprintf('CHECKSUM TABLE `%s`', $name))[0]['Checksum'],
      ];
    }

    return $content;
  }

}
