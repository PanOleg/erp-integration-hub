<?php

declare(strict_types=1);

namespace App\Core;

/** Помилка, яка напряму перетворюється на HTTP-відповідь з кодом статусу. */
final class HttpException extends \RuntimeException
{
    public function __construct(
        public readonly int $status,
        string $message,
        public readonly string $errorCode = 'error',
        public readonly array $details = [],
    ) {
        parent::__construct($message);
    }

    public static function notFound(string $what): self
    {
        return new self(404, "{$what} не знайдено", 'not_found');
    }
}
