<?php

declare(strict_types=1);

namespace App\Domain\Automation\Action;

use App\Domain\Automation\ActionInterface;
use App\Domain\Automation\AutomationContext;
use App\Domain\Order\OrderService;

/** Змінює статус замовлення. Каскад: породжує подію order.status_changed з тим самим ланцюжком. */
final class ChangeStatusAction implements ActionInterface
{
    public const LABEL = 'Змінити статус';

    public function __construct(private readonly OrderService $orders)
    {
    }

    public function execute(array $order, array $params, AutomationContext $context, array $rule): string
    {
        $to = (string) $params['status'];
        $changed = $this->orders->changeStatus(
            $order['id'],
            $to,
            'automation:#' . $rule['id'],
            'Правило «' . $rule['name'] . '»',
            $context,
        );

        return $changed ? "Статус → {$to}" : "Статус уже {$to} — пропущено";
    }
}
