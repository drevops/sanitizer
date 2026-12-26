<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Dummy;

/**
 * Creates a small tar archive.
 */
class TarFile {

  /**
   * Size of a tar block, in bytes.
   */
  protected const int BLOCK_SIZE = 512;

  /**
   * Position and size of the checksum in the header.
   */
  protected const int CHECKSUM_OFFSET = 148;
  protected const int CHECKSUM_SIZE = 8;

  /**
   * Create an archive with 1 file.
   *
   * @param string $name
   *   Name of the file, up to 100 bytes.
   * @param string $content
   *   Content of the file.
   */
  public function create(string $name, string $content): string {
    $header = pack('a100a8a8a8a12a12a8a1a100a6a2', $name, '0000644', '0000000', '0000000', sprintf('%011o', strlen($content)), '00000000000', str_repeat(' ', self::CHECKSUM_SIZE), '0', '', 'ustar', '00');
    $header = str_pad($header, self::BLOCK_SIZE, "\0");
    $checksum = array_sum((array) unpack('C*', $header));
    $header = substr_replace($header, sprintf("%06o\0 ", $checksum), self::CHECKSUM_OFFSET, self::CHECKSUM_SIZE);

    $padding = (self::BLOCK_SIZE - strlen($content) % self::BLOCK_SIZE) % self::BLOCK_SIZE;

    // 2 empty blocks end the archive.
    return $header . $content . str_repeat("\0", $padding + 2 * self::BLOCK_SIZE);
  }

}
