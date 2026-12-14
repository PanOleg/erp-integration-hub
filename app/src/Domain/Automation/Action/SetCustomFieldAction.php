<?php

declare(strict_types=1);

namespace App\Domain\Automation\Action;

use App\Domain\Automation\ActionInterface;
use App\Domain\Automation\AutomationContext;
use App\Domain\CustomField\CustomFieldRepository;

/** Записує значення в кастомне поле замовлення (наприклад, priority = VIP). */
final class SetCustomFieldAction implements ActionInterface
{
    public const LABEL = 'Заповнити кастомне поле';

    public function __construct(private readonly CustomFieldRepository $fields)
    {
    }

    public function execute(array $order, array $params, AutomationContext $context, array $rule): string
    {
        $code = (string) $params['field'];
        $value = $params['value'] ?? null;

        if (($order['cf'][$code] ?? null) === (string) $value) {
            return "Поле {$code} уже = {$value} — пропущено";
        }
        $this->fields->setValue('order', $order['id'], $code, $value);

        return "Поле {$code} = {$value}";
    }
}
