<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Config;

use AlexSkrypnyk\File\File;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

/**
 * Loads 1 profile from a configuration file.
 *
 * Checks the structure of the whole file, but returns only the chosen profile.
 */
class ProfileLoader {

  /**
   * Names of the presets that a profile can start from.
   */
  protected const array PRESETS = ['drupal'];

  /**
   * Load a profile.
   *
   * @param string $file
   *   Path to the configuration file. A relative path starts from the current
   *   directory.
   * @param string|null $name
   *   The profile name, or NULL to use the one that the file sets as default.
   *
   * @throws \DrevOps\Sanitizer\Config\ConfigException
   *   When the file can't be read, its structure is wrong or it doesn't have
   *   the profile.
   */
  public function load(string $file, ?string $name = NULL): Profile {
    $config = $this->read($file);
    $this->checkKeys($config, ['sanitizer', 'profiles'], '');

    $settings = $this->getMap($config, 'sanitizer', '') ?? [];
    $this->checkKeys($settings, ['profile'], 'sanitizer');
    $default_name = $this->getText($settings, 'profile', 'sanitizer');

    $directory = dirname(File::absolute($file));
    $sections = $this->getMap($config, 'profiles', '') ?? [];
    $profiles = [];

    foreach (array_keys($sections) as $key) {
      $profiles[$key] = $this->createProfile((string) $key, $this->getMap($sections, $key, 'profiles') ?? [], $directory);
    }

    $name ??= $default_name ?? throw new ConfigException('No profile is chosen. Use the "--profile" option, the "SANITIZER_PROFILE" variable or "sanitizer.profile" in the configuration file.');

    return $profiles[$name] ?? throw new ConfigException(sprintf('The profile "%s" is not in the configuration file. Profiles in the file: %s.', $name, implode(', ', array_keys($profiles)) ?: 'none'));
  }

  /**
   * Read the configuration file.
   *
   * @return array<mixed>
   *   The content of the file.
   */
  protected function read(string $file): array {
    if ($file === '') {
      throw new ConfigException('The path to the configuration file is empty.');
    }

    if (!File::exists($file)) {
      throw new ConfigException(sprintf('The configuration file "%s" does not exist.', $file));
    }

    try {
      $content = File::read($file);
    }
    catch (\RuntimeException) {
      throw new ConfigException(sprintf('The configuration file "%s" cannot be read.', $file));
    }

    try {
      $config = Yaml::parse($content);
    }
    catch (ParseException $exception) {
      // The parser's message quotes the file, which can contain a password.
      $line = $exception->getParsedLine();

      throw new ConfigException(sprintf('The configuration file "%s" is not valid YAML%s.', $file, $line > 0 ? sprintf(': see line %d', $line) : ''));
    }

    if (!is_array($config) || array_is_list($config)) {
      throw new ConfigException(sprintf('The configuration file "%s" is empty or is not a map.', $file));
    }

    return $config;
  }

  /**
   * Create a profile from its section of the file.
   *
   * @param string $name
   *   The profile name.
   * @param array<mixed> $section
   *   The section of the file.
   * @param string $directory
   *   Absolute path to the directory of the configuration file.
   */
  protected function createProfile(string $name, array $section, string $directory): Profile {
    $path = 'profiles.' . $name;
    $this->checkKeys($section, ['preset', 'db', 'files'], $path);

    $preset = $this->getText($section, 'preset', $path);

    if ($preset !== NULL && !in_array($preset, static::PRESETS, TRUE)) {
      throw new ConfigException(sprintf('The preset "%s" in "%s" is unknown. Known presets: %s.', $preset, $path . '.preset', implode(', ', static::PRESETS)));
    }

    return new Profile(
      $name,
      $directory,
      $preset,
      $this->getRules($section, 'db', 'gdpr_dump', $path),
      $this->getRules($section, 'files', 'map', $path, ['dummy']),
      $this->getDummyText($section, $path),
    );
  }

  /**
   * Get the text for the generated dummies.
   *
   * @param array<mixed> $profile
   *   The profile's section of the file.
   * @param string $path
   *   Where the profile is in the file.
   */
  protected function getDummyText(array $profile, string $path): ?string {
    $files = $this->getMap($profile, 'files', $path) ?? [];
    $dummy = $this->getMap($files, 'dummy', $path . '.files') ?? [];
    $path .= '.files.dummy';
    $this->checkKeys($dummy, ['text'], $path);

    return $this->getText($dummy, 'text', $path);
  }

  /**
   * Get the rules from a section.
   *
   * @param array<mixed> $profile
   *   The profile's section of the file.
   * @param string $key
   *   The key of the section.
   * @param string $rules_key
   *   The key of the rules in the section.
   * @param string $path
   *   Where the profile is in the file.
   * @param list<string> $optional_keys
   *   The other keys that the section can have.
   *
   * @return array<mixed>|null
   *   The rules, or NULL when the profile doesn't have the section.
   */
  protected function getRules(array $profile, string $key, string $rules_key, string $path, array $optional_keys = []): ?array {
    $section = $this->getMap($profile, $key, $path);

    if ($section === NULL) {
      return NULL;
    }

    $path .= '.' . $key;
    $this->checkKeys($section, [$rules_key, ...$optional_keys], $path);

    return $this->getMap($section, $rules_key, $path) ?? throw new ConfigException(sprintf('"%s" has no "%s" key.', $path, $rules_key));
  }

  /**
   * Check that a map has only known keys.
   *
   * @param array<mixed> $map
   *   The map to check.
   * @param list<string> $known_keys
   *   The keys that the map can have.
   * @param string $path
   *   Where the map is in the file. Empty for the top level.
   */
  protected function checkKeys(array $map, array $known_keys, string $path): void {
    foreach (array_keys($map) as $key) {
      if (!in_array($key, $known_keys, TRUE)) {
        $location = $path === '' ? 'at the top level of the configuration file' : sprintf('in "%s"', $path);

        throw new ConfigException(sprintf('Unknown key "%s" %s. Known keys: %s.', $key, $location, implode(', ', $known_keys)));
      }
    }
  }

  /**
   * Get a map from under a key.
   *
   * @param array<mixed> $parent
   *   The map that has the key.
   * @param int|string $key
   *   The key.
   * @param string $path
   *   Where the parent is in the file. Empty for the top level.
   *
   * @return array<mixed>|null
   *   The map, or NULL without the key. A key without a value is an error.
   */
  protected function getMap(array $parent, int|string $key, string $path): ?array {
    if (!array_key_exists($key, $parent)) {
      return NULL;
    }

    $value = $parent[$key];

    if (!is_array($value) || ($value !== [] && array_is_list($value))) {
      throw new ConfigException(sprintf('"%s" must be a map. For an empty map, use {}.', ltrim($path . '.' . $key, '.')));
    }

    return $value;
  }

  /**
   * Get a text value from under a key.
   *
   * @param array<mixed> $parent
   *   The map that has the key.
   * @param string $key
   *   The key.
   * @param string $path
   *   Where the parent is in the file.
   *
   * @return string|null
   *   The text, or NULL without the key. A key without a value is an error.
   */
  protected function getText(array $parent, string $key, string $path): ?string {
    if (!array_key_exists($key, $parent)) {
      return NULL;
    }

    $value = $parent[$key];

    if (!is_string($value) || $value === '') {
      throw new ConfigException(sprintf('"%s" must be a text value.', $path . '.' . $key));
    }

    return $value;
  }

}
