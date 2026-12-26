<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Tests\Unit\Rule;

use AlexSkrypnyk\PhpunitHelpers\UnitTestCase;
use DrevOps\Sanitizer\Config\ConfigException;
use DrevOps\Sanitizer\Database\Dump\Column;
use DrevOps\Sanitizer\Database\Dump\Connection;
use DrevOps\Sanitizer\Database\Dump\Plan;
use DrevOps\Sanitizer\Database\Dump\Schema;
use DrevOps\Sanitizer\Database\Dump\Table;
use DrevOps\Sanitizer\Database\Dump\View;
use DrevOps\Sanitizer\Database\Rule\PlanBuilder;
use DrevOps\Sanitizer\Database\Rule\RuleParser;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Yaml\Yaml;

/**
 * Unit test for turning the rules of a run into a plan.
 */
#[CoversClass(PlanBuilder::class)]
final class PlanBuilderTest extends UnitTestCase {

  /**
   * Test which tables and views are in the dump, and which have rows.
   *
   * @param string $profile
   *   The rules of the profile, as YAML.
   * @param string $preset
   *   The rules of the preset, as YAML.
   * @param list<string> $structure
   *   Names or patterns of tables to write without their rows.
   * @param list<string> $excluded
   *   Names or patterns of tables to leave out.
   * @param string $expected
   *   The expected names. A table without rows has "-" after its name.
   */
  #[DataProvider('dataProviderModes')]
  public function testModes(string $profile, string $preset, array $structure, array $excluded, string $expected): void {
    $plan = $this->createBuilder($profile, $preset, $structure, $excluded)->build($this->createStub(Connection::class));
    $tables = array_map(static fn(Table $table): string => $table->name . ($plan->hasRows($table) ? '' : '-'), $plan->getTables());

    $this->assertSame($expected, implode(' ', [...$tables, ...array_column($plan->getViews(), 'name')]));
  }

  public static function dataProviderModes(): \Iterator {
    yield 'no rules' => ['{}', '{}', [], [], 'log log_old member names'];
    yield 'structure' => ['{log: structure}', '{}', [], [], 'log- log_old member names'];
    yield 'excluded table and view' => ['{log: exclude, names: exclude}', '{}', [], [], 'log_old member'];
    yield 'pattern' => ['{log*: structure}', '{}', [], [], 'log- log_old- member names'];
    yield 'exact name over a pattern' => ['{log*: structure, log: keep}', '{}', [], [], 'log log_old- member names'];
    yield 'exact name over a pattern, other order' => ['{log: keep, log*: structure}', '{}', [], [], 'log log_old- member names'];
    yield 'only some tables' => ['{"*": exclude, member: {mode: keep}}', '{}', [], [], 'member'];
    yield 'patterns that agree' => ['{log*: structure, "*_old": structure}', '{}', [], [], 'log- log_old- member names'];
    yield 'exact name settles patterns' => ['{log*: structure, "*_old": exclude, log_old: keep}', '{}', [], [], 'log- log_old member names'];
    yield 'pattern of the profile over an exact name of the preset' => ['{log*: keep}', '{log: structure}', [], [], 'log log_old member names'];
    yield 'map without a mode' => ['{log: {columns: {id: keep}}}', '{log: structure}', [], [], 'log- log_old member names'];
    yield 'pattern for structure matches a view' => ['{"*": structure}', '{}', [], [], 'log- log_old- member- names'];
    yield 'structure option' => ['{log: keep}', '{}', ['log*'], [], 'log- log_old- member names'];
    yield 'structure option keeps an excluded table out' => ['{log: exclude}', '{}', ['log*'], [], 'log_old- member names'];
    yield 'both options' => ['{}', '{}', ['log*'], ['log', 'names'], 'log_old- member'];
  }

  #[DataProvider('dataProviderColumns')]
  public function testColumns(string $profile, string $preset, array $expected): void {
    $plan = $this->createBuilder($profile, $preset)->build($this->createStub(Connection::class));
    $values = [];

    foreach ($plan->getTables() as $table) {
      foreach ($plan->getReplacers($table) as $replacer) {
        $values[$table->name . '.' . $replacer->column->name] = $replacer->replace('real', ['1', 'real', 'real']);
      }
    }

    ksort($values);
    $this->assertSame($expected, $values);
  }

  public static function dataProviderColumns(): \Iterator {
    $value = static fn(string $value): string => '{replace: setValue, value: ' . $value . '}';

    yield 'no rules' => ['{}', '{}', []];
    yield 'columns of 2 entries add up' => ['{memb*: {columns: {name: ' . $value('a') . '}}, member: {columns: {mail: ' . $value('b') . '}}}', '{}', ['member.mail' => 'b', 'member.name' => 'a']];
    yield 'exact name over a pattern' => ['{memb*: {columns: {name: ' . $value('a') . '}}, member: {columns: {name: ' . $value('b') . '}}}', '{}', ['member.name' => 'b']];
    yield 'profile adds to the preset' => ['{member: {columns: {name: ' . $value('a') . '}}}', '{member: {columns: {mail: ' . $value('b') . '}}}', ['member.mail' => 'b', 'member.name' => 'a']];
    yield 'pattern of the profile over the preset' => ['{memb*: {columns: {name: ' . $value('a') . '}}}', '{member: {columns: {name: ' . $value('b') . '}}}', ['member.name' => 'a']];
    yield 'keep switches a rule off' => ['{member: {columns: {name: keep}}}', '{member: {columns: {name: ' . $value('b') . '}}}', []];
    yield 'keep in place of a whole list' => ['{member: {columns: {name: keep}}}', '{member: {columns: {name: [{replace: keep, when: {id: 5}}, setNull]}}}', []];
    yield 'mode leaves the columns' => ['{member: keep}', '{member: {columns: {name: ' . $value('b') . '}}}', ['member.name' => 'b']];
    yield 'pattern for tables with different columns' => ['{"*": {columns: {name: ' . $value('a') . '}}}', '{}', ['member.name' => 'a']];
    yield 'patterns with the same rule' => ['{memb*: {columns: {name: setNull}}, "*ber": {columns: {name: setNull}}}', '{}', ['member.name' => NULL]];
    yield 'same conditions in another order' => ['{memb*: {columns: {name: [{replace: setNull, when: {id: [1, 2], mail: real}}, keep]}}, "*ber": {columns: {name: [{replace: setNull, when: {mail: real, id: [2, 1]}}, keep]}}}', '{}', ['member.name' => NULL]];
    yield 'null and empty text in another order' => ['{memb*: {columns: {name: [{replace: setNull, when: {mail: [null, "", real]}}, keep]}}, "*ber": {columns: {name: [{replace: setNull, when: {mail: ["", real, null]}}, keep]}}}', '{}', ['member.name' => NULL]];
    yield 'column in another case' => ['{member: {columns: {NAME: ' . $value('a') . '}}}', '{}', ['member.name' => 'a']];
    yield 'column in another case, pattern' => ['{memb*: {columns: {Name: ' . $value('a') . '}}}', '{}', ['member.name' => 'a']];
    yield 'column in another case over the preset' => ['{member: {columns: {NAME: keep}}}', '{member: {columns: {name: ' . $value('b') . '}}}', []];
    yield 'template uses a column with "keep"' => ['{member: {columns: {name: {replace: template, text: "{mail}!"}, mail: keep}}}', '{member: {columns: {mail: setNull}}}', ['member.name' => 'real!']];
  }

  public function testConditions(): void {
    $connection = $this->createStub(Connection::class);
    $queries = [];
    $connection->method('findError')->willReturnCallback(static function (string $sql) use (&$queries): null {
      $queries[] = $sql;

      return NULL;
    });

    $plan = $this->createBuilder('{log*: {where: id > 5}, log: {where: id = 1 -- all}}', '{member: {where: id < 9}, log: {where: id = 2}}')->build($connection);

    $this->assertSame(['id = 1 -- all', 'id > 5', 'id < 9'], array_map($plan->getCondition(...), $plan->getTables()));
    $this->assertSame(["SELECT `id`, `message` FROM `log` WHERE (id = 1 -- all\n)", "SELECT `id`, `message` FROM `log_old` WHERE (id > 5\n)", "SELECT `id`, `name`, `mail` FROM `member` WHERE (id < 9\n)"], $queries);
  }

  #[DataProvider('dataProviderRefusedRules')]
  public function testRefusedRules(string $profile, string $preset, string $expected_error): void {
    $connection = $this->createStub(Connection::class);
    $connection->method('findError')->willReturnCallback(static fn(string $sql): ?string => str_contains($sql, 'wrong') ? 'server message' : NULL);

    $this->expectException(ConfigException::class);
    $this->expectExceptionMessage($expected_error);

    $this->createBuilder($profile, $preset)->build($connection);
  }

  public static function dataProviderRefusedRules(): \Iterator {
    yield 'missing columns' => ['{member: {columns: {phone: setNull, 5: keep}}, log*: {columns: {phone: setNull}}}', '{}', "The table \"member\" has no column \"phone\".\nThe table \"member\" has no column \"5\".\nNo table that \"log*\" matches has the column \"phone\"."];
    yield 'patterns with different modes' => ['{log*: structure, "*_old": exclude}', '{}', 'The patterns "log*" and "*_old" have different modes of "log_old". Add an entry with the exact name of the table.'];
    yield 'patterns with different conditions' => ['{log*: {where: id = 1}, "*_old": {where: id = 2}}', '{}', 'The patterns "log*" and "*_old" have different "where" conditions of "log_old".'];
    yield 'patterns with different rules' => ['{memb*: {columns: {name: setNull}}, "*ber": {columns: {name: keep}}}', '{}', 'The patterns "memb*" and "*ber" have different rules for the column "name" of "member".'];
    yield 'patterns with different rules in another case' => ['{memb*: {columns: {Name: setNull}}, "*ber": {columns: {NAME: keep}}}', '{}', 'The patterns "memb*" and "*ber" have different rules for the column "name" of "member".'];
    yield 'template with a replaced column in another case' => ['{member: {columns: {name: {replace: template, text: "{MAIL}"}, mail: setNull}}}', '{}', 'has "{MAIL}" in its template, but that column has a rule of its own.'];
    yield 'patterns of the preset' => ['{}', '{log*: structure, "*_old": exclude}', 'The patterns "log*" and "*_old" have different modes'];
    yield 'wrong condition' => ['{log: {where: wrong = 1}}', '{}', '"where" of the table "log" is not valid: server message'];
    yield 'structure of a view' => ['{names: structure}', '{}', '"names" is a view, so it can only have the mode "keep" or "exclude".'];
    yield 'columns of a view' => ['{names: {columns: {name: setNull}}}', '{}', '"names" is a view'];
    yield 'condition of a view' => ['{names: {where: id = 1}}', '{}', '"names" is a view'];
    yield 'missing column in a condition of "keep"' => ['{member: {columns: {name: [{replace: keep, when: {missing: 1}}, keep]}}}', '{}', 'The rule for "member.name" uses the column "missing", which the table does not have.'];
    yield 'rule that does not fit its column' => ['{member: {columns: {id: setNull}}}', '{}', 'The rule for "member.id" is "setNull", but the column cannot be NULL.'];
  }

  public function testUnmatchedPatterns(): void {
    $builder = $this->createBuilder('{log: keep, missing: {columns: {any: setNull}}, 5: structure, names: exclude}', '{cache_*: structure, log*: structure}', ['log', 'old_*'], ['gone']);

    $this->assertInstanceOf(Plan::class, $builder->build($this->createStub(Connection::class)));
    $this->assertSame(['cache_*', 'missing', '5', '--structure-tables: old_*', '--exclude-tables: gone'], $builder->getUnmatchedPatterns());
  }

  /**
   * Create a builder for a database with 3 tables and a view.
   *
   * @param string $profile
   *   The rules of the profile, as YAML.
   * @param string $preset
   *   The rules of the preset, as YAML.
   * @param list<string> $structure
   *   Names or patterns of tables to write without their rows.
   * @param list<string> $excluded
   *   Names or patterns of tables to leave out.
   */
  protected function createBuilder(string $profile, string $preset = '{}', array $structure = [], array $excluded = []): PlanBuilder {
    $id = new Column('id', 'int', 'int', FALSE);
    $message = new Column('message', 'text', 'text', TRUE, FALSE, 65535);
    $schema = new Schema([
      new Table('log', '', [$id, $message]),
      new Table('log_old', '', [$id, $message]),
      new Table('member', '', [$id, new Column('name', 'varchar', 'varchar(50)', TRUE, FALSE, 50), new Column('mail', 'varchar', 'varchar(50)', TRUE, FALSE, 50)]),
    ], [new View('names', '', '', ['name'])]);
    $parser = new RuleParser();

    return new PlanBuilder($schema, $parser->parse((array) Yaml::parse($profile), 'tables'), $parser->parse((array) Yaml::parse($preset), 'tables'), $structure, $excluded);
  }

}
