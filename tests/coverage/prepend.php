<?php

/**
 * @file
 * Saves the executed lines of an app that runs as a separate process.
 *
 * PHP includes this file before every script, so it must have no effect on
 * other scripts and never print anything.
 */

declare(strict_types=1);

use function pcov\collect;
use function pcov\start;
use function pcov\stop;
use function pcov\waiting;

(static function (): void {
  $root = dirname(__DIR__, 2);

  if (!extension_loaded('pcov') || realpath($_SERVER['SCRIPT_FILENAME'] ?? '') !== $root . '/bin/sanitizer') {
    return;
  }

  register_shutdown_function(static function () use ($root): void {
    stop();

    // Some tests limit the size of files. A warning would change the output
    // that they check.
    set_error_handler(static fn(): bool => TRUE);

    $files = array_filter(waiting(), static fn(string $file): bool => str_starts_with($file, $root . '/src/'));

    if ($files === []) {
      return;
    }

    $directory = $root . '/.logs/coverage';
    $path = $directory . '/process-' . bin2hex(random_bytes(8)) . '.json';
    $content = json_encode(collect(constant('pcov\inclusive'), $files), JSON_THROW_ON_ERROR);

    if (!is_dir($directory)) {
      mkdir($directory, 0777, TRUE);
    }

    if (file_put_contents($path, $content) !== strlen($content)) {
      unlink($path);
    }
  });

  start();
})();
