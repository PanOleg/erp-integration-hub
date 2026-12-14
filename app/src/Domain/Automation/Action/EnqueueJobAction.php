<?php

declare(strict_types=1);

namespace App\Domain\Automation\Action;

use App\Domain\Automation\ActionInterface;
use App\Domain\Automation\AutomationContext;
use App\Integration\Outbox\Outbox;

/**
 * Ставить інтеграційну задачу в outbox (створити ТТН, повідомити магазин…).
 * Зовнішній виклик НЕ робиться синхронно в правилі: якщо перевізник недоступний,
 * замовлення не «падає», а задача повториться з backoff.
 */
final class EnqueueJobAction implements ActionInterface
{
    public const LABEL = 'Поставити інтеграційну задачу в чергу';

    public function __construct(private readonly Outbox $outbox)
    {
    }

    public function execute(array $order, array $params, AutomationContext $context, array $rule): string
    {
        $type = (string) $params['job'];
        $jobId = $this->outbox->enqueue($type, ['order_id' => $order['id']], $order['id']);

        return $jobId === null
            ? "Задача {$type} уже в черзі — дубль не створено"
            : "Задача {$type} #{$jobId} у черзі";
    }
}
