<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Domain\Order\OrderCalculator;
use PHPUnit\Framework\TestCase;

final class OrderCalculatorTest extends TestCase
{
    private OrderCalculator $calculator;

    protected function setUp(): void
    {
        $this->calculator = new OrderCalculator();
    }

    public function testCalculatesTotalsMarginAndWeight(): void
    {
        $totals = $this->calculator->calculate([
            ['qty' => 2, 'price' => 1000, 'cost_price' => 700, 'weight_kg' => 1.5],
            ['qty' => 1, 'price' => 499.99, 'cost_price' => 300, 'weight_kg' => 0.25],
        ], 99.99);

        self::assertSame(2499.99, $totals['subtotal']);
        self::assertSame(99.99, $totals['discount']);
        self::assertSame(2400.0, $totals['total']);
        self::assertSame(1700.0, $totals['cost_total']);
        self::assertSame(700.0, $totals['margin']);
        self::assertSame(29.17, $totals['margin_pct']);
        self::assertSame(3.25, $totals['weight_kg']);
        self::assertSame(3, $totals['items_count']);
    }

    public function testDiscountIsClampedToSubtotal(): void
    {
        $totals = $this->calculator->calculate([['qty' => 1, 'price' => 100, 'cost_price' => 50]], 500);

        self::assertSame(100.0, $totals['discount']);
        self::assertSame(0.0, $totals['total']);
        self::assertSame(0.0, $totals['margin_pct'], 'Без ділення на нуль при нульовій сумі');
    }

    public function testNegativeDiscountIsIgnored(): void
    {
        $totals = $this->calculator->calculate([['qty' => 1, 'price' => 100, 'cost_price' => 50]], -20);

        self::assertSame(0.0, $totals['discount']);
        self::assertSame(100.0, $totals['total']);
    }

    public function testEmptyOrderGivesZeros(): void
    {
        $totals = $this->calculator->calculate([]);

        self::assertSame(0.0, $totals['total']);
        self::assertSame(0, $totals['items_count']);
    }
}
