<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Tests\Integration;

use AlexSkrypnyk\File\File;
use AlexSkrypnyk\PhpunitHelpers\Traits\EnvTrait;
use DrevOps\Sanitizer\Application;
use DrevOps\Sanitizer\Command\ProfileCommand;
use DrevOps\Sanitizer\Config\Profile;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Tester\ApplicationTester;

/**
 * Integration test for the base class of the commands that use a profile.
 */
#[CoversClass(ProfileCommand::class)]
#[Group('command')]
final class ProfileCommandTest extends IntegrationTestCase {

  use EnvTrait;

  /**
   * The current directory before the test.
   */
  protected string $originalCwd;

  protected function setUp(): void {
    parent::setUp();

    self::envUnsetMultiple(['SANITIZER_CONFIG', 'SANITIZER_PROFILE']);
    $this->originalCwd = File::cwd();
    chdir(self::$sut);

    foreach (['sanitizer', 'variable', 'option'] as $name) {
      $profiles = implode("\n", array_map(static fn(string $profile): string => sprintf('  %s: {db: {gdpr_dump: {source: %s}}}', $profile, $name), ['first', 'second', 'third']));
      File::dump(self::$sut . '/' . $name . '.yml', "sanitizer: {profile: first}\nprofiles:\n" . $profiles . "\n  files_only: {files: {map: {}}}\n");
    }

    File::dump(self::$sut . '/invalid.yml', 'profiles: [');
    File::dump(self::$sut . '/unknown-key.yml', 'profile: first');
    File::dump(self::$sut . '/unknown-preset.yml', 'profiles: {first: {preset: "<info>other</info>"}}');
  }

  protected function tearDown(): void {
    chdir($this->originalCwd);
    self::envUnsetMultiple(['SANITIZER_CONFIG', 'SANITIZER_PROFILE']);

    parent::tearDown();
  }

  #[DataProvider('dataProviderPrecedence')]
  public function testPrecedence(array $arguments, array $variables, string $expected): void {
    self::envSetMultiple($variables);
    $tester = $this->runCommand($arguments);

    $this->assertSame('', $tester->getErrorOutput());
    $this->assertSame(Command::SUCCESS, $tester->getStatusCode());
    $this->assertSame($expected, trim($tester->getDisplay()));
  }

  public static function dataProviderPrecedence(): \Iterator {
    yield 'defaults' => [[], [], 'sanitizer first'];
    yield 'config variable' => [[], ['SANITIZER_CONFIG' => 'variable.yml'], 'variable first'];
    yield 'config option' => [['--config' => 'option.yml'], [], 'option first'];
    yield 'config option wins over the variable' => [['--config' => 'option.yml'], ['SANITIZER_CONFIG' => 'variable.yml'], 'option first'];
    yield 'config option wins over a wrong variable' => [['--config' => 'option.yml'], ['SANITIZER_CONFIG' => 'missing.yml'], 'option first'];
    yield 'profile variable' => [[], ['SANITIZER_PROFILE' => 'second'], 'sanitizer second'];
    yield 'profile option' => [['--profile' => 'third'], [], 'sanitizer third'];
    yield 'profile option wins over the variable' => [['--profile' => 'third'], ['SANITIZER_PROFILE' => 'second'], 'sanitizer third'];
    yield 'empty variables' => [[], ['SANITIZER_CONFIG' => '', 'SANITIZER_PROFILE' => ''], 'sanitizer first'];
    yield 'both options' => [['--config' => 'option.yml', '--profile' => 'second'], [], 'option second'];
  }

  #[DataProvider('dataProviderError')]
  public function testError(array $arguments, string $expected_error): void {
    $tester = $this->runCommand($arguments);

    $this->assertSame(2, $tester->getStatusCode());
    $this->assertSame('', $tester->getDisplay());
    $this->assertSame($expected_error, trim($tester->getErrorOutput()));
  }

  public static function dataProviderError(): \Iterator {
    yield 'missing file' => [['--config' => 'missing.yml'], 'The configuration file "missing.yml" does not exist.'];
    yield 'empty path' => [['--config' => ''], 'The path to the configuration file is empty.'];
    yield 'invalid YAML' => [['--config' => 'invalid.yml'], 'The configuration file "invalid.yml" is not valid YAML: see line 1.'];
    yield 'unknown profile' => [['--profile' => 'other'], 'The profile "other" is not in the configuration file. Profiles in the file: first, second, third, files_only.'];
    yield 'unknown preset' => [['--config' => 'unknown-preset.yml'], 'The preset "<info>other</info>" in "profiles.first.preset" is unknown. Known presets: drupal.'];
    yield 'unknown key' => [['--config' => 'unknown-key.yml'], 'Unknown key "profile" at the top level of the configuration file. Known keys: sanitizer, profiles.'];
    yield 'missing section' => [['--profile' => 'files_only'], 'The profile "files_only" has no "db" section, which this command needs.'];
    yield 'quiet' => [['--profile' => 'files_only', '--quiet' => TRUE], 'The profile "files_only" has no "db" section, which this command needs.'];
  }

  /**
   * Run a command that prints the source of the rules and the profile name.
   */
  protected function runCommand(array $arguments): ApplicationTester {
    $command = new class('export db') extends ProfileCommand {

      /**
       * {@inheritdoc}
       */
      protected function executeProfile(Profile $profile, InputInterface $input, OutputInterface $output): int {
        $source = $profile->getGdprDump()['source'] ?? '';
        $output->writeln((is_string($source) ? $source : '') . ' ' . $profile->name);

        return Command::SUCCESS;
      }

    };

    $application = new Application('1.2.3');
    $application->setAutoExit(FALSE);
    $application->addCommand($command);

    $tester = new ApplicationTester($application);
    $tester->run(['command' => 'export db', ...$arguments], ['capture_stderr_separately' => TRUE]);

    return $tester;
  }

}
