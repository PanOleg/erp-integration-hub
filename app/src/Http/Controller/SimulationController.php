<?php

declare(strict_types=1);

namespace App\Http\Controller;

use App\Core\Config;
use App\Core\Database;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Database\Seeder;
use App\Integration\Http\HttpClient;
use App\Integration\Shop\WebhookSignature;

/**
 * Демо-сценарії: «магазин надсилає замовлення» реальним HTTP-запитом на вебхук
 * (з підписом), включно з дублем, невалідними даними та чужим підписом.
 */
final class SimulationController
{
    private const MODES = ['normal', 'duplicate', 'invalid', 'bad_signature', 'b2b_no_phone'];

    private const NAMES = [
        'Олена Коваленко', 'Андрій Шевчук', 'Ірина Бондар', 'Максим Ткаченко', 'Наталія Мельник',
        'Дмитро Кравець', 'Юлія Олійник', 'Сергій Поліщук', 'Тетяна Лисенко', 'Олег Гнатюк',
    ];
    private const CITIES = ['Київ', 'Львів', 'Одеса', 'Дніпро', 'Харків', 'Вінниця', 'Івано-Франківськ'];

    public function __construct(
        private readonly Database $db,
        private readonly HttpClient $http,
        private readonly Seeder $seeder,
    ) {
    }

    /** POST /simulate/shop-order {"mode": "normal|duplicate|invalid|bad_signature|b2b_no_phone", "payment_method": "card"} */
    public function shopOrder(Request $request): Response
    {
        $input = $request->json();
        $mode = (string) ($input['mode'] ?? 'normal');
        if (!in_array($mode, self::MODES, true)) {
            throw new HttpException(422, 'mode: ' . implode(', ', self::MODES), 'validation_failed');
        }

        $payload = $this->buildPayload($mode, $input['payment_method'] ?? null);
        $body = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $eventId = 'evt_' . bin2hex(random_bytes(8));
        $secret = $mode === 'bad_signature' ? 'wrong-secret' : (string) Config::get('SHOP_WEBHOOK_SECRET', 'shop-webhook-secret');

        $responses = [];
        $attempts = $mode === 'duplicate' ? 2 : 1;   // дубль = та сама подія двічі
        for ($i = 0; $i < $attempts; $i++) {
            $response = $this->http->request('POST', Config::internalUrl('/api/webhooks/shop/orders'), [
                'headers' => [
                    'X-Event-Id' => $eventId,
                    'X-Signature' => WebhookSignature::sign($body, $secret),
                    'User-Agent' => 'DemoShop-Webhooks/1.0',
                ],
                'body' => $body,
                'system' => 'shop-simulator',
                'operation' => 'simulate',
                'log' => false,   // у журналі достатньо вхідного запису на стороні ERP
            ]);
            $responses[] = ['http_status' => $response->status, 'body' => $response->json()];
        }

        return Response::data(['mode' => $mode, 'event_id' => $eventId, 'payload' => $payload, 'responses' => $responses]);
    }

    /** POST /demo/reset — повернути демо-дані до початкового стану. */
    public function reset(Request $request): Response
    {
        $this->seeder->reset();

        return Response::data(['reset' => true]);
    }

    private function buildPayload(string $mode, ?string $paymentMethod): array
    {
        $products = $this->db->fetchAll(
            "SELECT p.sku, p.price FROM products p
               JOIN stock s ON s.product_id = p.id
              WHERE p.is_active = 1
           GROUP BY p.id, p.sku, p.price
             HAVING SUM(s.quantity - s.reserved) >= 3
           ORDER BY RAND() LIMIT " . random_int(1, 3)
        );

        $items = array_map(static fn (array $p) => ['sku' => $p['sku'], 'qty' => random_int(1, 2), 'price' => (float) $p['price']], $products);
        $name = self::NAMES[array_rand(self::NAMES)];
        $city = self::CITIES[array_rand(self::CITIES)];
        $customer = [
            'name' => $name,
            'phone' => '+38 (0' . random_int(50, 99) . ') ' . random_int(100, 999) . '-' . random_int(10, 99) . '-' . random_int(10, 99),
            'email' => 'client' . random_int(1000, 9999) . '@example.com',
            'city' => $city,
            'country' => 'UA',
            'type' => 'b2c',
        ];

        if ($mode === 'invalid') {
            $items[] = ['sku' => 'UNKNOWN-SKU-404', 'qty' => 0];
            $customer['email'] = 'not-an-email';
        }
        if ($mode === 'b2b_no_phone') {
            // Корпоративний клієнт без телефону: магазин пропустить, а перевізник — ні (сценарій L2-інциденту).
            $customer = ['name' => 'ТОВ «Офіс Плюс»', 'email' => 'zakupivli' . random_int(10, 99) . '@office-plus.example', 'city' => 'Київ', 'country' => 'UA', 'type' => 'b2b', 'company' => 'ТОВ «Офіс Плюс»'];
            $paymentMethod = 'invoice';
        }

        return [
            'event' => 'order.created',
            'order' => [
                'id' => 'WEB-' . random_int(100000, 999999),
                'created_at' => date(DATE_ATOM),
                'payment_method' => $paymentMethod ?? (random_int(0, 1) ? 'card' : 'cod'),
                'discount' => random_int(0, 3) === 0 ? 500 : 0,
                'customer' => $customer,
                'delivery' => ['city' => $city, 'address' => 'Відділення №' . random_int(1, 120)],
                'items' => $items,
            ],
        ];
    }
}
