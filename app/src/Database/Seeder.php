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
 * Демо-дані: довідники, каталог зі складами UA/PL (33 товари), 30 клієнтів, правила автоматизацій,
 * шаблони документів і ~90 замовлень за два місяці з різних каналів продажу.
 *
 * Історія старша за два тижні генерується детерміновано (фіксований seed), тож після кожного
 * скидання демо цифри на дашборді однакові.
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
        $history = $this->generatedHistoryPlan();
        $this->catalog($history);
        $this->customers();
        $this->customFields();
        $this->rules();
        $this->templates();
        $this->writeHistoricalOrders($history);
        $this->historicalOrders();
        $this->backdateStockMovements();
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

    /**
     * Каталог: sku, назва, бренд, категорія, постачальник, собівартість, ціна, вага, [залишок UA, PL].
     * Залишки — це стан ПІСЛЯ історичних продажів. Кілька позицій навмисно відсутні на одному
     * складі: так видно, як резерв переходить на інший склад.
     *
     * @return list<array{0:string,1:string,2:string,3:string,4:string,5:float|int,6:int,7:float|int,8:array{0:int,1:int}}>
     */
    private static function products(): array
    {
        $eu = 'EuroTech Distribution';
        $ua = 'Укрпобуттехніка';

        return [
            // Велика техніка
            ['BSH-WM-7KG', 'Пральна машина 7 кг Inverter', 'Bosch', 'Велика техніка', $eu, 17310, 22999, 63, [6, 4]],
            ['WRP-WD-9KG', 'Пральна машина з сушкою 9/6 кг', 'Whirlpool', 'Велика техніка', $eu, 21750, 28999, 70, [3, 2]],
            ['BEK-TD-8', 'Сушильна машина 8 кг, тепловий насос', 'Beko', 'Велика техніка', $eu, 16490, 21999, 48, [2, 3]],
            ['SMS-FR-NF350', 'Холодильник No Frost 350 л', 'Samsung', 'Велика техніка', $eu, 24876, 32999, 72, [4, 3]],
            ['LBH-FR-203', 'Холодильник двокамерний 203 см', 'Liebherr', 'Велика техніка', $eu, 30390, 39999, 78, [2, 1]],
            ['ELX-DW-60', 'Посудомийна машина 60 см', 'Electrolux', 'Велика техніка', $eu, 19090, 24999, 45, [3, 5]],
            ['GRN-ST-50', 'Електроплита 50 см', 'Gorenje', 'Велика техніка', $ua, 11240, 14999, 40, [4, 0]],
            // Вбудована техніка
            ['BSH-OV-B60', 'Духова шафа вбудована 60 см', 'Bosch', 'Вбудована техніка', $eu, 14990, 19999, 35, [5, 2]],
            ['SMG-HB-IND', 'Індукційна варильна поверхня 60 см', 'Siemens', 'Вбудована техніка', $eu, 12740, 16999, 12, [4, 3]],
            ['ELX-HD-60', 'Витяжка похила 60 см', 'Electrolux', 'Вбудована техніка', $eu, 6740, 8999, 14, [6, 2]],
            // Кліматична техніка
            ['CPR-AC-12', 'Кондиціонер інверторний 12 BTU (до 35 м²)', 'Cooper&Hunter', 'Кліматична техніка', $ua, 18740, 24999, 38, [7, 0]],
            ['ARS-WH-80', 'Бойлер 80 л', 'Ariston', 'Кліматична техніка', $ua, 7490, 9999, 22, [5, 0]],
            ['XMI-AP-4', 'Очищувач повітря Smart Air Purifier 4', 'Xiaomi', 'Кліматична техніка', $eu, 5620, 7499, 9, [9, 5]],
            ['DLG-OH-11', 'Оливний обігрівач 11 секцій', 'DeLonghi', 'Кліматична техніка', $eu, 3220, 4299, 13, [12, 4]],
            // Дрібна техніка
            ['PHL-AF-4L', 'Мультипіч Airfryer 4.1 л', 'Philips', 'Дрібна техніка', $eu, 3960, 5299, 5.2, [25, 12]],
            ['DLG-CM-ECAM', 'Кавомашина автоматична', 'DeLonghi', 'Дрібна техніка', $eu, 14640, 18999, 9.5, [7, 6]],
            ['PHL-CM-3200', 'Кавомашина LatteGo 3200', 'Philips', 'Дрібна техніка', $eu, 16490, 21999, 8, [4, 3]],
            ['XMI-RV-S10', 'Робот-пилосос з вологим прибиранням', 'Xiaomi', 'Дрібна техніка', $eu, 10635, 13999, 4.4, [14, 8]],
            ['DSN-V-15', 'Бездротовий пилосос V15', 'Dyson', 'Дрібна техніка', $eu, 24430, 31999, 3.1, [0, 4]],
            ['TFL-IR-PRO', 'Праска з парогенератором', 'Tefal', 'Дрібна техніка', $eu, 5295, 6999, 3.1, [18, 6]],
            ['TFL-MC-6', 'Мультиварка 6 л', 'Tefal', 'Дрібна техніка', $eu, 2990, 3999, 5, [15, 5]],
            ['BRN-BL-9', 'Блендер заглибний MultiQuick 9', 'Braun', 'Дрібна техніка', $eu, 3590, 4799, 1.5, [20, 9]],
            ['KNW-KM-CH', 'Кухонна машина Chef', 'Kenwood', 'Дрібна техніка', $eu, 11990, 15999, 11, [3, 2]],
            ['GRN-KT-17', 'Електрочайник 1.7 л', 'Gorenje', 'Дрібна техніка', $ua, 1100, 1499, 1.2, [40, 0]],
            ['GRN-MW-20', 'Мікрохвильова піч 20 л', 'Gorenje', 'Дрібна техніка', $ua, 2900, 3899, 11, [2, 0]],
            // Догляд за собою
            ['DSN-HD-SS', 'Фен Supersonic', 'Dyson', 'Догляд за собою', $eu, 14990, 19999, 1.8, [6, 5]],
            ['PHL-SH-9000', 'Електробритва Series 9000', 'Philips', 'Догляд за собою', $eu, 6740, 8999, 0.7, [11, 6]],
            ['BRN-EP-9', 'Епілятор Silk-épil 9', 'Braun', 'Догляд за собою', $eu, 3370, 4499, 0.6, [13, 7]],
            ['ORB-TB-IO7', 'Електрична зубна щітка iO Series 7', 'Oral-B', 'Догляд за собою', $eu, 5240, 6999, 0.8, [17, 10]],
            // Електроніка
            ['LG-TV-55UHD', 'Телевізор 55" 4K UHD', 'LG', 'Електроніка', $eu, 18645, 23999, 16, [5, 2]],
            ['SMS-TV-65Q', 'Телевізор 65" QLED', 'Samsung', 'Електроніка', $eu, 32240, 42999, 25, [2, 2]],
            ['SNY-HP-WH1000', 'Навушники з шумопоглинанням', 'Sony', 'Електроніка', $eu, 12415, 15999, 0.6, [20, 10]],
            ['JBL-SP-CH5', 'Портативна колонка Charge 5', 'JBL', 'Електроніка', $eu, 4870, 6499, 1, [16, 8]],
        ];
    }

    /**
     * Товари й залишки. Початкове надходження = цільовий залишок + те, що продасть історія,
     * тож після запису історії на складі рівно цільові значення з products().
     *
     * @param list<array> $history план історичних замовлень (generatedHistoryPlan)
     */
    private function catalog(array $history): void
    {
        $consumed = $this->consumption($history);
        $receivedAt = date('Y-m-d H:i:s', strtotime('-62 days'));

        foreach (self::products() as [$sku, $name, $brand, $category, $supplier, $cost, $price, $weight, $targets]) {
            $id = $this->db->insert('products', [
                'sku' => $sku, 'name' => $name, 'brand' => $brand, 'category' => $category, 'supplier' => $supplier,
                'cost_price' => $cost, 'price' => $price, 'weight_kg' => $weight, 'supplier_stock' => 20,
            ]);
            // Склад 1 — Київ, 2 — Варшава. «+6 / +2» — запас під замовлення останніх двох тижнів.
            foreach ([1 => $targets[0] + 6, 2 => $targets[1] + 2] as $warehouseId => $target) {
                $quantity = $target + ($consumed[$sku][$warehouseId] ?? 0);
                $this->db->insert('stock', ['product_id' => $id, 'warehouse_id' => $warehouseId, 'quantity' => $quantity]);
                if ($quantity > 0) {
                    $this->db->insert('stock_movements', [
                        'product_id' => $id, 'warehouse_id' => $warehouseId, 'type' => 'receipt',
                        'qty' => $quantity, 'created_at' => $receivedAt,
                    ]);
                }
            }
        }
    }

    /** Скільки одиниць кожного SKU кожен склад відвантажить в історичних замовленнях. */
    private function consumption(array $history): array
    {
        $countries = array_column(array_map(static fn (array $c) => [$c[4]], self::customerList()), 0);
        $consumed = [];
        foreach ($history as [$customerId, $lines, , $status]) {
            if ($status !== 'delivered') {
                continue;   // скасовані повертають резерв — залишок не змінюється
            }
            $warehouseId = $countries[$customerId - 1] === 'PL' ? 2 : 1;
            foreach ($lines as [$sku, $qty]) {
                $consumed[$sku][$warehouseId] = ($consumed[$sku][$warehouseId] ?? 0) + $qty;
            }
        }

        return $consumed;
    }

    /**
     * Клієнти: ім'я, телефон, email, місто, країна, тип, компанія.
     * Перші 10 використовуються вручну складеними сценаріями (ID важливі), решта — історією.
     */
    private static function customerList(): array
    {
        return [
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
            // 11+ — покупці з історії продажів
            ['Сергій Литвиненко', '380671234511', 'lytvynenko.s@example.com', 'Київ', 'UA', 'b2c', null],
            ['Юлія Савченко', '380501234512', 'savchenko.yu@example.com', 'Харків', 'UA', 'b2c', null],
            ['Олександр Мороз', '380631234513', 'moroz.o@example.com', 'Запоріжжя', 'UA', 'b2c', null],
            ['Тетяна Гончаренко', '380971234514', 'goncharenko.t@example.com', 'Полтава', 'UA', 'b2c', null],
            ['Віктор Руденко', '380661234515', null, 'Черкаси', 'UA', 'b2c', null],
            ['Анна Поліщук', '380681234516', 'polishchuk.a@example.com', 'Івано-Франківськ', 'UA', 'b2c', null],
            ['Роман Кузьменко', '380931234517', 'kuzmenko.r@example.com', 'Житомир', 'UA', 'b2c', null],
            ['Марія Захарченко', '380991234518', 'zakharchenko.m@example.com', 'Ужгород', 'UA', 'b2c', null],
            ['Богдан Олійник', '380731234519', 'oliinyk.b@example.com', 'Тернопіль', 'UA', 'b2c', null],
            ['Світлана Іваненко', '380671234520', 'ivanenko.s@example.com', 'Чернігів', 'UA', 'b2c', null],
            ['ТОВ «Кав\'ярня Зерно»', '380442223355', 'orders@zerno.example', 'Київ', 'UA', 'b2b', 'ТОВ «Кав\'ярня Зерно»'],
            ['ФОП Гуменюк (міні-готель)', '380342225566', 'humeniuk.hotel@example.com', 'Буковель', 'UA', 'b2b', 'ФОП Гуменюк Р. В.'],
            ['Piotr Wiśniewski', '48601234521', 'p.wisniewski@example.pl', 'Краків', 'PL', 'b2c', null],
            ['Anna Kowalczyk', '48601234522', 'anna.kowalczyk@example.pl', 'Вроцлав', 'PL', 'b2c', null],
            ['Tomasz Zieliński', '48601234523', 't.zielinski@example.pl', 'Гданськ', 'PL', 'b2c', null],
            ['Marta Lewandowska', '48601234524', 'marta.lew@example.pl', 'Варшава', 'PL', 'b2c', null],
            ['Оксана Петренко', '48601234525', 'oksana.petrenko@example.pl', 'Познань', 'PL', 'b2c', null],
            ['Василь Ковальчук', '48601234526', 'v.kovalchuk@example.pl', 'Лодзь', 'PL', 'b2c', null],
            ['Hotel Wisła Sp. z o.o.', '48221234527', 'zakupy@hotel-wisla.example.pl', 'Варшава', 'PL', 'b2b', 'Hotel Wisła Sp. z o.o.'],
            ['Ірина Шевченко', '380501234530', 'shevchenko.i@example.com', 'Рівне', 'UA', 'b2c', null],
        ];
    }

    private function customers(): void
    {
        foreach (self::customerList() as [$name, $phone, $email, $city, $country, $type, $company]) {
            $this->db->insert('customers', [
                'name' => $name, 'phone' => $phone, 'email' => $email, 'city' => $city,
                'country' => $country, 'type' => $type, 'company' => $company,
                'created_at' => date('Y-m-d H:i:s', strtotime('-' . random_int(65, 120) . ' days')),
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
     * Історія за ~2 місяці (15–60 днів тому): лише фінальні статуси — доставлено або скасовано.
     * Детермінований генератор: однаковий результат після кожного скидання демо.
     *
     * @return list<array> у форматі writeOrders()
     */
    private function generatedHistoryPlan(): array
    {
        mt_srand(20261214);
        $customers = self::customerList();
        $products = self::products();
        // Популярність категорій: дрібну техніку купують частіше за велику.
        $weight = ['Дрібна техніка' => 5, 'Догляд за собою' => 4, 'Електроніка' => 3, 'Кліматична техніка' => 2,
            'Вбудована техніка' => 2, 'Велика техніка' => 2];
        $pool = [];
        foreach ($products as [$sku, , , $category]) {
            array_push($pool, ...array_fill(0, $weight[$category], $sku));
        }
        $prices = array_column($products, 6, 0);
        // Клієнти для історії: усі, крім дубля (#2) і B2B без телефону (#8).
        $customerIds = array_values(array_diff(range(1, count($customers)), [2, 8]));
        $managers = ['Ольга П.', 'Ігор С.', 'Марина Д.'];

        $plan = [];
        for ($n = 0; $n < 76; $n++) {
            $customerId = $customerIds[mt_rand(0, count($customerIds) - 1)];
            [, , , , $country, $type] = $customers[$customerId - 1];
            $isB2b = $type === 'b2b';

            $lines = [];
            $lineCount = [1, 1, 1, 1, 1, 1, 1, 2, 2, 3][mt_rand(0, 9)];
            while (count($lines) < $lineCount) {
                $sku = $pool[mt_rand(0, count($pool) - 1)];
                $lines[$sku] = [$sku, $isB2b ? mt_rand(1, 4) : 1];
            }
            $lines = array_values($lines);
            $sum = array_sum(array_map(static fn (array $l) => $prices[$l[0]] * $l[1], $lines));

            if ($isB2b) {
                [$source, $channel, $payment, $extId] = ['manual', 'b2b', 'invoice', sprintf('B2B-2026-%03d', 20 + $n)];
            } elseif (($r = mt_rand(1, 100)) <= 58) {
                [$source, $channel, $extId] = ['shop', 'website', 'WEB-' . (470000 + $n * 13)];
            } elseif ($r <= 85) {
                // Маркетплейс: Rozetka для України, Allegro для Польщі.
                [$source, $channel, $extId] = ['marketplace', 'marketplace', ($country === 'PL' ? 'ALG-' : 'RZ-') . (8_100_000 + $n * 37)];
            } else {
                [$source, $channel, $extId] = ['manual', 'phone', sprintf('TEL-%04d', 300 + $n)];
            }
            $payment ??= ($country === 'PL' || mt_rand(1, 100) <= 55) ? 'card' : 'cod';

            $cf = ['sales_channel' => $channel];
            if ($source === 'manual') {
                $cf['manager'] = $managers[mt_rand(0, 2)];
            }
            if ($sum >= 50000) {
                $cf['priority'] = 'VIP';
            }
            $discount = mt_rand(1, 100) <= 12 ? round($sum * 0.05 / 10) * 10 : 0;
            $status = mt_rand(1, 100) <= 11 ? 'cancelled' : 'delivered';
            $daysAgo = 60 - intdiv($n * 45, 76);   // рівномірно від 60 до 15 днів тому

            $plan[] = [$customerId, $lines, $payment, $status, $daysAgo, $discount, $source, $cf, $extId];
            unset($payment);
        }

        return $plan;
    }

    private function writeHistoricalOrders(array $plan): void
    {
        $this->writeOrders($plan);
    }

    /**
     * Останні два тижні — вручну складені сценарії (у т. ч. «завислі» й аномальні замовлення).
     * Формат: [клієнт, [[sku, к-сть]], оплата, статус, днів тому, знижка, джерело, кастомні поля, external_id]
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
        foreach ($orders as $n => &$order) {
            $order[] = 'WEB-' . (480100 + $n * 7);
        }
        unset($order);

        $this->writeOrders($orders);

        // Аномалія для діагностики: хтось «поправив» суму замовлення напряму в БД.
        $this->db->execute("UPDATE orders SET total = total + 1000, updated_at = updated_at WHERE external_id = 'WEB-480114'");
    }

    /** Записує замовлення напряму (без автоматизацій): історія статусів, склад, ТТН. */
    private function writeOrders(array $orders): void
    {
        $path = ['new', 'confirmed', 'paid', 'assembling', 'shipped', 'delivered'];
        foreach ($orders as [$customerId, $lines, $payment, $status, $daysAgo, $discount, $source, $cf, $externalId]) {
            $createdAt = strtotime("-{$daysAgo} days") - random_int(600, 30000);
            $orderId = $this->insertOrder($customerId, $lines, $payment, (float) $discount, $source, $externalId, $cf, $createdAt);

            // Історія статусів: COD пропускає «Оплачено».
            $steps = $status === 'cancelled' ? ['new', 'confirmed', 'cancelled'] : array_slice($path, 0, array_search($status, $path, true) + 1);
            if ($payment === 'cod') {
                $steps = array_values(array_diff($steps, ['paid']));
            }
            $creator = ['shop' => 'integration:shop', 'marketplace' => 'integration:marketplace'][$source] ?? 'user';
            $prev = null;
            foreach ($steps as $i => $step) {
                $this->db->insert('order_status_history', [
                    'order_id' => $orderId, 'from_status' => $prev, 'to_status' => $step,
                    'actor' => $i === 0 ? $creator : ($step === 'delivered' ? 'integration:carrier' : 'automation'),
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
    }

    /** Складські рухи історичних замовлень отримують дати самих замовлень, а не «зараз». */
    private function backdateStockMovements(): void
    {
        $this->db->execute(
            "UPDATE stock_movements m JOIN orders o ON o.id = m.order_id
                SET m.created_at = IF(m.type = 'reserve', o.created_at + INTERVAL 3 HOUR, o.updated_at)",
        );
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
