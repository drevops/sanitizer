<?php

/**
 * @file
 * Removes the database server and the dumps of the playground.
 */

declare(strict_types=1);

use AlexSkrypnyk\File\File;
use Symfony\Component\Process\Process;

require_once __DIR__ . '/../vendor/autoload.php';

$process = new Process(['docker', 'compose', '--file', __DIR__ . '/compose.yml', 'down', '--volumes'], NULL, NULL, NULL, NULL);
$code = $process->run(static function (string $type, string $text): void {
  fwrite(STDERR, $text);
});

if ($code !== 0) {
  exit($code);
}

File::remove(__DIR__ . '/output');

echo 'Removed the database server and the dumps of the playground.' . PHP_EOL;
