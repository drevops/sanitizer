<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Config;

use AlexSkrypnyk\File\File;
use DrevOps\Sanitizer\Database\Rule\RuleParser;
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
    RuleParser::checkKeys($config, ['sanitizer', 'profiles'], '');

    $settings = $this->getMap($config, 'sanitizer', '') ?? [];
    RuleParser::checkKeys($settings, ['profile'], 'sanitizer');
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
    RuleParser::checkKeys($section, ['preset', 'db', 'files'], $path);

    $preset = $this->getText($section, 'preset', $path);

    if ($preset !== NULL && !in_array($preset, static::PRESETS, TRUE)) {
      throw new ConfigException(sprintf('The preset "%s" in "%s" is unknown. Known presets: %s.', $preset, $path . '.preset', implode(', ', static::PRESETS)));
    }

    return new Profile(
      $name,
      $directory,
      $preset,
      $this->getTables($section, $path),
      $this->getFilesMap($section, $path),
      $this->getDummyText($section, $path),
    );
  }

  /**
   * Get the database rules of a profile.
   *
   * @param array<mixed> $profile
   *   The profile's section of the file.
   * @param string $path
   *   Where the profile is in the file.
   *
   * @return list<\DrevOps\Sanitizer\Database\Rule\TableEntry>|null
   *   The rules, or NULL when the profile has no "db" section.
   */
  protected function getTables(array $profile, string $path): ?array {
    $section = $this->getMap($profile, 'db', $path);

    if ($section === NULL) {
      return NULL;
    }

    $path .= '.db';
    RuleParser::checkKeys($section, ['tables'], $path);

    return (new RuleParser())->parse($this->getMap($section, 'tables', $path) ?? [], $path . '.tables');
  }

  /**
   * Get the files map of a profile.
   *
   * @param array<mixed> $profile
   *   The profile's section of the file.
   * @param string $path
   *   Where the profile is in the file.
   *
   * @return array<mixed>|null
   *   The map, or NULL when the profile has no "files" section.
   */
  protected function getFilesMap(array $profile, string $path): ?array {
    $section = $this->getMap($profile, 'files', $path);

    if ($section === NULL) {
      return NULL;
    }

    $path .= '.files';
    RuleParser::checkKeys($section, ['map', 'dummy'], $path);

    return $this->getMap($section, 'map', $path) ?? throw new ConfigException(sprintf('"%s" has no "map" key.', $path));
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
    RuleParser::checkKeys($dummy, ['text'], $path);

    return $this->getText($dummy, 'text', $path);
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
