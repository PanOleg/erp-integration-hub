<?php

declare(strict_types=1);

namespace App\Domain\Catalog;

use App\Core\Database;

final class ProductRepository
{
    public function __construct(private readonly Database $db)
    {
    }

    public function findBySku(string $sku): ?array
    {
        return $this->db->fetchOne('SELECT * FROM products WHERE sku = ?', [$sku]);
    }

    /** Каталог із залишками по складах UA/PL і розрахунковою маржею. */
    public function listWithStock(): array
    {
        $rows = $this->db->fetchAll(
            "SELECT p.*,
                    COALESCE(SUM(CASE WHEN w.code = 'UA' THEN s.quantity END), 0) AS stock_ua,
                    COALESCE(SUM(CASE WHEN w.code = 'UA' THEN s.reserved END), 0) AS reserved_ua,
                    COALESCE(SUM(CASE WHEN w.code = 'PL' THEN s.quantity END), 0) AS stock_pl,
                    COALESCE(SUM(CASE WHEN w.code = 'PL' THEN s.reserved END), 0) AS reserved_pl
               FROM products p
          LEFT JOIN stock s ON s.product_id = p.id
          LEFT JOIN warehouses w ON w.id = s.warehouse_id
           GROUP BY p.id
           ORDER BY p.category, p.name"
        );

        return array_map(static function (array $p): array {
            $price = (float) $p['price'];
            $cost = (float) $p['cost_price'];

            return [
                ...$p,
                'id' => (int) $p['id'],
                'price' => $price,
                'cost_price' => $cost,
                'weight_kg' => (float) $p['weight_kg'],
                'supplier_stock' => (int) $p['supplier_stock'],
                'stock_ua' => (int) $p['stock_ua'],
                'reserved_ua' => (int) $p['reserved_ua'],
                'stock_pl' => (int) $p['stock_pl'],
                'reserved_pl' => (int) $p['reserved_pl'],
                'margin_pct' => $price > 0 ? round(($price - $cost) / $price * 100, 1) : 0,
            ];
        }, $rows);
    }

    public function create(array $data): int
    {
        return $this->db->insert('products', $data);
    }

    public function update(int $id, array $data): void
    {
        $this->db->update('products', $data, ['id' => $id]);
    }
}
