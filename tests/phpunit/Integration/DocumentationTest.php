<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Tests\Integration;

use DrevOps\Sanitizer\Application;
use DrevOps\Sanitizer\Config\PresetLoader;
use DrevOps\Sanitizer\Database\Rule\ReplacementName;
use DrevOps\Sanitizer\Tests\Traits\DocumentationTrait;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Yaml\Yaml;

/**
 * Tests that the documentation matches the application.
 */
#[CoversNothing]
final class DocumentationTest extends IntegrationTestCase {

  use DocumentationTrait;

  /**
   * The commands of the application.
   */
  protected const array COMMANDS = ['export db', 'export files', 'check db', 'check files'];

  public function testOptions(): void {
    $page = self::documentationRead('docs/commands.md');
    $application = new Application();
    $variables = ['SANITIZER_DB_PASSWORD'];

    foreach (self::COMMANDS as $name) {
      foreach ($application->find($name)->getDefinition()->getOptions() as $option) {
        $is_found = preg_match('/\[variable: (\w+)\]/', $option->getDescription(), $matches) === 1;

        if ($is_found) {
          $variables[] = $matches[1];
          $this->assertMatchesRegularExpression(sprintf('/^\| `--%s` +\| `%s` +\|/m', preg_quote($option->getName(), '/'), $matches[1]), $page, $name);
        }
      }
    }

    preg_match_all('/SANITIZER_\w+/', $page, $matches);
    $this->assertEqualsCanonicalizing(array_values(array_unique($variables)), array_values(array_unique($matches[0])));
  }

  public function testReplacements(): void {
    $page = self::documentationRead('docs/configuration.md');
    $examples = implode("\n", self::documentationBlocks($page, 'yaml'));

    foreach (ReplacementName::cases() as $name) {
      $this->assertMatchesRegularExpression(sprintf('/^\| `%s` +\|/m', $name->value), $page);
      $this->assertMatchesRegularExpression(sprintf('/(?:: |- )%s\b/', $name->value), $examples);

      foreach (array_keys($name->getParameters()) as $parameter) {
        $this->assertMatchesRegularExpression(sprintf('/^\| `%s` +\|.*`%s`/m', $name->value, $parameter), $page);
      }
    }
  }

  public function testDownloadedScripts(): void {
    $installers = [];

    foreach (['AGENTS.md', 'CONTRIBUTING.md', 'RELEASING.md', 'SECURITY.md', ...self::documentationPages()] as $page) {
      $markdown = self::documentationRead($page);
      $this->assertDoesNotMatchRegularExpression('/\b(?:curl|wget)\b[^\n]*\|\s*(?:sudo\s+)?(?:ba|z)?sh\b/', $markdown, $page);

      foreach (self::documentationBlocks($markdown, 'bash') as $block) {
        if (str_contains($block, 'install.sh')) {
          $installers[$page] = $block;
        }
      }
    }

    $this->assertSame(['AGENTS.md', 'CONTRIBUTING.md', 'RELEASING.md'], array_keys($installers));
    $this->assertCount(1, array_unique($installers));
    $this->assertMatchesRegularExpression('~/releases/download/\d+\.\d+\.\d+/install\.sh\necho "[0-9a-f]{64}  install\.sh" \| shasum -a 256 --check && bash install\.sh github\n$~D', $installers['AGENTS.md']);
  }

  public function testPresetInSpecification(): void {
    $presets = array_values(array_filter(array_map(Yaml::parse(...), self::documentationSpecificationExamples()), static fn(mixed $example): bool => is_array($example) && is_array($example['tables'] ?? NULL) && isset($example['tables']['users_field_data'])));

    $this->assertSame([['tables' => PresetLoader::load('drupal')['tables']]], $presets);
  }

  public function testPresetPage(): void {
    $page = self::documentationRead('docs/drupal-preset.md');

    $tables = PresetLoader::load('drupal')['tables'];
    $this->assertIsArray($tables);

    foreach ($tables as $table => $entry) {
      $this->assertStringContainsString('`' . $table . '`', $page);
      $columns = is_array($entry) ? $entry['columns'] : [];
      $this->assertIsArray($columns);

      foreach (array_keys($columns) as $column) {
        $this->assertMatchesRegularExpression(sprintf('/^\| `%s`: .*`%s`/m', $table, $column), $page);
      }
    }

    foreach (array_keys(PresetLoader::load('drupal-files')) as $pattern) {
      $this->assertStringContainsString('`' . $pattern . '`', $page);
    }
  }

  #[DataProvider('dataProviderLinks')]
  public function testLinks(string $page): void {
    $markdown = self::documentationRead($page);
    preg_match_all('/\]\((?!https?:)([^)#]*)(?:#([^)]+))?\)/', $markdown, $links, PREG_SET_ORDER);
    $this->assertNotSame([], $links);

    foreach ($links as $link) {
      $file = $link[1] === '' ? $page : ltrim(dirname($page) . '/' . $link[1], './');
      $file = (string) preg_replace('~^docs/\.\./~', '', $file);
      $this->assertFileExists(self::documentationRoot() . '/' . $file);

      if (isset($link[2])) {
        preg_match_all('/^#+ (.+)$/m', self::documentationRead($file), $headings);
        $anchors = array_map(static fn(string $heading): string => str_replace(' ', '-', (string) preg_replace('/[^\w\- ]/', '', strtolower($heading))), $headings[1]);
        $this->assertContains($link[2], $anchors, $link[0]);
      }
    }
  }

  public static function dataProviderLinks(): \Iterator {
    foreach (self::documentationPages() as $page) {
      yield $page => [$page];
    }
  }

}
