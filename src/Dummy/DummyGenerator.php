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
   * Directory with a "dummy.<extension>" template for each type that the app
   * does not write itself.
   */
  protected const string TEMPLATES_DIR = __DIR__ . '/../../resources/dummies';

  /**
   * Extensions that share the dummy of another extension.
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

  /**
   * Name of the file inside an archive.
   */
  protected const string ARCHIVED_NAME = 'dummy.txt';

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
   *
   * @return string
   *   The dummy content. Empty if the file type has no dummy.
   *
   * @throws \InvalidArgumentException
   *   If the text is not valid UTF-8.
   */
  public function generate(string $path, string $text = DummyText::DEFAULT): string {
    $extension = $this->getExtension($path);
    $dummy_text = new DummyText($text);

    if ($this->officeDocument->supports($extension)) {
      return $this->officeDocument->create($extension, $this->readTemplate($extension), $dummy_text);
    }

    return match ($extension) {
      'csv', 'html', 'json', 'rtf', 'txt', 'xml', 'yml' => $this->textFile->create($extension, $dummy_text),
      'gif', 'jpg', 'png', 'webp' => $this->rasterImage->create($path, $extension, $dummy_text) ?? $this->readTemplate($extension),
      'gz' => (string) gzencode($this->textFile->create('txt', $dummy_text)),
      'pdf' => $this->pdfDocument->create($dummy_text),
      'svg' => $this->svgImage->create($path, $dummy_text),
      'svgz' => (string) gzencode($this->svgImage->create($path, $dummy_text)),
      'tar' => $this->createTar($dummy_text),
      'tar.gz' => (string) gzencode($this->createTar($dummy_text)),
      'zip' => $this->zipFile->create([self::ARCHIVED_NAME => $this->textFile->create('txt', $dummy_text)]),
      default => $this->readTemplate($extension),
    };
  }

  /**
   * Create a tar archive with a text file.
   */
  protected function createTar(DummyText $text): string {
    return $this->tarFile->create(self::ARCHIVED_NAME, $this->textFile->create('txt', $text));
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
