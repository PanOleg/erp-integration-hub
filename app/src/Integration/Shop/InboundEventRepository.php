<?php

declare(strict_types=1);

namespace App\Integration\Shop;

use App\Core\Database;

/**
 * Реєстр оброблених вхідних подій. Магазини повторюють вебхук, якщо не отримали 2xx
 * вчасно — без цього реєстру одне замовлення з'явилося б в ERP кілька разів.
 */
final class InboundEventRepository
{
    public function __construct(private readonly Database $db)
    {
    }

    /** true — подія нова; false — вже оброблялась (дубль). Атомарно завдяки UNIQUE-індексу. */
    public function register(string $source, string $eventId): bool
    {
        return $this->db->execute(
            'INSERT IGNORE INTO inbound_events (source, event_id) VALUES (?, ?)',
            [$source, $eventId],
        ) === 1;
    }

    /** Знімаємо реєстрацію, якщо обробка впала — щоб виправлений повтор пройшов. */
    public function unregister(string $source, string $eventId): void
    {
        $this->db->execute('DELETE FROM inbound_events WHERE source = ? AND event_id = ?', [$source, $eventId]);
    }
}
