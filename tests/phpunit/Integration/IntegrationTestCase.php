<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Tests\Integration;

use AlexSkrypnyk\File\Testing\DirectoryAssertionsTrait;
use AlexSkrypnyk\File\Testing\FileAssertionsTrait;
use AlexSkrypnyk\PhpunitHelpers\Traits\ProcessTrait;
use AlexSkrypnyk\PhpunitHelpers\UnitTestCase;

/**
 * Base class for tests that run the application as a separate process.
 */
abstract class IntegrationTestCase extends UnitTestCase {

  use DirectoryAssertionsTrait;
  use FileAssertionsTrait;
  use ProcessTrait;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->processCwd = static::$root;
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    $this->processTearDown();

    parent::tearDown();
  }

  /**
   * {@inheritdoc}
   */
  public static function locationsFixturesDir(): string {
    return 'tests/phpunit/Fixtures';
  }

  /**
   * Run the application entry point.
   */
  protected function runSanitizer(array $arguments): void {
    $this->processRun('./bin/sanitizer', ['--no-interaction', ...$arguments]);
  }

}
