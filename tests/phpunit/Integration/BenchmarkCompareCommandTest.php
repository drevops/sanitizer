<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Tests\Integration;

use AlexSkrypnyk\File\File;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Integration test for the "compare" command, with made-up revisions.
 */
#[CoversNothing]
final class BenchmarkCompareCommandTest extends IntegrationTestCase {

  /**
   * The code of an application that uses a known time and memory.
   */
  protected const string APPLICATION = <<<'CODE'
<?php

namespace DrevOps\Sanitizer;

class Application {

  public function setAutoExit(bool $exit): void {
  }

  public function run(object $input, object $output): int {
    $memory = str_repeat('.', %d);
    usleep(%d);
    $output->write('Made-up error');

    return strlen($memory) > 0 ? %d : 1;
  }

}
CODE;

  #[DataProvider('dataProviderCompare')]
  public function testCompare(array $base, array $head, int $expected_code, array $expected, array $not_expected): void {
    $this->createRevision('base', ...$base);
    $this->createRevision('head', ...$head);
    $this->runCompare(['--base=' . self::$sut . '/base', '--output=' . self::$sut . '/table.md']);

    $process = $this->processGet();
    $output = $process->getOutput() . $process->getErrorOutput();
    $this->assertSame($expected_code, $process->getExitCode(), $output);

    foreach ($expected as $text) {
      $this->assertStringContainsString($text, $output);
    }

    foreach ($not_expected as $text) {
      $this->assertStringNotContainsString($text, $output);
    }

    $this->assertFileContainsString(self::$sut . '/table.md', 'Check with Drupal preset: large, 1 GB');
  }

  public static function dataProviderCompare(): \Iterator {
    yield 'faster' => [[100000], [20000], 0, ['No regression.'], ['Regressions', '❌']];
    yield 'slower' => [[20000], [100000], 1, ['Regressions', '% slower'], ['more memory']];
    yield 'more memory' => [[100000, 1000000], [20000, 50000000], 1, ['Regressions', '% more memory'], ['slower']];
    yield 'failure on the base' => [[20000, 1000000, 2], [20000], 0, ['| new |', 'Failed on the base', 'Made-up error', 'No regression.'], ['❌']];
    yield 'failure on the head' => [[20000], [20000, 1000000, 2], 1, ['Failed on the head', 'Made-up error', 'A benchmark failed on the head', '**Failed:**'], ['Failed on the base', 'No regression.']];
  }

  public function testHeadOnly(): void {
    $this->createRevision('head', 20000);
    $this->runCompare([]);

    $this->assertProcessSuccessful();
    $output = $this->processGet()->getOutput();
    $this->assertStringContainsString('| Benchmark | Time | Peak memory |', $output);
    $this->assertStringNotContainsString('regression', $output);
  }

  public function testFailedReference(): void {
    $this->createRevision('head', 20000);
    // Nothing created the source, so "cp" fails and the made-up app doesn't.
    $this->runCompare([], 'FilesBench', ['SANITIZER_BENCHMARK_DIR' => self::$sut . '/files']);

    $this->assertProcessSuccessful();
    $output = $this->processGet()->getOutput();
    $this->assertStringContainsString('Failed on the reference: Copy with cp: 1,000 files', $output);
    $this->assertStringContainsString('| Export files without changes: 1,000 files |', $output);
    $this->assertStringNotContainsString('Without Sanitizer', $output);
  }

  #[DataProvider('dataProviderWrongInput')]
  public function testWrongInput(array $arguments, string $expected): void {
    $this->createRevision('head', 20000);
    $this->runCompare($arguments);

    $this->assertSame(1, $this->processGet()->getExitCode());
    $this->assertStringContainsString($expected, (string) preg_replace('/\s+/', ' ', $this->processGet()->getErrorOutput()));
  }

  public static function dataProviderWrongInput(): \Iterator {
    yield 'rounds' => [['--rounds=0'], 'The number of rounds must be a whole number greater than 0.'];
    yield 'base' => [['--base=missing'], 'The directory in "--base" does not exist'];
    yield 'filter' => [['--filter=missing'], 'none was found'];
  }

  /**
   * Create a revision with a made-up application.
   */
  protected function createRevision(string $name, int $time, int $memory = 1000000, int $exit_code = 0): void {
    $directory = self::$sut . '/' . $name;
    File::dump($directory . '/src/Application.php', sprintf(self::APPLICATION, $memory, $time, $exit_code));
    // The made-up class is loaded first, so the real one is never used.
    File::dump($directory . '/vendor/autoload.php', sprintf("<?php\n\nrequire_once dirname(__DIR__) . '/src/Application.php';\nrequire_once '%s/vendor/autoload.php';\n", self::$root));
  }

  /**
   * Compare the made-up revisions in 1 round.
   */
  protected function runCompare(array $arguments, string $filter = 'benchCheckWithDrupalPreset', array $variables = []): void {
    $this->processRun('php', ['tests/benchmark/benchmark.php', 'compare', '--head=' . self::$sut . '/head', '--rounds=1', '--filter=' . $filter, ...$arguments], [], $variables, 240, 120);
  }

}
