<?php

declare(strict_types=1);

namespace App\Core;

/**
 * Correlation ID поточного запиту/задачі.
 *
 * Один ID проходить увесь ланцюжок: вебхук магазину → створення замовлення →
 * автоматизації → задача в outbox → виклик перевізника. За ним у логах
 * інтеграцій знаходиться повна історія інциденту (L2/L3-розбір).
 */
final class RequestContext
{
    private static ?string $correlationId = null;

    public static function start(?string $incoming = null): string
    {
        $valid = $incoming !== null && preg_match('/^[A-Za-z0-9\-]{6,64}$/', $incoming) === 1;
        self::$correlationId = $valid ? $incoming : self::generate();

        return self::$correlationId;
    }

    public static function set(?string $correlationId): void
    {
        self::$correlationId = $correlationId ?: self::generate();
    }

    public static function correlationId(): string
    {
        return self::$correlationId ??= self::generate();
    }

    private static function generate(): string
    {
        return 'cid-' . bin2hex(random_bytes(6));
    }
}
