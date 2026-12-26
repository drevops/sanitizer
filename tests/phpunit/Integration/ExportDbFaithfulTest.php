<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Tests\Integration;

use AlexSkrypnyk\File\File;
use DrevOps\Sanitizer\Command\ExportDbCommand;
use DrevOps\Sanitizer\Database\DatabaseExporter;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests that a dump changes only what the rules name.
 */
#[CoversClass(ExportDbCommand::class)]
#[CoversClass(DatabaseExporter::class)]
#[Group('database')]
final class ExportDbFaithfulTest extends FaithfulTestCase {

  public function testProfilesStayApart(): void {
    $names = ['site' => $this->databaseSource, 'migration' => $this->databaseCreateReadable()];

    foreach ($names as $profile => $name) {
      $this->databaseExecute($name, sprintf("CREATE TABLE member (id INT PRIMARY KEY, email VARCHAR(255), name VARCHAR(255)); INSERT INTO member VALUES (1, '%s@example.com', 'Name of %s')", $profile, $profile));
    }

    File::dump(self::$sut . '/sanitizer.yml', <<<'YAML'
      sanitizer: {profile: site}
      profiles:
        site:
          db: {tables: {member: {columns: {email: {replace: setValue, value: site-rule}}}}}
        migration:
          db: {tables: {member: {columns: {name: {replace: setValue, value: migration-rule}}}}}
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
