<?php

declare(strict_types=1);

namespace App\Integration\Outbox;

/**
 * Обробник задачі outbox. Має бути ідемпотентним: задача може виконатися повторно
 * (ретрай після таймауту, коли зовнішня система насправді запит уже прийняла).
 */
interface JobHandler
{
    /** Повертає короткий результат для звіту; кидає IntegrationException при збої. */
    public function handle(array $job): string;
}
