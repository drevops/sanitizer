<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Tests\Unit\Rule;

use AlexSkrypnyk\PhpunitHelpers\UnitTestCase;
use DrevOps\Sanitizer\Config\ConfigException;
use DrevOps\Sanitizer\Database\Dump\TableMode;
use DrevOps\Sanitizer\Database\Rule\ReplacementName;
use DrevOps\Sanitizer\Database\Rule\Rule;
use DrevOps\Sanitizer\Database\Rule\RuleParser;
use DrevOps\Sanitizer\Database\Rule\TableEntry;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Yaml\Yaml;

/**
 * Unit test for reading the database rules.
 */
#[CoversClass(ReplacementName::class)]
#[CoversClass(Rule::class)]
#[CoversClass(RuleParser::class)]
#[CoversClass(TableEntry::class)]
final class RuleParserTest extends UnitTestCase {

  #[DataProvider('dataProviderEntries')]
  public function testEntries(string $yaml, array $expected): void {
    $this->assertEquals($expected, $this->parse($yaml));
  }

  public static function dataProviderEntries(): \Iterator {
    yield 'empty' => ['{}', []];
    yield 'words' => ['{a: keep, "b*": structure, 5: exclude}', [new TableEntry('a', TableMode::Copy), new TableEntry('b*', TableMode::Structure), new TableEntry('5', TableMode::Exclude)]];
    yield 'empty map' => ['{a: {}}', [new TableEntry('a')]];
    yield 'question mark in comments' => ['{a: {where: "b = 1 /* why? */ # why?\nAND c = 2 -- why?"}}', [new TableEntry('a', NULL, "b = 1 /* why? */ # why?\nAND c = 2 -- why?")]];
    yield 'complete map' => ['{a: {mode: keep, where: id > 1, columns: {b: setNull}}}', [new TableEntry('a', TableMode::Copy, 'id > 1', ['b' => [new Rule(ReplacementName::SetNull)]])]];
    yield 'question mark in quotes' => ["{a: {where: \"b = 'it''s ?' OR c = '\\\\\\\\'\"}}", [new TableEntry('a', NULL, "b = 'it''s ?' OR c = '\\\\'")]];
  }

  /**
   * Test the rules of a column.
   *
   * @param string $yaml
   *   The value of the column.
   * @param list<\DrevOps\Sanitizer\Database\Rule\Rule> $expected
   *   The expected rules.
   */
  #[DataProvider('dataProviderRules')]
  public function testRules(string $yaml, array $expected): void {
    $this->assertEquals([new TableEntry('a', columns: ['b' => $expected])], $this->parse('{a: {columns: {b: ' . $yaml . '}}}'));
  }

  public static function dataProviderRules(): \Iterator {
    yield 'name' => ['keep', [new Rule(ReplacementName::Keep)]];
    yield 'map' => ['{replace: setValue, value: 5}', [new Rule(ReplacementName::SetValue, ['value' => 5])]];
    yield 'empty text' => ['{replace: setValue, value: ""}', [new Rule(ReplacementName::SetValue, ['value' => ''])]];
    yield 'template' => ['{replace: template, text: "a{c}"}', [new Rule(ReplacementName::Template, ['parts' => [['a', FALSE], ['c', TRUE]]])]];
    yield 'faker' => ['{replace: faker, formatter: name}', [new Rule(ReplacementName::Faker, ['formatter' => 'name', 'arguments' => []])]];
    yield 'faker with arguments' => ['{replace: faker, formatter: numberBetween, arguments: [1, 5]}', [new Rule(ReplacementName::Faker, ['formatter' => 'numberBetween', 'arguments' => [1, 5]])]];
    yield 'list' => ['[{replace: setNull, when: {c: [x, 1, 1.5, null], 5: y}}, keep]', [new Rule(ReplacementName::SetNull, [], [], ['5' => ['y'], 'c' => [NULL, '1', '1.5', 'x']]), new Rule(ReplacementName::Keep)]];
    yield 'null and empty text' => ['[{replace: setNull, when: {c: ["", null, a]}}, keep]', [new Rule(ReplacementName::SetNull, [], [], ['c' => [NULL, '', 'a']]), new Rule(ReplacementName::Keep)]];
    yield 'list of 1 rule' => ['[keep]', [new Rule(ReplacementName::Keep)]];
    yield 'values' => ['{replace: jsonData, values: {d.e: setNull, c: {replace: setValue, value: x}}}', [new Rule(ReplacementName::JsonData, [], ['c' => new Rule(ReplacementName::SetValue, ['value' => 'x']), 'd.e' => new Rule(ReplacementName::SetNull)])]];
    yield 'value of the first item' => ['{replace: serializedData, values: {0: setNull}}', [new Rule(ReplacementName::SerializedData, [], ['0' => new Rule(ReplacementName::SetNull)])]];
  }

  #[DataProvider('dataProviderWrongEntries')]
  public function testWrongEntries(string $yaml, string $expected_error): void {
    $this->expectException(ConfigException::class);
    $this->expectExceptionMessage($expected_error);

    $this->parse($yaml);
  }

  public static function dataProviderWrongEntries(): \Iterator {
    yield 'empty name' => ['{"": keep}', 'An entry in "tables" has an empty table name.'];
    yield 'unknown word' => ['{a: truncate}', '"tables.a" must be 1 of the words keep, structure, exclude.'];
    yield 'nothing' => ['{a: }', '"tables.a" must be a map, or 1 of the words keep, structure, exclude.'];
    yield 'list' => ['{a: [keep]}', '"tables.a" must be a map, or 1 of the words'];
    yield 'unknown key' => ['{a: {rows: 5}}', 'Unknown key "rows" in "tables.a". Known keys: mode, where, columns.'];
    yield 'empty mode' => ['{a: {mode: }}', '"tables.a.mode" must be 1 of the words'];
    yield 'empty condition' => ['{a: {where: }}', '"tables.a.where" must be a text value.'];
    yield 'condition with only spaces' => ['{a: {where: " "}}', '"tables.a.where" must be a text value.'];
    yield 'place for a value in a condition' => ['{a: {where: "b = ?"}}', '"tables.a.where" has a "?" outside quotes and comments.'];
    yield 'place for a value between comments with quotes' => ['{a: {where: "b = /* \' */ ? /* \' */"}}', '"tables.a.where" has a "?" outside quotes and comments.'];
    yield 'place for a value in a comment that runs' => ['{a: {where: "b = /*!80000 ? */"}}', '"tables.a.where" has a "?" outside quotes and comments.'];
    yield 'place for a value after 2 minus signs' => ['{a: {where: "b = 1--?"}}', '"tables.a.where" has a "?" outside quotes and comments.'];
    yield 'empty columns' => ['{a: {columns: }}', '"tables.a.columns" must be a map of columns.'];
    yield 'columns as a list' => ['{a: {columns: [b]}}', '"tables.a.columns" must be a map of columns.'];
    yield 'truncate of gdpr-dump' => ['{a: {truncate: true}}', '"truncate" is a key of gdpr-dump. Write "structure" as the mode of the table.'];
    yield 'converters of gdpr-dump' => ['{a: {converters: {}}}', '"converters" is a key of gdpr-dump. Write "columns".'];
  }

  #[DataProvider('dataProviderWrongRules')]
  public function testWrongRules(string $yaml, string $expected_error): void {
    try {
      $this->parse('{a: {columns: {b: ' . $yaml . '}}}');
      $this->fail('The rule was accepted.');
    }
    catch (ConfigException $exception) {
      $this->assertStringContainsString($expected_error, $exception->getMessage());
      $this->assertStringNotContainsString('hidden', $exception->getMessage());
    }
  }

  public static function dataProviderWrongRules(): \Iterator {
    yield 'nothing' => ['', '"tables.a.columns.b" must be the name of a replacement, or a map with "replace".'];
    yield 'empty map' => ['{}', '"tables.a.columns.b" must be the name of a replacement'];
    yield 'number' => ['5', '"tables.a.columns.b" must be the name of a replacement'];
    yield 'unknown name' => ['other', 'Unknown replacement "other" in "tables.a.columns.b". Known replacements: keep, setNull, setValue,'];
    yield 'other case' => ['setnull', 'Unknown replacement "setnull"'];
    yield 'name that is not text' => ['{replace: [setNull]}', '"tables.a.columns.b.replace" must be the name of a replacement: keep,'];
    yield 'no name' => ['{value: hidden}', '"tables.a.columns.b" has no "replace" key.'];
    yield 'converter of gdpr-dump' => ['{converter: setNull}', '"converter" is a key of gdpr-dump. Write "replace".'];
    yield 'missing parameter' => ['setValue', '"tables.a.columns.b" has no "value", which "setValue" needs.'];
    yield 'unknown parameter' => ['{replace: setNull, value: hidden}', 'Unknown key "value" in "tables.a.columns.b". Known keys: replace, when.'];
    yield 'value without a value' => ['{replace: setValue, value: }', '"tables.a.columns.b.value" must be a text or a number.'];
    yield 'boolean value' => ['{replace: setValue, value: true}', '"tables.a.columns.b.value" must be a text or a number.'];
    yield 'empty template' => ['{replace: template, text: ""}', '"tables.a.columns.b.text" must be a text value.'];
    yield 'wrong template' => ['{replace: template, text: "hidden{c"}', '"tables.a.columns.b.text" has a brace without its pair.'];
    yield 'refused formatter' => ['{replace: faker, formatter: file}', 'The formatter "file" in "tables.a.columns.b" is not a formatter that can be used.'];
    yield 'unknown formatter' => ['{replace: faker, formatter: other}', 'The formatter "other" in "tables.a.columns.b" is unknown.'];
    yield 'arguments without a value' => ['{replace: faker, formatter: name, arguments: }', '"tables.a.columns.b.arguments" must be a list.'];
    yield 'arguments as a map' => ['{replace: faker, formatter: name, arguments: {a: hidden}}', '"tables.a.columns.b.arguments" must be a list.'];
    yield 'condition outside a list' => ['{replace: setNull, when: {c: hidden}}', '"tables.a.columns.b" has "when" outside a list.'];
    yield 'condition in the last rule' => ['[{replace: setNull, when: {c: hidden}}]', '"tables.a.columns.b.0" is the last rule of its list, so it cannot have "when".'];
    yield 'no condition in the first rule' => ['[setNull, keep]', '"tables.a.columns.b.0" needs "when", because the rules after it would never be used.'];
    yield 'empty condition' => ['[{replace: setNull, when: {}}, keep]', '"tables.a.columns.b.0.when" must be a map with at least 1 column.'];
    yield 'condition without values' => ['[{replace: setNull, when: {c: []}}, keep]', '"tables.a.columns.b.0.when.c" must be a value or a list of values.'];
    yield 'condition with an operator' => ['[{replace: setNull, when: {c: {gt: hidden}}}, keep]', '"tables.a.columns.b.0.when.c" must be a value or a list of values.'];
    yield 'boolean in a condition' => ['[{replace: setNull, when: {c: true}}, keep]', '"tables.a.columns.b.0.when.c" has a value that is not a text, a number or null.'];
    yield 'no paths' => ['{replace: jsonData, values: {}}', '"tables.a.columns.b.values" must be a map with at least 1 path.'];
    yield 'path with an empty key' => ['{replace: jsonData, values: {c..d: setNull}}', 'The path "c..d" in "tables.a.columns.b.values" has an empty key.'];
    yield 'structure in a structure' => ['{replace: jsonData, values: {c: {replace: serializedData, values: {d: setNull}}}}', '"tables.a.columns.b.values.c" cannot use "serializedData" inside another structure.'];
    yield 'condition of a path' => ['{replace: jsonData, values: {c: {replace: setNull, when: {d: hidden}}}}', '"tables.a.columns.b.values.c" cannot have "when".'];
    yield 'list for a path' => ['{replace: jsonData, values: {c: [setNull]}}', '"tables.a.columns.b.values.c" must be the name of a replacement'];
  }

  public function testDates(): void {
    $date = new \DateTimeImmutable();

    foreach ([['replace' => 'setValue', 'value' => $date], ['replace' => 'faker', 'formatter' => 'date', 'arguments' => ['Y', [$date]]]] as $rule) {
      try {
        (new RuleParser())->parse(['a' => ['columns' => ['b' => $rule]]], 'tables');
        $this->fail('The rule was accepted.');
      }
      catch (ConfigException $exception) {
        $this->assertStringContainsString('needs quotes', $exception->getMessage());
      }
    }
  }

  #[DataProvider('dataProviderMatches')]
  public function testMatches(string $pattern, string $table, bool $expected): void {
    $this->assertSame($expected, (new TableEntry($pattern))->matches($table));
  }

  public static function dataProviderMatches(): \Iterator {
    yield 'name' => ['log', 'log', TRUE];
    yield 'part of a name' => ['log', 'log_old', FALSE];
    yield 'other case' => ['Log', 'log', FALSE];
    yield 'end' => ['log*', 'log_old', TRUE];
    yield 'nothing for the wildcard' => ['log*', 'log', TRUE];
    yield 'start' => ['*_log', 'site_log', TRUE];
    yield 'middle' => ['a*c*e', 'abcde', TRUE];
    yield 'pattern in another case' => ['LOG*', 'log_old', FALSE];
    yield 'other special characters' => ['a?[b].*', 'a?[b].c', TRUE];
    yield 'question mark is no wildcard' => ['a?*', 'abc', FALSE];
    yield 'everything' => ['*', "a\nb", TRUE];
    yield 'line break at the end' => ['*a', "a\n", FALSE];
  }

  /**
   * Parse the content of the "tables" section.
   */
  protected function parse(string $yaml): array {
    $tables = Yaml::parse($yaml);
    $this->assertIsArray($tables);

    return (new RuleParser())->parse($tables, 'tables');
  }

}
