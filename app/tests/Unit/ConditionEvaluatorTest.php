<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Domain\Automation\ConditionEvaluator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ConditionEvaluatorTest extends TestCase
{
    private const FACTS = [
        'order' => ['total' => '32999.00', 'payment_method' => 'cod', 'cf' => ['priority' => 'VIP', 'ttn' => null]],
        'customer' => ['type' => 'b2b', 'phone' => '380671234567', 'name' => 'ТОВ «Готель Карпати»'],
        'event' => ['from' => 'new', 'to' => 'confirmed'],
    ];

    #[DataProvider('cases')]
    public function testOperators(array $condition, bool $expected): void
    {
        self::assertSame($expected, (new ConditionEvaluator())->matches([$condition], self::FACTS));
    }

    public static function cases(): iterable
    {
        yield 'eq: рядкове значення' => [['field' => 'event.to', 'op' => 'eq', 'value' => 'confirmed'], true];
        yield 'eq: числа як рядок і число' => [['field' => 'order.total', 'op' => 'eq', 'value' => 32999], true];
        yield 'neq' => [['field' => 'order.payment_method', 'op' => 'neq', 'value' => 'card'], true];
        yield 'gte' => [['field' => 'order.total', 'op' => 'gte', 'value' => 30000], true];
        yield 'lt: false' => [['field' => 'order.total', 'op' => 'lt', 'value' => 30000], false];
        yield 'in' => [['field' => 'customer.type', 'op' => 'in', 'value' => ['b2b', 'vip']], true];
        yield 'not_in' => [['field' => 'customer.type', 'op' => 'not_in', 'value' => ['b2c']], true];
        yield 'contains без урахування регістру' => [['field' => 'customer.name', 'op' => 'contains', 'value' => 'карпати'], true];
        yield 'вкладене кастомне поле' => [['field' => 'order.cf.priority', 'op' => 'eq', 'value' => 'VIP'], true];
        yield 'empty для null' => [['field' => 'order.cf.ttn', 'op' => 'empty'], true];
        yield 'empty для відсутнього поля' => [['field' => 'order.missing.path', 'op' => 'empty'], true];
        yield 'not_empty' => [['field' => 'customer.phone', 'op' => 'not_empty'], true];
        yield 'gt на нечисловому значенні' => [['field' => 'customer.type', 'op' => 'gt', 'value' => 1], false];
    }

    public function testAllConditionsMustMatch(): void
    {
        $evaluator = new ConditionEvaluator();

        self::assertTrue($evaluator->matches([
            ['field' => 'event.to', 'op' => 'eq', 'value' => 'confirmed'],
            ['field' => 'order.payment_method', 'op' => 'eq', 'value' => 'cod'],
        ], self::FACTS));

        self::assertFalse($evaluator->matches([
            ['field' => 'event.to', 'op' => 'eq', 'value' => 'confirmed'],
            ['field' => 'order.payment_method', 'op' => 'eq', 'value' => 'card'],
        ], self::FACTS));
    }

    public function testAnyGroupIsOr(): void
    {
        self::assertTrue((new ConditionEvaluator())->matches([
            ['any' => [
                ['field' => 'customer.type', 'op' => 'eq', 'value' => 'b2c'],
                ['field' => 'order.cf.priority', 'op' => 'eq', 'value' => 'VIP'],
            ]],
        ], self::FACTS));
    }

    public function testEmptyConditionsAlwaysMatch(): void
    {
        self::assertTrue((new ConditionEvaluator())->matches([], self::FACTS));
    }

    public function testUnknownOperatorThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new ConditionEvaluator())->matches([['field' => 'event.to', 'op' => 'regex', 'value' => '.*']], self::FACTS);
    }
}
