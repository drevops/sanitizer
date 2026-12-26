<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Dummy;

/**
 * Creates a small ZIP archive, and reads the ones that ship with the app.
 *
 * PHP's own ZIP class needs an optional extension and a file on the disk.
 */
class ZipFile {

  /**
   * 1 January 1980, the first date that the format has.
   */
  protected const int DATE = 0x0021;

  protected const int METHOD_STORE = 0;
  protected const int METHOD_DEFLATE = 8;

  /**
   * Create an archive.
   *
   * @param array<string, string> $entries
   *   The content of each file, by name.
   */
  public function create(array $entries): string {
    $files = '';
    $directory = '';

    foreach ($entries as $name => $content) {
      $data = (string) gzdeflate($content, 9);
      $method = self::METHOD_DEFLATE;

      // OpenDocument needs its type at a fixed position, uncompressed.
      if ($name === 'mimetype' || strlen($data) >= strlen($content)) {
        $data = $content;
        $method = self::METHOD_STORE;
      }

      $header = pack('vvvvvVVVvv', 20, 0, $method, 0, self::DATE, crc32($content), strlen($data), strlen($content), strlen($name), 0);
      $directory .= "PK\x01\x02" . pack('v', 20) . $header . pack('vvvVV', 0, 0, 0, 0, strlen($files)) . $name;
      $files .= "PK\x03\x04" . $header . $name . $data;
    }

    $count = count($entries);

    return $files . $directory . "PK\x05\x06" . pack('vvvvVVv', 0, 0, $count, $count, strlen($directory), strlen($files), 0);
  }

  /**
   * Read the files of an archive.
   *
   * It does not check the archive, so never give it one from a site.
   *
   * @return array<string, string>
   *   The content of each file, by name.
   */
  public function read(string $archive): array {
    $entries = [];
    $end = (array) unpack('vcount/Vsize/Voffset', $archive, (int) strrpos($archive, "PK\x05\x06") + 10);
    $position = $end['offset'];

    for ($i = 0; $i < $end['count']; $i++) {
      $entry = (array) unpack('vmethod/x8/Vcompressed/x4/vname/vextra/vcomment/x8/Voffset', $archive, $position + 10);
      $name = substr($archive, $position + 46, $entry['name']);
      $local = (array) unpack('vname/vextra', $archive, $entry['offset'] + 26);
      $data = substr($archive, $entry['offset'] + 30 + $local['name'] + $local['extra'], $entry['compressed']);

      $entries[$name] = $entry['method'] === self::METHOD_DEFLATE ? (string) gzinflate($data) : $data;
      $position += 46 + $entry['name'] + $entry['extra'] + $entry['comment'];
    }

    return $entries;
  }

}
