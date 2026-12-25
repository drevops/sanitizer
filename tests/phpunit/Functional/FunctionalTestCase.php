<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Tests\Functional;

use AlexSkrypnyk\File\File;
use DrevOps\Sanitizer\Tests\Integration\DatabaseTestCase;

/**
 * Base class for tests that run the built PHAR on a real site.
 *
 * The site is a copy of a directory in the fixtures. The tests of a class share
 * the copy.
 */
abstract class FunctionalTestCase extends DatabaseTestCase {

  /**
   * The PHAR, relative to the root of the project.
   */
  protected const string PHAR = 'dist/sanitizer.phar';

  /**
   * The directory of the site. Empty until the site is created.
   */
  protected static string $siteDir = '';

  protected function setUp(): void {
    parent::setUp();

    $this->assertFileExists(self::$root . '/' . self::PHAR, 'The PHAR is not built. Run "composer build".');
  }

  public static function tearDownAfterClass(): void {
    if (self::$siteDir !== '') {
      File::remove(self::$siteDir);
      self::$siteDir = '';
    }

    parent::tearDownAfterClass();
  }

  /**
   * Copy a site from the fixtures and install its Composer packages.
   *
   * @param string $fixture
   *   The name of the site's directory in the fixtures.
   */
  protected function createSite(string $fixture): void {
    // The workspace is removed after each test, so the site is next to it.
    self::$siteDir = self::locationsMkdir(self::$workspace . '-' . $fixture);
    self::locationsCopy(self::$fixtures . '/' . $fixture, self::$siteDir);

    $this->processCwd = self::$siteDir;
    $this->processRun('composer', ['install', '--no-interaction', '--no-progress'], [], [], 300, 300);
    $this->assertProcessSuccessful();
  }

}
