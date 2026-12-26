<?php

/**
 * @file
 * Shows the type, the size and the text of each file in a directory.
 *
 * Usage: php show-files.php <directory> [<copy>]
 *
 * With a copy of the directory, each file is beside its copy.
 */

declare(strict_types=1);

use AlexSkrypnyk\File\File;
use DrevOps\Sanitizer\Dummy\ZipFile;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Output\ConsoleOutput;

require __DIR__ . '/../vendor/autoload.php';

/**
 * Describes a file: its type, the width and height of an image, and its size.
 *
 * @return list<string>
 *   The type and the size.
 */
function describe_file(string $path): array {
  if (!is_file($path)) {
    return ['(left out)', ''];
  }

  // The full name of an Office type makes the table too wide for a terminal.
  $type = str_replace('vnd.openxmlformats-officedocument.', '', (string) mime_content_type($path));
  $size = str_starts_with($type, 'image/') ? @getimagesize($path) : FALSE;

  return [$size === FALSE ? $type : sprintf('%s, %dx%d', $type, $size[0], $size[1]), filesize($path) . ' B'];
}

/**
 * Reads the text of a file, or an empty string if its type has none.
 *
 * It reads only the PDF files and archives that the playground creates.
 */
function read_text(string $path): string {
  if (!is_file($path)) {
    return '(left out)';
  }

  $content = (string) file_get_contents($path);

  switch (pathinfo($path, PATHINFO_EXTENSION)) {
    case 'docx':
      $xml = str_replace('<w:br/>', "\n", (new ZipFile())->read($content)['word/document.xml'] ?? '');

      return trim(html_entity_decode(strip_tags($xml), ENT_QUOTES | ENT_XML1));

    case 'pdf':
      preg_match_all('/^\((.*)\) Tj/m', $content, $matches);

      return mb_convert_encoding(stripslashes(implode("\n", $matches[1])), 'UTF-8', 'Windows-1252');

    case 'svg':
      return trim(html_entity_decode(strip_tags($content), ENT_QUOTES | ENT_XML1));

    case 'zip':
      $entries = (new ZipFile())->read($content);

      return implode("\n", array_map(static fn(string $name, string $text): string => $name . ': ' . trim($text), array_keys($entries), $entries));

    case 'csv':
    case 'html':
    case 'txt':
      return trim($content);

    default:
      return '';
  }
}

$before = $argv[1];
$after = $argv[2] ?? NULL;

$file_rows = [];
$text_rows = [];
$paths = array_map(static fn(string $path): string => substr($path, strlen((string) realpath($before)) + 1), File::scandir((string) realpath($before)));
sort($paths);

foreach ($paths as $path) {
  $original = $before . '/' . $path;
  $copy = $after === NULL ? NULL : $after . '/' . $path;
  $file_rows[] = [$path, ...describe_file($original), ...($copy === NULL ? [] : describe_file($copy))];
  $text = read_text($original);

  if ($text !== '') {
    $copy_texts = $copy === NULL ? [] : [OutputFormatter::escape(read_text($copy))];
    $text_rows[] = [$path, OutputFormatter::escape($text), ...$copy_texts];
  }
}

$output = new ConsoleOutput();
$is_compared = $after !== NULL;

(new Table($output))
  ->setHeaders(['file', 'type', 'size', ...($is_compared ? ['type_after', 'size_after'] : [])])
  ->setRows($file_rows)
  ->render();

$output->writeln('');

(new Table($output))
  ->setHeaders(['file', 'text', ...($is_compared ? ['text_after'] : [])])
  ->setColumnMaxWidth(1, 60)
  ->setColumnMaxWidth(2, 60)
  ->setRows($text_rows)
  ->render();
