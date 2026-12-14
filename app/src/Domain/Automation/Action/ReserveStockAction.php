<?php

declare(strict_types=1);

namespace App\Domain\Automation\Action;

use App\Domain\Automation\ActionInterface;
use App\Domain\Automation\AutomationContext;
use App\Domain\Catalog\InventoryService;

final class ReserveStockAction implements ActionInterface
{
    public const LABEL = 'Зарезервувати товар на складі';

    public function __construct(private readonly InventoryService $inventory)
    {
    }

    public function execute(array $order, array $params, AutomationContext $context, array $rule): string
    {
        return $this->inventory->reserve($order['id']);
    }
}
