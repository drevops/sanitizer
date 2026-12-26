<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Tar;

/**
 * Creates the parts of a tar archive that aren't the content of a file.
 *
 * It writes the GNU format, which GNU tar and BSD tar both read. A name is
 * stored as its bytes. The other extended format, pax, stores a name as UTF-8,
 * and BSD tar can't convert every name to the locale of the user.
 */
class TarHeader {

  /**
   * The types of an entry.
   */
  public const string TYPE_FILE = '0';
  public const string TYPE_DIRECTORY = '5';
  protected const string TYPE_LONG_NAME = 'L';

  /**
   * Size of a tar block, in bytes.
   */
  protected const int BLOCK_SIZE = 512;

  /**
   * The most bytes of a name in the header itself.
   */
  protected const int NAME_SIZE = 100;

  /**
   * The largest size that fits in the header as 11 octal digits.
   */
  protected const int MAX_OCTAL_SIZE = 077777777777;

  /**
   * Position and size of the checksum in the header.
   */
  protected const int CHECKSUM_OFFSET = 148;
  protected const int CHECKSUM_SIZE = 8;

  /**
   * Create the header of 1 entry.
   *
   * @param string $name
   *   The path in the archive. The path of a directory ends with "/".
   * @param int $size
   *   The size of the content, in bytes.
   * @param int $permissions
   *   The permissions, without the type of the file.
   * @param int $time
   *   The time of the last change, as a Unix timestamp.
   * @param string $type
   *   One of the TYPE_* constants.
   */
  public static function create(string $name, int $size, int $permissions = 0644, int $time = 0, string $type = self::TYPE_FILE): string {
    $header = static::createBlock($name, $size, $permissions, $time, $type);

    if (strlen($name) <= self::NAME_SIZE) {
      return $header;
    }

    // The content of an entry before the real one is the complete name.
    $content = $name . "\0";

    return static::createBlock('././@LongLink', strlen($content), 0644, 0, self::TYPE_LONG_NAME) . $content . static::createPadding(strlen($content)) . $header;
  }

  /**
   * Create the zero bytes that fill the last block of a content.
   *
   * @param int $size
   *   The size of the content, in bytes.
   */
  public static function createPadding(int $size): string {
    return str_repeat("\0", (self::BLOCK_SIZE - $size % self::BLOCK_SIZE) % self::BLOCK_SIZE);
  }

  /**
   * Create the 2 empty blocks that end an archive.
   */
  public static function createEnd(): string {
    return str_repeat("\0", 2 * self::BLOCK_SIZE);
  }

  /**
   * Create 1 header block. A longer name is cut off.
   */
  protected static function createBlock(string $name, int $size, int $permissions, int $time, string $type): string {
    // The first bit marks a size that is a binary number.
    $size_field = $size > self::MAX_OCTAL_SIZE ? "\x80\0\0\0" . pack('J', $size) : sprintf('%011o', $size);

    $header = pack('a100a8a8a8a12a12a8a1a100a8', $name, sprintf('%07o', $permissions), '0000000', '0000000', $size_field, sprintf('%011o', $time), str_repeat(' ', self::CHECKSUM_SIZE), $type, '', 'ustar  ');
    $header = str_pad($header, self::BLOCK_SIZE, "\0");
    $checksum = array_sum((array) unpack('C*', $header));

    return substr_replace($header, sprintf("%06o\0 ", $checksum), self::CHECKSUM_OFFSET, self::CHECKSUM_SIZE);
  }

}
