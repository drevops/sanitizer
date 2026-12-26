<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Tests\Integration;

use AlexSkrypnyk\File\File;
use DrevOps\Sanitizer\Tests\Traits\DatabaseTrait;

/**
 * Base class for tests that run a command with a real database.
 */
abstract class DatabaseTestCase extends IntegrationTestCase {

  use DatabaseTrait;

  /**
   * The preset of the profile. Empty for a profile without one.
   */
  protected string $preset = '';

  protected function setUp(): void {
    parent::setUp();

    $this->databaseSetUp();
  }

  protected function tearDown(): void {
    $this->databaseTearDown();

    parent::tearDown();
  }

  /**
   * Assert that a dump has nothing before its first or after its last line.
   */
  protected function assertDump(string $dump): void {
    $this->assertStringStartsWith("-- Sanitizer database dump\n", $dump);
    $this->assertMatchesRegularExpression('/\n-- Dump completed on: [^\n]+\n$/D', $dump);
  }

  /**
   * Assert that the report of the last run is its only message.
   *
   * @param list<string> $without_data
   *   The lines for the tables without data, without their indentation.
   * @param list<string> $with_rules
   *   The lines for the tables with rules, without their indentation.
   */
  protected function assertReport(array $without_data, array $with_rules): void {
    $indent = static fn(string $line): string => '  ' . $line;
    $lines = ['Tables without data: ' . count($without_data), ...array_map($indent, $without_data), 'Tables with rules: ' . count($with_rules), ...array_map($indent, $with_rules)];

    $this->assertSame(implode("\n", $lines) . "\n", $this->processGet()->getErrorOutput());
  }

  /**
   * Write a configuration file with 1 profile.
   *
   * @param string $rules
   *   The content of the "db" section.
   */
  protected function writeConfig(string $rules): void {
    $rules = $rules === '{}' ? ' {}' : "\n      " . str_replace("\n", "\n      ", $rules);
    $preset = $this->preset === '' ? '' : '    preset: ' . $this->preset . "\n";
    File::dump(self::$sut . '/sanitizer.yml', "sanitizer: {profile: site}\nprofiles:\n  site:\n" . $preset . "    db:" . $rules . "\n");
  }

  /**
   * Get the variables that connect as the user that can only read.
   */
  protected function getVariables(): array {
    return [
      'SANITIZER_DB_HOST' => $this->databaseHost,
      'SANITIZER_DB_PORT' => $this->databasePort,
      'SANITIZER_DB_USER' => $this->databaseUser,
      'SANITIZER_DB_PASSWORD' => $this->databasePassword,
      'SANITIZER_DB_DATABASE' => $this->databaseSource,
    ];
  }

  /**
   * Export the source database as the user that can only read.
   */
  protected function runExport(string $rules, array $arguments = [], array $variables = []): void {
    $this->writeConfig($rules);
    $this->processRun('./bin/sanitizer', ['--no-interaction', 'export', 'db', '--config=' . self::$sut . '/sanitizer.yml', ...$arguments], [], $variables + $this->getVariables());
  }

}
