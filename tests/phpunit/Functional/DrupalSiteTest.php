<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Tests\Functional;

use AlexSkrypnyk\File\File;
use DrevOps\Sanitizer\Tests\Traits\DocumentationTrait;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Finder\Finder;
use Symfony\Component\Process\Process;
use Symfony\Component\Yaml\Yaml;

/**
 * Tests a sanitized copy of a real Drupal site.
 *
 * A dump has no personal data or credentials, and the site works with the copy.
 *
 * Every protected place of the site has its own mark, and the tests search for
 * the marks. The site is installed once, because an export only reads it.
 */
#[CoversNothing]
final class DrupalSiteTest extends FunctionalTestCase {

  use DocumentationTrait;

  /**
   * The columns that a rule of the preset protects.
   */
  protected const array PRESET_COLUMNS = [
    'comment_entity_statistics.last_comment_name',
    'comment_field_data.homepage',
    'comment_field_data.mail',
    'comment_field_data.name',
    'key_value.value',
    'users_field_data.init',
    'users_field_data.mail',
    'users_field_data.pass',
  ];

  /**
   * The tables that the preset exports without data.
   */
  protected const array PRESET_TABLES = ['batch', 'cache_*', 'config_snapshot', 'flood', 'key_value_expire', 'queue', 'search_dataset', 'search_index', 'search_total', 'sessions', 'watchdog'];

  /**
   * The columns with JSON and serialized data, which need a project's rules.
   */
  protected const array STRUCTURED_COLUMNS = ['config.data', 'user__field_profile.field_profile_value', 'users_data.value'];

  /**
   * The rules for the columns with JSON and serialized data.
   */
  protected const array STRUCTURED_RULES = [
    'tables' => [
      // The addresses that get notifications about updates of the site.
      'config' => ['columns' => ['data' => ['replace' => 'serializedData', 'values' => ['notification.emails.0' => ['replace' => 'setValue', 'value' => 'new@example.com']]]]],
      'user__field_profile' => ['columns' => ['field_profile_value' => ['replace' => 'jsonData', 'values' => ['contact.phone' => ['replace' => 'setValue', 'value' => 'new-phone']]]]],
      'users_data' => ['columns' => ['value' => ['replace' => 'serializedData', 'values' => ['contact.address' => ['replace' => 'setValue', 'value' => 'new-address']]]]],
    ],
  ];

  /**
   * The colors of the original photo and of a dummy image.
   */
  protected const array RED = [255, 0, 0];
  protected const array GREY = [204, 204, 204];

  /**
   * The name of the site's database. Empty until the site is installed.
   */
  protected static string $siteDatabase = '';

  /**
   * The connection that removes the site's database.
   */
  protected static ?\PDO $siteAdmin = NULL;

  /**
   * {@inheritdoc}
   */
  protected string $preset = 'drupal';

  protected function setUp(): void {
    parent::setUp();

    if (self::$siteDatabase === '') {
      $this->createSite('drupal');
      $this->installSite();
    }

    $this->processCwd = self::$siteDir;
    $this->databaseSource = self::$siteDatabase;
    $this->databaseAdmin->exec(sprintf("GRANT SELECT, SHOW VIEW ON `%s`.* TO '%s'@'%%'", $this->databaseSource, $this->databaseUser));
  }

  public static function tearDownAfterClass(): void {
    self::$siteAdmin?->exec(sprintf('DROP DATABASE IF EXISTS `%s`', self::$siteDatabase));
    self::$siteAdmin = NULL;
    self::$siteDatabase = '';

    parent::tearDownAfterClass();
  }

  /**
   * Test a complete dump.
   *
   * @param array<string, mixed> $rules
   *   The "db" section of the profile.
   * @param bool $has_file
   *   Whether to write the dump to a file.
   * @param list<string> $expected_leaks
   *   The columns that the rules leave as they are.
   */
  #[DataProvider('dataProviderNothingLeaks')]
  public function testNothingLeaks(array $rules, bool $has_file, array $expected_leaks): void {
    $this->exportSite($rules, $has_file);

    $this->assertProcessSuccessful();
    $dump = $has_file ? File::read(self::$sut . '/dumps/dump.sql') : $this->processGet()->getOutput();
    $this->assertDump($dump);
    $this->assertSame($expected_leaks, $this->findLeaks($dump));
    $this->assertSame([], $this->findLeaks($this->processGet()->getErrorOutput()));
    $this->assertNoLeaksInFiles($has_file ? ['dump.sql'] : []);
  }

  public static function dataProviderNothingLeaks(): \Iterator {
    yield 'all rules, file' => [self::STRUCTURED_RULES, TRUE, []];
    yield 'all rules, standard output' => [self::STRUCTURED_RULES, FALSE, []];
    // The marks that are left show that the search finds them.
    yield 'preset only' => [[], FALSE, self::STRUCTURED_COLUMNS];
  }

  #[DataProvider('dataProviderNothingLeaksFromFailedRun')]
  public function testNothingLeaksFromFailedRun(bool $has_file): void {
    // The new value of the first user is too long, after other tables are
    // written. The name of the anonymous user is empty.
    $this->exportSite(array_replace_recursive(self::STRUCTURED_RULES, ['tables' => ['users_field_data' => ['columns' => ['mail' => ['replace' => 'template', 'text' => str_repeat('a', 254) . '{name}']]]]]), $has_file);

    $this->assertSame(1, $this->processGet()->getExitCode());
    $this->assertProcessErrorOutputContains('The rule for "users_field_data.mail" gives a value that is too long for the column.');
    $this->assertSame([], $this->findLeaks($this->processGet()->getErrorOutput()));
    $dump = $this->processGet()->getOutput();
    $has_file ? $this->assertSame('', $dump) : $this->assertStringContainsString('INSERT INTO `comment_field_data`', $dump);
    $this->assertStringNotContainsString('-- Dump completed', $dump);
    $this->assertSame([], $this->findLeaks($dump));
    $this->assertNoLeaksInFiles([]);
  }

  public static function dataProviderNothingLeaksFromFailedRun(): \Iterator {
    yield 'file' => [TRUE];
    yield 'standard output' => [FALSE];
  }

  /**
   * Test that the search finds a leak when a rule is switched off.
   */
  #[DataProvider('dataProviderDisabledRuleLeaks')]
  public function testDisabledRuleLeaks(string $rule, string $expected_leak): void {
    [$table, $column] = explode('.', $rule) + [1 => ''];
    $disabled = $column === '' ? 'keep' : ['columns' => [$column => 'keep']];

    $this->exportSite(['tables' => [$table => $disabled] + self::STRUCTURED_RULES['tables']], FALSE);

    $this->assertProcessSuccessful();
    $this->assertContains($expected_leak, $this->findLeaks($this->processGet()->getOutput()));
  }

  public static function dataProviderDisabledRuleLeaks(): \Iterator {
    foreach (self::getMarkedPlaces() as $place) {
      // Drupal copies the name of the last commenter to the statistics.
      yield $place => [$place, $place === 'comment_entity_statistics.last_comment_name' ? 'comment_field_data.name' : $place];
    }
  }

  /**
   * Test that a new rule of the preset can't be left out of the leak tests.
   */
  public function testEveryPresetRuleHasMark(): void {
    /** @var array{tables: array<string, string|array{columns: array<string, mixed>}>} $preset */
    $preset = Yaml::parse(File::read(self::$root . '/resources/presets/drupal.yml'));
    $places = [];

    foreach ($preset['tables'] as $table => $rule) {
      $places = [...$places, ...(is_array($rule) ? array_map(static fn(string $column): string => $table . '.' . $column, array_keys($rule['columns'])) : [$table])];
    }

    $this->assertEqualsCanonicalizing(array_column(iterator_to_array(self::dataProviderDisabledRuleLeaks()), 0), [...$places, ...self::STRUCTURED_COLUMNS]);
  }

  /**
   * Test that Drupal works with a sanitized copy.
   *
   * @param array<string, mixed> $rules
   *   The "db" section of the profile.
   */
  #[DataProvider('dataProviderSiteWorks')]
  public function testSiteWorks(array $rules): void {
    $this->exportSite($rules, FALSE);
    $this->assertProcessSuccessful();
    $this->databaseExecute($this->databaseTarget, $this->processGet()->getOutput());
    $this->assertSame([['name' => 'Anonymous']], $this->databaseFetch($this->databaseTarget, 'SELECT last_comment_name AS name FROM comment_entity_statistics'));

    $this->runDrush($this->databaseTarget, ['updatedb:status', '--format=json']);
    $this->assertProcessOutputContains('sanitizer_test_update_11001');

    $this->runDrush($this->databaseTarget, ['updatedb', '--yes']);
    $this->runDrush($this->databaseTarget, ['updatedb:status', '--format=json']);
    $this->assertProcessOutputNotContains('sanitizer_test_update_11001');

    $this->runDrush($this->databaseTarget, ['cache:rebuild']);
    $this->runDrush($this->databaseTarget, ['config:status', '--format=json']);
    $this->runDrush($this->databaseTarget, ['core:cron']);

    $this->runDrush($this->databaseTarget, ['php:script', 'visit', '--script-path=' . $this->processCwd]);
    $this->assertProcessOutputContains(['Status: 200', 'Test article', 'Test comment text', 'Anonymous', 'Status report: 200', 'Cron page: 200', 'Link to cron: yes', 'Cron: 204', 'Private key: 74']);

    // Drupal can use the tables without rows again.
    $this->runDrush($this->databaseTarget, ['php:eval', "\\Drupal::queue('sanitizer_test')->createItem('new'); print \\Drupal::queue('sanitizer_test')->numberOfItems() . ' item, batch ' . \\Drupal::service('batch.storage')->getId();"]);
    $this->assertProcessOutputContains('1 item, batch ');
  }

  public static function dataProviderSiteWorks(): \Iterator {
    yield 'all rules' => [self::STRUCTURED_RULES];
    yield 'preset only' => [[]];
  }

  /**
   * Test that the pages of a sanitized site show the dummy images.
   *
   * @param string $map
   *   The files rules of the project.
   * @param bool $has_styles
   *   Whether the copy has the images that Drupal made from the originals.
   */
  #[DataProvider('dataProviderPagesShowDummyImages')]
  public function testPagesShowDummyImages(string $map, bool $has_styles): void {
    $this->exportSite(self::STRUCTURED_RULES, FALSE);
    $this->assertProcessSuccessful();
    $this->databaseExecute($this->databaseTarget, $this->processGet()->getOutput());

    $files = self::$siteDir . '/web/sites/default/files';
    $copy = self::$sut . '/files';
    $config = self::$sut . '/files.yml';
    File::dump($config, sprintf('{sanitizer: {profile: site}, profiles: {site: {preset: drupal, files: {map: %s}}}}', $map));
    $this->processRun(self::$root . '/' . self::PHAR, ['export', 'files', '--no-interaction', '--config=' . $config, '--cache-dir=' . self::$sut . '/cache', $files, $copy]);
    $this->assertProcessSuccessful();

    $photo = File::read($files . '/photo.png');
    $dummy = File::read($copy . '/photo.png');
    $this->assertStringContainsString(self::getMark('photo'), $photo);
    $this->assertStringNotContainsString(self::getMark('photo'), $dummy);
    $this->assertImage([300, 200], self::RED, $photo);

    $styles = glob($files . '/styles/thumbnail/public/photo.png*') ?: [];
    $this->assertCount(1, $styles);
    $this->assertImage([100, 67], self::RED, File::read($styles[0]));
    $style = substr($styles[0], strlen($files));
    $this->assertSame($has_styles, file_exists($copy . $style));

    $originals = self::$siteDir . '/original-files';
    rename($files, $originals);
    $server = NULL;

    try {
      File::copy($copy, $files);
      [$server, $url] = $this->startServer();

      $page = $this->fetch($server, $url . '/node/1');
      $this->assertStringContainsString('Test article', $page);

      if (!preg_match('/<a href="([^"]+)"[^>]*>\s*<img[^>]* src="([^"]+)"[^>]* alt="Test photo"/', $page, $matches)) {
        $this->fail('The page does not show the photo: ' . $page);
      }

      $photo_path = html_entity_decode($matches[1]);
      $style_path = html_entity_decode($matches[2]);
      $this->assertStringContainsString($style, $style_path);

      $served_photo = $this->fetch($server, $url . $photo_path);
      $this->assertImage([300, 200], self::GREY, $served_photo);
      $this->assertSame($dummy, $served_photo);

      $served_style = $this->fetch($server, $url . $style_path);
      $this->assertImage([100, 67], self::GREY, $served_style);
      $this->assertSame(File::read(($has_styles ? $copy : $files) . $style), $served_style);
    }
    finally {
      $server?->stop();
      File::remove($files);
      rename($originals, $files);
    }
  }

  public static function dataProviderPagesShowDummyImages(): \Iterator {
    yield 'preset only' => ['{}', TRUE];
    yield 'Drupal makes the styles again' => ["{'styles/**': exclude}", FALSE];
  }

  public function testQuickStart(): void {
    // The section ends at the next heading of the same level.
    $section = explode("\n## ", explode("\n## Quick start for Drupal\n", self::documentationRead('README.md'))[1] ?? '')[0];
    $configs = self::documentationBlocks($section, 'yaml');
    $commands = array_values(array_filter(array_map(trim(...), self::documentationBlocks($section, 'bash')), static fn(string $command): bool => str_starts_with($command, './sanitizer.phar ')));
    $this->assertCount(1, $configs);
    $this->assertCount(4, $commands);

    $files = array_map(fn(string $name): string => $this->processCwd . '/' . $name, ['sanitizer.phar', 'sanitizer.yml', 'dump.sql', 'files-copy']);
    [$phar, $config, $dump, $copy] = $files;

    try {
      File::copy(self::$root . '/' . self::PHAR, $phar);
      chmod($phar, 0755);
      File::dump($config, $configs[0]);

      foreach ($commands as $command) {
        $arguments = explode(' ', $command);
        $this->processRun(array_shift($arguments), $arguments, [], $this->getExportVariables());
        $this->assertProcessSuccessful();
        $this->assertSame([], $this->findLeaks($this->processGet()->getErrorOutput()));
      }

      // The site has fields with JSON and serialized data of its own.
      $this->assertSame(array_values(array_diff(self::STRUCTURED_COLUMNS, ['config.data'])), $this->findLeaks(File::read($dump)));
      $this->assertDirectoryExists($copy);

      $this->databaseLoad($this->databaseTarget, File::read($dump));
      $this->assertSame([['name' => 'user1', 'mail' => 'user+1@localhost.localdomain']], $this->databaseFetch($this->databaseTarget, 'SELECT name, mail FROM users_field_data WHERE uid = 1'));
      $this->runDrush($this->databaseTarget, ['cache:rebuild']);
      $this->runDrush($this->databaseTarget, ['user:login', '--no-browser']);
    }
    finally {
      File::remove($files);
    }
  }

  public function testPasswordStaysHidden(): void {
    // Drush can run this client, which saves its arguments. A real one can be
    // missing, or can end before the list of programs is read.
    $calls = self::$sut . '/client/calls.log';
    File::dump(self::$sut . '/client/mysql', "#!/bin/sh\necho \"\$@\" >> '" . $calls . "'\n");
    chmod(self::$sut . '/client/mysql', 0755);
    $variables = ['PATH' => self::$sut . '/client:' . getenv('PATH')] + $this->getExportVariables();

    $this->processRun('./vendor/bin/drush', ['sql:conf', '--show-passwords'], [], $variables);
    $this->assertProcessOutputContains($this->databasePassword);
    $this->assertStringContainsString($this->databasePassword, File::read($calls));
    File::remove($calls);

    $commands = array_values(array_filter(array_map(trim(...), self::documentationBlocks(self::documentationRead('README.md'), 'bash')), static fn(string $command): bool => str_contains($command, 'dump.sql') && str_contains($command, 'vendor/bin/')));
    $this->assertCount(1, $commands);
    File::dump($this->processCwd . '/dump.sql', "SELECT 1;\n");
    $this->processRun('bash', ['-c', $commands[0]], [], $variables);
    $this->assertProcessSuccessful();
    $this->assertStringContainsString('--defaults-file=', File::read($calls));
    $this->assertStringNotContainsString($this->databasePassword, File::read($calls));
    File::remove([$calls, $this->processCwd . '/dump.sql']);

    $this->writeConfig('{}');
    $process = new Process($this->getExportCommand(TRUE), $this->processCwd, $variables);
    $programs = '';
    $cleanup = 'rm -f -- "$1" sh ' . self::$sut . '/dumps/';

    // The export waits for the rows of this table in the middle of the dump, so
    // the list has every process that runs next to it.
    $this->databaseAdmin->exec(sprintf('LOCK TABLES `%s`.users_field_data WRITE', $this->databaseSource));

    try {
      $end = microtime(TRUE) + 20;
      $process->start();

      while ($process->isRunning()) {
        $programs .= (new Process(['ps', '-axww', '-o', 'args']))->mustRun()->getOutput();

        if (str_contains($programs, $cleanup) || microtime(TRUE) > $end) {
          $this->databaseAdmin->exec('UNLOCK TABLES');
        }

        usleep(5000);
      }
    }
    finally {
      $this->databaseAdmin->exec('UNLOCK TABLES');
      $process->stop(0);
    }

    $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());

    // These parts show that the list has the arguments of the app, Drush and
    // the process that removes the temporary file.
    foreach (['--config=' . self::$sut, '--show-passwords', $cleanup] as $argument) {
      $this->assertStringContainsString($argument, $programs);
    }

    $this->assertStringNotContainsString($this->databasePassword, $programs);
    $this->assertStringNotContainsString($this->databasePassword, $process->getOutput() . $process->getErrorOutput());
    $this->assertNoLeaksInFiles(['dump.sql'], self::STRUCTURED_COLUMNS);
  }

  /**
   * Assert the size of an image and the color of its corner.
   *
   * @param array{int, int} $size
   *   The width and height.
   * @param array{int, int, int} $color
   *   The red, green and blue.
   * @param string $content
   *   The content of the image.
   */
  protected function assertImage(array $size, array $color, string $content): void {
    $image = imagecreatefromstring($content);
    $this->assertInstanceOf(\GdImage::class, $image);
    $this->assertSame($size, [imagesx($image), imagesy($image)]);
    $corner = imagecolorsforindex($image, (int) imagecolorat($image, 0, 0));
    // The formats of image styles change colors a little.
    $this->assertEqualsWithDelta($color, [$corner['red'], $corner['green'], $corner['blue']], 5);
  }

  /**
   * Serve the site from the database that a test loaded.
   *
   * @return array{\Symfony\Component\Process\Process, string}
   *   The running server and its URL.
   */
  protected function startServer(): array {
    // The system picks a free port.
    $socket = stream_socket_server('tcp://127.0.0.1:0');
    $this->assertIsResource($socket);
    $address = (string) stream_socket_get_name($socket, FALSE);
    fclose($socket);

    $server = new Process([PHP_BINARY, '-S', $address, '.ht.router.php'], self::$siteDir . '/web', $this->getSiteVariables($this->databaseTarget, getenv('SANITIZER_TEST_DB_USER') ?: 'root', getenv('SANITIZER_TEST_DB_PASSWORD') ?: ''), NULL, NULL);
    $server->start();

    return [$server, 'http://' . $address];
  }

  /**
   * Get a page or a file from the server, and wait until the server is ready.
   */
  protected function fetch(Process $server, string $url): string {
    $context = stream_context_create(['http' => ['ignore_errors' => TRUE, 'timeout' => 60]]);
    $content = FALSE;

    for ($i = 0; $i < 100 && $content === FALSE && $server->isRunning(); $i++) {
      $content = @file_get_contents($url, FALSE, $context);

      if ($content === FALSE) {
        usleep(100000);
      }
    }

    $this->assertIsString($content, $server->getErrorOutput());
    $this->assertStringContainsString(' 200 ', (http_get_last_response_headers() ?? [''])[0], $url . "\n" . $server->getErrorOutput());

    return $content;
  }

  /**
   * Get every place that has a rule: a column, or a table without data.
   *
   * @return list<string>
   *   The places. A column has the name of its table before it.
   */
  protected static function getMarkedPlaces(): array {
    return [...self::PRESET_COLUMNS, ...self::PRESET_TABLES, ...self::STRUCTURED_COLUMNS];
  }

  /**
   * Get the mark of a place.
   *
   * It has only letters, so no kind of encoding or search index changes it.
   * Drupal shortens names of more than 20 characters on a page.
   */
  protected static function getMark(string $place): string {
    return 'mark' . strtr(substr(hash('sha256', $place), 0, 12), '0123456789', 'ghijklmnop');
  }

  /**
   * Find the places whose marks are in a text, as they are or in hexadecimal.
   *
   * @return list<string>
   *   The places.
   */
  protected function findLeaks(string $text): array {
    return array_values(array_filter(self::getMarkedPlaces(), static fn(string $place): bool => stripos($text, self::getMark($place)) !== FALSE || stripos($text, bin2hex(self::getMark($place))) !== FALSE));
  }

  /**
   * Assert that no file of the run or the site has the password or a mark.
   *
   * @param list<string> $dumps
   *   The names of the only files in the directory of the dump.
   * @param list<string> $expected_leaks
   *   The places whose marks can be in the files.
   */
  protected function assertNoLeaksInFiles(array $dumps, array $expected_leaks = []): void {
    $this->assertSame($dumps, array_values(array_diff(scandir(self::$sut . '/dumps') ?: [], ['.', '..'])));

    $files = (new Finder())->files()->ignoreDotFiles(FALSE)->in([self::$sut, (string) $this->processCwd])->exclude(['vendor', 'web/core']);

    foreach ($files as $file) {
      $content = $file->getContents();
      $this->assertStringNotContainsString($this->databasePassword, $content, $file->getPathname());
      $this->assertSame([], array_diff($this->findLeaks($content), $expected_leaks), $file->getPathname());
    }
  }

  /**
   * Export the site as the user that can only read.
   *
   * Drush gives the connection, and the app writes its messages in full.
   *
   * @param array<string, mixed> $rules
   *   The "db" section of the profile.
   * @param bool $has_file
   *   Whether to write the dump to a file.
   */
  protected function exportSite(array $rules, bool $has_file): void {
    $this->writeConfig($rules === [] ? '{}' : Yaml::dump($rules, 1));
    $command = $this->getExportCommand($has_file);
    $this->processRun((string) array_shift($command), $command, [], $this->getExportVariables());
  }

  /**
   * Get the command that exports the site.
   *
   * @return list<string>
   *   The path to the app and its arguments.
   */
  protected function getExportCommand(bool $has_file): array {
    File::mkdir(self::$sut . '/dumps');
    $command = [self::$root . '/' . self::PHAR, 'export', 'db', '-vvv', '--no-interaction', '--config=' . self::$sut . '/sanitizer.yml'];

    return $has_file ? [...$command, self::$sut . '/dumps/dump.sql'] : $command;
  }

  /**
   * Get the variables of an export.
   *
   * The app gets no connection, and the site gets the user that can only read.
   *
   * @return array<string, string>
   *   The variables.
   */
  protected function getExportVariables(): array {
    File::mkdir(self::$sut . '/system');

    return array_fill_keys(array_keys($this->getVariables()), '') + [
      // Files that the run leaves in these directories are searched too.
      'HOME' => self::$sut . '/system',
      'TMPDIR' => self::$sut . '/system',
    ] + $this->getSiteVariables($this->databaseSource, $this->databaseUser, $this->databasePassword);
  }

  /**
   * Get the variables that connect the site to a database.
   *
   * @return array<string, string>
   *   The variables, which "settings.php" of the site reads.
   */
  protected function getSiteVariables(string $database, string $user, string $password): array {
    return [
      'TEST_SITE_DB_HOST' => $this->databaseHost,
      'TEST_SITE_DB_PORT' => $this->databasePort,
      'TEST_SITE_DB_DATABASE' => $database,
      'TEST_SITE_DB_USER' => $user,
      'TEST_SITE_DB_PASSWORD' => $password,
    ];
  }

  /**
   * Run Drush of the site as the user that can change the database.
   */
  protected function runDrush(string $database, array $arguments): void {
    $this->processRun('./vendor/bin/drush', $arguments, [], $this->getSiteVariables($database, getenv('SANITIZER_TEST_DB_USER') ?: 'root', getenv('SANITIZER_TEST_DB_PASSWORD') ?: ''), 300, 300);
    $this->assertProcessSuccessful();
  }

  /**
   * Install the site and mark every place that has a rule.
   */
  protected function installSite(): void {
    $web = $this->processCwd . '/web';
    $this->copySettings();
    File::copy($this->processCwd . '/modules', $web . '/modules');

    $marks = array_combine(self::getMarkedPlaces(), array_map(self::getMark(...), self::getMarkedPlaces()));
    $database = $this->databaseCreate();

    // Drupal copies the address of the first user to its configuration.
    $this->runDrush($database, ['site:install', 'minimal', '--yes', '--account-mail=' . $marks['config.data'] . '@example.com', '--site-mail=site@example.com']);
    // The installer adds the values of the connection to the settings.
    $this->copySettings();
    $this->runDrush($database, ['recipe', 'core/recipes/article_comment']);
    $this->runDrush($database, ['recipe', 'core/recipes/content_search']);
    $this->runDrush($database, ['pm:install', '--yes', 'dblog,image,search_node,sanitizer_test']);
    $this->runDrush($database, ['php:script', 'seed', '--script-path=' . $this->processCwd, '--', json_encode($marks + ['photo' => self::getMark('photo')], JSON_THROW_ON_ERROR)]);

    foreach (self::PRESET_TABLES as $pattern) {
      $this->markTables($database, $pattern, $marks[$pattern]);
    }

    // The site is removed after the last test, and not after this one.
    $this->databaseNames = array_values(array_diff($this->databaseNames, [$database]));
    self::$siteDatabase = $database;
    self::$siteAdmin = $this->databaseAdmin;
  }

  /**
   * Copy the settings, which read the connection from variables, to the site.
   */
  protected function copySettings(): void {
    File::dump($this->processCwd . '/web/sites/default/settings.php', File::read($this->processCwd . '/settings.php'));
  }

  /**
   * Add a row to each table, with the mark in every column that can have it.
   */
  protected function markTables(string $database, string $pattern, string $mark): void {
    $columns = $this->databaseFetch($database, sprintf("SELECT TABLE_NAME AS name, COLUMN_NAME AS col FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME LIKE '%s' AND DATA_TYPE IN ('varchar', 'text', 'mediumtext', 'longtext', 'blob', 'mediumblob', 'longblob')", strtr($pattern, ['_' => '\\_', '*' => '%'])));
    $this->assertNotSame([], $columns, $pattern);
    $tables = [];

    foreach ($columns as $column) {
      $tables[$column['name']]['`' . $column['col'] . '`'] = "'" . $mark . "'";
    }

    $sql = "SET SESSION sql_mode = '';";

    foreach ($tables as $table => $values) {
      $sql .= sprintf('INSERT INTO `%s` (%s) VALUES (%s);', $table, implode(', ', array_keys($values)), implode(', ', $values));
    }

    $this->databaseExecute($database, $sql);
  }

}
