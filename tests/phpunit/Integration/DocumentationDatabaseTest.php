<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Tests\Integration;

use AlexSkrypnyk\File\File;
use AlexSkrypnyk\PhpunitHelpers\Traits\ApplicationTrait;
use AlexSkrypnyk\PhpunitHelpers\Traits\EnvTrait;
use DrevOps\Sanitizer\Command\CheckDbCommand;
use DrevOps\Sanitizer\Command\CheckFilesCommand;
use DrevOps\Sanitizer\Command\ExportDbCommand;
use DrevOps\Sanitizer\Tests\Traits\DocumentationTrait;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\Yaml\Yaml;

/**
 * Tests that every configuration example of the documentation works.
 */
#[CoversNothing]
#[Group('database')]
final class DocumentationDatabaseTest extends DatabaseTestCase {

  use ApplicationTrait;
  use DocumentationTrait;
  use EnvTrait;

  protected function setUp(): void {
    parent::setUp();

    self::envSetMultiple($this->getVariables());
    $this->createTables();
  }

  protected function tearDown(): void {
    self::envReset();
    $this->applicationTearDown();

    parent::tearDown();
  }

  #[DataProvider('dataProviderExample')]
  public function testExample(string $yaml): void {
    $profiles = self::documentationProfiles($yaml);
    $config = self::$sut . '/sanitizer.yml';
    File::dump($config, Yaml::dump(['profiles' => $profiles], 20));
    File::dump(self::$sut . '/dummies/form.pdf', 'form');
    File::mkdir(self::$sut . '/files');

    foreach ($profiles as $name => $profile) {
      $options = ['--config' => $config, '--profile' => $name];
      $this->assertIsArray($profile);
      $this->assertNotSame([], array_intersect_key($profile, ['db' => TRUE, 'files' => TRUE]));

      if (isset($profile['db'])) {
        $this->applicationInitFromCommand(CheckDbCommand::class);
        $this->applicationRun($options);
        // A rule for a table that the test doesn't create is not checked.
        $this->assertStringContainsString("The rules are valid.\nRules that match no table: 0\n", $this->applicationGetTester()->getDisplay());

        $this->applicationInitFromCommand(ExportDbCommand::class);
        $this->applicationRun(['file' => self::$sut . '/dump.sql'] + $options);
        $this->assertApplicationSuccessful();
        $this->assertDump(File::read(self::$sut . '/dump.sql'));
        $this->assertStringNotContainsString("emptied: 1\n", $this->applicationGetTester()->getErrorOutput());
      }

      if (isset($profile['files'])) {
        $this->applicationInitFromCommand(CheckFilesCommand::class);
        $this->applicationRun(['source' => self::$sut . '/files'] + $options);
        $this->assertApplicationSuccessful();
      }
    }
  }

  public static function dataProviderExample(): \Iterator {
    foreach (self::documentationPages() as $page) {
      foreach (self::documentationBlocks(self::documentationRead($page), 'yaml') as $index => $yaml) {
        yield $page . ', example ' . ($index + 1) => [$yaml];
      }
    }

    foreach (self::documentationSpecificationExamples() as $index => $yaml) {
      yield 'specification, example ' . ($index + 1) => [$yaml];
    }
  }

  /**
   * Create every table that an example has a rule for, with 1 row.
   */
  protected function createTables(): void {
    $this->databaseExecute($this->databaseSource, <<<'SQL'
      CREATE TABLE customer (
        id INT PRIMARY KEY, email VARCHAR(255), full_name VARCHAR(255), phone VARCHAR(50), nickname VARCHAR(50), notes TEXT, country VARCHAR(50),
        card_holder VARCHAR(255), username VARCHAR(50), born DATE, settings JSON, profile BLOB
      );
      INSERT INTO customer VALUES (
        1, 'real@example.com', 'Real Name', '+61 491 570 006', 'real', 'note', 'AU',
        'Real Name', 'real', '1990-01-01', '{"contact": {"email": "real@example.com"}}', 'a:1:{s:7:"contact";a:1:{s:5:"phone";s:3:"123";}}'
      );
      CREATE TABLE example (id INT PRIMARY KEY, uid INT, label VARCHAR(255), mail VARCHAR(255), name VARCHAR(255), born DATE, status VARCHAR(50), blocked INT);
      INSERT INTO example VALUES (7, 1, 'real', 'real@example.com', 'Real Name', '1990-01-01', 'member', 0);
      CREATE TABLE payment (id INT PRIMARY KEY, status VARCHAR(50), card_holder VARCHAR(255));
      INSERT INTO payment VALUES (1, 'paid', 'Real Name');
      CREATE TABLE members (id INT PRIMARY KEY, email VARCHAR(255));
      INSERT INTO members VALUES (1, 'real@example.com');
      CREATE TABLE config (collection VARCHAR(255), name VARCHAR(255), data LONGBLOB);
      INSERT INTO config VALUES
        ('', 'update.settings', 'a:1:{s:12:"notification";a:1:{s:6:"emails";a:1:{i:0;s:16:"real@example.com";}}}'),
        ('', 'system.site', 'a:1:{s:4:"mail";s:16:"real@example.com";}');
      CREATE TABLE users_field_data (uid INT PRIMARY KEY, name VARCHAR(60), pass VARCHAR(255), mail VARCHAR(254), init VARCHAR(254));
      INSERT INTO users_field_data VALUES (0, '', NULL, NULL, NULL), (1, 'real', 'hash', 'real@example.com', 'real@example.com');
      CREATE TABLE user__field_phone (entity_id INT PRIMARY KEY, langcode VARCHAR(32), field_phone_value VARCHAR(50));
      INSERT INTO user__field_phone VALUES (1, 'und', '123');
      CREATE TABLE comment_field_data (cid INT PRIMARY KEY, uid INT, name VARCHAR(60), mail VARCHAR(64), homepage VARCHAR(255), hostname VARCHAR(128));
      INSERT INTO comment_field_data VALUES (1, 1, 'real', 'real@example.com', NULL, '192.0.2.1');
      CREATE TABLE comment_entity_statistics (entity_id INT PRIMARY KEY, last_comment_name VARCHAR(60));
      INSERT INTO comment_entity_statistics VALUES (1, 'real');
      CREATE TABLE key_value (collection VARCHAR(128), name VARCHAR(128), value LONGBLOB);
      INSERT INTO key_value VALUES ('state', 'system.private_key', 's:4:"real";'), ('state', 'system.cron_key', 's:4:"real";');
      SQL);

    foreach (['access_log', 'batch', 'cache_page', 'config_snapshot', 'flood', 'key_value_expire', 'legacy_import_1', 'log', 'old_backup_1', 'queue', 'search_api_db_content', 'search_dataset', 'search_index', 'search_total', 'sessions', 'watchdog', 'webform_submission'] as $table) {
      $this->databaseExecute($this->databaseSource, sprintf('CREATE TABLE %s (id INT PRIMARY KEY)', $table));
    }
  }

}
