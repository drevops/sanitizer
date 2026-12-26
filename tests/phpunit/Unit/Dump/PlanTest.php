<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Tests\Unit\Dump;

use AlexSkrypnyk\PhpunitHelpers\UnitTestCase;
use DrevOps\Sanitizer\Database\Dump\ForeignKey;
use DrevOps\Sanitizer\Database\Dump\Plan;
use DrevOps\Sanitizer\Database\Dump\Schema;
use DrevOps\Sanitizer\Database\Dump\Table;
use DrevOps\Sanitizer\Database\Dump\TableMode;
use DrevOps\Sanitizer\Database\Dump\Trigger;
use DrevOps\Sanitizer\Database\Dump\View;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Unit test for the plan of a dump.
 */
#[CoversClass(Plan::class)]
final class PlanTest extends UnitTestCase {

  #[DataProvider('dataProviderPlan')]
  public function testPlan(array $modes, array $expected_tables, array $expected_with_rows, array $expected_views, array $expected_triggers): void {
    $plan = new Plan($this->createSchema(), $modes);

    $this->assertSame($expected_tables, array_column($plan->getTables(), 'name'));
    $this->assertSame($expected_with_rows, array_column(array_filter($plan->getTables(), $plan->hasRows(...)), 'name'));
    $this->assertSame($expected_views, array_column($plan->getViews(), 'name'));
    $this->assertSame($expected_triggers, array_column($plan->getTriggers(), 'statement'));
  }

  public static function dataProviderPlan(): \Iterator {
    $all = ['123', 'log', 'member'];

    yield 'no modes' => [[], $all, $all, ['names'], ['log trigger', 'member trigger']];
    yield 'copy' => [['log' => TableMode::Copy], $all, $all, ['names'], ['log trigger', 'member trigger']];
    yield 'structure' => [['member' => TableMode::Structure], $all, ['123', 'log'], ['names'], ['log trigger', 'member trigger']];
    yield 'excluded table' => [['log' => TableMode::Exclude], ['123', 'member'], ['123', 'member'], ['names'], ['member trigger']];
    yield 'excluded view' => [['names' => TableMode::Exclude], $all, $all, [], ['log trigger', 'member trigger']];
    yield 'name that is a number' => [['123' => TableMode::Exclude], ['log', 'member'], ['log', 'member'], ['names'], ['log trigger', 'member trigger']];
  }

  public function testUnknownTable(): void {
    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessage('The database has no table or view "missing", "456".');

    new Plan($this->createSchema(), ['log' => TableMode::Copy, 'missing' => TableMode::Exclude, '456' => TableMode::Copy]);
  }

  #[DataProvider('dataProviderIncompleteForeignKeys')]
  public function testIncompleteForeignKeys(array $modes, array $conditions, array $expected): void {
    $schema = new Schema([
      new Table('city', '', []),
      new Table('member', '', [], [new ForeignKey('a', 'city', ['city_id' => 'id']), new ForeignKey('b', 'city', ['born_id' => 'id']), new ForeignKey('c', 'member', ['parent_id' => 'id'])]),
      new Table('order', '', [], [new ForeignKey('d', 'member', ['member_id' => 'id'])]),
    ]);

    $this->assertSame($expected, (new Plan($schema, $modes, $conditions))->getIncompleteForeignKeys());
  }

  public static function dataProviderIncompleteForeignKeys(): \Iterator {
    yield 'all rows' => [[], [], []];
    yield 'no rows' => [['city' => TableMode::Structure], [], ['member' => ['city']]];
    yield 'excluded' => [['city' => TableMode::Exclude], [], ['member' => ['city']]];
    yield 'some rows' => [[], ['member' => 'id = 1'], ['member' => ['member'], 'order' => ['member']]];
    yield 'table without rows of its own' => [['city' => TableMode::Structure, 'member' => TableMode::Structure], [], ['order' => ['member']]];
  }

  /**
   * Create a schema with tables, a view and triggers.
   */
  protected function createSchema(): Schema {
    return new Schema(
      [new Table('123', '', []), new Table('log', '', []), new Table('member', '', [])],
      [new View('names', '', '', ['name'])],
      [new Trigger('log', 'log trigger', '', ''), new Trigger('member', 'member trigger', '', '')],
    );
  }

}
