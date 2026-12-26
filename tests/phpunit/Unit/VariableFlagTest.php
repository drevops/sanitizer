<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Tests\Unit;

use AlexSkrypnyk\PhpunitHelpers\Traits\EnvTrait;
use AlexSkrypnyk\PhpunitHelpers\UnitTestCase;
use DrevOps\Sanitizer\Config\ConfigException;
use DrevOps\Sanitizer\Input\VariableFlag;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputDefinition;

/**
 * Unit test for the VariableFlag class.
 */
#[CoversClass(VariableFlag::class)]
final class VariableFlagTest extends UnitTestCase {

  use EnvTrait;

  protected function tearDown(): void {
    self::envUnset('SANITIZER_TEST_FLAG');

    parent::tearDown();
  }

  #[DataProvider('dataProviderResolve')]
  public function testResolve(array $arguments, ?string $variable, ?bool $expected): void {
    self::envUnset('SANITIZER_TEST_FLAG');

    if ($variable !== NULL) {
      self::envSet('SANITIZER_TEST_FLAG', $variable);
    }

    if ($expected === NULL) {
      $this->expectException(ConfigException::class);
      $this->expectExceptionMessage('The "SANITIZER_TEST_FLAG" variable has to be "1" or "0".');
    }

    $option = new VariableFlag('flag', 'SANITIZER_TEST_FLAG', 'The flag');

    $this->assertSame($expected, $option->resolve(new ArrayInput($arguments, new InputDefinition([$option]))));
  }

  public static function dataProviderResolve(): \Iterator {
    yield 'neither' => [[], NULL, FALSE];
    yield 'option only' => [['--flag' => NULL], NULL, TRUE];
    yield 'negated option only' => [['--no-flag' => NULL], NULL, FALSE];
    yield 'variable "1"' => [[], '1', TRUE];
    yield 'variable "true"' => [[], 'true', TRUE];
    yield 'variable "0"' => [[], '0', FALSE];
    yield 'variable "false"' => [[], 'false', FALSE];
    yield 'empty variable' => [[], '', FALSE];
    yield 'option wins over the variable' => [['--flag' => NULL], '0', TRUE];
    yield 'negated option wins over the variable' => [['--no-flag' => NULL], '1', FALSE];
    yield 'unknown variable' => [[], 'maybe', NULL];
  }

  public function testDescription(): void {
    $option = new VariableFlag('flag', 'SANITIZER_TEST_FLAG', 'The flag');

    $this->assertSame('The flag [variable: SANITIZER_TEST_FLAG]', $option->getDescription());
    $this->assertFalse($option->acceptValue());
  }

}
