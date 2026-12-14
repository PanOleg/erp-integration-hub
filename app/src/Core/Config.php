<?php

declare(strict_types=1);

namespace App\Core;

/**
 * Доступ до конфігурації через змінні оточення (12-factor).
 * Усі значення за замовчуванням безпечні лише для локального демо.
 */
final class Config
{
    public static function get(string $key, ?string $default = null): ?string
    {
        $value = getenv($key);

        return ($value === false || $value === '') ? $default : $value;
    }

    /** Базова адреса, за якою застосунок звертається до «зовнішніх» мок-сервісів. */
    public static function internalUrl(string $path): string
    {
        return rtrim((string) self::get('INTERNAL_BASE_URL', 'http://web'), '/') . $path;
    }
}
