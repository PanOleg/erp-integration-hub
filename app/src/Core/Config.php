<?php

declare(strict_types=1);

namespace App\Core;

/**
 * Доступ до конфігурації через змінні оточення (12-factor).
 *
 * У Docker змінні задає docker-compose. На віртуальному хостингу задати їх ніде,
 * тому додатково читається файл app/.env (KEY=VALUE). Справжні змінні оточення
 * мають пріоритет над файлом. Усі значення за замовчуванням безпечні лише для локального демо.
 */
final class Config
{
    /** @var array<string, string>|null значення з app/.env (null — файл ще не читали) */
    private static ?array $file = null;

    public static function get(string $key, ?string $default = null): ?string
    {
        $value = getenv($key);
        if ($value === false || $value === '') {
            $value = self::fromFile()[$key] ?? '';
        }

        return $value === '' ? $default : $value;
    }

    /** Базова адреса, за якою застосунок звертається до «зовнішніх» мок-сервісів. */
    public static function internalUrl(string $path): string
    {
        return rtrim((string) self::get('INTERNAL_BASE_URL', 'http://web'), '/') . $path;
    }

    /** @return array<string, string> */
    private static function fromFile(): array
    {
        if (self::$file !== null) {
            return self::$file;
        }
        self::$file = [];
        $path = dirname(__DIR__, 2) . '/.env';
        if (!is_readable($path)) {
            return self::$file;
        }
        foreach (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            if (preg_match('/^\s*([A-Z0-9_]+)\s*=\s*(.*?)\s*$/', $line, $m) === 1) {
                self::$file[$m[1]] = trim($m[2], '"\'');
            }
        }

        return self::$file;
    }
}
