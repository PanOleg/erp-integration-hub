<?php

declare(strict_types=1);

namespace App\Domain\Automation;

use App\Core\Container;
use App\Core\DomainError;

/**
 * Реєстр доступних автоматичних дій. Нова дія = новий клас + рядок у ACTIONS.
 * Дії створюються ліниво, щоб не тягнути залежності, поки вони не потрібні.
 */
final class ActionRegistry
{
    private const ACTIONS = [
        'change_status' => Action\ChangeStatusAction::class,
        'set_field' => Action\SetCustomFieldAction::class,
        'add_comment' => Action\AddCommentAction::class,
        'reserve_stock' => Action\ReserveStockAction::class,
        'release_stock' => Action\ReleaseStockAction::class,
        'enqueue_job' => Action\EnqueueJobAction::class,
        'render_document' => Action\RenderDocumentAction::class,
        'send_email' => Action\SendEmailAction::class,
    ];

    public function __construct(private readonly Container $container)
    {
    }

    public function get(string $type): ActionInterface
    {
        $class = self::ACTIONS[$type] ?? throw new DomainError("Невідомий тип дії «{$type}»");

        return $this->container->get($class);
    }

    /** @return array<string, string> тип => опис (для UI) */
    public function describe(): array
    {
        return array_map(static fn (string $class) => $class::LABEL, self::ACTIONS);
    }
}
