<?php

declare(strict_types=1);

namespace App\Domain\Automation\Action;

use App\Domain\Automation\ActionInterface;
use App\Domain\Automation\AutomationContext;
use App\Domain\Document\DocumentService;

/**
 * Рендерить email-шаблон і «надсилає» лист. У демо SMTP не використовується:
 * лист зберігається в документах замовлення й пишеться в журнал інтеграцій.
 */
final class SendEmailAction implements ActionInterface
{
    public const LABEL = 'Надіслати email клієнту';

    public function __construct(private readonly DocumentService $documents)
    {
    }

    public function execute(array $order, array $params, AutomationContext $context, array $rule): string
    {
        $email = $order['customer']['email'] ?? null;
        if (!$email) {
            return 'У клієнта немає email — лист не надіслано';
        }
        $doc = $this->documents->sendEmail($order['id'], (string) $params['template'], $email);

        return "Лист «{$doc['title']}» → {$email}";
    }
}
