<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Tests\Integration;

use AlexSkrypnyk\File\File;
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

  #[DataProvider('dataProviderFind')]
  public function testFind(array $values, array $expected): void {
    $this->drushCreate(self::$sut, $values);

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
    yield 'empty PDO options' => [$required + ['pdo' => []], ['name' => 'site']];
    yield 'MariaDB driver' => [['driver' => 'mariadb'] + $required, ['name' => 'site']];
    yield 'MySQLi driver' => [['driver' => 'mysqli'] + $required, ['name' => 'site']];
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

  #[DataProvider('dataProviderFailure')]
  public function testFailure(string $code, string $expected_problem): void {
    $this->drushCreateScript(self::$sut, $code);

    try {
      (new DrushConnection())->find([self::$sut]);
      $this->fail('No exception was thrown.');
    }
    catch (ExportException $exception) {
      $this->assertSame(sprintf('Drush %s, so the database connection is unknown. To see why, run "vendor/bin/drush sql:conf" in "%s".', $expected_problem, self::$sut), $exception->getMessage());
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
