<?php

declare(strict_types=1);

namespace App\Core;

/**
 * Незмінна HTTP-відповідь.
 * Контракт API: успіх — {"data": ...}, помилка — {"error": {"code", "message", "details"}}.
 */
final class Response
{
    public const JSON_FLAGS = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR;

    /** @param array<string, string> $headers */
    public function __construct(
        public readonly int $status,
        public readonly string $body,
        public readonly array $headers = [],
    ) {
    }

    public static function json(mixed $payload, int $status = 200): self
    {
        return new self($status, json_encode($payload, self::JSON_FLAGS), ['Content-Type' => 'application/json; charset=utf-8']);
    }

    /** Стандартна обгортка успішної відповіді. */
    public static function data(mixed $data, int $status = 200): self
    {
        return self::json(['data' => $data], $status);
    }

    public static function error(int $status, string $code, string $message, array $details = []): self
    {
        $error = ['code' => $code, 'message' => $message];
        if ($details !== []) {
            $error['details'] = $details;
        }

        return self::json(['error' => $error], $status);
    }

    public static function html(string $html, int $status = 200): self
    {
        return new self($status, $html, ['Content-Type' => 'text/html; charset=utf-8']);
    }

    public static function xml(string $xml, int $status = 200): self
    {
        return new self($status, $xml, ['Content-Type' => 'application/xml; charset=utf-8']);
    }

    public function withHeader(string $name, string $value): self
    {
        return new self($this->status, $this->body, [...$this->headers, $name => $value]);
    }

    public function send(): void
    {
        http_response_code($this->status);
        foreach ($this->headers as $name => $value) {
            header("{$name}: {$value}");
        }
        echo $this->body;
    }
}
