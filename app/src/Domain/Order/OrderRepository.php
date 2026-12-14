<?php

declare(strict_types=1);

namespace App\Domain\Order;

use App\Core\Database;
use App\Domain\CustomField\CustomFieldRepository;

/**
 * Читання/запис замовлень. find() повертає «повну картку»: клієнт, позиції,
 * склад і кастомні поля (ключ cf) — саме з неї будуються умови автоматизацій
 * та контекст друкованих форм.
 */
final class OrderRepository
{
    private const MONEY_FIELDS = ['subtotal', 'discount', 'total', 'cost_total', 'margin', 'margin_pct', 'weight_kg'];

    public function __construct(
        private readonly Database $db,
        private readonly CustomFieldRepository $customFields,
    ) {
    }

    public function find(int $id): ?array
    {
        $order = $this->db->fetchOne('SELECT * FROM orders WHERE id = ?', [$id]);
        if ($order === null) {
            return null;
        }

        $order = self::cast($order);
        $order['customer'] = $this->db->fetchOne('SELECT * FROM customers WHERE id = ?', [$order['customer_id']]);
        $order['warehouse'] = $order['warehouse_id']
            ? $this->db->fetchOne('SELECT * FROM warehouses WHERE id = ?', [$order['warehouse_id']])
            : null;
        $order['items'] = array_map(
            static fn (array $i) => [...$i, 'qty' => (int) $i['qty'], 'price' => (float) $i['price'], 'cost_price' => (float) $i['cost_price'], 'weight_kg' => (float) $i['weight_kg'], 'line_total' => (float) $i['line_total']],
            $this->db->fetchAll('SELECT * FROM order_items WHERE order_id = ? ORDER BY id', [$id]),
        );
        $order['cf'] = $this->customFields->valuesFor('order', $id);

        return $order;
    }

    public function findIdByExternal(string $source, string $externalId): ?int
    {
        $id = $this->db->fetchValue('SELECT id FROM orders WHERE source = ? AND external_id = ?', [$source, $externalId]);

        return $id === null ? null : (int) $id;
    }

    /** Список для канбану/таблиці з фільтрами. */
    public function list(array $filters = []): array
    {
        $where = ['1 = 1'];
        $params = [];

        if (!empty($filters['status'])) {
            $where[] = 'o.status = ?';
            $params[] = $filters['status'];
        }
        if (!empty($filters['source'])) {
            $where[] = 'o.source = ?';
            $params[] = $filters['source'];
        }
        if (!empty($filters['q'])) {
            $where[] = '(o.number LIKE ? OR c.name LIKE ? OR c.phone LIKE ? OR o.external_id LIKE ?)';
            $like = '%' . $filters['q'] . '%';
            array_push($params, $like, $like, $like, $like);
        }

        $rows = $this->db->fetchAll(
            'SELECT o.*, c.name AS customer_name, c.phone AS customer_phone, c.type AS customer_type,
                    w.code AS warehouse_code,
                    (SELECT cfv.value FROM custom_field_values cfv
                       JOIN custom_fields cf ON cf.id = cfv.field_id AND cf.entity = \'order\' AND cf.code = \'priority\'
                      WHERE cfv.entity_id = o.id) AS priority,
                    (SELECT cfv.value FROM custom_field_values cfv
                       JOIN custom_fields cf ON cf.id = cfv.field_id AND cf.entity = \'order\' AND cf.code = \'ttn\'
                      WHERE cfv.entity_id = o.id) AS ttn
               FROM orders o
               JOIN customers c ON c.id = o.customer_id
          LEFT JOIN warehouses w ON w.id = o.warehouse_id
              WHERE ' . implode(' AND ', $where) . '
           ORDER BY o.created_at DESC, o.id DESC
              LIMIT 500',
            $params,
        );

        return array_map(self::cast(...), $rows);
    }

    public function insert(array $data): int
    {
        // Тимчасовий номер, щоб отримати id; людський номер будуємо від id.
        $id = $this->db->insert('orders', [...$data, 'number' => 'TMP-' . bin2hex(random_bytes(6))]);
        $this->db->update('orders', ['number' => self::formatNumber($id)], ['id' => $id]);

        return $id;
    }

    public static function formatNumber(int $id): string
    {
        return 'ORD-' . (10000 + $id);
    }

    /** @param list<array<string, mixed>> $items */
    public function insertItems(int $orderId, array $items): void
    {
        foreach ($items as $item) {
            $this->db->insert('order_items', [
                'order_id' => $orderId,
                'product_id' => $item['product_id'],
                'sku' => $item['sku'],
                'name' => $item['name'],
                'qty' => $item['qty'],
                'price' => $item['price'],
                'cost_price' => $item['cost_price'],
                'weight_kg' => $item['weight_kg'],
                'line_total' => OrderCalculator::lineTotal((int) $item['qty'], (float) $item['price']),
            ]);
        }
    }

    public function updateFields(int $id, array $data): void
    {
        if ($data !== []) {
            $this->db->update('orders', $data, ['id' => $id]);
        }
    }

    public function addHistory(int $orderId, ?string $from, string $to, string $actor, ?string $comment = null): void
    {
        $this->db->insert('order_status_history', [
            'order_id' => $orderId,
            'from_status' => $from,
            'to_status' => $to,
            'actor' => $actor,
            'comment' => $comment !== null ? mb_substr($comment, 0, 255) : null,
        ]);
    }

    public function addComment(int $orderId, string $author, string $body): void
    {
        $this->db->insert('order_comments', ['order_id' => $orderId, 'author' => $author, 'body' => $body]);
    }

    /**
     * Єдина хронологія замовлення: зміни статусів, коментарі, спрацювання правил.
     * Це перше, що відкривають при розборі інциденту.
     */
    public function timeline(int $orderId): array
    {
        return $this->db->fetchAll(
            "SELECT 'status' AS kind, h.created_at, h.actor, h.from_status, h.to_status, h.comment AS text,
                    NULL AS result, NULL AS rule_name, NULL AS details, NULL AS chain_id, NULL AS depth
               FROM order_status_history h WHERE h.order_id = :id1
             UNION ALL
             SELECT 'comment', c.created_at, c.author, NULL, NULL, c.body, NULL, NULL, NULL, NULL, NULL
               FROM order_comments c WHERE c.order_id = :id2
             UNION ALL
             SELECT 'automation', r.created_at, CONCAT('automation:#', r.rule_id), NULL, NULL, r.event,
                    r.result, ar.name, r.details, r.chain_id, r.depth
               FROM automation_runs r JOIN automation_rules ar ON ar.id = r.rule_id
              WHERE r.order_id = :id3
           ORDER BY created_at, kind",
            ['id1' => $orderId, 'id2' => $orderId, 'id3' => $orderId],
        );
    }

    private static function cast(array $row): array
    {
        foreach (self::MONEY_FIELDS as $field) {
            if (array_key_exists($field, $row)) {
                $row[$field] = (float) $row[$field];
            }
        }
        foreach (['id', 'customer_id', 'items_count'] as $field) {
            if (array_key_exists($field, $row)) {
                $row[$field] = (int) $row[$field];
            }
        }
        if (array_key_exists('warehouse_id', $row) && $row['warehouse_id'] !== null) {
            $row['warehouse_id'] = (int) $row['warehouse_id'];
        }

        return $row;
    }
}
