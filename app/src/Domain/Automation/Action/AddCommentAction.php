<?php

declare(strict_types=1);

namespace App\Domain\Automation\Action;

use App\Domain\Automation\ActionInterface;
use App\Domain\Automation\AutomationContext;
use App\Domain\Order\OrderRepository;

/** Додає службовий коментар менеджеру. Підтримує підстановки {number}, {total}. */
final class AddCommentAction implements ActionInterface
{
    public const LABEL = 'Додати коментар';

    public function __construct(private readonly OrderRepository $orders)
    {
    }

    public function execute(array $order, array $params, AutomationContext $context, array $rule): string
    {
        $text = strtr((string) $params['text'], [
            '{number}' => $order['number'],
            '{total}' => number_format($order['total'], 2, ',', ' '),
        ]);
        $this->orders->addComment($order['id'], 'automation:#' . $rule['id'], $text);

        return 'Коментар додано';
    }
}
