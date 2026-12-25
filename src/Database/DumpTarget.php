<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Database;

/**
 * The file or stream that a dump is written to.
 *
 * A file gets its name only when the dump is complete. Until then, the dump is
 * in a temporary file in the same directory. Standard output, devices and pipes
 * are written directly.
 *
 * PHP warnings must be turned into exceptions while a target is in use.
 */
class DumpTarget {

  /**
   * Stream filters and their parameters, keyed by the "compress" setting.
   *
   * With the window size 31, zlib writes the gzip format.
   */
  protected const array FILTERS = [
    'gzip' => ['zlib.deflate', ['window' => 31]],
    'bzip2' => ['bzip2.compress', ['blocks' => 9]],
  ];

  /**
   * Removes the file in its first argument when its input ends.
   *
   * The signals that end the app also reach this script, because both are in
   * the same process group.
   */
  protected const string CLEANUP_SCRIPT = 'trap "" HUP INT QUIT TERM; read -r _; rm -f -- "$1"';

  /**
   * The open file.
   *
   * @var resource|null
   */
  protected mixed $file = NULL;

  /**
   * The stream that compresses the dump and writes it to the open file.
   *
   * @var resource|null
   */
  protected mixed $compressor = NULL;

  /**
   * The filter of the compressing stream.
   *
   * @var resource|null
   */
  protected mixed $filter = NULL;

  /**
   * The process that removes the temporary file if the app is stopped.
   *
   * @var resource|null
   */
  protected mixed $cleanupProcess = NULL;

  /**
   * The input of the cleanup process.
   *
   * @var resource|null
   */
  protected mixed $cleanupInput = NULL;

  /**
   * Path to the file to create, with links resolved.
   */
  protected string $target = '';

  /**
   * Path to the temporary file, or an empty string if there is none.
   */
  protected string $temporary = '';

  /**
   * Create a target.
   *
   * @param string $path
   *   Path to a file, or "php://stdout".
   */
  public function __construct(protected string $path) {
  }

  /**
   * Open the target.
   *
   * @param string $compression
   *   The value of the "compress" setting.
   *
   * @return string
   *   The name of the stream to write the dump to.
   */
  public function open(string $compression = 'none'): string {
    $is_direct = $this->path === 'php://stdout' || (file_exists($this->path) && !is_file($this->path));
    $this->file = $is_direct ? $this->openFile($this->path, 'wb') : $this->createTemporary();

    if (!isset(static::FILTERS[$compression])) {
      return DumpStream::add('dump', $this->file);
    }

    [$name, $parameters] = static::FILTERS[$compression];
    $this->compressor = $this->openFile(DumpStream::add('compressed', $this->file), 'wb');
    $this->filter = stream_filter_append($this->compressor, $name, STREAM_FILTER_WRITE, $parameters) ?: throw new \RuntimeException(sprintf('PHP cannot compress with %s.', $compression));

    return DumpStream::add('dump', $this->compressor);
  }

  /**
   * Finish a complete dump and give the file its name.
   */
  public function commit(): void {
    if ($this->file === NULL) {
      throw new \LogicException('The dump target is not open.');
    }

    if ($this->filter !== NULL) {
      // This writes the end of the compressed data.
      $filter = $this->filter;
      $this->filter = NULL;
      stream_filter_remove($filter);
    }

    if ($this->temporary === '') {
      return;
    }

    // Some file systems report a failed write only here.
    if (!fsync($this->file)) {
      throw new \RuntimeException(sprintf('Cannot write "%s" to the disk.', $this->path));
    }

    rename($this->temporary, $this->target);
    $this->temporary = '';
  }

  /**
   * Close the target. Without a commit, this removes the temporary file.
   */
  public function close(): void {
    // A warning here must not replace the error that ended the dump.
    set_error_handler(static fn(): bool => TRUE);

    try {
      DumpStream::removeAll();

      if ($this->temporary !== '') {
        unlink($this->temporary);
        $this->temporary = '';
      }

      if ($this->compressor !== NULL) {
        fclose($this->compressor);
        $this->compressor = NULL;
        $this->filter = NULL;
      }

      if ($this->file !== NULL) {
        fclose($this->file);
        $this->file = NULL;
      }

      if ($this->cleanupInput !== NULL) {
        fclose($this->cleanupInput);
        $this->cleanupInput = NULL;
      }

      if ($this->cleanupProcess !== NULL) {
        proc_close($this->cleanupProcess);
        $this->cleanupProcess = NULL;
      }
    }
    finally {
      restore_error_handler();
    }
  }

  /**
   * Create the temporary file next to the target.
   *
   * @return resource
   *   The open file.
   */
  protected function createTemporary(): mixed {
    // A rename would replace a link instead of the file that it points to.
    $target = is_link($this->path) ? realpath($this->path) : $this->path;

    if ($target === FALSE) {
      throw new \RuntimeException(sprintf('Cannot write "%s", because it is a link to a missing file.', $this->path));
    }

    $this->target = $target;
    $temporary = dirname($target) . '/.sanitizer-' . bin2hex(random_bytes(8)) . '.tmp';

    // The process starts first, so the file never exists without it.
    $this->startCleanup($temporary);
    $umask = umask(0177);

    try {
      $file = $this->openFile($temporary, 'xb');
    }
    finally {
      umask($umask);
    }

    $this->temporary = $temporary;

    return $file;
  }

  /**
   * Open a file for writing.
   *
   * @return resource
   *   The open file.
   */
  protected function openFile(string $path, string $mode): mixed {
    try {
      $file = fopen($path, $mode);
    }
    catch (\ErrorException $exception) {
      $reason = preg_replace('/^.*Failed to open stream: /s', '', $exception->getMessage());

      throw new \RuntimeException(sprintf('Cannot write "%s": %s.', $this->path, $reason), 0, $exception);
    }

    return $file ?: throw new \RuntimeException(sprintf('Cannot write "%s".', $this->path));
  }

  /**
   * Start the process that removes the temporary file if the app is stopped.
   *
   * It also covers signals that PHP can't handle, and needs no extension. The
   * export continues without it on a system that can't start it.
   */
  protected function startCleanup(string $temporary): void {
    if (!function_exists('proc_open')) {
      return;
    }

    $null = ['file', '/dev/null', 'w'];

    try {
      // The environment of the app can have the database password.
      $process = proc_open(['sh', '-c', static::CLEANUP_SCRIPT, 'sh', $temporary], [['pipe', 'r'], $null, $null], $pipes, NULL, ['PATH' => (string) getenv('PATH')]);
    }
    catch (\Throwable) {
      return;
    }

    if (is_resource($process)) {
      $this->cleanupProcess = $process;
      $this->cleanupInput = $pipes[0];
    }
  }

}
