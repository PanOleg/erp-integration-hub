<?php

declare(strict_types=1);

namespace App\Domain\Diagnostics;

use App\Core\Database;

/**
 * SQL-перевірки цілісності даних — «health check» для L2/L3-підтримки.
 *
 * Кожна перевірка — це SQL-запит, пояснення, ЩО означає знахідка, і рекомендація,
 * як усунути ПЕРШОПРИЧИНУ (а не лише наслідок). SQL показується в UI як є.
 */
final class DiagnosticsService
{
    public function __construct(private readonly Database $db)
    {
    }

    public function checks(): array
    {
        return [
            [
                'code' => 'duplicate_customers',
                'title' => 'Дублікати клієнтів за email',
                'severity' => 'warning',
                'explain' => 'Один email — кілька карток клієнта. Історія покупок і знижки розпорошуються.',
                'fix' => 'Об\'єднати картки; дедуплікувати при імпорті за нормалізованим телефоном і email (див. CustomerRepository::upsert).',
                'sql' => "SELECT LOWER(email) AS email, COUNT(*) AS cards, GROUP_CONCAT(id ORDER BY id) AS customer_ids,
       GROUP_CONCAT(name ORDER BY id SEPARATOR ' | ') AS names
  FROM customers
 WHERE email IS NOT NULL
 GROUP BY LOWER(email)
HAVING COUNT(*) > 1",
            ],
            [
                'code' => 'totals_mismatch',
                'title' => 'Розрахункові поля не збігаються з позиціями',
                'severity' => 'critical',
                'explain' => 'Сума замовлення ≠ сума рядків − знижка. Причина — ручне редагування БД або імпорт в обхід перерахунку.',
                'fix' => 'POST /api/v1/orders/{id}/recalculate; заборонити запис сум напряму, лише через OrderCalculator.',
                'sql' => "SELECT o.id, o.number, o.total AS stored_total,
       ROUND(SUM(i.line_total) - o.discount, 2) AS expected_total
  FROM orders o
  JOIN order_items i ON i.order_id = o.id
 GROUP BY o.id, o.number, o.total, o.discount
HAVING ABS(o.total - (SUM(i.line_total) - o.discount)) > 0.01",
            ],
            [
                'code' => 'stuck_orders',
                'title' => 'Замовлення «зависли» у статусі',
                'severity' => 'warning',
                'explain' => 'Підтверджені, але не оплачені понад 2 доби, або в комплектації понад добу.',
                'fix' => 'Перевірити, чи спрацювала автоматизація / чи не впала задача перевізника; додати правило-нагадування.',
                'sql' => "SELECT o.id, o.number, o.status, o.updated_at,
       TIMESTAMPDIFF(HOUR, o.updated_at, NOW()) AS hours_in_status
  FROM orders o
 WHERE (o.status = 'confirmed'  AND o.updated_at < NOW() - INTERVAL 2 DAY)
    OR (o.status = 'assembling' AND o.updated_at < NOW() - INTERVAL 1 DAY)
 ORDER BY o.updated_at",
            ],
            [
                'code' => 'dead_jobs',
                'title' => 'Інтеграційні задачі в статусі dead',
                'severity' => 'critical',
                'explain' => 'Задачу не вдалося виконати після всіх спроб або зовнішня система відхилила дані (4xx).',
                'fix' => 'Відкрити журнал за correlation_id, виправити дані (напр., телефон клієнта) і натиснути «Повторити».',
                'sql' => "SELECT j.id, j.type, o.number, j.attempts, j.last_error, j.correlation_id
  FROM outbox_jobs j
  LEFT JOIN orders o ON o.id = j.order_id
 WHERE j.status = 'dead'
 ORDER BY j.id DESC",
            ],
            [
                'code' => 'stock_inconsistency',
                'title' => 'Резерв перевищує фізичний залишок',
                'severity' => 'critical',
                'explain' => 'reserved > quantity: продано більше, ніж є на складі.',
                'fix' => 'Інвентаризація складу; резерв лише атомарним UPDATE з умовою quantity - reserved >= qty.',
                'sql' => "SELECT p.sku, w.code AS warehouse, s.quantity, s.reserved
  FROM stock s
  JOIN products p ON p.id = s.product_id
  JOIN warehouses w ON w.id = s.warehouse_id
 WHERE s.reserved > s.quantity OR s.quantity < 0",
            ],
            [
                'code' => 'shipped_without_ttn',
                'title' => 'Відправлені замовлення без ТТН',
                'severity' => 'warning',
                'explain' => 'Статус «Відправлено» виставлено вручну в обхід інтеграції з перевізником.',
                'fix' => 'Обмежити ручний перехід у «Відправлено»; статус має ставити лише автоматизація після створення ТТН.',
                'sql' => "SELECT o.id, o.number, o.updated_at
  FROM orders o
 WHERE o.status IN ('shipped', 'delivered')
   AND NOT EXISTS (
       SELECT 1 FROM custom_field_values v
         JOIN custom_fields f ON f.id = v.field_id AND f.entity = 'order' AND f.code = 'ttn'
        WHERE v.entity_id = o.id AND v.value IS NOT NULL)",
            ],
            [
                'code' => 'automation_loops',
                'title' => 'Заблоковані зациклення автоматизацій (7 днів)',
                'severity' => 'info',
                'explain' => 'Правила, які намагались спрацювати повторно в межах одного ланцюжка. Захист спрацював, але логіку правил варто переглянути.',
                'fix' => 'Знайти пару правил, що «перекидають» статус одне одному, і додати умову або вимкнути одне з них.',
                'sql' => "SELECT r.rule_id, ar.name, COUNT(*) AS blocked, MAX(r.created_at) AS last_at
  FROM automation_runs r
  JOIN automation_rules ar ON ar.id = r.rule_id
 WHERE r.result = 'loop_blocked' AND r.created_at > NOW() - INTERVAL 7 DAY
 GROUP BY r.rule_id, ar.name
 ORDER BY blocked DESC",
            ],
        ];
    }

    public function run(): array
    {
        return array_map(function (array $check): array {
            $rows = $this->db->fetchAll($check['sql']);

            return [...$check, 'rows' => $rows, 'count' => count($rows), 'ok' => $rows === []];
        }, $this->checks());
    }
}
