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
    $extension = FileType::fromPath($path);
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
   * Read the template of an extension, or an empty string if it has none.
   */
  protected function readTemplate(string $extension): string {
    $template = self::TEMPLATES_DIR . '/dummy.' . $extension;

    return is_file($template) ? File::read($template) : '';
  }

}
