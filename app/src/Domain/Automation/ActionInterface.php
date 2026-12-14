<?php

declare(strict_types=1);

namespace App\Domain\Automation;

/**
 * Автоматична дія правила. Кожна реалізація має константу LABEL (опис для UI).
 *
 * Вимога до дій — ідемпотентність: повторний виклик не повинен ламати дані
 * (подвійний резерв, дубль ТТН тощо). Результат — короткий текст для журналу.
 */
interface ActionInterface
{
    public function execute(array $order, array $params, AutomationContext $context, array $rule): string;
}
