<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Files;

/**
 * The place that a sanitized copy is written to.
 */
interface TargetInterface {

  /**
   * Check the target and prepare it for the first file.
   *
   * @param string $source
   *   Absolute path to the source, with links resolved.
   *
   * @throws \DrevOps\Sanitizer\Config\ConfigException
   *   When the target can't be used. Nothing is changed.
   * @throws \DrevOps\Sanitizer\Files\FilesException
   *   When the target can't be read or written.
   */
  public function open(string $source): void;

  /**
   * Get the directory that the copy is written to.
   *
   * @return string|null
   *   The absolute path, after open(). NULL when the copy isn't a directory.
   */
  public function getDirectory(): ?string;

  /**
   * Write 1 file, and the directories above it that aren't in the copy yet.
   *
   * @param string $path
   *   The path of the file, relative to the source.
   * @param iterable<string> $chunks
   *   The content.
   * @param int $permissions
   *   The permissions of the original. The umask applies to them.
   * @param int $size
   *   The size of the content before it is read, in bytes. The content can
   *   have another size, because the site can change the file at any time.
   *
   * @throws \DrevOps\Sanitizer\Files\FilesException
   *   When the content can't be read or written.
   */
  public function write(string $path, iterable $chunks, int $permissions, int $size): void;

  /**
   * Mark the copy as complete.
   */
  public function commit(): void;

  /**
   * Close the target. Without a commit, the copy is not usable.
   */
  public function close(): void;

}
