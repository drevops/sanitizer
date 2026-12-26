<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Tests\Integration;

use AlexSkrypnyk\File\File;
use AlexSkrypnyk\PhpunitHelpers\Traits\EnvTrait;
use DrevOps\Sanitizer\Database\DrushConnection;
use DrevOps\Sanitizer\Database\ExportException;
use DrevOps\Sanitizer\Tests\Traits\DrushTrait;
use Pdo\Mysql;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Integration test for the DrushConnection class with a script as Drush.
 */
#[CoversClass(DrushConnection::class)]
final class DrushConnectionTest extends IntegrationTestCase {

  use DrushTrait;
  use EnvTrait;

  protected function tearDown(): void {
    self::envReset();

    parent::tearDown();
  }

  #[DataProvider('dataProviderFind')]
  public function testFind(array $values, array $expected): void {
    $this->drushCreate(self::$sut, $values);

    $this->assertSame($expected, (new DrushConnection())->find([self::$sut]));

    $this->drushCreateVersion15(self::$sut, $values);

    $this->assertSame($expected, (new DrushConnection())->find([self::$sut]));
  }

  public static function dataProviderFind(): \Iterator {
    $required = ['driver' => 'mysql', 'database' => 'site'];

    yield 'host' => [
      $required + ['username' => 'reader', 'password' => 'secret', 'host' => 'db', 'port' => '3307', 'prefix' => 'old_', 'pdo' => [1 => TRUE], 'namespace' => 'Drupal\mysql'],
      ['name' => 'site', 'user' => 'reader', 'password' => 'secret', 'host' => 'db', 'port' => '3307'],
    ];
    yield 'port as a number' => [$required + ['host' => 'db', 'port' => 3307], ['name' => 'site', 'host' => 'db', 'port' => '3307']];
    yield 'socket' => [
      $required + ['username' => 'reader', 'password' => 'secret', 'unix_socket' => '/run/mysql.sock'],
      ['name' => 'site', 'user' => 'reader', 'password' => 'secret', 'unix_socket' => '/run/mysql.sock'],
    ];
    yield 'socket wins over the host' => [$required + ['host' => '127.0.0.1', 'port' => '3306', 'unix_socket' => '/run/mysql.sock'], ['name' => 'site', 'unix_socket' => '/run/mysql.sock']];
    yield 'empty socket' => [$required + ['host' => 'db', 'unix_socket' => ''], ['name' => 'site', 'host' => 'db']];
    yield 'empty values' => [$required + ['username' => '', 'password' => NULL, 'host' => 'db', 'port' => ''], ['name' => 'site', 'host' => 'db']];
    yield 'password "0"' => [$required + ['password' => '0'], ['name' => 'site', 'password' => '0']];
    yield 'special characters in the password' => [$required + ['password' => " %env(A)% 'é\"\\/;\n"], ['name' => 'site', 'password' => " %env(A)% 'é\"\\/;\n"]];
    yield 'TLS options' => [
      $required + ['pdo' => [Mysql::ATTR_FOUND_ROWS => TRUE, Mysql::ATTR_SSL_CA => '/ca.pem', Mysql::ATTR_SSL_VERIFY_SERVER_CERT => FALSE]],
      ['name' => 'site', 'driver_options' => [Mysql::ATTR_SSL_CA => '/ca.pem', Mysql::ATTR_SSL_VERIFY_SERVER_CERT => FALSE]],
    ];
    yield 'options that the export does not need' => [$required + ['pdo' => [Mysql::ATTR_LOCAL_INFILE => FALSE, Mysql::ATTR_MULTI_STATEMENTS => FALSE, Mysql::ATTR_INIT_COMMAND => 'SET x = 1', Mysql::ATTR_SSL_KEY => NULL]], ['name' => 'site']];
    yield 'empty PDO options' => [$required + ['pdo' => []], ['name' => 'site']];
    yield 'MariaDB driver' => [['driver' => 'mariadb'] + $required, ['name' => 'site']];
    yield 'MySQLi driver' => [['driver' => 'mysqli'] + $required, ['name' => 'site']];
  }

  #[DataProvider('dataProviderRefusedOption')]
  public function testRefusedOption(int $option, mixed $value): void {
    $this->drushCreate(self::$sut, ['driver' => 'mysql', 'database' => 'site', 'pdo' => [$option => $value]]);

    try {
      (new DrushConnection())->find([self::$sut]);
      $this->fail('No exception was thrown.');
    }
    catch (ExportException $exception) {
      $this->assertStringStartsWith(sprintf('The database connection of the site has the PDO option %d, which cannot be read.', $option), $exception->getMessage());
      $this->assertStringNotContainsString('secret', $exception->getMessage());
    }
  }

  public static function dataProviderRefusedOption(): \Iterator {
    yield 'unknown option' => [1099, '/secret.pem'];
    yield 'path in an option that has none' => [Mysql::ATTR_SERVER_PUBLIC_KEY, '/secret.pem'];
    yield 'path in a flag' => [Mysql::ATTR_MULTI_STATEMENTS, '/secret.pem'];
    yield 'flag in place of a path' => [Mysql::ATTR_SSL_CA, FALSE];
    yield 'path in place of the check of the server' => [Mysql::ATTR_SSL_VERIFY_SERVER_CERT, '/secret.pem'];
  }

  public function testFindAfterWarnings(): void {
    $this->drushCreateScript(self::$sut, 'echo "\nWarning: {old} in settings.php\n", json_encode(["default" => ["default" => ["driver" => "mysql", "database" => "site", "init_commands" => ["mode" => "SET {x}"]]]], JSON_PRETTY_PRINT), "\n";');

    $this->assertSame(['name' => 'site'], (new DrushConnection())->find([self::$sut]));
  }

  public function testFindWithOtherConnections(): void {
    $this->drushCreateScript(self::$sut, 'echo json_encode(["old" => ["default" => ["driver" => "mysql", "database" => "old"]], "default" => ["replica" => ["driver" => "mysql", "database" => "replica"], "default" => ["driver" => "mysql", "database" => "site"]]]);');

    $this->assertSame(['name' => 'site'], (new DrushConnection())->find([self::$sut]));
  }

  public function testShellLauncher(): void {
    $file = self::$sut . '/vendor/bin/drush';
    File::dump($file, "#!/usr/bin/env sh\necho '{\"default\": {\"default\": {\"driver\": \"mysql\", \"database\": \"site\"}}}'\n");
    chmod($file, 0755);

    $this->assertSame(['name' => 'site'], (new DrushConnection())->find([self::$sut]));
  }

  public function testFindDirectory(): void {
    foreach (['first', 'second'] as $name) {
      $this->drushCreate(self::$sut . '/' . $name, ['driver' => 'mysql', 'database' => $name]);
    }

    File::mkdir(self::$sut . '/first/web');
    $drush = new DrushConnection();

    $this->assertSame(['name' => 'first'], $drush->find([self::$sut . '/first', self::$sut . '/second']));
    $this->assertSame(['name' => 'second'], $drush->find([self::$sut . '/missing', self::$sut . '/second']));
    $this->assertNull($drush->find([self::$sut . '/first/web', self::$sut]));
    $this->assertNull($drush->find([]));
  }

  public function testRun(): void {
    $this->drushCreate(self::$sut, ['driver' => 'mysql', 'database' => 'site']);
    (new DrushConnection())->find([self::$sut]);

    $this->assertSame([
      'arguments' => ['sql:conf', '--all', '--show-passwords', '--format=json', '--no-interaction'],
      'directory' => File::realpath(self::$sut),
      'pwd' => self::$sut,
      'verbosity' => FALSE,
    ], json_decode(File::read(self::$sut . '/drush.json'), TRUE));
  }

  public function testRunVersion15(): void {
    $this->drushCreateVersion15(self::$sut, ['driver' => 'mysql', 'database' => 'site']);
    (new DrushConnection())->find([self::$sut]);

    $this->assertSame([
      'arguments' => ['sql:connect', '--format=json', '--no-interaction'],
      'directory' => File::realpath(self::$sut),
      'verbosity' => FALSE,
    ], json_decode(File::read(self::$sut . '/dr.json'), TRUE));
  }

  #[DataProvider('dataProviderSiteVersion15')]
  public function testSiteVersion15(array $variables, string $sites_file, bool $is_refused): void {
    foreach (['DRUSH_OPTIONS_URI', 'DRUPAL_URI', 'DRUPAL_DEV_SITE_PATH'] as $name) {
      self::envSet($name, $variables[$name] ?? '');
    }

    $directory = self::$sut . '/project [1]';
    $this->drushCreateVersion15($directory, ['driver' => 'mysql', 'database' => 'site']);

    if ($sites_file !== '') {
      File::dump($directory . '/' . $sites_file, "<?php\n");
    }

    if ($is_refused) {
      $this->expectException(ExportException::class);
      $this->expectExceptionMessage('Drush 15 cannot select a site of a multisite by its address, so the database connection is unknown. Set the "DRUPAL_DEV_SITE_PATH" variable to the directory of the site, such as "sites/example.com".');
    }

    $this->assertSame(['name' => 'site'], (new DrushConnection())->find([$directory]));
  }

  public static function dataProviderSiteVersion15(): \Iterator {
    $address = 'https://second.example.com';

    yield 'one site with an address' => [['DRUSH_OPTIONS_URI' => $address, 'DRUPAL_URI' => $address], '', FALSE];
    yield 'multisite without an address' => [[], 'web/sites/sites.php', FALSE];
    yield 'multisite with an address for Drush' => [['DRUSH_OPTIONS_URI' => $address], 'web/sites/sites.php', TRUE];
    yield 'multisite with an address for Drupal' => [['DRUPAL_URI' => $address], 'docroot/sites/sites.php', TRUE];
    yield 'multisite in the root directory' => [['DRUPAL_URI' => $address], 'sites/sites.php', TRUE];
    yield 'multisite with a directory' => [['DRUSH_OPTIONS_URI' => $address, 'DRUPAL_DEV_SITE_PATH' => 'sites/second'], 'web/sites/sites.php', FALSE];
  }

  public function testMultisiteWithOlderDrush(): void {
    self::envSet('DRUSH_OPTIONS_URI', 'https://second.example.com');
    $this->drushCreate(self::$sut, ['driver' => 'mysql', 'database' => 'site']);
    File::dump(self::$sut . '/web/sites/sites.php', "<?php\n");

    $this->assertSame(['name' => 'site'], (new DrushConnection())->find([self::$sut]));
  }

  public function testOlderDrushNextToDrupalLauncher(): void {
    $this->drushCreate(self::$sut, ['driver' => 'mysql', 'database' => 'site']);
    $this->drushCreateScript(self::$sut, 'exit(1);', 'dr');

    $this->assertSame(['name' => 'site'], (new DrushConnection())->find([self::$sut]));
  }

  public function testFailureOfOlderDrushNextToDrupalLauncher(): void {
    $this->drushCreateVersion15(self::$sut, ['driver' => 'mysql', 'database' => 'other_site']);
    $this->drushCreateScript(self::$sut, 'fwrite(STDERR, "secret"); exit(1);');

    try {
      (new DrushConnection())->find([self::$sut]);
      $this->fail('No exception was thrown.');
    }
    catch (ExportException $exception) {
      $this->assertStringStartsWith('Drush failed with the exit code 1,', $exception->getMessage());
      $this->assertFileDoesNotExist(self::$sut . '/dr.json');
    }
  }

  #[DataProvider('dataProviderFailureVersion15')]
  public function testFailureVersion15(string $code, string $expected_problem): void {
    $this->drushCreateScript(self::$sut, 'fwrite(STDERR, "Instead of calling drush, call dr."); exit(3);');
    $this->drushCreateScript(self::$sut, $code, 'dr');

    $this->expectException(ExportException::class);
    $this->expectExceptionMessage(sprintf('Drush %s, so the database connection is unknown. To see why, run "vendor/bin/drush sql:conf --all", or "vendor/bin/dr sql:connect --format=json" for Drush 15, in "%s".', $expected_problem, self::$sut));

    (new DrushConnection())->find([self::$sut]);
  }

  public static function dataProviderFailureVersion15(): \Iterator {
    yield 'both fail' => ['echo "secret"; exit(1);', 'failed with the exit code 3'];
    yield 'no connection' => ['echo "secret";', 'did not return a connection'];
    yield 'SQLite' => ['echo \'{"driver": "sqlite", "database": "secret"}\';', 'did not return a connection to a MySQL or MariaDB database'];
  }

  #[DataProvider('dataProviderFailure')]
  public function testFailure(string $code, string $expected_problem): void {
    $this->drushCreateScript(self::$sut, $code);

    try {
      (new DrushConnection())->find([self::$sut]);
      $this->fail('No exception was thrown.');
    }
    catch (ExportException $exception) {
      $this->assertSame(sprintf('Drush %s, so the database connection is unknown. To see why, run "vendor/bin/drush sql:conf --all" in "%s".', $expected_problem, self::$sut), $exception->getMessage());
      $this->assertNotInstanceOf(\Throwable::class, $exception->getPrevious());
    }
  }

  public static function dataProviderFailure(): \Iterator {
    yield 'error' => ['echo "secret"; fwrite(STDERR, "secret"); exit(3);', 'failed with the exit code 3'];
    yield 'no output' => ['', 'did not return a connection'];
    yield 'text' => ['echo "secret";', 'did not return a connection'];
    yield 'incomplete JSON' => ['echo \'{"password": "secret"\';', 'did not return a connection'];
    yield 'JSON text' => ['echo \'"secret"\';', 'did not return a connection'];
    yield 'empty list' => ['echo "[]";', 'did not return a connection'];
    yield 'empty map' => ['echo "{}";', 'did not return a connection'];
    yield 'text in place of the targets' => ['echo \'{"default": "secret"}\';', 'did not return a connection'];
    yield 'no default connection' => ['echo \'{"old": {"default": {"driver": "mysql", "database": "secret"}}}\';', 'did not return a connection'];
    yield 'no default target' => ['echo \'{"default": {"replica": {"driver": "mysql", "database": "secret"}}}\';', 'did not return a connection'];
    yield 'empty connection' => ['echo \'{"default": {"default": {}}}\';', 'did not return a connection to a MySQL or MariaDB database'];
    yield 'SQLite' => ['echo \'{"default": {"default": {"driver": "sqlite", "database": "site.sqlite"}}}\';', 'did not return a connection to a MySQL or MariaDB database'];
    yield 'no database name' => ['echo \'{"default": {"default": {"driver": "mysql", "password": "secret"}}}\';', 'did not return a database name'];
  }

  public function testTimeout(): void {
    $this->drushCreateScript(self::$sut, 'sleep(30);');
    $drush = new class() extends DrushConnection {

      protected const int TIMEOUT = 1;

    };

    $this->expectException(ExportException::class);
    $this->expectExceptionMessage('Drush did not start or did not finish');
    $drush->find([self::$sut]);
  }

}
