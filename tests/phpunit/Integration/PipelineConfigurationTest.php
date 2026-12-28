<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Tests\Integration;

use AlexSkrypnyk\File\File;
use PHPUnit\Framework\Attributes\CoversNothing;
use Symfony\Component\Yaml\Yaml;

/**
 * Tests the configuration of the build, the release and the CI jobs.
 */
#[CoversNothing]
final class PipelineConfigurationTest extends IntegrationTestCase {

  public function testBuildToolIsLocked(): void {
    $project = $this->readJson('composer.json');
    $box = $this->readJson('vendor-bin/box/composer.json');

    $this->assertSame('@composer bin box install', $project['scripts']['build'][0]);
    $this->assertSame($project['config']['policy'], $box['config']['policy']);
    $this->assertContains('humbug/box', array_column($this->readJson('vendor-bin/box/composer.lock')['packages'], 'name'));
    $this->assertContains('/vendor-bin/*/vendor', explode("\n", File::read(self::$root . '/.gitignore')));
  }

  public function testReleaseImageIsPinned(): void {
    $workflow = File::read(self::$root . '/.github/workflows/release-php.yml');
    $job = $this->readWorkflow('release-php')['build'];

    $this->assertMatchesRegularExpression('/^composer:\d+\.\d+\.\d+@sha256:[0-9a-f]{64}$/D', $job['env']['BUILD_IMAGE']);
    $this->assertStringNotContainsString('setup-php', $workflow);
    // The runner has a PHP and a Composer of its own.
    $this->assertDoesNotMatchRegularExpression('/^ *(?:composer|php|\.\/dist\/sanitizer\.phar) /m', implode("\n", array_column($job['steps'], 'run')));
  }

  public function testUpdatesOfBuildTools(): void {
    $renovate = $this->readJson('renovate.json');
    $rule = end($renovate['packageRules']);

    $this->assertSame(['vendor-bin/box/**', '.github/workflows/release-php.yml'], $rule['matchFileNames']);
    $this->assertSame('build-tools', $rule['groupSlug']);

    foreach (['release-php', 'test-php'] as $index => $name) {
      $this->assertMatchesRegularExpression('~' . $renovate['customManagers'][$index]['matchStrings'][0] . '~', File::read(self::$root . '/.github/workflows/' . $name . '.yml'));
    }
  }

  public function testUpdatesWaitForReview(): void {
    $values = [];
    $renovate = $this->readJson('renovate.json');

    array_walk_recursive($renovate, static function (mixed $value, int|string $key) use (&$values): void {
      if (str_contains(strtolower((string) $key), 'automerge')) {
        $values[] = [$key, $value];
      }
    });

    $this->assertSame([['automerge', FALSE]], $values);
    $this->assertFalse($renovate['automerge']);
    $this->assertSame(['config:recommended'], $renovate['extends']);
  }

  public function testJobsWithProjectCodeHaveNoSecrets(): void {
    $jobs = $this->readWorkflow('test-php');
    $count = 0;

    foreach ($jobs as $name => $job) {
      if (str_contains(implode("\n", array_column($job['steps'], 'run')), 'composer ')) {
        $this->assertSame(['contents' => 'read'], $job['permissions'], $name);
        $this->assertStringNotContainsString('secrets.', Yaml::dump($job, 10), $name);
        $count++;
      }
    }

    $this->assertSame(count($jobs) - 2, $count);
    $this->assertSame(['pull-requests' => 'write'], $jobs['comment-coverage']['permissions']);
    $this->assertStringNotContainsString('secrets.', Yaml::dump($jobs['comment-coverage'], 10));
    $this->assertSame(['contents' => 'read'], $jobs['upload-coverage']['permissions']);
  }

  public function testCoverageOfEveryTestJobIsUploaded(): void {
    $jobs = $this->readWorkflow('test-php');
    $names = array_column($jobs['test-php']['strategy']['matrix']['include'], 'name');

    $this->assertSame($names, $jobs['upload-coverage']['strategy']['matrix']['name']);
    $this->assertContains(substr($jobs['comment-coverage']['steps'][0]['with']['name'], strlen('code-coverage-report-')), $names);

    foreach ($jobs['upload-coverage']['steps'] as $step) {
      if (str_starts_with($step['uses'], 'codecov/')) {
        $this->assertSame('${{ env.CODECOV_CLI_VERSION }}', $step['with']['version']);
      }
    }
  }

  public function testCoverageOfForkIsUploadedWithoutToken(): void {
    $job = $this->readWorkflow('test-php')['upload-coverage'];
    $steps = array_column($job['steps'], NULL, 'name');
    $results = $steps['Upload test results to Codecov'];
    $coverage = $steps['Upload coverage report to Codecov'];
    $repository = $this->readJson('composer.json')['name'];

    $this->assertSame('${{ !cancelled() }}', $job['if']);
    $this->assertSame([], array_column($job['steps'], 'run'));
    $this->assertSame("env.CODECOV_TOKEN != ''", $results['if']);
    $this->assertSame("hashFiles('.logs/cobertura.xml') != '' && (env.CODECOV_TOKEN != '' || (github.repository == '" . $repository . "' && github.event.pull_request.head.repo.fork))", $coverage['if']);
    $this->assertTrue($coverage['with']['fail_ci_if_error']);
    $this->assertSame('noop', $coverage['with']['plugins']);
  }

  public function testTagKeepsReleaseNotes(): void {
    $workflow = Yaml::parseFile(self::$root . '/.github/workflows/draft-release-notes.yml');
    $this->assertIsArray($workflow);

    $this->assertSame(['push' => ['branches' => ['main']]], $workflow['on']);
  }

  public function testTitlesInReleaseNotesAreEscaped(): void {
    $configuration = Yaml::parseFile(self::$root . '/.github/release-drafter.yml');
    $this->assertIsArray($configuration);
    $escapes = $configuration['change-title-escapes'];
    $this->assertIsString($escapes);

    foreach (['\\', '<', '*', '_', '&', '[', '@', '`', ':', '.'] as $character) {
      $this->assertStringContainsString($character, $escapes);
    }
  }

  public function testAuthorsInReleaseNotesAreLogins(): void {
    $configuration = Yaml::parseFile(self::$root . '/.github/release-drafter.yml');
    $this->assertIsArray($configuration);
    // Without a template of its own, a change uses the default one, which has
    // the names of the authors.
    $this->assertArrayHasKey('pr-template', $configuration);
    $this->assertArrayHasKey('commit-template', $configuration);

    preg_match_all('/\$\w*(?:AUTHOR|CONTRIBUTOR)\w*/', Yaml::dump($configuration, 10), $matches);
    $this->assertSame(['$PR_AUTHOR'], $matches[0]);
    $this->assertSame('- $CHANGE_TITLE $PR_AUTHOR ($CHANGE_REFERENCE)', $configuration['pr-template']);
  }

  /**
   * Read a JSON file of the project.
   */
  protected function readJson(string $path): array {
    return (array) json_decode(File::read(self::$root . '/' . $path), TRUE, 512, JSON_THROW_ON_ERROR);
  }

  /**
   * Read the jobs of a workflow, keyed by name.
   */
  protected function readWorkflow(string $name): array {
    $workflow = Yaml::parseFile(self::$root . '/.github/workflows/' . $name . '.yml');
    $this->assertIsArray($workflow);
    $this->assertIsArray($workflow['jobs']);

    return $workflow['jobs'];
  }

}
