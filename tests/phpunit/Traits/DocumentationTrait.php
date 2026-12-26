<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Tests\Traits;

use AlexSkrypnyk\File\File;
use Symfony\Component\Yaml\Yaml;

/**
 * Reads the examples of the documentation.
 */
trait DocumentationTrait {

  /**
   * Get the paths of the pages for users, relative to the project.
   *
   * @return list<string>
   *   The paths.
   */
  protected static function documentationPages(): array {
    $pages = glob(self::documentationRoot() . '/docs/*.md') ?: [];

    return ['README.md', ...array_map(static fn(string $page): string => 'docs/' . basename($page), $pages)];
  }

  /**
   * Read a file of the documentation.
   */
  protected static function documentationRead(string $file): string {
    return File::read(self::documentationRoot() . '/' . $file);
  }

  /**
   * Get the code blocks of a Markdown text in 1 language, without indentation.
   *
   * @return list<string>
   *   The content of the blocks.
   */
  protected static function documentationBlocks(string $markdown, string $language): array {
    preg_match_all('/^( *)```' . $language . '\n(.*?)^\1```$/ms', $markdown, $matches, PREG_SET_ORDER);

    return array_map(static fn(array $match): string => (string) preg_replace('/^' . $match[1] . '/m', '', $match[2]), $matches);
  }

  /**
   * Get the configuration examples of the specification.
   *
   * @return list<string>
   *   The YAML of each example.
   */
  protected static function documentationSpecificationExamples(): array {
    preg_match_all('~<pre>((?:sanitizer|profiles|tables|files|map|columns|config):.*?)</pre>~s', self::documentationRead('spec/spec-sanitizer.html'), $matches);

    return array_map(static fn(string $html): string => html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5), $matches[1]);
  }

  /**
   * Turn an example into the profiles of a configuration file.
   *
   * An example can be a part of a profile.
   *
   * @return array<mixed>
   *   The profiles, keyed by name.
   */
  protected static function documentationProfiles(string $yaml): array {
    $example = Yaml::parse($yaml);
    $key = is_array($example) ? array_key_last($example) : NULL;

    return match ($key) {
      'profiles' => (array) $example['profiles'],
      'tables' => ['example' => ['db' => $example]],
      'columns' => ['example' => ['db' => ['tables' => ['example' => $example]]]],
      'config' => ['example' => ['db' => ['tables' => $example]]],
      'files' => ['example' => $example],
      'map' => ['example' => ['files' => $example]],
      default => throw new \RuntimeException(sprintf('The example ends with the unknown key "%s".', $key)),
    };
  }

  /**
   * Get the root directory of the project.
   */
  protected static function documentationRoot(): string {
    return dirname(__DIR__, 3);
  }

}
