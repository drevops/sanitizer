<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Files;

use AlexSkrypnyk\File\File;
use DrevOps\Sanitizer\Config\ConfigException;
use DrevOps\Sanitizer\Config\PresetLoader;
use DrevOps\Sanitizer\Config\Profile;
use DrevOps\Sanitizer\Dummy\FileType;

/**
 * Decides what happens to each file.
 */
final readonly class FilesMap {

  /**
   * Construct a map.
   *
   * @param list<\DrevOps\Sanitizer\Files\Rule> $rules
   *   The rules. The last one that matches wins.
   * @param list<\DrevOps\Sanitizer\Files\Rule> $excludes
   *   The rules that win over all the others.
   * @param string|null $dummyText
   *   The text for a dummy whose rule doesn't have one.
   */
  protected function __construct(protected array $rules, protected array $excludes, protected ?string $dummyText) {}

  /**
   * Create the map of a profile, and check every line of it.
   *
   * @param \DrevOps\Sanitizer\Config\Profile $profile
   *   The profile.
   * @param list<string> $excludes
   *   Paths with wildcards to leave out, whatever the profile says.
   *
   * @throws \DrevOps\Sanitizer\Config\ConfigException
   *   When a line or a path is wrong.
   */
  public static function create(Profile $profile, array $excludes = []): self {
    $lines = $profile->getFilesMap();

    if ($profile->preset !== NULL) {
      // A repeated pattern takes the position of the profile's line.
      $lines = array_diff_key(PresetLoader::load($profile->preset . '-files'), $lines) + $lines;
    }

    $rules = [];

    foreach ($lines as $pattern => $action) {
      $rules[] = self::createRule((string) $pattern, $action, $profile);
    }

    $exclude_rules = array_map(static fn(string $path): Rule => new Rule(Pattern::fromPath($path), new Decision(Action::Exclude, '--exclude=' . $path)), $excludes);

    return new self($rules, $exclude_rules, $profile->dummyText);
  }

  /**
   * Decide what happens to a file.
   *
   * @param string $path
   *   The path of the file, relative to the source.
   */
  public function decide(string $path): Decision {
    foreach ($this->excludes as $rule) {
      // When PHP can't compare them, leaving the file out can't leak it.
      if ($rule->pattern->matches($path) ?? TRUE) {
        return $rule->decision;
      }
    }

    $decision = new Decision(Action::Dummy, NULL, $this->dummyText);

    foreach ($this->rules as $rule) {
      $matches = $rule->pattern->matches($path);

      if ($matches === NULL) {
        return new Decision(Action::Dummy, $rule->decision->rule, $this->dummyText);
      }

      if ($matches) {
        $decision = $rule->decision;
      }
    }

    if ($decision->file !== NULL && FileType::fromPath($decision->file) !== FileType::fromPath($path)) {
      return new Decision(Action::Dummy, $decision->rule, $this->dummyText);
    }

    return $decision;
  }

  /**
   * Get every rule, with the paths to leave out at the end.
   *
   * @return list<\DrevOps\Sanitizer\Files\Rule>
   *   The rules.
   */
  public function getRules(): array {
    return [...$this->rules, ...$this->excludes];
  }

  /**
   * Create a rule from a line of the map.
   */
  protected static function createRule(string $text, mixed $action, Profile $profile): Rule {
    $pattern = Pattern::fromMap($text);

    if (is_array($action) && count($action) === 1) {
      $value = reset($action);
      $key = key($action);

      if ($key === 'dummy') {
        if (!is_string($value) || $value === '') {
          throw self::createException($text, 'the text of "dummy" is empty or is not a text value');
        }

        return new Rule($pattern, new Decision(Action::Dummy, $text, $value));
      }

      if ($key === 'file') {
        return new Rule($pattern, new Decision(Action::File, $text, NULL, self::findReplacement($pattern, $text, $value, $profile->directory)));
      }
    }

    return new Rule($pattern, match ($action) {
      'keep' => new Decision(Action::Keep, $text),
      'dummy' => new Decision(Action::Dummy, $text, $profile->dummyText),
      'exclude' => new Decision(Action::Exclude, $text),
      default => throw self::createException($text, 'its action is unknown. Known actions: keep, dummy, exclude, {dummy: <text>}, {file: <path>}'),
    });
  }

  /**
   * Get the absolute path to a replacement file.
   */
  protected static function findReplacement(Pattern $pattern, string $text, mixed $path, string $directory): string {
    if (!is_string($path) || $path === '') {
      throw self::createException($text, 'the path of "file" is empty or is not a text value');
    }

    $file = File::absolute($path, $directory);

    if (!is_file($file) || !is_readable($file)) {
      throw self::createException($text, 'its replacement file does not exist or cannot be read. A relative path starts from the directory of the configuration file');
    }

    if (!$pattern->canMatchType(FileType::fromPath($file))) {
      throw self::createException($text, 'it matches no file of the same type as its replacement file, so it can never use that file');
    }

    return $file;
  }

  /**
   * Create the exception for a wrong line.
   *
   * @param string $text
   *   The pattern of the line.
   * @param string $reason
   *   What is wrong. Without the value of the line.
   */
  protected static function createException(string $text, string $reason): ConfigException {
    return new ConfigException(sprintf('The line "%s" in the files map is wrong: %s.', $text, $reason));
  }

}
