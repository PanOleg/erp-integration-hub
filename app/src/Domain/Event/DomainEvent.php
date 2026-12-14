<?php

declare(strict_types=1);

namespace App\Domain\Event;

use App\Domain\Automation\AutomationContext;

/**
 * Доменна подія — тригер для автоматизацій.
 * context != null означає, що подію спричинила інша автоматизація (каскад).
 */
final class DomainEvent
{
    public const ORDER_CREATED = 'order.created';
    public const ORDER_STATUS_CHANGED = 'order.status_changed';
    public const SHIPMENT_CREATED = 'shipment.created';

    /** Події, на які можна навісити правило (для UI та валідації). */
    public const ALL = [
        self::ORDER_CREATED => 'Замовлення створено',
        self::ORDER_STATUS_CHANGED => 'Змінено статус замовлення',
        self::SHIPMENT_CREATED => 'Створено ТТН у перевізника',
    ];

    public function __construct(
        public readonly string $name,
        public readonly int $orderId,
        public readonly array $payload = [],
        public readonly ?AutomationContext $context = null,
    ) {
    }
}
