<?php

declare(strict_types=1);

namespace App\Integration;

use App\Integration\Http\HttpResponse;

/**
 * Помилка обміну з зовнішньою системою.
 *
 * retryable = true  → тимчасовий збій (5xx, 429, таймаут): повторюємо з backoff;
 * retryable = false → помилка даних (4xx, валідація): повтор не допоможе,
 *                     задача одразу йде в dead, потрібне втручання людини.
 */
final class IntegrationException extends \RuntimeException
{
    public function __construct(
        string $message,
        public readonly bool $retryable = true,
        public readonly ?HttpResponse $response = null,
    ) {
        parent::__construct($message);
    }
}
