<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Tests\Traits;

use AlexSkrypnyk\File\File;

/**
 * Creates a project that has a script in place of Drush.
 */
trait DrushTrait {

  /**
   * Create a script that prints a connection, as "drush sql:conf --all" does.
   *
   * It writes its arguments, directory and verbosity to "drush.json" in the
   * project. Like Drush, it prints nothing when it is quiet.
   */
  protected function drushCreate(string $directory, array $connection): void {
    $this->drushCreateScript($directory, sprintf(<<<'PHP'
      file_put_contents(__DIR__ . '/../../drush.json', json_encode(['arguments' => array_slice($argv, 1), 'directory' => getcwd(), 'pwd' => getenv('PWD'), 'verbosity' => getenv('SHELL_VERBOSITY')]));
      if ((int) getenv('SHELL_VERBOSITY') >= 0) {
        echo json_encode(%s, JSON_PRETTY_PRINT);
      }
      PHP, var_export(['default' => ['default' => $connection]], TRUE)));
  }

  /**
   * Create a script from PHP code.
   */
  protected function drushCreateScript(string $directory, string $code): void {
    $file = $directory . '/vendor/bin/drush';
    File::dump($file, "#!/usr/bin/env php\n<?php\n" . $code . "\n");
    chmod($file, 0755);
  }

}
