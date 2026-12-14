<?php

declare(strict_types=1);

namespace App\Integration\Carrier;

use App\Core\Database;
use App\Core\DomainError;
use App\Domain\Order\OrderService;
use App\Integration\IntegrationException;

/**
 * Синхронізація трекінгу (pull): для відправлених замовлень питаємо перевізника про статус
 * і переводимо замовлення в «Доставлено». Запускається воркером періодично або кнопкою в UI.
 */
final class TrackingSync
{
    public function __construct(
        private readonly Database $db,
        private readonly CarrierClient $carrier,
        private readonly OrderService $orders,
    ) {
    }

    /** @return array{checked:int, delivered:int, errors:list<string>} */
    public function run(): array
    {
        $shipped = $this->db->fetchAll(
            "SELECT o.id, o.number, cfv.value AS ttn
               FROM orders o
               JOIN custom_fields cf ON cf.entity = 'order' AND cf.code = 'ttn'
               JOIN custom_field_values cfv ON cfv.field_id = cf.id AND cfv.entity_id = o.id
              WHERE o.status = 'shipped' AND cfv.value IS NOT NULL
              LIMIT 50"
        );

        $report = ['checked' => 0, 'delivered' => 0, 'errors' => []];
        foreach ($shipped as $row) {
            $report['checked']++;
            try {
                $tracking = $this->carrier->tracking((string) $row['ttn'], (int) $row['id']);
                if (($tracking['status'] ?? null) === 'delivered') {
                    $this->orders->changeStatus((int) $row['id'], 'delivered', 'integration:carrier', 'Перевізник підтвердив доставку ТТН ' . $row['ttn']);
                    $report['delivered']++;
                }
            } catch (IntegrationException|DomainError $e) {
                $report['errors'][] = "{$row['number']}: {$e->getMessage()}";
            }
        }

        return $report;
    }
}
