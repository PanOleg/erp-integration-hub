<?php

declare(strict_types=1);

namespace App\Integration\Shop;

/**
 * Підпис вебхуків HMAC-SHA256 від «сирого» тіла запиту.
 * Заголовок: X-Signature: sha256=<hex>. Порівняння — hash_equals (стійке до timing-атак).
 */
final class WebhookSignature
{
    public static function sign(string $body, string $secret): string
    {
        return 'sha256=' . hash_hmac('sha256', $body, $secret);
    }

    public static function verify(string $body, ?string $header, string $secret): bool
    {
        return $header !== null && $header !== '' && hash_equals(self::sign($body, $secret), trim($header));
    }
}
