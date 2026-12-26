<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Tests\Unit\Dump;

use AlexSkrypnyk\PhpunitHelpers\UnitTestCase;
use DrevOps\Sanitizer\Database\Dump\Connection;
use Pdo\Mysql;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Unit test for the values of a connection.
 */
#[CoversClass(Connection::class)]
final class ConnectionTest extends UnitTestCase {

  #[DataProvider('dataProviderIsExposed')]
  public function testIsExposed(array $values, bool $expected): void {
    $this->assertSame($expected, Connection::isExposed($values + ['name' => 'site']));
  }

  public static function dataProviderIsExposed(): \Iterator {
    yield 'no host' => [[], FALSE];
    yield 'empty host' => [['host' => ''], FALSE];
    yield 'only a port' => [['port' => '3307'], FALSE];
    yield 'socket' => [['unix_socket' => '/run/mysqld.sock'], FALSE];

    foreach (['localhost', 'LocalHost', '127.0.0.1', '127.1.2.3', '::1', '[::1]', '0:0:0:0:0:0:0:1', '::ffff:127.0.0.1', 'localhost:3306', '127.0.0.1:3306', '[::1]:3306'] as $host) {
      yield 'this machine, ' . $host => [['host' => $host], FALSE];
    }

    foreach (['db', 'db.example.com', 'localhost.example.com', '127.0.0.1.example.com', '10.0.0.5', '0.0.0.0', '128.0.0.1', '::', '::2', '::ffff:10.0.0.5', '7f00::1', 'fe80::1', 'db:3306', '10.0.0.5:3306', '[::2]:3306', '::1:3306'] as $host) {
      yield 'other machine, ' . $host => [['host' => $host], TRUE];
    }

    $options = ['CA certificate' => Mysql::ATTR_SSL_CA, 'directory of CA certificates' => Mysql::ATTR_SSL_CAPATH, 'key' => Mysql::ATTR_SSL_KEY, 'certificate' => Mysql::ATTR_SSL_CERT, 'ciphers' => Mysql::ATTR_SSL_CIPHER];

    foreach ($options as $name => $option) {
      yield 'other machine, TLS with ' . $name => [['host' => 'db', 'driver_options' => [$option => 'value']], FALSE];
    }

    yield 'other machine, only a check of the certificate' => [['host' => 'db', 'driver_options' => [Mysql::ATTR_SSL_VERIFY_SERVER_CERT => FALSE]], TRUE];
  }

}
