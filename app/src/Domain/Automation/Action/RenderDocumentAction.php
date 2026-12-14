<?php

declare(strict_types=1);

namespace App\Domain\Automation\Action;

use App\Domain\Automation\ActionInterface;
use App\Domain\Automation\AutomationContext;
use App\Domain\Document\DocumentService;

/** Формує друковану форму (рахунок, пакувальний лист) і зберігає в документах замовлення. */
final class RenderDocumentAction implements ActionInterface
{
    public const LABEL = 'Сформувати друковану форму';

    public function __construct(private readonly DocumentService $documents)
    {
    }

    public function execute(array $order, array $params, AutomationContext $context, array $rule): string
    {
        $doc = $this->documents->generate($order['id'], (string) $params['template']);

        return "Документ «{$doc['title']}» #{$doc['id']}";
    }
}
