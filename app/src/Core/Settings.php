<?php

declare(strict_types=1);

namespace App\Core;

/**
 * Key-value налаштування в БД: курси валют, режим «збою» перевізника,
 * кеш OAuth-токена тощо. Аналог системних довідників у ERP.
 */
final class Settings
{
    public function __construct(private readonly Database $db)
    {
    }

    public function get(string $key, ?string $default = null): ?string
    {
        $value = $this->db->fetchValue('SELECT `value` FROM settings WHERE `key` = ?', [$key]);

        return $value === null ? $default : (string) $value;
    }

    public function set(string $key, string $value): void
    {
        $this->db->execute(
            'INSERT INTO settings (`key`, `value`) VALUES (?, ?) ON DUPLICATE KEY UPDATE `value` = VALUES(`value`)',
            [$key, $value],
        );
    }

    public function delete(string $key): void
    {
        $this->db->execute('DELETE FROM settings WHERE `key` = ?', [$key]);
    }

    /** @return array<string, string> */
    public function all(string $prefix = ''): array
    {
        $rows = $this->db->fetchAll('SELECT `key`, `value` FROM settings WHERE `key` LIKE ? ORDER BY `key`', [$prefix . '%']);

        return array_column($rows, 'value', 'key');
    }
}
