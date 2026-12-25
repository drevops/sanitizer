<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Playground;

use AlexSkrypnyk\File\File;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\SingleCommandApplication;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Process\Process;

/**
 * Shows how Sanitizer changes the rows of a small database, step by step.
 *
 * The server and the dumps stay in place after a run. Every method that takes
 * tables gets the columns to show, keyed by table. The first column identifies
 * the row.
 */
class Scenario extends SingleCommandApplication {

  /**
   * The start of every Docker Compose command.
   */
  protected const string COMPOSE = 'docker compose --file playground/compose.yml';

  /**
   * The password of the database user "root".
   */
  protected const string PASSWORD = 'root';

  /**
   * The directory for the dumps, relative to the project root.
   */
  protected const string OUTPUT = 'playground/output';

  /**
   * The style of the output.
   */
  protected SymfonyStyle $io;

  /**
   * The Sanitizer program, relative to the project root.
   */
  protected string $program = 'bin/sanitizer';

  /**
   * The port of the database server on this machine.
   */
  protected string $port = '';

  /**
   * Whether to wait for the Enter key between the steps.
   */
  protected bool $pauses = FALSE;

  /**
   * The number of the current step.
   */
  protected int $step = 0;

  /**
   * Construct a scenario.
   *
   * @param string $directory
   *   The directory of the scenario, which has its "sanitizer.yml".
   * @param string $title
   *   The title.
   * @param string $summary
   *   What the scenario shows.
   */
  public function __construct(protected string $directory, protected string $title, protected string $summary) {
    parent::__construct('playground');

    $this->setDescription($summary);
    $this->addOption('phar', NULL, InputOption::VALUE_NONE, 'Run dist/sanitizer.phar in place of bin/sanitizer');
  }

  /**
   * Start the server and run the steps of the scenario.
   *
   * @param \Closure(self): void $steps
   *   The steps.
   */
  public function play(\Closure $steps): void {
    $this->setCode(function (InputInterface $input, OutputInterface $output) use ($steps): int {
      $this->io = new SymfonyStyle($input, $output);
      $this->pauses = $input->isInteractive() && stream_isatty(STDIN);

      if ($input->getOption('phar')) {
        $this->program = 'dist/sanitizer.phar';
      }

      if (!is_file($this->getRoot() . '/' . $this->program)) {
        throw new \RuntimeException(sprintf('The file "%s" does not exist. To build it, run "composer build".', $this->program));
      }

      $this->io->title($this->title);
      $this->io->text($this->summary);

      $this->startStep('Start the database server');
      $this->runCommand(static::COMPOSE . ' up --detach --wait');
      $this->port = $this->findPort();

      $steps($this);

      $this->io->section('Done');
      $this->io->text([
        'The databases and the dumps in ' . static::OUTPUT . ' stay in place. To look at the databases, run:',
        '  ' . static::COMPOSE . ' exec --env MYSQL_PWD=' . static::PASSWORD . ' database mysql',
        'To remove everything the playground made, run:',
        '  php playground/clean.php',
      ]);

      return Command::SUCCESS;
    });

    $this->run();
  }

  /**
   * Replace a database with the given data and show its rows.
   *
   * @param string $database
   *   The name of the database.
   * @param string $sql
   *   The statements that create and fill the tables.
   * @param array<string, non-empty-list<string>> $tables
   *   The columns to show, keyed by table.
   */
  public function fill(string $database, string $sql, array $tables): void {
    $this->startStep(sprintf('Fill the database "%s" with invented data', $database));
    $this->createDatabase($database);

    $statement = $this->connect($database)->query($sql);

    // An error in a later statement is thrown only when its result is read.
    do {
      $has_result = $statement instanceof \PDOStatement && $statement->nextRowset();
    } while ($has_result);

    foreach ($tables as $table => $columns) {
      $rows = array_map(fn(array $row): array => array_map($this->format(...), $row), $this->fetchRows($database, $table, $columns) ?? []);
      $this->io->text(sprintf('<comment>%s</comment>', $table));
      $this->io->table($columns, $rows);
    }
  }

  /**
   * Show the configuration file of the scenario.
   */
  public function showRules(): void {
    $this->startStep('Read the rules in ' . $this->getConfig());
    $this->io->writeln(OutputFormatter::escape(File::read($this->getRoot() . '/' . $this->getConfig())));
  }

  /**
   * Check the rules against a database.
   *
   * @param string $title
   *   The title of the step.
   * @param string $database
   *   The name of the database.
   * @param list<string> $options
   *   More options of the command.
   * @param int $expected_code
   *   The exit code that the command must have.
   */
  public function check(string $title, string $database, array $options = [], int $expected_code = 0): void {
    $this->startStep($title);
    $this->runCommand($this->getSanitizerCommand('check db', $database, $options), $expected_code);
  }

  /**
   * Export a database, load the dump and show the rows beside the originals.
   *
   * @param string $database
   *   The name of the database.
   * @param array<string, non-empty-list<string>> $tables
   *   The columns to show, keyed by table.
   * @param list<string> $options
   *   More options of the command.
   */
  public function sanitize(string $database, array $tables, array $options = []): void {
    $copy = $database . '_sanitized';
    $dump = static::OUTPUT . '/' . $database . '.sql';

    $this->startStep(sprintf('Export a sanitized dump of "%s"', $database));
    File::mkdir($this->getRoot() . '/' . static::OUTPUT);
    $this->runCommand($this->getSanitizerCommand('export db', $database, [...$options, $dump]));

    $this->startStep(sprintf('Load the dump into a second database, "%s"', $copy));
    $this->createDatabase($copy);
    $this->runCommand(sprintf('%s exec -T --env MYSQL_PWD=%s database mysql %s < %s', static::COMPOSE, static::PASSWORD, $copy, $dump));

    $this->startStep('Compare the rows');
    $this->io->text('Values that changed are green.');

    foreach ($tables as $table => $columns) {
      $this->io->text(sprintf('<comment>%s</comment>', $table));
      $this->io->table([$columns[0], 'Column', 'Before', 'After'], $this->compareRows($database, $copy, $table, $columns));
    }
  }

  /**
   * Get the lines that compare the rows of a table with their copies.
   *
   * @param string $database
   *   The original database.
   * @param string $copy
   *   The database with the sanitized copy.
   * @param string $table
   *   The table.
   * @param non-empty-list<string> $columns
   *   The columns to compare. The first one identifies the row.
   *
   * @return list<list<string>>
   *   The key, column, original value and new value of each line.
   */
  protected function compareRows(string $database, string $copy, string $table, array $columns): array {
    $key = $columns[0];
    $copies = $this->fetchRows($copy, $table, $columns);
    $missing = $copies === NULL ? '(no table)' : '(no row)';
    $copies = array_column($copies ?? [], NULL, $key);
    $lines = [];

    foreach ($this->fetchRows($database, $table, $columns) ?? [] as $row) {
      $id = (string) $row[$key];

      foreach (array_slice($columns, 1) as $column) {
        $before = $this->format($row[$column]);
        $after = isset($copies[$id]) ? $this->format($copies[$id][$column]) : $missing;
        $after = $after === $before ? $after : sprintf('<info>%s</info>', $after);
        $lines[] = [$this->format($id), $column, $before, $after];
      }
    }

    return $lines;
  }

  /**
   * Get rows of a table, sorted by their first column.
   *
   * @param string $database
   *   The database.
   * @param string $table
   *   The table.
   * @param non-empty-list<string> $columns
   *   The columns.
   *
   * @return list<array<string, scalar|null>>|null
   *   The rows, keyed by column, or NULL when the table does not exist.
   */
  protected function fetchRows(string $database, string $table, array $columns): ?array {
    $connection = $this->connect($database);
    $statement = $connection->prepare('SELECT 1 FROM information_schema.tables WHERE table_schema = ? AND table_name = ?');
    $statement->execute([$database, $table]);

    if ($statement->fetchColumn() === FALSE) {
      return NULL;
    }

    $statement = $connection->prepare(sprintf('SELECT `%s` FROM `%s` ORDER BY 1', implode('`, `', $columns), $table));
    $statement->execute();

    /** @var list<array<string, scalar|null>> $rows */
    $rows = $statement->fetchAll(\PDO::FETCH_ASSOC);

    return $rows;
  }

  /**
   * Format a database value for the terminal.
   */
  protected function format(string|int|float|bool|null $value): string {
    return match ($value) {
      NULL => 'NULL',
      '' => '(empty)',
      default => OutputFormatter::escape((string) $value),
    };
  }

  /**
   * Create an empty database, and remove the one of an earlier run.
   */
  protected function createDatabase(string $name): void {
    $connection = $this->connect();
    $connection->exec(sprintf('DROP DATABASE IF EXISTS `%s`', $name));
    $connection->exec(sprintf('CREATE DATABASE `%s` CHARACTER SET utf8mb4', $name));
  }

  /**
   * Connect to the server.
   */
  protected function connect(string $database = ''): \PDO {
    return new \PDO(sprintf('mysql:host=127.0.0.1;port=%s;dbname=%s;charset=utf8mb4', $this->port, $database), 'root', static::PASSWORD);
  }

  /**
   * Find the port that Docker picked for the server.
   */
  protected function findPort(): string {
    $process = Process::fromShellCommandline(static::COMPOSE . ' port database 3306', $this->getRoot());
    $process->mustRun();

    return substr((string) strrchr(trim($process->getOutput()), ':'), 1);
  }

  /**
   * Get a Sanitizer command that uses the rules of the scenario.
   *
   * @param string $name
   *   The name of the command.
   * @param string $database
   *   The name of the database.
   * @param list<string> $arguments
   *   More arguments.
   */
  protected function getSanitizerCommand(string $name, string $database, array $arguments): string {
    $arguments = [
      '--config=' . $this->getConfig(),
      '--host=127.0.0.1',
      '--port=' . $this->port,
      '--user=root',
      '--database=' . $database,
      ...$arguments,
    ];

    $quote = static fn(string $argument): string => preg_match('~^[\w./=,-]+$~D', $argument) === 1 ? $argument : escapeshellarg($argument);

    return sprintf('SANITIZER_DB_PASSWORD=%s %s %s %s', static::PASSWORD, $this->program, $name, implode(' ', array_map($quote, $arguments)));
  }

  /**
   * Print a shell command, run it in the project root and check its exit code.
   */
  protected function runCommand(string $command, int $expected_code = 0): void {
    $this->io->writeln(['<info>$ ' . OutputFormatter::escape($command) . '</info>', '']);

    // The variables of the user would change what Sanitizer does.
    $variables = array_filter(array_keys(getenv()), static fn(string $name): bool => str_starts_with($name, 'SANITIZER_'));
    $process = Process::fromShellCommandline($command, $this->getRoot(), array_fill_keys($variables, FALSE), NULL, NULL);
    $code = $process->run(fn(string $type, string $text) => $this->io->write($text, FALSE, OutputInterface::OUTPUT_RAW));

    $this->io->writeln(['', 'Exit code: ' . $code]);

    if ($code !== $expected_code) {
      throw new \RuntimeException(sprintf('The command ended with exit code %d. Expected: %d.', $code, $expected_code));
    }
  }

  /**
   * Print the title of the next step, after a pause.
   */
  protected function startStep(string $title): void {
    if ($this->step > 0) {
      $this->pause();
    }

    $this->step++;
    $this->io->section(sprintf('Step %d: %s', $this->step, $title));
  }

  /**
   * Wait for the Enter key, unless nobody can press it.
   */
  protected function pause(): void {
    if ($this->pauses) {
      $this->io->newLine();
      $this->io->write('Press Enter to continue.');
      fgets(STDIN);
    }
  }

  /**
   * Get the configuration file of the scenario, relative to the project root.
   */
  protected function getConfig(): string {
    return 'playground/' . basename($this->directory) . '/sanitizer.yml';
  }

  /**
   * Get the project root.
   */
  protected function getRoot(): string {
    return dirname(__DIR__);
  }

}
