<?php

declare(strict_types=1);

namespace App\Domain\Order;

/**
 * Розраховувані поля замовлення. Чиста функція без БД: легко тестувати
 * і використовувати як «еталон» при діагностиці розбіжностей (див. Diagnostics).
 */
final class OrderCalculator
{
    /**
     * @param iterable<array{qty:int|float|string, price:float|string, cost_price:float|string, weight_kg?:float|string}> $items
     * @return array{subtotal:float, discount:float, total:float, cost_total:float, margin:float, margin_pct:float, weight_kg:float, items_count:int}
     */
    public function calculate(iterable $items, float $discount = 0.0): array
    {
        $subtotal = $costTotal = $weight = 0.0;
        $count = 0;

        foreach ($items as $item) {
            $qty = (int) $item['qty'];
            $subtotal += self::lineTotal($qty, (float) $item['price']);
            $costTotal += round($qty * (float) $item['cost_price'], 2);
            $weight += $qty * (float) ($item['weight_kg'] ?? 0);
            $count += $qty;
        }

        // Знижка не може бути від'ємною або більшою за суму товарів.
        $discount = round(min(max(0.0, $discount), $subtotal), 2);
        $total = round($subtotal - $discount, 2);
        $margin = round($total - $costTotal, 2);

        return [
            'subtotal' => round($subtotal, 2),
            'discount' => $discount,
            'total' => $total,
            'cost_total' => round($costTotal, 2),
            'margin' => $margin,
            'margin_pct' => $total > 0 ? round($margin / $total * 100, 2) : 0.0,
            'weight_kg' => round($weight, 2),
            'items_count' => $count,
        ];
    }

    public static function lineTotal(int $qty, float $price): float
    {
        return round($qty * $price, 2);
    }
}
