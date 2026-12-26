<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Config;

/**
 * The set of rules that a run uses.
 */
final readonly class Profile {

  /**
   * Construct a profile.
   *
   * @param string $name
   *   The profile name.
   * @param string $directory
   *   Absolute path to the directory of the configuration file. Relative paths
   *   in the rules start from it.
   * @param string|null $preset
   *   The name of the preset that the profile starts from.
   * @param array<mixed>|null $gdprDump
   *   The gdpr-dump configuration, or NULL without a "db" section.
   * @param array<mixed>|null $filesMap
   *   The files map, or NULL without a "files" section.
   * @param string|null $dummyText
   *   The text for the generated dummies, or NULL without one.
   */
  public function __construct(
    public string $name,
    public string $directory,
    public ?string $preset = NULL,
    protected ?array $gdprDump = NULL,
    protected ?array $filesMap = NULL,
    public ?string $dummyText = NULL,
  ) {}

  /**
   * Get the gdpr-dump configuration, exactly as it is in the file.
   *
   * @return array<mixed>
   *   The configuration. Its content is not checked.
   *
   * @throws \DrevOps\Sanitizer\Config\ConfigException
   *   When the profile has no "db" section.
   */
  public function getGdprDump(): array {
    return $this->gdprDump ?? throw $this->createMissingSectionException('db');
  }

  /**
   * Get the files map, exactly as it is in the file.
   *
   * @return array<mixed>
   *   The map. Its content is not checked.
   *
   * @throws \DrevOps\Sanitizer\Config\ConfigException
   *   When the profile has no "files" section.
   */
  public function getFilesMap(): array {
    return $this->filesMap ?? throw $this->createMissingSectionException('files');
  }

  /**
   * Create the exception for a section that the profile doesn't have.
   */
  protected function createMissingSectionException(string $section): ConfigException {
    return new ConfigException(sprintf('The profile "%s" has no "%s" section, which this command needs.', $this->name, $section));
  }

}
