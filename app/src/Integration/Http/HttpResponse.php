<?php

declare(strict_types=1);

namespace App\Integration\Http;

final class HttpResponse
{
    /** @param array<string, string> $headers */
    public function __construct(
        public readonly int $status,
        public readonly string $body,
        public readonly array $headers = [],
    ) {
    }

    public function isOk(): bool
    {
        return $this->status >= 200 && $this->status < 300;
    }

    public function json(): array
    {
        $data = json_decode($this->body, true);

        return is_array($data) ? $data : [];
    }

    /** Коротке повідомлення про помилку з тіла відповіді (для last_error). */
    public function errorSummary(): string
    {
        $json = $this->json();
        $message = $json['error']['message'] ?? $json['error'] ?? $json['message'] ?? null;
        if (is_string($message)) {
            $details = isset($json['errors']) ? ' ' . json_encode($json['errors'], JSON_UNESCAPED_UNICODE) : '';

            return $message . $details;
        }

        return mb_substr(trim(strip_tags($this->body)), 0, 200);
    }
}
