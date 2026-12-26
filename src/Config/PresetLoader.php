<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Config;

use AlexSkrypnyk\File\File;
use Symfony\Component\Yaml\Yaml;

/**
 * Loads the rules that ship with the app.
 */
final class PresetLoader {

  /**
   * Load a file with rules.
   *
   * @param string $name
   *   The name of the file, without its extension.
   *
   * @return array<string, mixed>
   *   The rules.
   */
  public static function load(string $name): array {
    // The gdpr-dump loader cannot find a file inside a PHAR by its path.
    /** @var array<string, mixed> $rules */
    $rules = Yaml::parse(File::read(dirname(__DIR__, 2) . '/resources/presets/' . $name . '.yml'));

    return $rules;
  }

}
