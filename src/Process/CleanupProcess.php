<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Process;

/**
 * Runs a shell script when the app ends, however it ends.
 *
 * It covers signals that PHP can't handle, and needs no extension.
 */
class CleanupProcess {

  /**
   * Waits until the input ends.
   *
   * It writes a line once a signal can't end it anymore.
   *
   * The signals that end the app also reach the script, because both are in the
   * same process group.
   */
  protected const string WAIT_SCRIPT = 'trap "" HUP INT QUIT TERM; echo; exec >/dev/null; read -r _; ';

  /**
   * The running process.
   *
   * @var resource|null
   */
  protected mixed $process = NULL;

  /**
   * The input of the process.
   *
   * @var resource|null
   */
  protected mixed $input = NULL;

  /**
   * Start the process. Does nothing on a system that can't start it.
   *
   * @param string $script
   *   The script to run at the end. It also runs after stop(), so it has to
   *   check whether there is anything to remove.
   * @param list<string> $arguments
   *   The arguments of the script, from "$1".
   */
  public function start(string $script, array $arguments): void {
    if (!function_exists('proc_open')) {
      return;
    }

    $null = ['file', '/dev/null', 'w'];
    $command = ['sh', '-c', static::WAIT_SCRIPT . $script, 'sh', ...$arguments];

    try {
      // The environment of the app can have the database password.
      $process = proc_open($command, [['pipe', 'r'], ['pipe', 'w'], $null], $pipes, NULL, ['PATH' => (string) getenv('PATH')]);
    }
    catch (\Throwable) {
      return;
    }

    if (is_resource($process)) {
      $this->process = $process;
      $this->input = $pipes[0];
      // A signal that arrives before the trap would end the process, so nothing
      // would remove the files.
      fgets($pipes[1]);
      fclose($pipes[1]);
    }
  }

  /**
   * End the input of the process and wait until its script is done.
   */
  public function stop(): void {
    if ($this->input !== NULL) {
      fclose($this->input);
      $this->input = NULL;
    }

    if ($this->process !== NULL) {
      proc_close($this->process);
      $this->process = NULL;
    }
  }

}
