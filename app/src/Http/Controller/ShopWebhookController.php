<?php

declare(strict_types=1);

namespace App\Http\Controller;

use App\Core\Config;
use App\Core\DomainError;
use App\Core\Request;
use App\Core\Response;
use App\Domain\Order\OrderRepository;
use App\Domain\Order\OrderService;
use App\Integration\Http\IntegrationLogger;
use App\Integration\Shop\InboundEventRepository;
use App\Integration\Shop\ShopOrderMapper;
use App\Integration\Shop\WebhookSignature;

/**
 * Вхідний вебхук інтернет-магазину «замовлення створено».
 *
 * Конвеєр обробки:
 *   1. перевірка підпису HMAC (X-Signature)       → 401
 *   2. обов'язковий X-Event-Id                     → 400
 *   3. дедуплікація події (inbound_events)         → 200 duplicate
 *   4. валідація і мапінг payload                  → 422 з переліком помилок
 *   5. створення замовлення (ідемпотентно)         → 201 created / 200 exists
 * Кожен виклик, включно з відхиленими, пишеться в журнал інтеграцій.
 */
final class ShopWebhookController
{
    private const SOURCE = 'shop';

    public function __construct(
        private readonly OrderService $orders,
        private readonly OrderRepository $orderRepository,
        private readonly ShopOrderMapper $mapper,
        private readonly InboundEventRepository $inbound,
        private readonly IntegrationLogger $logger,
    ) {
    }

    public function orderCreated(Request $request): Response
    {
        $started = microtime(true);
        [$response, $orderId, $status] = $this->process($request);

        $this->logger->log([
            'direction' => 'in',
            'system' => 'shop',
            'operation' => 'webhook.order_created',
            'method' => $request->method,
            'url' => $request->path,
            'request_headers' => array_intersect_key($request->headers, array_flip(['content-type', 'x-event-id', 'x-signature', 'user-agent'])),
            'request_body' => $request->body,
            'response_code' => $response->status,
            'response_body' => $response->body,
            'duration_ms' => (int) round((microtime(true) - $started) * 1000),
            'status' => $status,
            'error' => $status === 'error' ? (json_decode($response->body, true)['error']['message'] ?? null) : null,
            'order_id' => $orderId,
        ]);

        return $response;
    }

    /** @return array{0:Response, 1:?int, 2:string} відповідь, id замовлення, статус для журналу */
    private function process(Request $request): array
    {
        $secret = (string) Config::get('SHOP_WEBHOOK_SECRET', 'shop-webhook-secret');
        if (!WebhookSignature::verify($request->body, $request->header('x-signature'), $secret)) {
            return [Response::error(401, 'invalid_signature', 'Підпис X-Signature невалідний'), null, 'error'];
        }

        $eventId = trim((string) $request->header('x-event-id'));
        if ($eventId === '') {
            return [Response::error(400, 'missing_event_id', 'Заголовок X-Event-Id обов\'язковий для ідемпотентності'), null, 'error'];
        }

        if (!$this->inbound->register(self::SOURCE, $eventId)) {
            return [Response::json(['status' => 'duplicate', 'message' => "Подію {$eventId} вже оброблено"]), null, 'duplicate'];
        }

        try {
            $mapped = $this->mapper->map($request->json());
            if ($mapped['errors'] !== []) {
                $this->inbound->unregister(self::SOURCE, $eventId);

                return [Response::error(422, 'validation_failed', 'Payload не пройшов валідацію', $mapped['errors']), null, 'error'];
            }

            $result = $this->orders->create($mapped['data'], self::SOURCE, 'integration:shop');
            $order = $this->orderRepository->find($result['id']);

            return [
                Response::json([
                    'status' => $result['created'] ? 'created' : 'exists',
                    'order_id' => $result['id'],
                    'number' => $order['number'],
                    'erp_status' => $order['status'],
                ], $result['created'] ? 201 : 200),
                $result['id'],
                $result['created'] ? 'success' : 'duplicate',
            ];
        } catch (DomainError $e) {
            $this->inbound->unregister(self::SOURCE, $eventId);

            return [Response::error(422, 'business_rule_violation', $e->getMessage()), null, 'error'];
        } catch (\Throwable $e) {
            $this->inbound->unregister(self::SOURCE, $eventId);
            throw $e;
        }
    }
}
