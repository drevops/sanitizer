<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Dummy;

use DrevOps\Sanitizer\Tar\TarHeader;

/**
 * Creates a small tar archive.
 */
class TarFile {

  /**
   * Create an archive with 1 file.
   *
   * @param string $name
   *   Name of the file.
   * @param string $content
   *   Content of the file.
   */
  public function create(string $name, string $content): string {
    return TarHeader::create($name, strlen($content)) . $content . TarHeader::createPadding(strlen($content)) . TarHeader::createEnd();
  }

}
