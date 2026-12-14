<?php

declare(strict_types=1);

namespace App\Integration\Outbox\Handler;

use App\Core\Config;
use App\Domain\Order\OrderRepository;
use App\Integration\Http\HttpClient;
use App\Integration\IntegrationException;
use App\Integration\Outbox\JobHandler;
use App\Integration\Shop\WebhookSignature;

/** Зворотний вебхук у магазин: повідомляємо новий статус і ТТН (підпис HMAC). */
final class ShopStatusCallbackHandler implements JobHandler
{
    public function __construct(
        private readonly OrderRepository $orders,
        private readonly HttpClient $http,
    ) {
    }

    public function handle(array $job): string
    {
        $order = $this->orders->find((int) $job['payload']['order_id'])
            ?? throw new IntegrationException('Замовлення не знайдено', false);

        $body = json_encode([
            'event' => 'order.status_updated',
            'external_id' => $order['external_id'],
            'number' => $order['number'],
            'status' => $order['status'],
            'ttn' => $order['cf']['ttn'] ?? null,
            'updated_at' => date(DATE_ATOM),
        ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

        $response = $this->http->request('POST', Config::internalUrl('/mock/shop/callback'), [
            'headers' => [
                'Content-Type' => 'application/json',
                'X-Signature' => WebhookSignature::sign($body, (string) Config::get('SHOP_WEBHOOK_SECRET', 'shop-webhook-secret')),
            ],
            'body' => $body,
            'system' => 'shop',
            'operation' => 'callback.status',
            'order_id' => $order['id'],
        ]);

        if (!$response->isOk()) {
            throw new IntegrationException("Магазин відповів HTTP {$response->status}", $response->status >= 500);
        }

        return "Магазин отримав статус {$order['status']}";
    }
}
