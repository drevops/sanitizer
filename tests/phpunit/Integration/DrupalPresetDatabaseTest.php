<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Tests\Integration;

use DrevOps\Sanitizer\Command\ExportDbCommand;
use DrevOps\Sanitizer\Database\DatabaseExporter;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Integration test for the Drupal preset with a real database.
 */
#[CoversClass(ExportDbCommand::class)]
#[CoversClass(DatabaseExporter::class)]
#[Group('database')]
final class DrupalPresetDatabaseTest extends DatabaseTestCase {

  protected const string USER_MAIL = 'user+7@localhost.localdomain';

  protected const array TABLES_WITHOUT_DATA = ['sessions', 'cache_default', 'cache_page', 'flood', 'watchdog', 'queue', 'batch', 'config_snapshot', 'key_value_expire'];

  /**
   * {@inheritdoc}
   */
  protected string $preset = 'drupal';

  protected function setUp(): void {
    parent::setUp();

    // The columns and types are the ones that Drupal 11 creates.
    $this->databaseExecute($this->databaseSource, <<<'SQL'
      CREATE TABLE users_field_data (
        uid INT UNSIGNED NOT NULL,
        langcode VARCHAR(12) CHARACTER SET ascii NOT NULL,
        name VARCHAR(60) NOT NULL,
        pass VARCHAR(255) DEFAULT NULL,
        mail VARCHAR(254) DEFAULT NULL,
        init VARCHAR(254) DEFAULT NULL,
        status TINYINT NOT NULL,
        PRIMARY KEY (uid, langcode)
      );
      INSERT INTO users_field_data VALUES
        (0, 'en', '', NULL, NULL, '', 0),
        (1, 'en', 'admin', '$2y$10$secretadmin', 'secret-admin@example.com', 'secret-first@example.com', 1),
        (7, 'en', 'editor', '$2y$10$secreteditor', 'secret-editor@example.com', '', 1),
        (7, 'fr', 'editor', '$2y$10$secreteditor', 'secret-editor@example.com', NULL, 1),
        (8, 'en', 'imported', NULL, NULL, NULL, 1);
      CREATE TABLE comment_field_data (
        cid INT UNSIGNED PRIMARY KEY,
        subject VARCHAR(64),
        uid INT UNSIGNED NOT NULL,
        name VARCHAR(60) DEFAULT NULL,
        mail VARCHAR(254) DEFAULT NULL,
        homepage VARCHAR(255) DEFAULT NULL
      );
      INSERT INTO comment_field_data VALUES
        (1, 'First', 0, 'Secret Visitor', 'secret-visitor@example.com', 'https://secret-visitor.example.com'),
        (2, 'Second', 7, 'Secret Editor', 'secret-editor@example.com', 'https://secret-editor.example.com'),
        (3, 'Third', 7, NULL, NULL, NULL);
      CREATE TABLE sessions (sid VARCHAR(128) PRIMARY KEY, session LONGBLOB);
      INSERT INTO sessions VALUES ('secret-sid', 'secret-session');
      CREATE TABLE cache_default (cid VARCHAR(255) PRIMARY KEY, data LONGBLOB);
      INSERT INTO cache_default VALUES ('secret-cid', 'secret-cache');
      CREATE TABLE cache_page LIKE cache_default;
      INSERT INTO cache_page SELECT * FROM cache_default;
      CREATE TABLE flood (fid INT PRIMARY KEY, identifier VARCHAR(128));
      INSERT INTO flood VALUES (1, 'secret-address');
      CREATE TABLE watchdog (wid INT PRIMARY KEY, message LONGTEXT);
      INSERT INTO watchdog VALUES (1, 'secret-message');
      CREATE TABLE queue (item_id INT PRIMARY KEY, data LONGBLOB);
      INSERT INTO queue VALUES (1, 'secret-item');
      CREATE TABLE batch (bid INT PRIMARY KEY, batch LONGBLOB);
      INSERT INTO batch VALUES (1, 'secret-batch');
      CREATE TABLE config_snapshot (collection VARCHAR(255), name VARCHAR(255), data LONGBLOB, PRIMARY KEY (collection, name));
      INSERT INTO config_snapshot VALUES ('', 'system.site', 'secret-configuration');
      CREATE TABLE key_value (collection VARCHAR(128) CHARACTER SET ascii NOT NULL, name VARCHAR(128) CHARACTER SET ascii NOT NULL, value LONGBLOB NOT NULL, PRIMARY KEY (collection, name));
      INSERT INTO key_value VALUES
        ('other', 'system.cron_key', 's:5:"other";'),
        ('state', 'system.cron_key', 's:10:"secret-key";'),
        ('state', 'system.cron_last', 'i:1790000000;'),
        ('state', 'system.private_key', 's:10:"secret-key";'),
        ('system.schema', 'node', 'i:10100;');
      CREATE TABLE key_value_expire (collection VARCHAR(128) CHARACTER SET ascii NOT NULL, name VARCHAR(128) CHARACTER SET ascii NOT NULL, value LONGBLOB NOT NULL, expire INT NOT NULL, PRIMARY KEY (collection, name));
      INSERT INTO key_value_expire VALUES ('form', 'form-1', 'secret-form', 2147483647);
      CREATE TABLE node_field_data (nid INT PRIMARY KEY, title VARCHAR(255));
      INSERT INTO node_field_data VALUES (1, 'Page title');
      SQL);
  }

  public function testPreset(): void {
    $dump = $this->exportAndLoad('{}');

    $this->assertStringNotContainsStringIgnoringCase('secret', $dump);
    $this->assertReport(['batch', 'cache_default', 'cache_page', 'config_snapshot', 'flood', 'key_value_expire', 'queue', 'sessions', 'watchdog'], ['comment_field_data: homepage, mail, name', 'key_value: value', 'users_field_data: init, mail, pass']);
    $this->assertSame([
      ['uid' => 0, 'langcode' => 'en', 'name' => '', 'mail' => NULL, 'init' => ''],
      ['uid' => 1, 'langcode' => 'en', 'name' => 'admin', 'mail' => 'user+1@localhost.localdomain', 'init' => 'user+1@localhost.localdomain'],
      ['uid' => 7, 'langcode' => 'en', 'name' => 'editor', 'mail' => self::USER_MAIL, 'init' => self::USER_MAIL],
      ['uid' => 7, 'langcode' => 'fr', 'name' => 'editor', 'mail' => self::USER_MAIL, 'init' => NULL],
      ['uid' => 8, 'langcode' => 'en', 'name' => 'imported', 'mail' => NULL, 'init' => NULL],
    ], $this->databaseFetch($this->databaseTarget, 'SELECT uid, langcode, name, mail, init FROM users_field_data ORDER BY uid, langcode'));

    $passwords = array_column($this->databaseFetch($this->databaseTarget, 'SELECT pass FROM users_field_data ORDER BY uid, langcode'), 'pass');
    $this->assertSame([NULL, NULL], [$passwords[0], $passwords[4]]);
    $this->assertCount(3, array_unique(array_slice($passwords, 1, 3)));

    foreach (array_slice($passwords, 1, 3) as $password) {
      $this->assertMatchesRegularExpression('/^[0-9a-z]{18,}$/', $password);
    }

    $this->assertSame([
      ['cid' => 1, 'subject' => 'First', 'uid' => 0, 'name' => 'Anonymous', 'mail' => '', 'homepage' => 'http://example.com'],
      ['cid' => 2, 'subject' => 'Second', 'uid' => 7, 'name' => 'User7', 'mail' => self::USER_MAIL, 'homepage' => 'http://example.com'],
      ['cid' => 3, 'subject' => 'Third', 'uid' => 7, 'name' => NULL, 'mail' => NULL, 'homepage' => NULL],
    ], $this->databaseFetch($this->databaseTarget, 'SELECT * FROM comment_field_data ORDER BY cid'));

    foreach (self::TABLES_WITHOUT_DATA as $table) {
      $this->assertSame([], $this->databaseFetch($this->databaseTarget, 'SELECT * FROM ' . $table), $table);
    }

    $values = array_column($this->databaseFetch($this->databaseTarget, 'SELECT CONCAT(collection, ":", name) AS name, value FROM key_value'), 'value', 'name');
    $this->assertMatchesRegularExpression('/^s:64:"[a-zA-Z0-9]{64}";$/D', $values['state:system.cron_key']);
    $this->assertSame('s:0:"";', $values['state:system.private_key']);
    unset($values['state:system.cron_key'], $values['state:system.private_key']);
    ksort($values);
    $this->assertSame(['other:system.cron_key' => 's:5:"other";', 'state:system.cron_last' => 'i:1790000000;', 'system.schema:node' => 'i:10100;'], $values);

    $this->assertSame([['nid' => 1, 'title' => 'Page title']], $this->databaseFetch($this->databaseTarget, 'SELECT * FROM node_field_data'));
  }

  #[DataProvider('dataProviderOverride')]
  public function testOverride(string $rules, string $expected_mail, string $expected_init, string $expected_name): void {
    $this->exportAndLoad($rules);

    $user = $this->databaseFetch($this->databaseTarget, "SELECT mail, init, name, pass FROM users_field_data WHERE uid = 7 AND langcode = 'en'")[0];
    $this->assertStringNotContainsString('secret', (string) $user['pass']);
    unset($user['pass']);
    $this->assertSame(['mail' => $expected_mail, 'init' => $expected_init, 'name' => $expected_name], $user);
    $this->assertSame([['name' => 'User7', 'mail' => self::USER_MAIL]], $this->databaseFetch($this->databaseTarget, 'SELECT name, mail FROM comment_field_data WHERE cid = 2'));
    $this->assertSame([], $this->databaseFetch($this->databaseTarget, 'SELECT * FROM sessions'));
  }

  public static function dataProviderOverride(): \Iterator {
    $users = static fn(string $columns): string => sprintf('tables: {users_field_data: {columns: {%s}}}', $columns);
    $set_value = '{replace: setValue, value: new@example.com}';

    yield 'column of the preset' => [$users('mail: ' . $set_value), 'new@example.com', self::USER_MAIL, 'editor'];
    yield 'own list of rules' => [$users('mail: [{replace: keep, when: {uid: 1}}, ' . $set_value . ']'), 'new@example.com', self::USER_MAIL, 'editor'];
    yield 'pattern' => ['tables: {users_field_*: {columns: {mail: ' . $set_value . '}}}', 'new@example.com', self::USER_MAIL, 'editor'];
    yield 'rule that is switched off' => [$users('mail: keep'), 'secret-editor@example.com', self::USER_MAIL, 'editor'];
    yield 'new column' => [$users('name: {replace: setValue, value: person}'), self::USER_MAIL, self::USER_MAIL, 'person'];
    yield 'mode of the table' => ['tables: {users_field_data: keep}', self::USER_MAIL, self::USER_MAIL, 'editor'];
  }

  public function testOverrideAppliesToUserZero(): void {
    $this->exportAndLoad('tables: {users_field_data: {columns: {init: {replace: setValue, value: new@example.com}}}}');

    $this->assertSame([['init' => 'new@example.com']], $this->databaseFetch($this->databaseTarget, 'SELECT init FROM users_field_data WHERE uid = 0'));
  }

  public function testTableWithData(): void {
    $this->exportAndLoad('tables: {watchdog: keep}');

    $this->assertCount(1, $this->databaseFetch($this->databaseTarget, 'SELECT * FROM watchdog'));
    $this->assertSame([], $this->databaseFetch($this->databaseTarget, 'SELECT * FROM flood'));
  }

  public function testWithoutCommentModule(): void {
    $this->databaseExecute($this->databaseSource, 'DROP TABLE comment_field_data');

    $dump = $this->exportAndLoad('{}');

    $this->assertStringNotContainsStringIgnoringCase('secret', $dump);
    $this->assertStringNotContainsString('comment_field_data', $dump);
  }

  public function testOtherTableNames(): void {
    $this->databaseExecute($this->databaseSource, 'RENAME TABLE users_field_data TO site_users_field_data');

    $this->runExport('{}');

    $this->assertSame(2, $this->processGet()->getExitCode());
    $this->assertSame('', $this->processGet()->getOutput());
    $this->assertSame('The database has no "users_field_data" table, so the preset "drupal" does not match it. Remove the preset from the profile, and write the rules for the tables of this database.', trim($this->processGet()->getErrorOutput()));
  }

  /**
   * Export the source database and load the dump into the target one.
   */
  protected function exportAndLoad(string $rules): string {
    $this->runExport($rules);
    $this->assertProcessSuccessful();

    $dump = $this->processGet()->getOutput();
    $this->assertDump($dump);
    $this->databaseExecute($this->databaseTarget, $dump);

    return $dump;
  }

}
