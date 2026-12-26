<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Tests\Unit\Rule;

use AlexSkrypnyk\PhpunitHelpers\UnitTestCase;
use DrevOps\Sanitizer\Config\ConfigException;
use DrevOps\Sanitizer\Database\Dump\Column;
use DrevOps\Sanitizer\Database\Dump\RowTransformer;
use DrevOps\Sanitizer\Database\Dump\Table;
use DrevOps\Sanitizer\Database\ExportException;
use DrevOps\Sanitizer\Database\Replacement\Keep;
use DrevOps\Sanitizer\Database\Replacement\ReplacementInterface;
use DrevOps\Sanitizer\Database\Rule\ColumnReplacer;
use DrevOps\Sanitizer\Database\Rule\Condition;
use DrevOps\Sanitizer\Database\Rule\ReplacementCase;
use DrevOps\Sanitizer\Database\Rule\ReplacementFactory;
use DrevOps\Sanitizer\Database\Rule\ReplacementName;
use DrevOps\Sanitizer\Database\Rule\Rule;
use DrevOps\Sanitizer\Database\Rule\RuleParser;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Yaml\Yaml;

/**
 * Unit test for turning the rules of a table into changes of its rows.
 */
#[CoversClass(ColumnReplacer::class)]
#[CoversClass(Condition::class)]
#[CoversClass(ReplacementCase::class)]
#[CoversClass(ReplacementFactory::class)]
#[CoversClass(RowTransformer::class)]
#[CoversClass(Table::class)]
final class ReplacementFactoryTest extends UnitTestCase {

  /**
   * The values of a row, keyed by column.
   */
  protected const array ROW = [
    'id' => '7',
    'name' => 'Real',
    'mail' => 'real@mail.example',
    'price' => '10.50',
    'data' => '{"a":"real"}',
    'bytes' => "\x00real",
    'place' => 'point',
    'status' => 'On',
    'born' => '1980-01-01',
    'empty' => '',
    'nothing' => NULL,
    '12' => 'Real',
  ];

  #[DataProvider('dataProviderTransform')]
  public function testTransform(string $rules, array $expected): void {
    $this->assertSame(array_replace(self::ROW, $expected), $this->transform($rules));
  }

  public static function dataProviderTransform(): \Iterator {
    yield 'no rules' => ['{}', []];
    yield 'null' => ['{name: setNull}', ['name' => NULL]];
    yield 'number in a text column' => ['{name: {replace: setValue, value: 1.5}}', ['name' => '1.5']];
    yield 'NULL stays NULL' => ['{nothing: {replace: setValue, value: new}}', []];
    yield 'empty text is replaced' => ['{empty: {replace: setValue, value: new}}', ['empty' => 'new']];
    yield 'empty text stays with a random one' => ['{empty: randomizeText}', []];
    yield 'column with a number as its name' => ['{12: {replace: setValue, value: new}}', ['12' => 'new']];
    yield 'bytes' => ['{bytes: {replace: setValue, value: new}}', ['bytes' => 'new']];
    yield 'keep on a special type' => ['{place: keep}', []];
    yield 'null on a special type' => ['{place: setNull}', ['place' => NULL]];
    yield 'template' => ['{mail: {replace: template, text: "{id}+{name}{nothing}@example.com"}}', ['mail' => '7+Real@example.com']];
    yield 'column in another case' => ['{NAME: setNull}', ['name' => NULL]];
    yield 'template with a column in another case' => ['{name: {replace: template, text: "a{ID}"}}', ['name' => 'a7']];
    yield 'template in a date column' => ['{born: {replace: template, text: "2000-01-0{id}"}}', ['born' => '2000-01-07']];
    yield 'json' => ['{data: {replace: jsonData, values: {a: {replace: template, text: "{id}"}}}}', ['data' => '{"a":"7"}']];

    $when = static fn(string $when): string => '{name: [{replace: setNull, when: ' . $when . '}, keep]}';
    yield 'number' => [$when('{id: 7}'), ['name' => NULL]];
    yield 'column in another case in a condition' => [$when('{ID: 7}'), ['name' => NULL]];
    yield 'number as text' => [$when('{id: "7.0"}'), ['name' => NULL]];
    yield 'number with an exponent' => [$when('{id: "70e-1"}'), ['name' => NULL]];
    yield 'template with a column that has only "keep"' => ['{mail: keep, name: {replace: template, text: "{status}{id}"}, status: [{replace: keep, when: {id: 7}}, keep]}', ['name' => 'On7']];
    yield 'other number' => [$when('{id: 8}'), []];
    yield 'decimal' => [$when('{price: 10.5}'), ['name' => NULL]];
    yield 'text' => [$when('{status: On}'), ['name' => NULL]];
    yield 'text in another case' => [$when('{status: "on"}'), []];
    yield 'any of the values' => [$when('{status: [Off, On]}'), ['name' => NULL]];
    yield 'all of the columns' => [$when('{status: On, id: 7}'), ['name' => NULL]];
    yield 'not all of the columns' => [$when('{status: On, id: 8}'), []];
    yield 'null in a condition' => [$when('{nothing: null}'), ['name' => NULL]];
    yield 'null is not an empty text' => [$when('{empty: null}'), []];
    yield 'empty text is not null' => [$when('{nothing: ""}'), []];
    yield 'null in a number column' => [$when('{id: [null, 7]}'), ['name' => NULL]];
    yield 'first rule that fits' => ['{name: [{replace: setValue, value: a, when: {id: 8}}, {replace: setValue, value: b, when: {id: 7}}, setNull]}', ['name' => 'b']];
    yield 'real value in a condition' => ['{status: setNull, name: [{replace: setNull, when: {status: On}}, keep]}', ['status' => NULL, 'name' => NULL]];
  }

  #[DataProvider('dataProviderRandom')]
  public function testRandom(string $rules, string $column, string $expected_pattern): void {
    $this->assertMatchesRegularExpression($expected_pattern, (string) $this->transform($rules)[$column]);
  }

  public static function dataProviderRandom(): \Iterator {
    yield 'text' => ['{name: randomizeText}', 'name', '/^[0-9a-z]{4}$/D'];
    yield 'bytes' => ['{bytes: randomizeText}', 'bytes', '/^[0-9a-z]{5}$/D'];
    yield 'email' => ['{mail: randomizeEmail}', 'mail', '/^[0-9a-z]{4}@example\.(com|net|org)$/D'];
    yield 'number' => ['{price: randomizeNumber}', 'price', '/^\d\d\.\d\d$/D'];
    yield 'number in a text column' => ['{born: keep, name: randomizeNumber}', 'name', '/^Real$/D'];
    yield 'faker' => ['{name: {replace: faker, formatter: numerify, arguments: ["##"]}}', 'name', '/^\d\d$/D'];
  }

  #[DataProvider('dataProviderRefusedRules')]
  public function testRefusedRules(string $rules, string $expected_error): void {
    $this->expectException(ConfigException::class);
    $this->expectExceptionMessage($expected_error);

    $this->transform($rules);
  }

  public static function dataProviderRefusedRules(): \Iterator {
    yield 'missing column' => ['{other: setNull}', 'The rule for "member.other" uses the column "other", which the table does not have.'];
    yield 'generated column' => ['{total: setNull}', 'The rule for "member.total" uses the generated column "total".'];
    yield 'generated column in another case' => ['{TOTAL: setNull}', 'The rule for "member.TOTAL" uses the generated column "TOTAL".'];
    yield 'null in a required column' => ['{id: setNull}', 'The rule for "member.id" is "setNull", but the column cannot be NULL.'];
    yield 'long value' => ['{name: {replace: setValue, value: "12345678901234567"}}', 'The rule for "member.name" has a value that is too long for the column.'];
    yield 'value out of range' => ['{id: {replace: setValue, value: 5000000000}}', 'The rule for "member.id" has a value that is out of the range of the column.'];
    yield 'text in a number column' => ['{id: {replace: setValue, value: text}}', 'The rule for "member.id" has a value that is not a number.'];
    yield 'long template' => ['{name: {replace: template, text: "{id}12345678901234567"}}', 'The rule for "member.name" has a value that is too long for the column.'];
    yield 'template that is not a date' => ['{born: {replace: template, text: text}}', 'The rule for "member.born" has a value that is not a date'];
    yield 'special type' => ['{place: {replace: setValue, value: x}}', 'The rule for "member.place" is "setValue", but a column of the type "point" can have only "setNull" or "keep".'];
    yield 'random text in a number column' => ['{id: randomizeText}', 'The rule for "member.id" is "randomizeText", which does not work on a column of the type "int".'];
    yield 'random number in a date column' => ['{born: randomizeNumber}', 'which does not work on a column of the type "date".'];
    yield 'serialized PHP in a JSON column' => ['{data: {replace: serializedData, values: {a: setNull}}}', 'which does not work on a column of the type "json".'];
    yield 'email in a short column' => ['{status: randomizeEmail}', 'The rule for "member.status" is "randomizeEmail", but the column is too short for an address.'];
    yield 'missing column in a condition' => ['{name: [{replace: setNull, when: {other: 1}}, keep]}', 'The rule for "member.name" uses the column "other"'];
    yield 'binary column in a condition of "keep"' => ['{name: [{replace: keep, when: {bytes: a}}, keep]}', 'The rule for "member.name" has the binary column "bytes" in "when".'];
    yield 'generated column in a condition of "keep"' => ['{name: [{replace: keep, when: {total: 1}}, keep]}', 'The rule for "member.name" uses the generated column "total".'];
    yield 'binary column in a condition' => ['{name: [{replace: setNull, when: {bytes: a}}, keep]}', 'The rule for "member.name" has the binary column "bytes" in "when".'];
    yield 'text in a condition for a number' => ['{name: [{replace: setNull, when: {id: text}}, keep]}', 'The rule for "member.name" compares the number column "id" with a text.'];
    yield 'missing column in a template' => ['{name: {replace: template, text: "{other}"}}', 'The rule for "member.name" uses the column "other"'];
    yield 'generated column in a template' => ['{name: {replace: template, text: "{total}"}}', 'The rule for "member.name" uses the generated column "total".'];
    yield 'binary column in a template' => ['{name: {replace: template, text: "{bytes}"}}', 'The rule for "member.name" has the binary column "bytes" in its template.'];
    yield 'column with a rule in a template' => ['{mail: randomizeEmail, name: {replace: template, text: "{mail}"}}', 'The rule for "member.name" has "{mail}" in its template, but that column has a rule of its own.'];
    yield 'own column in a template' => ['{name: {replace: template, text: "{name}"}}', 'has "{name}" in its template, but that column has a rule of its own.'];
    yield 'column with a rule in a nested template' => ['{data: {replace: jsonData, values: {a: {replace: template, text: "{data}"}}}}', 'has "{data}" in its template'];
  }

  #[DataProvider('dataProviderFailedRows')]
  public function testFailedRows(string $rules, string $expected_error): void {
    try {
      $this->transform($rules);
      $this->fail('The value was accepted.');
    }
    catch (ExportException $exception) {
      $this->assertSame($expected_error, $exception->getMessage());
    }
  }

  public static function dataProviderFailedRows(): \Iterator {
    yield 'long template' => ['{name: {replace: template, text: "{mail}"}}', 'The rule for "member.name" gives a value that is too long for the column.'];
    yield 'made-up value' => ['{id: {replace: faker, formatter: name}}', 'The rule for "member.id" gives a value that is not a number.'];
    yield 'template in a date column' => ['{born: {replace: template, text: "{name}"}}', 'The rule for "member.born" gives a value that is not a date such as "2026-12-31".'];
  }

  public function testRefusedFormatter(): void {
    $rules = ['name' => [new Rule(ReplacementName::Faker, ['formatter' => 'words', 'arguments' => []])]];

    $this->expectException(ConfigException::class);
    $this->expectExceptionMessage('The rule for "member.name" has the formatter "words", which does not return a text or a number.');

    (new ReplacementFactory($this->createTable(), $rules))->create();
  }

  public function testFailedReplacement(): void {
    $replacement = $this->createStub(ReplacementInterface::class);
    $replacement->method('replace')->willThrowException(new \UnexpectedValueException('The formatter failed.'));

    $this->expectException(ExportException::class);
    $this->expectExceptionMessage('The rule for "member.id" failed: The formatter failed.');

    (new ColumnReplacer('member', new Column('id', 'int'), [new ReplacementCase($replacement)]))->replace('7', ['7']);
  }

  public function testNoCase(): void {
    $column = new Column('id', 'int');
    $replacer = new ColumnReplacer('member', $column, [new ReplacementCase(new Keep(), [new Condition($column, 0, ['8'])])]);

    $this->expectException(\LogicException::class);
    $this->expectExceptionMessage('No rule for "member.id" fits a row.');

    $replacer->replace('7', ['7']);
  }

  /**
   * Apply rules to the row.
   *
   * @return array<string|null>
   *   The changed row, keyed by column.
   */
  protected function transform(string $rules): array {
    $entries = (new RuleParser())->parse(['member' => ['columns' => Yaml::parse($rules)]], 'tables');
    $row = (new RowTransformer((new ReplacementFactory($this->createTable(), $entries[0]->columns))->create()))->transform(array_values(self::ROW));

    return array_combine(array_keys(self::ROW), $row);
  }

  /**
   * Create a table with columns of different types.
   */
  protected function createTable(): Table {
    return new Table('member', '', [
      new Column('id', 'int', 'int unsigned', FALSE),
      new Column('total', 'int', 'int', TRUE, TRUE),
      new Column('name', 'varchar', 'varchar(16)', TRUE, FALSE, 16),
      new Column('mail', 'varchar', 'varchar(50)', TRUE, FALSE, 50),
      new Column('price', 'decimal', 'decimal(10,2)'),
      new Column('data', 'json', 'json'),
      new Column('bytes', 'blob', 'blob', TRUE, FALSE, 65535),
      new Column('place', 'point', 'point'),
      new Column('status', 'varchar', 'varchar(5)', TRUE, FALSE, 5),
      new Column('born', 'date', 'date'),
      new Column('empty', 'text', 'text', TRUE, FALSE, 65535),
      new Column('nothing', 'varchar', 'varchar(9)', TRUE, FALSE, 9),
      new Column('12', 'varchar', 'varchar(9)', TRUE, FALSE, 9),
    ]);
  }

}
