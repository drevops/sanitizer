<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Dummy;

/**
 * Puts a text into an Office or OpenDocument template.
 */
class OfficeDocument {

  /**
   * The file inside each type of document that has the text.
   */
  protected const array PARTS = [
    'docm' => 'word/document.xml',
    'docx' => 'word/document.xml',
    'dotx' => 'word/document.xml',
    'odg' => 'content.xml',
    'odp' => 'content.xml',
    'ods' => 'content.xml',
    'odt' => 'content.xml',
    'potx' => 'ppt/slides/slide1.xml',
    'ppsx' => 'ppt/slides/slide1.xml',
    'pptm' => 'ppt/slides/slide1.xml',
    'pptx' => 'ppt/slides/slide1.xml',
    'xlsm' => 'xl/sharedStrings.xml',
    'xlsx' => 'xl/sharedStrings.xml',
    'xltx' => 'xl/sharedStrings.xml',
  ];

  /**
   * OpenDocument types that are 1 XML file and not an archive.
   */
  protected const array FLAT_TYPES = ['fodg', 'fodp', 'fods', 'fodt'];

  public function __construct(protected ZipFile $zipFile = new ZipFile()) {}

  /**
   * Check if a type of document can have a text.
   */
  public function supports(string $extension): bool {
    return isset(self::PARTS[$extension]) || in_array($extension, self::FLAT_TYPES, TRUE);
  }

  /**
   * Replace the default text of a template.
   *
   * @param string $extension
   *   A supported extension.
   * @param string $template
   *   Content of the template.
   * @param \DrevOps\Sanitizer\Dummy\DummyText $text
   *   The new text.
   */
  public function create(string $extension, string $template, DummyText $text): string {
    if (in_array($extension, self::FLAT_TYPES, TRUE)) {
      return $this->replaceText($template, $text, '<text:line-break/>');
    }

    $part = self::PARTS[$extension];
    $line_break = match ($part) {
      'content.xml' => '<text:line-break/>',
      'ppt/slides/slide1.xml' => '</a:t></a:r><a:br/><a:r><a:t>',
      'word/document.xml' => '</w:t><w:br/><w:t>',
      default => "\n",
    };

    if ($part === 'xl/sharedStrings.xml') {
      // Excel reads "_x000A_" as the character with that code.
      $text = new DummyText((string) preg_replace('/_(?=x[0-9A-F]{4}_)/i', '_x005F_', (string) $text));
    }

    $entries = $this->zipFile->read($template);
    $entries[$part] = $this->replaceText($entries[$part], $text, $line_break);

    return $this->zipFile->create($entries);
  }

  /**
   * Replace the default text in XML content.
   */
  protected function replaceText(string $xml, DummyText $text, string $line_break): string {
    return str_replace(DummyText::DEFAULT, $text->toXml($line_break), $xml);
  }

}
