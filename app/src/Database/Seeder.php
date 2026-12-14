<?php

declare(strict_types=1);

namespace App\Database;

use App\Core\Database;
use App\Core\RequestContext;
use App\Domain\Catalog\InventoryService;
use App\Domain\Order\OrderCalculator;
use App\Domain\Order\OrderRepository;
use App\Domain\Order\OrderService;
use App\Integration\Outbox\Outbox;

/**
 * Демо-дані: довідники, каталог зі складами UA/PL, клієнти, правила автоматизацій,
 * шаблони документів та ~20 замовлень у різних статусах.
 *
 * Навмисно закладено кілька «аномалій», які знаходить діагностика:
 * дубль клієнта за email, розбіжність суми замовлення, «завислий» статус,
 * B2B-клієнт без телефону (перевізник відхилить ТТН).
 */
final class Seeder
{
    /** Таблиці в порядку очищення (діти → батьки). */
    private const TABLES = [
        'mock_carrier_shipments', 'documents', 'document_templates', 'integration_logs', 'inbound_events',
        'outbox_jobs', 'automation_runs', 'automation_rules', 'custom_field_values', 'custom_fields',
        'stock_movements', 'order_comments', 'order_status_history', 'order_items', 'orders',
        'customers', 'stock', 'products', 'settings', 'order_statuses', 'warehouses',
    ];

    public function __construct(
        private readonly Database $db,
        private readonly OrderRepository $orders,
        private readonly OrderService $orderService,
        private readonly OrderCalculator $calculator,
        private readonly InventoryService $inventory,
        private readonly Outbox $outbox,
    ) {
    }

    public function isSeeded(): bool
    {
        return (int) $this->db->fetchValue('SELECT COUNT(*) FROM warehouses') > 0;
    }

    public function reset(): void
    {
        $pdo = $this->db->pdo();
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
        foreach (self::TABLES as $table) {
            $pdo->exec("TRUNCATE TABLE `{$table}`");
        }
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
        $this->seed();
    }

    public function seed(): void
    {
        RequestContext::set('cid-seed-' . date('His'));
        $this->dictionaries();
        $this->catalog();
        $this->customers();
        $this->customFields();
        $this->rules();
        $this->templates();
        $this->historicalOrders();
        $this->liveOrders();
    }

    // ------------------------------------------------------------------ довідники

    private function dictionaries(): void
    {
        $this->db->insert('warehouses', ['code' => 'UA', 'name' => 'Склад Київ', 'country' => 'UA', 'city' => 'Київ']);
        $this->db->insert('warehouses', ['code' => 'PL', 'name' => 'Magazyn Warszawa', 'country' => 'PL', 'city' => 'Варшава']);

        $statuses = [
            ['new', 'Новий', '#64748b', ['confirmed', 'cancelled']],
            ['confirmed', 'Підтверджено', '#3b82f6', ['paid', 'assembling', 'new', 'cancelled']],
            ['paid', 'Оплачено', '#8b5cf6', ['assembling', 'cancelled']],
            ['assembling', 'Комплектується', '#f59e0b', ['shipped', 'cancelled']],
            ['shipped', 'Відправлено', '#06b6d4', ['delivered']],
            ['delivered', 'Доставлено', '#10b981', []],
            ['cancelled', 'Скасовано', '#ef4444', []],
        ];
        foreach ($statuses as $i => [$code, $name, $color, $next]) {
            $this->db->insert('order_statuses', [
                'code' => $code, 'name' => $name, 'color' => $color, 'sort' => ($i + 1) * 10,
                'is_final' => $next === [], 'allowed_next' => $next,
            ]);
        }

        foreach (['rate.EUR' => '44.50', 'rate.USD' => '41.20', 'carrier.chaos_mode' => '0'] as $key => $value) {
            $this->db->insert('settings', ['key' => $key, 'value' => $value]);
        }
    }

    private function catalog(): void
    {
        // sku, назва, бренд, категорія, постачальник, собівартість, ціна, вага, [залишок UA, PL]
        $products = [
            ['BSH-WM-7KG', 'Пральна машина 7 кг Inverter', 'Bosch', 'Велика техніка', 'EuroTech Distribution', 17310, 22999, 63, [6, 4]],
            ['SMS-FR-NF350', 'Холодильник No Frost 350 л', 'Samsung', 'Велика техніка', 'EuroTech Distribution', 24876, 32999, 72, [4, 3]],
            ['ELX-DW-60', 'Посудомийна машина 60 см', 'Electrolux', 'Велика техніка', 'EuroTech Distribution', 19090, 24999, 45, [3, 5]],
            ['PHL-AF-4L', 'Мультипіч Airfryer 4.1 л', 'Philips', 'Дрібна техніка', 'EuroTech Distribution', 3960, 5299, 5.2, [25, 12]],
            ['DLG-CM-ECAM', 'Кавомашина автоматична', 'DeLonghi', 'Дрібна техніка', 'EuroTech Distribution', 14640, 18999, 9.5, [7, 6]],
            ['XMI-RV-S10', 'Робот-пилосос з вологим прибиранням', 'Xiaomi', 'Дрібна техніка', 'EuroTech Distribution', 10635, 13999, 4.4, [14, 8]],
            ['TFL-IR-PRO', 'Праска з парогенератором', 'Tefal', 'Дрібна техніка', 'EuroTech Distribution', 5295, 6999, 3.1, [18, 6]],
            ['LG-TV-55UHD', 'Телевізор 55" 4K UHD', 'LG', 'Електроніка', 'EuroTech Distribution', 18645, 23999, 16, [5, 2]],
            ['SNY-HP-WH1000', 'Навушники з шумопоглинанням', 'Sony', 'Електроніка', 'EuroTech Distribution', 12415, 15999, 0.6, [20, 10]],
            ['DSN-V-15', 'Бездротовий пилосос V15', 'Dyson', 'Дрібна техніка', 'EuroTech Distribution', 24430, 31999, 3.1, [0, 4]],
            ['GRN-KT-17', 'Електрочайник 1.7 л', 'Gorenje', 'Дрібна техніка', 'Укрпобуттехніка', 1100, 1499, 1.2, [40, 0]],
            ['GRN-MW-20', 'Мікрохвильова піч 20 л', 'Gorenje', 'Дрібна техніка', 'Укрпобуттехніка', 2900, 3899, 11, [2, 0]],
        ];

        foreach ($products as [$sku, $name, $brand, $category, $supplier, $cost, $price, $weight, [$ua, $pl]]) {
            $id = $this->db->insert('products', [
                'sku' => $sku, 'name' => $name, 'brand' => $brand, 'category' => $category, 'supplier' => $supplier,
                'cost_price' => $cost, 'price' => $price, 'weight_kg' => $weight, 'supplier_stock' => 20,
            ]);
            $this->db->insert('stock', ['product_id' => $id, 'warehouse_id' => 1, 'quantity' => $ua + 6]);
            $this->db->insert('stock', ['product_id' => $id, 'warehouse_id' => 2, 'quantity' => $pl + 2]);
        }
    }

    private function customers(): void
    {
        $customers = [
            ['Олена Коваленко', '380671234501', 'olena.k@example.com', 'Київ', 'UA', 'b2c', null],
            ['Коваленко О.', '380931112233', 'Olena.K@example.com', 'Київ', 'UA', 'b2c', null], // дубль за email
            ['Андрій Шевчук', '380501234502', 'shevchuk@example.com', 'Львів', 'UA', 'b2c', null],
            ['Ірина Бондар', '380631234503', 'bondar.i@example.com', 'Одеса', 'UA', 'b2c', null],
            ['Максим Ткаченко', '380981234504', null, 'Дніпро', 'UA', 'b2c', null],
            ['Katarzyna Nowak', '380661234505', 'k.nowak@example.pl', 'Варшава', 'PL', 'b2c', null],
            ['ТОВ «Готель Карпати»', '380322223344', 'zakupivli@hotel-karpaty.example', 'Яремче', 'UA', 'b2b', 'ТОВ «Готель Карпати»'],
            ['ТОВ «Склад-Сервіс»', null, 'office@sklad-service.example', 'Харків', 'UA', 'b2b', 'ТОВ «Склад-Сервіс»'], // без телефону
            ['Наталія Мельник', '380671234506', 'n.melnyk@example.com', 'Вінниця', 'UA', 'b2c', null],
            ['Дмитро Кравець', '380951234507', 'kravets.d@example.com', 'Київ', 'UA', 'b2c', null],
        ];
        foreach ($customers as [$name, $phone, $email, $city, $country, $type, $company]) {
            $this->db->insert('customers', [
                'name' => $name, 'phone' => $phone, 'email' => $email, 'city' => $city,
                'country' => $country, 'type' => $type, 'company' => $company,
                'created_at' => date('Y-m-d H:i:s', strtotime('-' . random_int(20, 90) . ' days')),
            ]);
        }
    }

    private function customFields(): void
    {
        $fields = [
            ['order', 'priority', 'Пріоритет', 'select', ['Звичайний', 'VIP', 'Терміново']],
            ['order', 'sales_channel', 'Канал продажу', 'select', ['website', 'marketplace', 'phone', 'b2b']],
            ['order', 'ttn', 'ТТН перевізника', 'string', null],
            ['order', 'manager', 'Менеджер', 'string', null],
            ['order', 'gift_wrap', 'Подарункове пакування', 'bool', null],
            ['customer', 'loyalty_level', 'Рівень лояльності', 'select', ['Bronze', 'Silver', 'Gold']],
        ];
        foreach ($fields as [$entity, $code, $name, $type, $options]) {
            $this->db->insert('custom_fields', ['entity' => $entity, 'code' => $code, 'name' => $name, 'type' => $type, 'options' => $options]);
        }
    }

    // ------------------------------------------------------------------ автоматизації

    private function rules(): void
    {
        $to = static fn (string $status) => ['field' => 'event.to', 'op' => 'eq', 'value' => $status];

        $rules = [
            [10, 'order.created', 'Великі замовлення → VIP',
                'Замовлення від 30 000 ₴ отримують пріоритет VIP і нагадування менеджеру.',
                [['field' => 'order.total', 'op' => 'gte', 'value' => 30000]],
                [['type' => 'set_field', 'params' => ['field' => 'priority', 'value' => 'VIP']],
                 ['type' => 'add_comment', 'params' => ['text' => 'Замовлення {number} на {total} ₴ — VIP. Передзвонити протягом 15 хвилин.']]]],
            [20, 'order.created', 'Накладений платіж → автопідтвердження',
                'COD-замовлення з телефоном підтверджуються автоматично, без дзвінка.',
                [['field' => 'order.payment_method', 'op' => 'eq', 'value' => 'cod'], ['field' => 'customer.phone', 'op' => 'not_empty']],
                [['type' => 'change_status', 'params' => ['status' => 'confirmed']]]],
            [10, 'order.status_changed', 'Підтверджено → резерв + лист клієнту',
                'Резервуємо товар на складі в країні клієнта (UA/PL) і надсилаємо підтвердження.',
                [$to('confirmed')],
                [['type' => 'reserve_stock', 'params' => []],
                 ['type' => 'send_email', 'params' => ['template' => 'order_confirmed']]]],
            [20, 'order.status_changed', 'COD: підтверджено → комплектація',
                'Накладений платіж не чекає оплати — одразу на склад.',
                [$to('confirmed'), ['field' => 'order.payment_method', 'op' => 'eq', 'value' => 'cod']],
                [['type' => 'change_status', 'params' => ['status' => 'assembling']]]],
            [30, 'order.status_changed', 'Оплачено → рахунок + комплектація',
                'Після оплати формуємо рахунок-фактуру і передаємо на склад.',
                [$to('paid')],
                [['type' => 'render_document', 'params' => ['template' => 'invoice']],
                 ['type' => 'change_status', 'params' => ['status' => 'assembling']]]],
            [40, 'order.status_changed', 'Комплектація → пакувальний лист + ТТН',
                'Друкуємо пакувальний лист і ставимо в чергу створення ТТН у перевізника.',
                [$to('assembling')],
                [['type' => 'render_document', 'params' => ['template' => 'packing_list']],
                 ['type' => 'enqueue_job', 'params' => ['job' => 'carrier.create_shipment']]]],
            [10, 'shipment.created', 'ТТН створено → «Відправлено» + повідомлення',
                'Статус «Відправлено», зворотний вебхук у магазин та лист з ТТН клієнту.',
                [],
                [['type' => 'change_status', 'params' => ['status' => 'shipped']],
                 ['type' => 'enqueue_job', 'params' => ['job' => 'shop.status_callback']],
                 ['type' => 'send_email', 'params' => ['template' => 'order_shipped']]]],
            [50, 'order.status_changed', 'Скасування → зняти резерв',
                'Повертаємо товар у вільний залишок.',
                [$to('cancelled')],
                [['type' => 'release_stock', 'params' => []]]],
            [60, 'order.status_changed', 'Доставлено → повідомити магазин',
                'Магазин закриває замовлення у себе.',
                [$to('delivered'), ['field' => 'order.source', 'op' => 'eq', 'value' => 'shop']],
                [['type' => 'enqueue_job', 'params' => ['job' => 'shop.status_callback']]]],
            [90, 'order.status_changed', '⚠ ДЕМО: «Підтверджено» → назад у «Новий»',
                'Навмисно погане правило. Увімкніть разом із наступним, щоб побачити захист від зациклення.',
                [$to('confirmed'), ['field' => 'order.payment_method', 'op' => 'neq', 'value' => 'cod']],
                [['type' => 'change_status', 'params' => ['status' => 'new']]], false],
            [90, 'order.status_changed', '⚠ ДЕМО: «Новий» → автопідтвердження',
                'Разом із попереднім утворює цикл new ↔ confirmed. Рушій зупинить його і запише loop_blocked.',
                [$to('new')],
                [['type' => 'change_status', 'params' => ['status' => 'confirmed']]], false],
        ];

        foreach ($rules as $rule) {
            [$priority, $event, $name, $description, $conditions, $actions] = $rule;
            $this->db->insert('automation_rules', [
                'name' => $name, 'description' => $description, 'event' => $event,
                'conditions' => $conditions, 'actions' => $actions, 'priority' => $priority,
                'is_active' => $rule[6] ?? true,
            ]);
        }
    }

    private function templates(): void
    {
        $dir = dirname(__DIR__, 2) . '/resources/templates/';
        $templates = [
            ['invoice', 'Рахунок-фактура', 'print', null],
            ['packing_list', 'Пакувальний лист', 'print', null],
            ['order_confirmed', 'Лист: замовлення підтверджено', 'email', 'Замовлення {{ order.number }} підтверджено'],
            ['order_shipped', 'Лист: замовлення відправлено', 'email', 'Замовлення {{ order.number }} відправлено{% if cf.ttn %}, ТТН {{ cf.ttn }}{% endif %}'],
        ];
        foreach ($templates as [$code, $name, $kind, $subject]) {
            $this->db->insert('document_templates', [
                'code' => $code, 'name' => $name, 'kind' => $kind, 'subject' => $subject,
                'body' => (string) file_get_contents($dir . $code . '.twig'),
            ]);
        }
    }

    // ------------------------------------------------------------------ замовлення

    /**
     * Історичні замовлення пишемо напряму (без автоматизацій), щоб мати історію за 2 тижні.
     * Формат: [клієнт, [[sku, к-сть]], оплата, статус, днів тому, знижка, джерело, кастомні поля]
     */
    private function historicalOrders(): void
    {
        $orders = [
            [1, [['BSH-WM-7KG', 1]], 'card', 'delivered', 13, 0, 'shop', ['sales_channel' => 'website']],
            [3, [['PHL-AF-4L', 1], ['TFL-IR-PRO', 1]], 'cod', 'delivered', 12, 0, 'shop', ['sales_channel' => 'website']],
            [4, [['XMI-RV-S10', 1]], 'card', 'delivered', 11, 500, 'shop', ['sales_channel' => 'website']],
            [7, [['SMS-FR-NF350', 2], ['ELX-DW-60', 2]], 'invoice', 'delivered', 10, 3000, 'manual', ['sales_channel' => 'b2b', 'priority' => 'VIP', 'manager' => 'Ольга П.']],
            [5, [['SNY-HP-WH1000', 1]], 'cod', 'cancelled', 9, 0, 'shop', ['sales_channel' => 'website']],
            [6, [['DSN-V-15', 1]], 'card', 'delivered', 8, 0, 'shop', ['sales_channel' => 'website']],
            [9, [['DLG-CM-ECAM', 1], ['GRN-KT-17', 2]], 'card', 'shipped', 6, 0, 'shop', ['sales_channel' => 'website', 'gift_wrap' => '1']],
            [10, [['LG-TV-55UHD', 1]], 'cod', 'shipped', 5, 0, 'shop', ['sales_channel' => 'marketplace']],
            [2, [['PHL-AF-4L', 2]], 'card', 'confirmed', 4, 0, 'shop', ['sales_channel' => 'website']],   // «завис» без оплати
            [3, [['GRN-MW-20', 1], ['GRN-KT-17', 1]], 'card', 'paid', 3, 0, 'shop', ['sales_channel' => 'website']],
            [1, [['TFL-IR-PRO', 1]], 'cod', 'shipped', 2, 0, 'manual', ['sales_channel' => 'phone', 'manager' => 'Ігор С.']],
            [9, [['SNY-HP-WH1000', 1], ['PHL-AF-4L', 1]], 'card', 'new', 1, 0, 'shop', ['sales_channel' => 'website']],
            [10, [['XMI-RV-S10', 1]], 'card', 'new', 0, 0, 'shop', ['sales_channel' => 'website']],
        ];

        $path = ['new', 'confirmed', 'paid', 'assembling', 'shipped', 'delivered'];
        foreach ($orders as $n => [$customerId, $lines, $payment, $status, $daysAgo, $discount, $source, $cf]) {
            $createdAt = strtotime("-{$daysAgo} days") - random_int(600, 30000);
            $orderId = $this->insertOrder($customerId, $lines, $payment, (float) $discount, $source, 'WEB-' . (480100 + $n * 7), $cf, $createdAt);

            // Історія статусів: COD пропускає «Оплачено».
            $steps = $status === 'cancelled' ? ['new', 'confirmed', 'cancelled'] : array_slice($path, 0, array_search($status, $path, true) + 1);
            if ($payment === 'cod') {
                $steps = array_values(array_diff($steps, ['paid']));
            }
            $prev = null;
            foreach ($steps as $i => $step) {
                $this->db->insert('order_status_history', [
                    'order_id' => $orderId, 'from_status' => $prev, 'to_status' => $step,
                    'actor' => $i === 0 ? 'integration:shop' : ($step === 'delivered' ? 'integration:carrier' : 'automation'),
                    'comment' => $i === 0 ? 'Замовлення створено' : null,
                    'created_at' => date('Y-m-d H:i:s', $createdAt + $i * 3 * 3600),
                ]);
                $prev = $step;
            }

            // Складські операції відповідно до статусу.
            if (in_array($status, ['confirmed', 'paid', 'assembling', 'shipped', 'delivered', 'cancelled'], true)) {
                $this->inventory->reserve($orderId);
            }
            if (in_array($status, ['shipped', 'delivered'], true)) {
                $this->inventory->ship($orderId);
                $ttn = '2045' . str_pad((string) random_int(0, 9_999_999_999), 10, '0', STR_PAD_LEFT);
                $this->setField($orderId, 'ttn', $ttn);
                $this->db->insert('mock_carrier_shipments', [
                    'ttn' => $ttn, 'reference' => OrderRepository::formatNumber($orderId), 'payload' => ['seed' => true],
                    'created_at' => date('Y-m-d H:i:s', $createdAt + 6 * 3600),
                ]);
            }
            if ($status === 'cancelled') {
                $this->inventory->release($orderId);
            }

            $this->db->update('orders', [
                'status' => $status,
                'payment_status' => in_array($status, ['paid', 'assembling', 'shipped', 'delivered'], true) && $payment !== 'cod' ? 'paid' : 'pending',
                'updated_at' => date('Y-m-d H:i:s', $createdAt + (count($steps) - 1) * 3 * 3600),
            ], ['id' => $orderId]);
        }

        // Аномалія для діагностики: хтось «поправив» суму замовлення напряму в БД.
        $this->db->execute('UPDATE orders SET total = total + 1000, updated_at = updated_at WHERE id = 3');
    }

    /**
     * «Живі» замовлення проходять через справжні сервіси й автоматизації — після старту
     * в журналах уже видно спрацювання правил, документи, листи та задачі для перевізника.
     */
    private function liveOrders(): void
    {
        // COD з телефоном → автопідтвердження → резерв → комплектація → задача на ТТН.
        $this->orderService->create([
            'external_id' => 'WEB-490001',
            'customer' => ['name' => 'Андрій Шевчук', 'phone' => '0501234502', 'email' => 'shevchuk@example.com', 'city' => 'Львів'],
            'items' => [['sku' => 'XMI-RV-S10', 'qty' => 1], ['sku' => 'GRN-KT-17', 'qty' => 1]],
            'payment_method' => 'cod',
            'delivery_city' => 'Львів',
            'delivery_address' => 'Відділення №12',
            'custom_fields' => ['sales_channel' => 'website'],
        ], 'shop', 'integration:shop');

        // Велике B2B-замовлення → VIP; менеджер підтверджує, оплата за рахунком.
        $b2b = $this->orderService->create([
            'external_id' => 'B2B-2026-118',
            'customer' => ['name' => 'ТОВ «Готель Карпати»', 'phone' => '+38 (032) 222-33-44', 'type' => 'b2b'],
            'items' => [['sku' => 'BSH-WM-7KG', 'qty' => 2], ['sku' => 'DLG-CM-ECAM', 'qty' => 1]],
            'payment_method' => 'invoice',
            'delivery_city' => 'Яремче',
            'delivery_address' => 'вул. Свободи, 5',
            'custom_fields' => ['sales_channel' => 'b2b', 'manager' => 'Ольга П.'],
        ], 'manual', 'user');
        $this->orderService->changeStatus($b2b['id'], 'confirmed', 'user', 'Узгоджено з клієнтом телефоном');

        // B2B без телефону: дійде до комплектації, але перевізник відхилить ТТН (422) → задача dead.
        $noPhone = $this->orderService->create([
            'external_id' => 'MP-77120',
            'customer' => ['name' => 'ТОВ «Склад-Сервіс»', 'email' => 'office@sklad-service.example', 'type' => 'b2b'],
            'items' => [['sku' => 'TFL-IR-PRO', 'qty' => 3]],
            'payment_method' => 'card',
            'delivery_city' => 'Харків',
            'delivery_address' => 'Відділення №3',
            'custom_fields' => ['sales_channel' => 'marketplace'],
        ], 'marketplace', 'integration:marketplace');
        $this->orderService->changeStatus($noPhone['id'], 'confirmed', 'user');
        $this->orderService->changeStatus($noPhone['id'], 'paid', 'integration:bank', 'Оплата LiqPay підтверджена');
    }

    private function insertOrder(int $customerId, array $lines, string $payment, float $discount, string $source, string $externalId, array $cf, int $createdAt): int
    {
        $items = [];
        foreach ($lines as [$sku, $qty]) {
            $p = $this->db->fetchOne('SELECT * FROM products WHERE sku = ?', [$sku]);
            $items[] = [
                'product_id' => (int) $p['id'], 'sku' => $sku, 'name' => $p['name'], 'qty' => $qty,
                'price' => (float) $p['price'], 'cost_price' => (float) $p['cost_price'], 'weight_kg' => (float) $p['weight_kg'],
            ];
        }
        $customer = $this->db->fetchOne('SELECT * FROM customers WHERE id = ?', [$customerId]);

        $id = $this->orders->insert([
            'source' => $source,
            'external_id' => $externalId,
            'customer_id' => $customerId,
            'status' => 'new',
            'payment_method' => $payment,
            'delivery_city' => $customer['city'],
            'delivery_address' => 'Відділення №' . random_int(1, 80),
            'created_at' => date('Y-m-d H:i:s', $createdAt),
            ...$this->calculator->calculate($items, $discount),
        ]);
        $this->orders->insertItems($id, $items);
        foreach ($cf as $code => $value) {
            $this->setField($id, $code, $value);
        }

        return $id;
    }

    private function setField(int $orderId, string $code, string $value): void
    {
        $this->db->execute(
            "INSERT INTO custom_field_values (field_id, entity_id, value)
             SELECT id, ?, ? FROM custom_fields WHERE entity = 'order' AND code = ?
             ON DUPLICATE KEY UPDATE value = VALUES(value)",
            [$orderId, $value, $code],
        );
    }
}
