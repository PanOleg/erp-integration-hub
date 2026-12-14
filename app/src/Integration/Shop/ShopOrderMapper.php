<?php

declare(strict_types=1);

namespace App\Integration\Shop;

/**
 * Мапінг замовлення з формату інтернет-магазину у внутрішню модель ERP + валідація.
 *
 * Вхід (вебхук магазину):
 * {
 *   "event": "order.created",
 *   "order": {
 *     "id": "WEB-58231", "payment_method": "card|cod|invoice", "discount": 0,
 *     "customer": {"name": "...", "phone": "...", "email": "...", "city": "...", "country": "UA", "type": "b2c"},
 *     "delivery": {"city": "...", "address": "..."},
 *     "items": [{"sku": "...", "qty": 1, "price": 12999}]
 *   }
 * }
 */
final class ShopOrderMapper
{
    private const PAYMENT_MAP = [
        'card' => 'card', 'online' => 'card', 'liqpay' => 'card',
        'cod' => 'cod', 'cash_on_delivery' => 'cod',
        'invoice' => 'invoice', 'bank_transfer' => 'invoice',
    ];

    /** @return array{errors:list<string>, data:?array} */
    public function map(array $payload): array
    {
        $errors = [];
        $order = $payload['order'] ?? null;

        if (($payload['event'] ?? null) !== 'order.created') {
            $errors[] = 'event: очікується "order.created"';
        }
        if (!is_array($order)) {
            return ['errors' => [...$errors, 'order: обов\'язковий об\'єкт'], 'data' => null];
        }

        $externalId = trim((string) ($order['id'] ?? ''));
        if ($externalId === '') {
            $errors[] = 'order.id: обов\'язкове поле';
        }

        $payment = self::PAYMENT_MAP[strtolower((string) ($order['payment_method'] ?? ''))] ?? null;
        if ($payment === null) {
            $errors[] = 'order.payment_method: допустимі ' . implode(', ', array_keys(self::PAYMENT_MAP));
        }

        $customer = is_array($order['customer'] ?? null) ? $order['customer'] : [];
        if (trim((string) ($customer['name'] ?? '')) === '') {
            $errors[] = 'order.customer.name: обов\'язкове поле';
        }
        if (empty($customer['phone']) && empty($customer['email'])) {
            $errors[] = 'order.customer: потрібен phone або email';
        }
        if (!empty($customer['email']) && !filter_var($customer['email'], FILTER_VALIDATE_EMAIL)) {
            $errors[] = 'order.customer.email: некоректний формат';
        }

        $items = [];
        $rawItems = $order['items'] ?? [];
        if (!is_array($rawItems) || $rawItems === []) {
            $errors[] = 'order.items: потрібна хоча б одна позиція';
        } else {
            foreach (array_values($rawItems) as $i => $item) {
                $sku = trim((string) ($item['sku'] ?? ''));
                $qty = filter_var($item['qty'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 999]]);
                if ($sku === '') {
                    $errors[] = "order.items[{$i}].sku: обов'язкове поле";
                }
                if ($qty === false) {
                    $errors[] = "order.items[{$i}].qty: ціле число 1..999";
                }
                if (isset($item['price']) && (!is_numeric($item['price']) || $item['price'] < 0)) {
                    $errors[] = "order.items[{$i}].price: невід'ємне число";
                }
                $items[] = ['sku' => $sku, 'qty' => (int) $qty, 'price' => isset($item['price']) ? (float) $item['price'] : null];
            }
        }

        if ($errors !== []) {
            return ['errors' => $errors, 'data' => null];
        }

        $delivery = is_array($order['delivery'] ?? null) ? $order['delivery'] : [];

        return ['errors' => [], 'data' => [
            'external_id' => $externalId,
            'payment_method' => $payment,
            'discount' => (float) ($order['discount'] ?? 0),
            'customer' => [
                'name' => trim((string) $customer['name']),
                'phone' => $customer['phone'] ?? null,
                'email' => $customer['email'] ?? null,
                'city' => $customer['city'] ?? ($delivery['city'] ?? ''),
                'country' => $customer['country'] ?? 'UA',
                'type' => in_array($customer['type'] ?? 'b2c', ['b2c', 'b2b'], true) ? ($customer['type'] ?? 'b2c') : 'b2c',
                'company' => $customer['company'] ?? null,
            ],
            'delivery_city' => (string) ($delivery['city'] ?? ($customer['city'] ?? '')),
            'delivery_address' => (string) ($delivery['address'] ?? ''),
            'items' => array_map(static fn (array $i) => array_filter($i, static fn ($v) => $v !== null), $items),
            'custom_fields' => ['sales_channel' => 'website'],
        ]];
    }
}
