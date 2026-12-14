-- SQL-перевірки цілісності даних (ті самі, що в розділі «Діагностика»).
-- Виконувати в Adminer: http://localhost:8089, база erp.

-- ======================================================================
-- Дублікати клієнтів за email
-- Один email — кілька карток клієнта. Історія покупок і знижки розпорошуються.
-- Як усунути: Об'єднати картки; дедуплікувати при імпорті за нормалізованим телефоном і email (див. CustomerRepository::upsert).
SELECT LOWER(email) AS email, COUNT(*) AS cards, GROUP_CONCAT(id ORDER BY id) AS customer_ids,
       GROUP_CONCAT(name ORDER BY id SEPARATOR ' | ') AS names
  FROM customers
 WHERE email IS NOT NULL
 GROUP BY LOWER(email)
HAVING COUNT(*) > 1;

-- ======================================================================
-- Розрахункові поля не збігаються з позиціями
-- Сума замовлення ≠ сума рядків − знижка. Причина — ручне редагування БД або імпорт в обхід перерахунку.
-- Як усунути: POST /api/v1/orders/{id}/recalculate; заборонити запис сум напряму, лише через OrderCalculator.
SELECT o.id, o.number, o.total AS stored_total,
       ROUND(SUM(i.line_total) - o.discount, 2) AS expected_total
  FROM orders o
  JOIN order_items i ON i.order_id = o.id
 GROUP BY o.id, o.number, o.total, o.discount
HAVING ABS(o.total - (SUM(i.line_total) - o.discount)) > 0.01;

-- ======================================================================
-- Замовлення «зависли» у статусі
-- Підтверджені, але не оплачені понад 2 доби, або в комплектації понад добу.
-- Як усунути: Перевірити, чи спрацювала автоматизація / чи не впала задача перевізника; додати правило-нагадування.
SELECT o.id, o.number, o.status, o.updated_at,
       TIMESTAMPDIFF(HOUR, o.updated_at, NOW()) AS hours_in_status
  FROM orders o
 WHERE (o.status = 'confirmed'  AND o.updated_at < NOW() - INTERVAL 2 DAY)
    OR (o.status = 'assembling' AND o.updated_at < NOW() - INTERVAL 1 DAY)
 ORDER BY o.updated_at;

-- ======================================================================
-- Інтеграційні задачі в статусі dead
-- Задачу не вдалося виконати після всіх спроб або зовнішня система відхилила дані (4xx).
-- Як усунути: Відкрити журнал за correlation_id, виправити дані (напр., телефон клієнта) і натиснути «Повторити».
SELECT j.id, j.type, o.number, j.attempts, j.last_error, j.correlation_id
  FROM outbox_jobs j
  LEFT JOIN orders o ON o.id = j.order_id
 WHERE j.status = 'dead'
 ORDER BY j.id DESC;

-- ======================================================================
-- Резерв перевищує фізичний залишок
-- reserved > quantity: продано більше, ніж є на складі.
-- Як усунути: Інвентаризація складу; резерв лише атомарним UPDATE з умовою quantity - reserved >= qty.
SELECT p.sku, w.code AS warehouse, s.quantity, s.reserved
  FROM stock s
  JOIN products p ON p.id = s.product_id
  JOIN warehouses w ON w.id = s.warehouse_id
 WHERE s.reserved > s.quantity OR s.quantity < 0;

-- ======================================================================
-- Відправлені замовлення без ТТН
-- Статус «Відправлено» виставлено вручну в обхід інтеграції з перевізником.
-- Як усунути: Обмежити ручний перехід у «Відправлено»; статус має ставити лише автоматизація після створення ТТН.
SELECT o.id, o.number, o.updated_at
  FROM orders o
 WHERE o.status IN ('shipped', 'delivered')
   AND NOT EXISTS (
       SELECT 1 FROM custom_field_values v
         JOIN custom_fields f ON f.id = v.field_id AND f.entity = 'order' AND f.code = 'ttn'
        WHERE v.entity_id = o.id AND v.value IS NOT NULL);

-- ======================================================================
-- Заблоковані зациклення автоматизацій (7 днів)
-- Правила, які намагались спрацювати повторно в межах одного ланцюжка. Захист спрацював, але логіку правил варто переглянути.
-- Як усунути: Знайти пару правил, що «перекидають» статус одне одному, і додати умову або вимкнути одне з них.
SELECT r.rule_id, ar.name, COUNT(*) AS blocked, MAX(r.created_at) AS last_at
  FROM automation_runs r
  JOIN automation_rules ar ON ar.id = r.rule_id
 WHERE r.result = 'loop_blocked' AND r.created_at > NOW() - INTERVAL 7 DAY
 GROUP BY r.rule_id, ar.name
 ORDER BY blocked DESC;
