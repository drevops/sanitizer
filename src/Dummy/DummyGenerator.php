<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Dummy;

use AlexSkrypnyk\File\File;

/**
 * Generates dummy content of the same type as an original file.
 *
 * The type comes from the file extension. The original is opened only to read
 * the size of an image.
 */
class DummyGenerator {

  /**
   * Directory with a "dummy.<extension>" template for each supported type.
   */
  protected const string TEMPLATES_DIR = __DIR__ . '/../../resources/dummies';

  /**
   * Extensions that share the template of another extension.
   */
  protected const array ALIASES = [
    'htm' => 'html',
    'jar' => 'zip',
    'jfif' => 'jpg',
    'jpe' => 'jpg',
    'jpeg' => 'jpg',
    'log' => 'txt',
    'm4v' => 'mp4',
    'md' => 'txt',
    'mpeg' => 'mpg',
    'oga' => 'ogg',
    'tbz' => 'tar.bz2',
    'tbz2' => 'tar.bz2',
    'text' => 'txt',
    'tgz' => 'tar.gz',
    'tsv' => 'csv',
    'txz' => 'tar.xz',
    'yaml' => 'yml',
  ];

  public function __construct(
    protected RasterImage $rasterImage = new RasterImage(),
    protected SvgImage $svgImage = new SvgImage(),
  ) {}

  /**
   * Generate the dummy content for a file.
   *
   * @param string $path
   *   Path to the original file. The file does not have to exist or be valid.
   *
   * @return string
   *   The dummy content. Empty if the file type has no dummy.
   */
  public function generate(string $path): string {
    $extension = $this->getExtension($path);

    if ($extension === 'svgz') {
      return (string) gzencode($this->svgImage->create($path) ?? $this->readTemplate('svg'));
    }

    $sized = match ($extension) {
      'gif', 'jpg', 'png', 'webp' => $this->rasterImage->create($path, $extension),
      'svg' => $this->svgImage->create($path),
      default => NULL,
    };

    return $sized ?? $this->readTemplate($extension);
  }

  /**
   * Get the lowercase extension of a file, with aliases resolved.
   */
  protected function getExtension(string $path): string {
    if (!preg_match('/\.(tar\.(?:bz2|gz|xz)|[^.\/]+)$/D', strtolower($path), $matches)) {
      return '';
    }

    return self::ALIASES[$matches[1]] ?? $matches[1];
  }

  /**
   * Read the template of an extension, or an empty string if it has none.
   */
  protected function readTemplate(string $extension): string {
    $template = self::TEMPLATES_DIR . '/dummy.' . $extension;

    return is_file($template) ? File::read($template) : '';
  }

}
