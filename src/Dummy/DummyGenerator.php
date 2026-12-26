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
   * Directory with the "dummy.<extension>" templates.
   */
  protected const string TEMPLATES_DIR = __DIR__ . '/../../resources/dummies';

  /**
   * Name of the file inside an archive.
   */
  protected const string ARCHIVED_NAME = 'dummy.txt';

  /**
   * Types that are generated. Every other type is a template or has no dummy.
   *
   * OfficeDocument has its own list.
   */
  protected const array GENERATED_TYPES = [
    'avif', 'csv', 'gif', 'gz', 'html', 'jpg', 'json', 'pdf', 'png', 'rtf',
    'svg', 'svgz', 'tar', 'tar.gz', 'txt', 'webp', 'xml', 'yml', 'zip',
  ];

  /**
   * Identifies the code and the libraries that generate the dummies.
   */
  protected ?string $fingerprint = NULL;

  public function __construct(
    protected RasterImage $rasterImage = new RasterImage(),
    protected SvgImage $svgImage = new SvgImage(),
    protected TextFile $textFile = new TextFile(),
    protected PdfDocument $pdfDocument = new PdfDocument(),
    protected OfficeDocument $officeDocument = new OfficeDocument(),
    protected ZipFile $zipFile = new ZipFile(),
    protected TarFile $tarFile = new TarFile(),
  ) {}

  /**
   * Generate the dummy content for a file.
   *
   * @param string $path
   *   Path to the original file. The file does not have to exist or be valid.
   * @param string $text
   *   Plain text to put in the dummy, in UTF-8. A type that cannot have a text
   *   ignores it.
   * @param \DrevOps\Sanitizer\Dummy\DummyCache|null $cache
   *   Keeps the generated dummies. A template is never kept, because reading it
   *   takes no more time than reading the cache.
   *
   * @return string
   *   The dummy content. Empty if the file type has no dummy.
   *
   * @throws \InvalidArgumentException
   *   If the text is not valid UTF-8.
   */
  public function generate(string $path, string $text = DummyText::DEFAULT, ?DummyCache $cache = NULL): string {
    $extension = FileType::fromPath($path);
    $dummy_text = new DummyText($text);

    if (!in_array($extension, self::GENERATED_TYPES, TRUE) && !$this->officeDocument->supports($extension)) {
      return $this->readTemplate($extension);
    }

    if (in_array($extension, ['avif', 'gif', 'jpg', 'png', 'webp'], TRUE)) {
      $size = $this->rasterImage->measure($path, $extension);

      if ($size === NULL) {
        return $this->readTemplate($extension);
      }

      $create = fn(): ?string => $this->rasterImage->create($extension, $size, $dummy_text);
    }
    elseif (in_array($extension, ['svg', 'svgz'], TRUE)) {
      $size = $this->svgImage->measure($path);
      $create = fn(): string => $this->createSvg($extension, $size, $dummy_text);
    }
    else {
      $size = NULL;
      $create = fn(): string => $this->createFromText($extension, $dummy_text);
    }

    if (!$cache instanceof DummyCache) {
      return $create() ?? $this->readTemplate($extension);
    }

    // The type, the size and the text are all that a dummy has from its
    // original and the configuration. The key never has a name or a path.
    // PHP can write its substitute character for one that a font lacks.
    $key = json_encode([$this->getFingerprint(), mb_substitute_character(), $extension, $size, (string) $dummy_text], JSON_THROW_ON_ERROR);
    $content = $cache->read($key);

    if ($content !== NULL) {
      return $content;
    }

    $content = $create();

    if ($content === NULL) {
      return $this->readTemplate($extension);
    }

    $cache->write($key, $content);

    return $content;
  }

  /**
   * Create a dummy that depends only on its type and text.
   */
  protected function createFromText(string $extension, DummyText $text): string {
    return match ($extension) {
      'gz' => (string) gzencode($this->textFile->create('txt', $text)),
      'pdf' => $this->pdfDocument->create($text),
      'tar' => $this->createTar($text),
      'tar.gz' => (string) gzencode($this->createTar($text)),
      'zip' => $this->zipFile->create([self::ARCHIVED_NAME => $this->textFile->create('txt', $text)]),
      'csv', 'html', 'json', 'rtf', 'txt', 'xml', 'yml' => $this->textFile->create($extension, $text),
      default => $this->officeDocument->create($extension, $this->readTemplate($extension), $text),
    };
  }

  /**
   * Create a drawing, plain or compressed.
   *
   * @param string $extension
   *   Either "svg" or "svgz".
   * @param array{string, string} $size
   *   The width and height.
   * @param \DrevOps\Sanitizer\Dummy\DummyText $text
   *   The text to draw.
   */
  protected function createSvg(string $extension, array $size, DummyText $text): string {
    $content = $this->svgImage->create($size, $text);

    return $extension === 'svgz' ? (string) gzencode($content) : $content;
  }

  /**
   * Get a hash of the code, the templates and the libraries.
   *
   * The version of the app is not enough: a development build and a copy that
   * Composer installed have no version of their own.
   */
  protected function getFingerprint(): string {
    if ($this->fingerprint === NULL) {
      $parts = [PHP_VERSION, defined('GD_VERSION') ? GD_VERSION : ''];

      foreach ([__DIR__, __DIR__ . '/../Tar', self::TEMPLATES_DIR] as $directory) {
        // This also works inside a PHAR, where glob() finds nothing.
        foreach (scandir($directory) ?: [] as $name) {
          if (is_file($directory . '/' . $name)) {
            $parts[] = $name . ' ' . hash_file('sha256', $directory . '/' . $name);
          }
        }
      }

      $this->fingerprint = hash('sha256', implode("\n", $parts));
    }

    return $this->fingerprint;
  }

  /**
   * Create a tar archive with a text file.
   */
  protected function createTar(DummyText $text): string {
    return $this->tarFile->create(self::ARCHIVED_NAME, $this->textFile->create('txt', $text));
  }

  /**
   * Read the template of an extension, or an empty string if it has none.
   */
  protected function readTemplate(string $extension): string {
    $template = self::TEMPLATES_DIR . '/dummy.' . $extension;

    return is_file($template) ? File::read($template) : '';
  }

}
