<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Tests\Unit\Replacement;

use AlexSkrypnyk\PhpunitHelpers\UnitTestCase;
use DrevOps\Sanitizer\Database\Replacement\JsonData;
use DrevOps\Sanitizer\Database\Replacement\Keep;
use DrevOps\Sanitizer\Database\Replacement\PathNode;
use DrevOps\Sanitizer\Database\Replacement\RandomizeNumber;
use DrevOps\Sanitizer\Database\Replacement\SerializedData;
use DrevOps\Sanitizer\Database\Replacement\SetNull;
use DrevOps\Sanitizer\Database\Replacement\SetValue;
use DrevOps\Sanitizer\Database\Replacement\StructuredData;
use DrevOps\Sanitizer\Database\Replacement\Template;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Unit test for replacing values inside JSON and serialized PHP.
 */
#[CoversClass(JsonData::class)]
#[CoversClass(PathNode::class)]
#[CoversClass(SerializedData::class)]
#[CoversClass(StructuredData::class)]
final class StructuredDataTest extends UnitTestCase {

  #[DataProvider('dataProviderJson')]
  public function testJson(array $replacements, string $value, string $expected, int $expected_emptied = 0): void {
    $replacement = new JsonData($replacements);

    $this->assertSame($expected, $replacement->replace($value, ['7']));
    $this->assertSame($expected_emptied, $replacement->getEmptiedCount());
  }

  public static function dataProviderJson(): \Iterator {
    $new = new SetValue('new');

    yield 'value' => [['email' => $new], '{"email":"real","id":1}', '{"email":"new","id":1}'];
    yield 'nested value' => [['a.b' => $new], '{"a":{"b":"real","c":"real"}}', '{"a":{"b":"new","c":"real"}}'];
    yield 'item of a list' => [['a.1' => $new], '{"a":["x","real"]}', '{"a":["x","new"]}'];
    yield 'list at the top' => [['0' => $new], '["real","x"]', '["new","x"]'];
    yield 'map with numbers as keys' => [['a.0' => $new], '{"a":{"0":"real"}}', '{"a":{"0":"new"}}'];
    yield 'everything below a path' => [['a' => $new], '{"a":{"b":"real","c":[1,{"d":true}],"e":null}}', '{"a":{"b":"new","c":["new",{"d":"new"}],"e":null}}'];
    yield 'longest path wins' => [['a' => $new, 'a.b' => new Keep()], '{"a":{"b":{"x":"kept"},"c":"real"}}', '{"a":{"b":{"x":"kept"},"c":"new"}}'];
    yield 'longest path wins, other order' => [['a.b' => new Keep(), 'a' => $new], '{"a":{"b":{"x":"kept"},"c":"real"}}', '{"a":{"b":{"x":"kept"},"c":"new"}}'];
    yield 'NULL stays' => [['a' => $new], '{"a":null}', '{"a":null}'];
    yield 'empty text' => [['a' => $new], '{"a":""}', '{"a":"new"}'];
    yield 'value to NULL' => [['a' => new SetNull()], '{"a":"real"}', '{"a":null}'];
    yield 'column of the row' => [['a' => new Template(['user+', 0])], '{"a":"real"}', '{"a":"user+7"}'];
    yield 'missing path' => [['b.c' => $new], '{"a":"x","b":{"d":"x"}}', '{"a":"x","b":{"d":"x"}}'];
    yield 'nothing on the way' => [['b.c' => $new], '{"b":null}', '{"b":null}'];
    yield 'empty text on the way' => [['b.c' => $new], '{"b":""}', '{"b":""}'];
    yield 'single value on the way' => [['b.c' => $new], '{"b":"real"}', '{}', 1];
    yield 'number on the way' => [['b.c' => $new], '{"b":61491570006}', '{}', 1];
    yield 'single value on the way with a rule of its own' => [['b' => $new, 'b.c' => new Keep()], '{"b":"real"}', '{"b":"new"}'];
    yield 'single value at a path with "keep" on the way' => [['a' => new Keep(), 'a.b' => $new], '{"a":"real"}', '{}', 1];
    yield 'single value below a path with "keep" on the way' => [['a' => new Keep(), 'a.b.c' => $new], '{"a":{"b":"real","d":"kept"}}', '{}', 1];
    yield 'value below a path with "keep"' => [['a' => new Keep(), 'a.b.c' => $new], '{"a":{"b":{"c":"real"},"d":"kept"}}', '{"a":{"b":{"c":"new"},"d":"kept"}}'];
    yield 'empty maps and lists stay' => [['z' => $new], '{"a":{},"b":[]}', '{"a":{},"b":[]}'];
    yield 'numbers and characters stay' => [['z' => $new], '{"a":1.0,"b":"ž/\"","c":0.1}', '{"a":1.0,"b":"ž/\"","c":0.1}'];
    $numbers = '"b":18446744073709551615,"c":"18446744073709551615","d":[-9223372036854775809,0.12345678901234567890,1e400,-0],"e":"1.5 \" 12345678901234567890","f":9223372036854775807,"g":1.5';
    yield 'numbers that PHP has no type for stay' => [['a' => $new], '{"a":"real",' . $numbers . '}', '{"a":"new",' . $numbers . '}'];
    yield 'large number with "keep"' => [['a' => $new, 'a.b' => new Keep()], '{"a":{"b":18446744073709551615,"c":18446744073709551615}}', '{"a":{"b":18446744073709551615,"c":"new"}}'];
    $long = str_repeat('\"1.5e3\n', 500000);
    yield 'long text beside a large number' => [['a' => $new], '{"a":"real","b":18446744073709551615,"c":"' . $long . '"}', '{"a":"new","b":18446744073709551615,"c":"' . $long . '"}'];
    yield 'damaged large number' => [['a' => $new], '{"a":"real","b":018446744073709551615}', '{}', 1];
    yield 'empty key' => [['a' => $new], '{"":"x","a":"real"}', '{"":"x","a":"new"}'];
    yield 'empty text as the value' => [['a' => $new], '', ''];
    yield 'damaged' => [['a' => $new], '{"a":"real"', '{}', 1];
    yield 'damaged text' => [['a' => $new], "{\"a\":\"\xFF\"}", '{}', 1];
    yield 'single value' => [['a' => $new], '"real"', '{}', 1];
    yield 'null' => [['a' => $new], 'null', '{}', 1];
    yield 'too deep' => [['a' => $new], str_repeat('[', 600) . '"real"' . str_repeat(']', 600), '{}', 1];
    yield 'result that is not text' => [['a' => new SetValue("\xFF")], '{"a":"real"}', '{}', 1];
  }

  public function testLargeNumberIsReplaced(): void {
    $replacement = new JsonData(['a' => new RandomizeNumber()]);

    $this->assertMatchesRegularExpression('/^\{"a":"\d{20}"\}$/D', $replacement->replace('{"a":18446744073709551615}', []));
  }

  #[DataProvider('dataProviderSerialized')]
  public function testSerialized(array $replacements, string $value, string $expected, int $expected_emptied = 0): void {
    $replacement = new SerializedData($replacements);

    $this->assertSame($expected, $replacement->replace($value, ['7']));
    $this->assertSame($expected_emptied, $replacement->getEmptiedCount());
  }

  public static function dataProviderSerialized(): \Iterator {
    $new = new SetValue('new');
    $object = serialize(new \ArrayObject(['real']));
    $class = 'O:8:"MissingX":1:{s:1:"p";s:4:"real";}';

    yield 'value' => [['email' => $new], serialize(['email' => 'real', 'id' => 1]), serialize(['email' => 'new', 'id' => 1])];
    yield 'item of a list' => [['a.b.0' => $new], serialize(['a' => ['b' => ['real', 'x']]]), serialize(['a' => ['b' => ['new', 'x']]])];
    yield 'everything below a path' => [['a' => $new], serialize(['a' => ['real', ['real', NULL, FALSE]]]), serialize(['a' => ['new', ['new', NULL, 'new']]])];
    yield 'types stay' => [['z' => $new], serialize(['a' => 1.5, 'b' => TRUE, 'c' => "\x00\xFF"]), serialize(['a' => 1.5, 'b' => TRUE, 'c' => "\x00\xFF"])];
    yield 'object beside the path' => [['a' => $new], 'a:2:{s:1:"a";s:4:"real";s:1:"o";' . $class . '}', 'a:2:{s:1:"a";s:3:"new";s:1:"o";' . $class . '}'];
    yield 'empty text as the value' => [['a' => $new], '', ''];
    yield 'object at the path' => [['a' => $new], 'a:1:{s:1:"a";' . $class . '}', 'a:0:{}', 1];
    yield 'object on the way' => [['a.p' => $new], 'a:1:{s:1:"a";' . $class . '}', 'a:0:{}', 1];
    yield 'object below the path' => [['a' => $new], 'a:1:{s:1:"a";a:1:{i:0;' . $class . '}}', 'a:0:{}', 1];
    yield 'object at the top' => [['p' => $new], $class, 'a:0:{}', 1];
    yield 'existing class' => [['a' => $new], 'a:1:{s:1:"a";' . $object . '}', 'a:0:{}', 1];
    yield 'single value on the way' => [['a.b' => $new], serialize(['a' => 'real']), 'a:0:{}', 1];
    yield 'object with a pointer to itself' => [['email' => $new], 'O:8:"stdClass":2:{s:5:"email";s:4:"real";s:4:"self";r:1;}', 'a:0:{}', 1];
    yield 'object in 2 places' => [['a.email' => $new], 'a:2:{s:1:"a";O:8:"stdClass":1:{s:5:"email";s:4:"real";}s:1:"b";r:2;}', 'a:0:{}', 1];
    yield 'pointer to a text' => [['a' => $new], 'a:2:{s:1:"a";s:4:"real";s:1:"b";r:2;}', 'a:0:{}', 1];
    yield 'pointer to a list' => [['a' => $new], 'a:2:{s:1:"a";a:1:{i:0;s:4:"real";}s:1:"b";r:2;}', 'a:0:{}', 1];
    yield 'damaged' => [['a' => $new], 'a:1:{s:1:"a";s:9:"real";}', 'a:0:{}', 1];
    yield 'text after the end' => [['a' => $new], 'a:1:{s:1:"a";s:4:"real";}real', 'a:0:{}', 1];
    yield 'plain text' => [['a' => $new], 'real', 'a:0:{}', 1];
    yield 'single value' => [['a' => $new], serialize('real'), 'a:0:{}', 1];
    yield 'false' => [['a' => $new], serialize(FALSE), 'a:0:{}', 1];
    yield 'reference to a replaced value' => [['a' => $new], 'a:2:{s:1:"a";s:4:"real";s:1:"b";R:2;}', 'a:2:{s:1:"a";s:3:"new";s:1:"b";R:2;}'];
    yield 'reference with 2 replacements' => [['a' => $new, 'b' => new Keep()], 'a:2:{s:1:"a";s:4:"real";s:1:"b";R:2;}', 'a:0:{}', 1];
    yield 'list inside itself' => [['a' => $new], 'a:1:{s:1:"a";a:1:{i:0;R:2;}}', 'a:0:{}', 1];
  }

  #[DataProvider('dataProviderSize')]
  public function testSize(\Closure $create, string $value): void {
    $new = new SetValue(str_repeat('x', 10));
    // A column of 5 characters can have 20 bytes.
    $fitting = $create([0 => $new, 1 => $new], 5);
    $long = $create([0 => $new, 1 => $new, 2 => $new], 5);
    $this->assertInstanceOf(StructuredData::class, $fitting);
    $this->assertInstanceOf(StructuredData::class, $long);

    $this->assertStringContainsString(str_repeat('x', 10), $fitting->replace($value, []));

    $this->expectException(\UnexpectedValueException::class);
    $this->expectExceptionMessage('The new value is too long for the column.');

    $long->replace($value, []);
  }

  public static function dataProviderSize(): \Iterator {
    yield 'json' => [static fn(array $replacements, int $max_length): JsonData => new JsonData($replacements, $max_length), '[1,2,3]'];
    yield 'serialized' => [static fn(array $replacements, int $max_length): SerializedData => new SerializedData($replacements, $max_length), serialize([1, 2, 3])];
  }

  public function testNoObjectIsCreated(): void {
    $spy = 'O:' . strlen(WakeupSpy::class) . ':"' . WakeupSpy::class . '":0:{}';

    (new SerializedData(['a' => new SetValue('new')]))->replace('a:2:{s:1:"a";s:4:"real";s:1:"o";' . $spy . '}', []);

    $this->assertFalse(WakeupSpy::$isCreated);
  }

  public function testReport(): void {
    $replacement = new JsonData(['a' => new SetNull(), 'b.c' => new SetNull(), '5' => new SetNull(), 'd' => new SetNull()]);

    $this->assertSame(['a', 'b.c', '5', 'd'], $replacement->getMissingPaths());

    $replacement->replace('{"a":null,"b":{}}', []);
    $replacement->replace('{"5":1}', []);
    $replacement->replace('damaged', []);
    $replacement->replace('damaged', []);

    $this->assertSame(['b.c', 'd'], $replacement->getMissingPaths());
    $this->assertSame(2, $replacement->getEmptiedCount());
  }

}
