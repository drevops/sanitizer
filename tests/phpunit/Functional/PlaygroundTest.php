<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Tests\Functional;

use AlexSkrypnyk\File\File;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Functional test for the scenarios of the playground.
 *
 * The scenarios start a database server in Docker, so the tests are skipped
 * unless the SANITIZER_TEST_PLAYGROUND variable is set.
 */
#[CoversNothing]
#[Group('playground')]
final class PlaygroundTest extends FunctionalTestCase {

  /**
   * Keeps the server of the tests apart from the one of a developer.
   */
  protected const array VARIABLES = ['COMPOSE_PROJECT_NAME' => 'sanitizer-playground-test'];

  /**
   * The seconds that a run can take. The first one downloads the server.
   */
  protected const int TIMEOUT = 300;

  protected function setUp(): void {
    parent::setUp();

    if (in_array(getenv('SANITIZER_TEST_PLAYGROUND'), [FALSE, ''], TRUE)) {
      $this->markTestSkipped('The SANITIZER_TEST_PLAYGROUND variable is not set.');
    }
  }

  /**
   * Run a scenario twice, because the second run finds what the first one left.
   *
   * @param string $scenario
   *   The directory of the scenario.
   * @param list<string> $expected
   *   The lines that the output must have.
   */
  #[DataProvider('dataProviderScenario')]
  public function testScenario(string $scenario, array $expected): void {
    foreach (['first', 'second'] as $run) {
      $this->runScript($scenario . '/run.php', ['--no-interaction']);

      $this->assertProcessSuccessful();
      $this->assertLines($expected, $run);
    }
  }

  public static function dataProviderScenario(): \Iterator {
    yield 'drupal-preset' => ['drupal-preset', [
      '1 mail olivia.stone@mail.example user+1@localhost.localdomain',
      '1 name admin admin',
      '1 name Mia Visitor Anonymous',
      '1 subject Great article Great article',
      'invented-session-1 hostname 192.0.2.10 (no row)',
    ]];
    yield 'own-rules' => ['own-rules', [
      '1 name Ava Lindström A** L********',
      '1 email ava@mail.example customer+1@localhost.localdomain',
      '1 notes Call after 5 pm NULL',
      '1 city Melbourne Melbourne',
      '2 status failed (no row)',
      '3 card_holder N PARK Test Customer',
    ]];
    yield 'two-profiles' => ['two-profiles', [
      '~^1 email zoe@mail\.example \S+@example\.\w+$~m',
      '1 topic Gardening Gardening',
      '1 requester Isla Novak Requester',
      '1 message My order never arrived M** o**** n**** a******',
    ]];
    yield 'skip-tables' => ['skip-tables', [
      '~^1 email grace@mail\.example \S+@example\.\w+$~m',
      '1 ip 192.0.2.30 (no row)',
      '/account data Hello, grace@mail.example (no row)',
      'main data Home, Account (no row)',
      '1 email grace@old.example (no table)',
    ]];
    yield 'check-rules' => ['check-rules', [
      'The rules are valid.',
      'tables: appointment',
      'The table "patient" uses a converter on an undefined column "mail".',
      'Exit code: 2',
      '~^1 email ruby@mail\.example \S+@example\.\w+$~m',
      '1 ward East East',
    ]];
  }

  public function testPhar(): void {
    if (!is_file(self::$root . '/dist/sanitizer.phar')) {
      $this->markTestSkipped('The PHAR is not built.');
    }

    $this->runScript('drupal-preset/run.php', ['--no-interaction', '--phar']);

    $this->assertProcessSuccessful();
    $this->assertStringContainsString(' dist/sanitizer.phar export db ', $this->processGet()->getOutput());
    $this->assertLines(['1 mail olivia.stone@mail.example user+1@localhost.localdomain']);
  }

  public function testEveryScenarioHasTest(): void {
    $scenarios = array_map(static fn(string $script): string => basename(dirname($script)), array_filter(File::scandir(self::$root . '/playground'), static fn(string $file): bool => basename($file) === 'run.php'));

    $this->assertEqualsCanonicalizing(array_keys(iterator_to_array(self::dataProviderScenario())), array_values($scenarios));
  }

  /**
   * Remove everything, which also ends the server of the other tests.
   */
  public function testClean(): void {
    $this->runScript('drupal-preset/run.php', ['--no-interaction']);
    $this->assertProcessSuccessful();
    $this->assertDirectoryExists(self::$root . '/playground/output');

    // The second run finds nothing to remove.
    foreach (range(1, 2) as $ignored) {
      $this->runScript('clean.php');

      $this->assertProcessSuccessful();
      $this->assertDirectoryDoesNotExist(self::$root . '/playground/output');
    }

    $this->processRun('docker', ['volume', 'ls', '--quiet', '--filter', 'label=com.docker.compose.project=' . self::VARIABLES['COMPOSE_PROJECT_NAME']]);
    $this->assertProcessSuccessful();
    $this->assertSame('', $this->processGet()->getOutput());
  }

  /**
   * Run a script of the playground.
   */
  protected function runScript(string $script, array $arguments = []): void {
    $this->processRun('php', ['playground/' . $script, ...$arguments], [], self::VARIABLES, self::TIMEOUT, self::TIMEOUT);
  }

  /**
   * Assert that the output has lines, whatever the width of the columns is.
   *
   * @param list<string> $expected
   *   The lines with 1 space between the words, or regular expressions that
   *   start with "~".
   * @param string $message
   *   The message of a failed assertion.
   */
  protected function assertLines(array $expected, string $message = ''): void {
    $lines = array_map(static fn(string $line): string => (string) preg_replace('/\s+/', ' ', trim($line)), explode("\n", $this->processGet()->getOutput()));

    foreach ($expected as $line) {
      if (str_starts_with($line, '~')) {
        $this->assertMatchesRegularExpression($line, implode("\n", $lines), $message);
      }
      else {
        $this->assertContains($line, $lines, $message);
      }
    }
  }

}
