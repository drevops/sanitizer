<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Tests\Unit;

use AlexSkrypnyk\PhpunitHelpers\Traits\EnvTrait;
use AlexSkrypnyk\PhpunitHelpers\UnitTestCase;
use DrevOps\Sanitizer\Input\VariableOption;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputDefinition;

/**
 * Unit test for the VariableOption class.
 */
#[CoversClass(VariableOption::class)]
final class VariableOptionTest extends UnitTestCase {

  use EnvTrait;

  protected function tearDown(): void {
    self::envUnset('SANITIZER_TEST_HOST');

    parent::tearDown();
  }

  #[DataProvider('dataProviderResolve')]
  public function testResolve(array $arguments, ?string $variable, ?string $expected): void {
    self::envUnset('SANITIZER_TEST_HOST');

    if ($variable !== NULL) {
      self::envSet('SANITIZER_TEST_HOST', $variable);
    }

    $option = new VariableOption('host', 'SANITIZER_TEST_HOST', 'The host');

    $this->assertSame($expected, $option->resolve(new ArrayInput($arguments, new InputDefinition([$option]))));
  }

  public static function dataProviderResolve(): \Iterator {
    yield 'neither' => [[], NULL, NULL];
    yield 'option only' => [['--host' => 'option'], NULL, 'option'];
    yield 'variable only' => [[], 'variable', 'variable'];
    yield 'option wins over the variable' => [['--host' => 'option'], 'variable', 'option'];
    yield 'empty variable' => [[], '', NULL];
    yield 'empty option' => [['--host' => ''], 'variable', ''];
    yield 'option "0"' => [['--host' => '0'], 'variable', '0'];
    yield 'variable "0"' => [[], '0', '0'];
  }

  public function testDescription(): void {
    $option = new VariableOption('host', 'SANITIZER_TEST_HOST', 'The host');

    $this->assertSame('The host [variable: SANITIZER_TEST_HOST]', $option->getDescription());
    $this->assertTrue($option->isValueRequired());
    $this->assertNull($option->getDefault());
  }

}
