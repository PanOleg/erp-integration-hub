<?php

declare(strict_types=1);

namespace App\Core;

/**
 * Незмінний HTTP-запит. Заголовки зберігаються з ключами в нижньому регістрі.
 */
final class Request
{
    /** @var array<string, string> */
    private array $params = [];

    /**
     * @param array<string, mixed>  $query
     * @param array<string, string> $headers
     */
    public function __construct(
        public readonly string $method,
        public readonly string $path,
        public readonly array $query = [],
        public readonly array $headers = [],
        public readonly string $body = '',
    ) {
    }

    public static function fromGlobals(): self
    {
        $headers = [];
        foreach ($_SERVER as $key => $value) {
            if (str_starts_with($key, 'HTTP_')) {
                $headers[strtolower(str_replace('_', '-', substr($key, 5)))] = (string) $value;
            }
        }
        // Apache + PHP-FPM (віртуальний хостинг) не передає Authorization напряму:
        // .htaccess прокидає його через змінну, яка після rewrite отримує префікс REDIRECT_.
        if (!isset($headers['authorization']) && isset($_SERVER['REDIRECT_HTTP_AUTHORIZATION'])) {
            $headers['authorization'] = (string) $_SERVER['REDIRECT_HTTP_AUTHORIZATION'];
        }
        if (isset($_SERVER['CONTENT_TYPE'])) {
            $headers['content-type'] = (string) $_SERVER['CONTENT_TYPE'];
        }

        $path = parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?: '/';

        return new self(
            strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')),
            $path === '/' ? '/' : rtrim($path, '/'),
            $_GET,
            $headers,
            (string) file_get_contents('php://input'),
        );
    }

    public function header(string $name): ?string
    {
        return $this->headers[strtolower($name)] ?? null;
    }

    public function query(string $key, mixed $default = null): mixed
    {
        $value = $this->query[$key] ?? null;

        return ($value === null || $value === '') ? $default : $value;
    }

    /** Тіло запиту як JSON-об'єкт. Порожнє тіло — порожній масив. */
    public function json(): array
    {
        if (trim($this->body) === '') {
            return [];
        }

        try {
            $data = json_decode($this->body, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new HttpException(400, 'Невалідний JSON: ' . $e->getMessage(), 'invalid_json');
        }
        if (!is_array($data)) {
            throw new HttpException(400, 'Очікується JSON-об\'єкт', 'invalid_json');
        }

        return $data;
    }

    /** @param array<string, string> $params */
    public function withParams(array $params): self
    {
        $clone = clone $this;
        $clone->params = $params;

        return $clone;
    }

    public function param(string $name): string
    {
        return $this->params[$name] ?? throw new \LogicException("Параметр маршруту {$name} відсутній");
    }

    public function intParam(string $name): int
    {
        $value = $this->param($name);
        if (!ctype_digit($value)) {
            throw new HttpException(400, "Параметр {$name} має бути числом", 'invalid_param');
        }

        return (int) $value;
    }
}
