<?php

declare(strict_types=1);

namespace App\Domain\Automation\Action;

use App\Domain\Automation\ActionInterface;
use App\Domain\Automation\AutomationContext;
use App\Domain\Catalog\InventoryService;

final class ReleaseStockAction implements ActionInterface
{
    public const LABEL = 'Зняти резерв';

    public function __construct(private readonly InventoryService $inventory)
    {
    }

    public function execute(array $order, array $params, AutomationContext $context, array $rule): string
    {
        return $this->inventory->release($order['id']);
    }
}
