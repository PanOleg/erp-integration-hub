<?php

declare(strict_types=1);

namespace App\Integration\Outbox\Handler;

use App\Domain\Order\OrderRepository;
use App\Domain\Order\OrderService;
use App\Integration\Carrier\CarrierClient;
use App\Integration\IntegrationException;
use App\Integration\Outbox\JobHandler;

/**
 * Створення ТТН у перевізника.
 * Ідемпотентність на двох рівнях: (1) якщо ТТН уже записана — нічого не робимо;
 * (2) перевізник дедуплікує за reference = номер замовлення.
 */
final class CreateShipmentHandler implements JobHandler
{
    public function __construct(
        private readonly OrderRepository $orders,
        private readonly OrderService $orderService,
        private readonly CarrierClient $carrier,
    ) {
    }

    public function handle(array $job): string
    {
        $order = $this->orders->find((int) $job['payload']['order_id'])
            ?? throw new IntegrationException('Замовлення не знайдено', false);

        if (!empty($order['cf']['ttn'])) {
            return "ТТН уже існує ({$order['cf']['ttn']}) — пропущено";
        }

        $ttn = $this->carrier->createShipment($order);
        $this->orderService->registerShipment($order['id'], $ttn);

        return "ТТН {$ttn}";
    }
}
