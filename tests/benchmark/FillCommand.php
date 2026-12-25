<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Tests\Benchmark;

use Random\Engine\Mt19937;
use Random\Randomizer;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Fills an empty database with made-up data in the tables of a Drupal site.
 *
 * The same size always gives the same data. The server multiplies a small set
 * of random texts, so the rows don't go through PHP.
 */
class FillCommand extends Command {

  use ConnectionTrait;

  /**
   * The number of rows that 1 statement inserts.
   */
  protected const int BATCH = 10000;

  /**
   * The number of different texts of each kind.
   */
  protected const int TEXTS = 500;

  /**
   * The size that the row counts in getTables() give, in gigabytes.
   */
  protected const int BASE_SIZE = 10;

  /**
   * Words of the texts. Some have characters that a dump has to escape.
   */
  protected const array WORDS = ['access', 'annual', "council's", 'community', 'health', 'report', 'service', '"open"', 'the', 'and', 'of', 'for', 'with', 'program', 'funding', 'über', 'café', 'research', 'policy', 'review', 'contact', 'education', 'transport', 'environment'];

  /**
   * {@inheritdoc}
   */
  protected function configure(): void {
    $this->setName('fill');
    $this->setDescription('Fill an empty database with made-up data');
    $this->addOption('size', NULL, InputOption::VALUE_REQUIRED, 'The size of the data and indexes in GB', (string) static::BASE_SIZE);
  }

  /**
   * {@inheritdoc}
   */
  protected function execute(InputInterface $input, OutputInterface $output): int {
    $size = $input->getOption('size');

    if (!is_numeric($size) || (float) $size <= 0) {
      throw new \InvalidArgumentException('The size must be a number greater than 0.');
    }

    $this->fill($this->connect(), (float) $size, $output);

    return Command::SUCCESS;
  }

  /**
   * Fill an empty database.
   *
   * @param \PDO $connection
   *   The connection to the database.
   * @param float $size
   *   The size of the data and indexes in gigabytes.
   * @param \Symfony\Component\Console\Output\OutputInterface $output
   *   The output for the name and the rows of each table.
   */
  public function fill(\PDO $connection, float $size, OutputInterface $output): void {
    if ($this->fetch($connection, 'SHOW TABLES') !== []) {
      throw new \RuntimeException(sprintf('The database "%s" is not empty.', $this->fetch($connection, 'SELECT DATABASE() AS name')[0]['name']));
    }

    $this->createSources($connection);

    foreach ($this->getTables() as $table => [$rows, $columns, $values]) {
      $rows = max(1, (int) round($rows * $size / static::BASE_SIZE));
      $output->writeln(sprintf('%s: %s rows', $table, number_format($rows)));
      $connection->exec(sprintf('CREATE TABLE %s (%s) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4', $table, $columns));

      for ($start = 0; $start < $rows; $start += static::BATCH) {
        $connection->exec(sprintf('INSERT INTO %s SELECT %s FROM (SELECT n + %d AS id FROM benchmark_numbers WHERE n <= %d) rows_to_add JOIN benchmark_texts ON text_id = id %% %d', $table, $values, $start, min(static::BATCH, $rows - $start), static::TEXTS));
      }

      $this->fetch($connection, 'ANALYZE TABLE ' . $table);
    }
  }

  /**
   * Create the temporary tables that the rows are made from.
   */
  protected function createSources(\PDO $connection): void {
    $connection->exec('CREATE TEMPORARY TABLE benchmark_numbers (n INT UNSIGNED PRIMARY KEY)');
    $connection->exec('INSERT INTO benchmark_numbers VALUES (' . implode('),(', range(1, static::BATCH)) . ')');

    $connection->exec('CREATE TEMPORARY TABLE benchmark_texts (text_id INT UNSIGNED PRIMARY KEY, word VARCHAR(50), summary TEXT, body MEDIUMTEXT, cache MEDIUMTEXT) DEFAULT CHARSET=utf8mb4');
    $statement = $connection->prepare('INSERT INTO benchmark_texts VALUES (?, ?, ?, ?, ?)');
    $randomizer = new Randomizer(new Mt19937(1));

    for ($id = 0; $id < static::TEXTS; $id++) {
      $statement->execute([
        $id,
        'word' . $id,
        $this->createText($randomizer, $randomizer->getInt(100, 500)),
        $this->createText($randomizer, $randomizer->getInt(500, 7500)),
        serialize(['#markup' => $this->createText($randomizer, $randomizer->getInt(5000, 30000)), '#cache' => ['max-age' => -1]]),
      ]);
    }
  }

  /**
   * Create a text of HTML paragraphs that has at least the given length.
   */
  protected function createText(Randomizer $randomizer, int $length): string {
    $text = '';

    while (strlen($text) < $length) {
      $words = [];

      for ($count = $randomizer->getInt(5, 60); $count > 0; $count--) {
        $words[] = static::WORDS[$randomizer->getInt(0, count(static::WORDS) - 1)];
      }

      $text .= '<p class="text">' . implode(' ', $words) . ".</p>\r\n";
    }

    return $text;
  }

  /**
   * Get the tables: the rows in 10 GB, the columns, and the values of a row.
   *
   * The columns and types are the ones that Drupal 11 creates. A value can use
   * "id", which is the number of the row, and the columns of the text that the
   * row has.
   *
   * @return array<string, array{int, string, string}>
   *   The tables, keyed by name.
   */
  protected function getTables(): array {
    $ascii = 'CHARACTER SET ascii';
    $field = sprintf('bundle VARCHAR(128) %1$s NOT NULL, deleted TINYINT NOT NULL, entity_id INT UNSIGNED NOT NULL, revision_id INT UNSIGNED NOT NULL, langcode VARCHAR(32) %1$s NOT NULL, delta INT UNSIGNED NOT NULL', $ascii);
    $body = $field . sprintf(', %%1$s_value LONGTEXT NOT NULL, %%1$s_summary LONGTEXT, %%1$s_format VARCHAR(255) %s DEFAULT NULL, PRIMARY KEY (entity_id, revision_id, deleted, delta, langcode), KEY bundle (bundle), KEY revision_id (revision_id)', $ascii);
    $cache = sprintf('cid VARCHAR(255) %1$s NOT NULL PRIMARY KEY, data LONGBLOB, expire BIGINT NOT NULL, created DECIMAL(14,3) NOT NULL, serialized SMALLINT NOT NULL, tags LONGTEXT, checksum VARCHAR(255) %1$s NOT NULL, KEY expire (expire), KEY created (created)', $ascii);
    $cache_values = "SHA2(id, 256), cache, -1, 1790000000.123, 1, 'config:system.site node_list rendered', '42'";

    return [
      'users_field_data' => [
        200000,
        sprintf('uid INT UNSIGNED NOT NULL, langcode VARCHAR(12) %s NOT NULL, name VARCHAR(60) NOT NULL, pass VARCHAR(255) DEFAULT NULL, mail VARCHAR(254) DEFAULT NULL, timezone VARCHAR(32) DEFAULT NULL, status TINYINT NOT NULL, created INT NOT NULL, access INT NOT NULL, login INT DEFAULT NULL, init VARCHAR(254) DEFAULT NULL, PRIMARY KEY (uid, langcode), KEY name (name), KEY mail (mail(191)), KEY access (access)', $ascii),
        "id, 'en', CONCAT('person', id), CONCAT('\$2y\$10\$', LEFT(SHA2(id, 256), 53)), CONCAT('person', id, '@mail.example'), 'Australia/Melbourne', 1, 1600000000 + id, 1700000000 + id, 1700000000 + id, CONCAT('person', id, '@mail.example')",
      ],
      'comment_field_data' => [
        800000,
        sprintf('cid INT UNSIGNED NOT NULL, comment_type VARCHAR(32) %1$s NOT NULL, langcode VARCHAR(12) %1$s NOT NULL, status TINYINT NOT NULL, uid INT UNSIGNED NOT NULL, entity_id INT UNSIGNED NOT NULL, subject VARCHAR(64), name VARCHAR(60) DEFAULT NULL, mail VARCHAR(254) DEFAULT NULL, homepage VARCHAR(255) DEFAULT NULL, hostname VARCHAR(128), created INT NOT NULL, thread VARCHAR(255) NOT NULL, PRIMARY KEY (cid, langcode), KEY entity (entity_id, status), KEY created (created)', $ascii),
        "id, 'comment', 'en', 1, id % 1000, id % 300000, LEFT(summary, 60), CONCAT('Visitor ', id), CONCAT('visitor', id, '@mail.example'), CONCAT('https://visitor', id, '.example'), '192.0.2.1', 1600000000 + id, '01/'",
      ],
      'comment__comment_body' => [
        800000,
        sprintf($body, 'comment_body'),
        "'comment', 0, id, id, 'en', 0, summary, NULL, 'basic_html'",
      ],
      'node_field_data' => [
        250000,
        sprintf('nid INT UNSIGNED NOT NULL, vid INT UNSIGNED NOT NULL, type VARCHAR(32) %1$s NOT NULL, langcode VARCHAR(12) %1$s NOT NULL, status TINYINT NOT NULL, uid INT UNSIGNED NOT NULL, title VARCHAR(255) NOT NULL, created INT NOT NULL, changed INT NOT NULL, promote TINYINT NOT NULL, sticky TINYINT NOT NULL, PRIMARY KEY (nid, langcode), KEY vid (vid), KEY title (title(191), type(4)), KEY created (created), KEY changed (changed)', $ascii),
        "id, id, 'page', 'en', 1, id % 1000, CONCAT('Page ', id, ' ', LEFT(summary, 50)), 1600000000 + id, 1700000000 + id, 0, 0",
      ],
      'node__body' => [
        250000,
        sprintf($body, 'body'),
        "'page', 0, id, id, 'en', 0, body, summary, 'full_html'",
      ],
      'node_revision__body' => [
        550000,
        sprintf($body, 'body'),
        "'page', 0, id % 250000, id, 'en', 0, body, summary, 'full_html'",
      ],
      'node__field_tags' => [
        1000000,
        $field . ', field_tags_target_id INT UNSIGNED NOT NULL, PRIMARY KEY (entity_id, deleted, delta, langcode), KEY field_tags_target_id (field_tags_target_id)',
        "'page', 0, id, id, 'en', 0, id % 5000",
      ],
      'path_alias' => [
        250000,
        sprintf('id INT UNSIGNED NOT NULL PRIMARY KEY, revision_id INT UNSIGNED, uuid VARCHAR(128) %1$s NOT NULL, langcode VARCHAR(12) %1$s NOT NULL, path VARCHAR(255), alias VARCHAR(255), status TINYINT NOT NULL, KEY alias (alias(50)), KEY path (path(50))', $ascii),
        "id, id, SHA2(id, 224), 'en', CONCAT('/node/', id), CONCAT('/section/page-', id), 1",
      ],
      'file_managed' => [
        300000,
        sprintf('fid INT UNSIGNED NOT NULL PRIMARY KEY, uuid VARCHAR(128) %1$s NOT NULL, langcode VARCHAR(12) %1$s NOT NULL, uid INT UNSIGNED, filename VARCHAR(255), uri VARCHAR(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL, filemime VARCHAR(255) %1$s, filesize BIGINT UNSIGNED, status TINYINT NOT NULL, created INT, changed INT NOT NULL, KEY uri (uri(191))', $ascii),
        "id, SHA2(id, 224), 'en', id % 1000, CONCAT('document-', id, '.pdf'), CONCAT('public://documents/document-', id, '.pdf'), 'application/pdf', id * 7, 1, 1600000000 + id, 1700000000 + id",
      ],
      'search_index' => [
        8000000,
        sprintf('word VARCHAR(50) NOT NULL, sid INT UNSIGNED NOT NULL, langcode VARCHAR(12) %1$s NOT NULL, type VARCHAR(64) %1$s NOT NULL, score FLOAT DEFAULT NULL, PRIMARY KEY (word, sid, langcode, type), KEY sid_type (sid, langcode, type)', $ascii),
        "word, id, 'en', 'node_search', id % 100 / 7",
      ],
      'webform_submission_data' => [
        5000000,
        sprintf('webform_id VARCHAR(32) %1$s NOT NULL, sid INT UNSIGNED NOT NULL, name VARCHAR(128) %1$s NOT NULL, property VARCHAR(128) %1$s NOT NULL, delta INT UNSIGNED NOT NULL, value MEDIUMTEXT NOT NULL, PRIMARY KEY (sid, name, property, delta), KEY webform_id (webform_id)', $ascii),
        "'contact', id, 'email', '', 0, CONCAT('person', id, '@mail.example')",
      ],
      'cache_render' => [30000, $cache, $cache_values],
      'cache_dynamic_page_cache' => [30000, $cache, $cache_values],
      'sessions' => [
        200000,
        sprintf('uid INT UNSIGNED NOT NULL, sid VARCHAR(128) %1$s NOT NULL PRIMARY KEY, hostname VARCHAR(128) %1$s NOT NULL, timestamp BIGINT NOT NULL, session LONGBLOB, KEY timestamp (timestamp), KEY uid (uid)', $ascii),
        "id, SHA2(id, 256), '192.0.2.1', 1700000000 + id, summary",
      ],
      'watchdog' => [
        1000000,
        sprintf('wid BIGINT NOT NULL PRIMARY KEY, uid INT UNSIGNED NOT NULL, type VARCHAR(64) %1$s NOT NULL, message LONGTEXT NOT NULL, variables LONGBLOB NOT NULL, severity TINYINT UNSIGNED NOT NULL, link TEXT, location TEXT NOT NULL, referer TEXT, hostname VARCHAR(128) %1$s NOT NULL, timestamp INT NOT NULL, KEY type (type), KEY uid (uid), KEY severity (severity)', $ascii),
        "id, id % 1000, 'page not found', '@uri', 'a:1:{s:4:\"@uri\";s:8:\"/missing\";}', 4, '', CONCAT('https://site.example/missing/', id), '', '192.0.2.1', 1700000000 + id",
      ],
    ];
  }

}
