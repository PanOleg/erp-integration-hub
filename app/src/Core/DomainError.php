<?php

declare(strict_types=1);

namespace App\Core;

/**
 * Порушення бізнес-правила (заборонений перехід статусу, нестача залишку тощо).
 * В API повертається як 422 Unprocessable Entity.
 */
final class DomainError extends \RuntimeException
{
}
