<?php

declare(strict_types=1);

namespace App\Domain\Catalog;

use App\Core\Database;
use App\Core\DomainError;
use App\Domain\Order\OrderRepository;

/**
 * Складська логіка: резерв → відвантаження / зняття резерву.
 *
 * Усі операції ідемпотентні за станом orders.stock_state: повторний виклик
 * (наприклад, через повторне спрацювання правила) не зарезервує товар двічі.
 */
final class InventoryService
{
    public function __construct(
        private readonly Database $db,
        private readonly OrderRepository $orders,
    ) {
    }

    /** Резервує всі позиції на одному складі (пріоритет — склад у країні клієнта). */
    public function reserve(int $orderId): string
    {
        $order = $this->mustFind($orderId);
        if (in_array($order['stock_state'], ['reserved', 'shipped'], true)) {
            return "Резерв уже існує (склад {$order['warehouse']['code']}) — пропущено";
        }

        $warehouses = $this->db->fetchAll('SELECT * FROM warehouses ORDER BY id');
        $country = $order['customer']['country'] ?? 'UA';
        usort($warehouses, static fn (array $a, array $b) => ($b['country'] === $country) <=> ($a['country'] === $country));

        $shortages = [];
        foreach ($warehouses as $warehouse) {
            $missing = $this->shortages($order['items'], (int) $warehouse['id']);
            if ($missing === []) {
                $this->db->transaction(function () use ($order, $warehouse): void {
                    foreach ($order['items'] as $item) {
                        // Умова в WHERE захищає від гонки: двох резервів на останню одиницю.
                        $affected = $this->db->execute(
                            'UPDATE stock SET reserved = reserved + ?
                              WHERE product_id = ? AND warehouse_id = ? AND quantity - reserved >= ?',
                            [$item['qty'], $item['product_id'], $warehouse['id'], $item['qty']],
                        );
                        if ($affected !== 1) {
                            throw new DomainError("Залишок {$item['sku']} змінився під час резервування, повторіть спробу");
                        }
                        $this->movement((int) $item['product_id'], (int) $warehouse['id'], $order['id'], 'reserve', (int) $item['qty']);
                    }
                    $this->orders->updateFields($order['id'], ['warehouse_id' => $warehouse['id'], 'stock_state' => 'reserved']);
                });

                return "Зарезервовано на складі {$warehouse['name']} ({$warehouse['code']})";
            }
            $shortages[$warehouse['code']] = $missing;
        }

        $details = [];
        foreach ($shortages as $code => $items) {
            $details[] = $code . ': ' . implode(', ', $items);
        }
        throw new DomainError('Недостатньо залишку на жодному складі — ' . implode('; ', $details));
    }

    /** Знімає резерв (скасування замовлення). */
    public function release(int $orderId): string
    {
        $order = $this->mustFind($orderId);
        if ($order['stock_state'] !== 'reserved') {
            return 'Активного резерву немає — пропущено';
        }

        $this->db->transaction(function () use ($order): void {
            foreach ($order['items'] as $item) {
                $this->db->execute(
                    'UPDATE stock SET reserved = GREATEST(0, reserved - ?) WHERE product_id = ? AND warehouse_id = ?',
                    [$item['qty'], $item['product_id'], $order['warehouse_id']],
                );
                $this->movement((int) $item['product_id'], (int) $order['warehouse_id'], $order['id'], 'release', (int) $item['qty']);
            }
            $this->orders->updateFields($order['id'], ['stock_state' => 'released']);
        });

        return "Резерв знято (склад {$order['warehouse']['code']})";
    }

    /** Списує зарезервований товар при передачі перевізнику. */
    public function ship(int $orderId): string
    {
        $order = $this->mustFind($orderId);
        if ($order['stock_state'] === 'shipped') {
            return 'Товар уже списано';
        }
        if ($order['stock_state'] !== 'reserved') {
            $this->reserve($orderId);
            $order = $this->mustFind($orderId);
        }

        $this->db->transaction(function () use ($order): void {
            foreach ($order['items'] as $item) {
                $this->db->execute(
                    'UPDATE stock SET quantity = quantity - ?, reserved = GREATEST(0, reserved - ?)
                      WHERE product_id = ? AND warehouse_id = ?',
                    [$item['qty'], $item['qty'], $item['product_id'], $order['warehouse_id']],
                );
                $this->movement((int) $item['product_id'], (int) $order['warehouse_id'], $order['id'], 'ship', -(int) $item['qty']);
            }
            $this->orders->updateFields($order['id'], ['stock_state' => 'shipped']);
        });

        return "Списано зі складу {$order['warehouse']['code']}";
    }

    /** @return list<string> SKU, яких не вистачає на складі */
    private function shortages(array $items, int $warehouseId): array
    {
        $missing = [];
        foreach ($items as $item) {
            $available = (int) $this->db->fetchValue(
                'SELECT quantity - reserved FROM stock WHERE product_id = ? AND warehouse_id = ?',
                [$item['product_id'], $warehouseId],
            );
            if ($available < $item['qty']) {
                $missing[] = "{$item['sku']} (потрібно {$item['qty']}, є {$available})";
            }
        }

        return $missing;
    }

    private function movement(int $productId, int $warehouseId, int $orderId, string $type, int $qty): void
    {
        $this->db->insert('stock_movements', [
            'product_id' => $productId,
            'warehouse_id' => $warehouseId,
            'order_id' => $orderId,
            'type' => $type,
            'qty' => $qty,
        ]);
    }

    private function mustFind(int $orderId): array
    {
        return $this->orders->find($orderId) ?? throw new DomainError("Замовлення #{$orderId} не знайдено");
    }
}
