<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Files;

use DrevOps\Sanitizer\Config\ConfigException;
use DrevOps\Sanitizer\Tar\TarHeader;

/**
 * A tar archive that a sanitized copy is written to as a stream.
 *
 * Only a complete archive has the 2 empty blocks at its end.
 */
class TarTarget implements TargetInterface {

  use FileCallTrait;

  /**
   * The most zero bytes to write at once.
   */
  protected const int CHUNK_SIZE = 1024 * 1024;

  /**
   * The open archive.
   *
   * @var resource|null
   */
  protected mixed $file = NULL;

  /**
   * Absolute path to the source, with links resolved.
   */
  protected string $source = '';

  /**
   * The last directory in the archive, relative to the source.
   */
  protected string $directory = '';

  /**
   * The time of every entry, as a Unix timestamp.
   */
  protected int $time = 0;

  /**
   * The number of files that were filled with zero bytes.
   */
  protected int $filledCount = 0;

  /**
   * Construct a target.
   *
   * @param string $path
   *   Path to a file, or "php://stdout".
   */
  public function __construct(protected string $path = 'php://stdout') {}

  /**
   * {@inheritdoc}
   */
  public function open(string $source): void {
    $this->source = $source;
    $this->directory = '';
    $this->filledCount = 0;
    $this->time = time();
    $this->file = $this->call('Cannot write the archive', fn(): mixed => fopen($this->path, 'wb'));

    if (stream_isatty($this->file)) {
      throw new ConfigException('Standard output is a terminal, which cannot show a tar archive. Name a target directory after the source, or send the output to a file or another program.');
    }
  }

  /**
   * {@inheritdoc}
   */
  public function getDirectory(): null {
    return NULL;
  }

  /**
   * {@inheritdoc}
   *
   * The files of a directory have to come before the files of the next one,
   * except those of the directories below it.
   */
  public function write(string $path, iterable $chunks, int $permissions, int $size): void {
    $this->writeDirectory(dirname($path));
    $this->writeHeader($path, $size, $permissions);
    $missing = $size;

    // The archive already has the size, so the content has to match it.
    foreach ($chunks as $chunk) {
      $chunk = substr($chunk, 0, $missing);
      $this->writeData($chunk);
      $missing -= strlen($chunk);

      if ($missing === 0) {
        break;
      }
    }

    if ($missing > 0) {
      $this->filledCount++;
    }

    while ($missing > 0) {
      $length = min($missing, self::CHUNK_SIZE);
      $this->writeData(str_repeat("\0", $length));
      $missing -= $length;
    }

    $this->writeData(TarHeader::createPadding($size));
  }

  /**
   * {@inheritdoc}
   */
  public function commit(): void {
    $this->writeData(TarHeader::createEnd());
  }

  /**
   * {@inheritdoc}
   */
  public function close(): void {
    if ($this->file !== NULL) {
      fclose($this->file);
      $this->file = NULL;
    }
  }

  /**
   * Get the number of files that got shorter while they were read.
   */
  public function getFilledCount(): int {
    return $this->filledCount;
  }

  /**
   * Write a directory, and the ones above it, if the archive has no entry yet.
   *
   * @param string $path
   *   The path of the directory, relative to the source.
   */
  protected function writeDirectory(string $path): void {
    // The walk never comes back to a directory that it has left. An entry is
    // missing only if the directory isn't the last one or above it.
    if ($path === '.' || str_starts_with($this->directory . '/', $path . '/')) {
      return;
    }

    $this->writeDirectory(dirname($path));
    // Without these permissions, unpacking the files of the directory can fail.
    $this->writeHeader($path . '/', 0, (int) @fileperms($this->source . '/' . $path) | 0700, TarHeader::TYPE_DIRECTORY);
    $this->directory = $path;
  }

  /**
   * Write the header of 1 entry.
   *
   * The root user unpacks permissions as they are, so the umask applies here.
   */
  protected function writeHeader(string $path, int $size, int $permissions, string $type = TarHeader::TYPE_FILE): void {
    $this->writeData(TarHeader::create($path, $size, $permissions & 0777 & ~umask(), $this->time, $type));
  }

  /**
   * Write all of the data to the archive.
   */
  protected function writeData(string $data): void {
    $file = $this->file ?? throw new \LogicException('The archive is not open.');

    $this->call('Cannot write the archive', static fn(): bool => fwrite($file, $data) === strlen($data));
  }

}
