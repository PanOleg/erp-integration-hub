<?php

declare(strict_types=1);

namespace App\Domain\Dashboard;

use App\Core\Database;

/** Агрегати для головного екрана: продажі, воронка статусів, здоров'я інтеграцій. */
final class DashboardService
{
    public function __construct(private readonly Database $db)
    {
    }

    public function summary(): array
    {
        $kpi = $this->db->fetchOne(
            "SELECT COUNT(*) AS orders_30d,
                    COALESCE(SUM(total), 0) AS revenue_30d,
                    COALESCE(AVG(total), 0) AS avg_check,
                    COALESCE(SUM(margin), 0) AS margin_30d,
                    SUM(DATE(created_at) = CURDATE()) AS orders_today
               FROM orders
              WHERE status <> 'cancelled' AND created_at >= NOW() - INTERVAL 30 DAY"
        );

        $byDay = $this->db->fetchAll(
            "SELECT DATE(created_at) AS day, COUNT(*) AS orders, COALESCE(SUM(total), 0) AS revenue
               FROM orders
              WHERE created_at >= CURDATE() - INTERVAL 13 DAY AND status <> 'cancelled'
           GROUP BY DATE(created_at)
           ORDER BY day"
        );
        // Заповнюємо дні без продажів нулями, щоб графік був безперервним.
        $indexed = array_column($byDay, null, 'day');
        $series = [];
        for ($i = 13; $i >= 0; $i--) {
            $day = date('Y-m-d', strtotime("-{$i} day"));
            $series[] = [
                'day' => $day,
                'orders' => (int) ($indexed[$day]['orders'] ?? 0),
                'revenue' => (float) ($indexed[$day]['revenue'] ?? 0),
            ];
        }

        $funnel = $this->db->fetchAll(
            'SELECT s.code, s.name, s.color, COUNT(o.id) AS cnt
               FROM order_statuses s
          LEFT JOIN orders o ON o.status = s.code
           GROUP BY s.code, s.name, s.color, s.sort
           ORDER BY s.sort'
        );

        $integrations = $this->db->fetchAll(
            "SELECT `system`,
                    COUNT(*) AS total,
                    SUM(status = 'success') AS success,
                    SUM(status = 'error') AS errors,
                    SUM(status = 'duplicate') AS duplicates,
                    ROUND(AVG(duration_ms)) AS avg_ms
               FROM integration_logs
              WHERE created_at >= NOW() - INTERVAL 1 DAY
           GROUP BY `system`
           ORDER BY total DESC"
        );

        $topProducts = $this->db->fetchAll(
            "SELECT i.sku, i.name, SUM(i.qty) AS qty, SUM(i.line_total) AS revenue
               FROM order_items i
               JOIN orders o ON o.id = i.order_id AND o.status <> 'cancelled'
           GROUP BY i.sku, i.name
           ORDER BY revenue DESC
              LIMIT 5"
        );

        $recent = $this->db->fetchAll(
            "SELECT r.id, r.result, r.created_at, r.depth, ar.name AS rule_name, o.number AS order_number, o.id AS order_id
               FROM automation_runs r
               JOIN automation_rules ar ON ar.id = r.rule_id
          LEFT JOIN orders o ON o.id = r.order_id
           ORDER BY r.id DESC
              LIMIT 8"
        );

        $outbox = array_map('intval', array_column(
            $this->db->fetchAll('SELECT status, COUNT(*) AS cnt FROM outbox_jobs GROUP BY status'),
            'cnt',
            'status',
        ));

        return [
            'kpi' => [
                'orders_30d' => (int) $kpi['orders_30d'],
                'orders_today' => (int) $kpi['orders_today'],
                'revenue_30d' => (float) $kpi['revenue_30d'],
                'avg_check' => round((float) $kpi['avg_check'], 2),
                'margin_30d' => (float) $kpi['margin_30d'],
                'margin_pct' => (float) $kpi['revenue_30d'] > 0 ? round((float) $kpi['margin_30d'] / (float) $kpi['revenue_30d'] * 100, 1) : 0,
            ],
            'series' => $series,
            'funnel' => array_map(static fn (array $r) => [...$r, 'cnt' => (int) $r['cnt']], $funnel),
            'integrations' => array_map(static fn (array $r) => array_map(static fn ($v) => is_numeric($v) ? (int) $v : $v, $r), $integrations),
            'outbox' => $outbox,
            'top_products' => $topProducts,
            'recent_automation' => $recent,
        ];
    }
}
