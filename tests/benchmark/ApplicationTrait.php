<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Tests\Benchmark;

use DrevOps\Sanitizer\Application;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Process\Process;

/**
 * Runs the application that the PHPBench bootstrap file loads.
 *
 * It can be another revision, so only its command line is used.
 */
trait ApplicationTrait {

  /**
   * Get a configuration file of the measured revision, or the one here.
   */
  protected function getConfig(string $name): string {
    $config = dirname((string) (new \ReflectionClass(Application::class))->getFileName(), 2) . '/tests/benchmark/' . $name;

    return is_file($config) ? $config : __DIR__ . '/' . $name;
  }

  /**
   * Run a command of the application in this process.
   *
   * @param list<string> $arguments
   *   The command and its arguments.
   */
  protected function runApplication(array $arguments): void {
    $application = new Application();
    $application->setAutoExit(FALSE);
    $output = new BufferedOutput();
    $exit_code = $application->run(new ArgvInput(['sanitizer', ...$arguments, '--no-interaction']), $output);

    if ($exit_code !== 0) {
      throw new \RuntimeException(sprintf('The command "%s" failed with the exit code %d: %s', implode(' ', $arguments), $exit_code, $output->fetch()));
    }
  }

  /**
   * Run another program.
   *
   * @param list<string> $command
   *   The program and its arguments.
   * @param array<string, string> $variables
   *   Additional environment variables.
   */
  protected function runProgram(array $command, array $variables = []): void {
    (new Process($command, NULL, $variables, NULL, NULL))->mustRun();
  }

}
