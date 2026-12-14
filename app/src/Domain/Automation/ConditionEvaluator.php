<?php

declare(strict_types=1);

namespace App\Domain\Automation;

/**
 * Обчислення умов правила над «фактами» (order, customer, event).
 *
 * Формат умов (JSON у БД), усі умови верхнього рівня об'єднуються через AND:
 *   [
 *     {"field": "event.to",        "op": "eq",  "value": "paid"},
 *     {"field": "order.total",     "op": "gte", "value": 20000},
 *     {"any": [                                     ← група OR
 *       {"field": "customer.type", "op": "eq", "value": "b2b"},
 *       {"field": "order.cf.priority", "op": "eq", "value": "VIP"}
 *     ]}
 *   ]
 */
final class ConditionEvaluator
{
    public const OPERATORS = [
        'eq' => '=', 'neq' => '≠', 'gt' => '>', 'gte' => '≥', 'lt' => '<', 'lte' => '≤',
        'in' => 'в списку', 'not_in' => 'не в списку', 'contains' => 'містить',
        'empty' => 'порожнє', 'not_empty' => 'заповнене',
    ];

    /** @param list<array<string, mixed>> $conditions */
    public function matches(array $conditions, array $facts): bool
    {
        foreach ($conditions as $condition) {
            if (!$this->matchOne($condition, $facts)) {
                return false;
            }
        }

        return true;
    }

    private function matchOne(array $condition, array $facts): bool
    {
        if (isset($condition['any'])) {
            foreach ($condition['any'] as $sub) {
                if ($this->matchOne($sub, $facts)) {
                    return true;
                }
            }

            return false;
        }

        $actual = self::resolve($facts, (string) $condition['field']);
        $expected = $condition['value'] ?? null;

        return match ($condition['op']) {
            'eq' => self::equals($actual, $expected),
            'neq' => !self::equals($actual, $expected),
            'gt' => is_numeric($actual) && (float) $actual > (float) $expected,
            'gte' => is_numeric($actual) && (float) $actual >= (float) $expected,
            'lt' => is_numeric($actual) && (float) $actual < (float) $expected,
            'lte' => is_numeric($actual) && (float) $actual <= (float) $expected,
            'in' => in_array((string) $actual, array_map('strval', (array) $expected), true),
            'not_in' => !in_array((string) $actual, array_map('strval', (array) $expected), true),
            'contains' => is_scalar($actual) && str_contains(mb_strtolower((string) $actual), mb_strtolower((string) $expected)),
            'empty' => $actual === null || $actual === '' || $actual === [],
            'not_empty' => !($actual === null || $actual === '' || $actual === []),
            default => throw new \InvalidArgumentException("Невідомий оператор «{$condition['op']}»"),
        };
    }

    /** Доступ до вкладених значень за шляхом «order.cf.priority». */
    public static function resolve(array $data, string $path): mixed
    {
        $current = $data;
        foreach (explode('.', $path) as $segment) {
            if (!is_array($current) || !array_key_exists($segment, $current)) {
                return null;
            }
            $current = $current[$segment];
        }

        return $current;
    }

    /** Числа порівнюємо як числа ("100.00" == 100), решту — як рядки. */
    private static function equals(mixed $actual, mixed $expected): bool
    {
        if (is_numeric($actual) && is_numeric($expected)) {
            return abs((float) $actual - (float) $expected) < 0.0001;
        }
        if (is_bool($expected)) {
            return (bool) $actual === $expected;
        }

        return (string) $actual === (string) $expected;
    }
}
