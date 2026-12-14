<?php

declare(strict_types=1);

namespace App\Domain\Event;

/**
 * Синхронна шина подій. Розриває залежність «сервіс замовлень ↔ рушій автоматизацій»:
 * OrderService лише публікує події, а AutomationEngine на них підписаний.
 */
final class EventBus
{
    /** @var list<EventListener> */
    private array $listeners = [];

    public function subscribe(EventListener $listener): void
    {
        $this->listeners[] = $listener;
    }

    public function publish(DomainEvent $event): void
    {
        foreach ($this->listeners as $listener) {
            $listener->handle($event);
        }
    }
}
