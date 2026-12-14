<?php

declare(strict_types=1);

namespace App\Domain\Automation;

/**
 * Контекст каскаду автоматизацій — основа захисту від зациклення.
 *
 * Коли дія правила змінює статус, виникає нова подія, яка може запустити інші правила.
 * Усі такі спрацювання — один «ланцюжок» (chainId), що має:
 *  1) обмеження глибини (MAX_DEPTH) — страховка від будь-яких нескінченних каскадів;
 *  2) множину вже виконаних «відбитків» (правило + замовлення + подія + payload):
 *     те саме правило на ту саму подію двічі в одному ланцюжку не виконується.
 *
 * Множина спільна для всіх дочірніх контекстів (ArrayObject передається за посиланням).
 */
final class AutomationContext
{
    public const MAX_DEPTH = 6;

    private function __construct(
        public readonly string $chainId,
        public readonly int $depth,
        private readonly \ArrayObject $fired,
    ) {
    }

    public static function root(): self
    {
        return new self('ch-' . bin2hex(random_bytes(5)), 0, new \ArrayObject());
    }

    public function child(): self
    {
        return new self($this->chainId, $this->depth + 1, $this->fired);
    }

    public function isTooDeep(): bool
    {
        return $this->depth >= self::MAX_DEPTH;
    }

    public function hasFired(string $fingerprint): bool
    {
        return isset($this->fired[$fingerprint]);
    }

    public function markFired(string $fingerprint): void
    {
        $this->fired[$fingerprint] = true;
    }

    public static function fingerprint(int $ruleId, int $orderId, string $event, array $payload): string
    {
        ksort($payload);

        return $ruleId . '|' . $orderId . '|' . $event . '|' . json_encode($payload, JSON_UNESCAPED_UNICODE);
    }
}
