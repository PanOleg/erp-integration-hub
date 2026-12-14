<?php

declare(strict_types=1);

namespace App\Integration\Http;

use App\Core\Database;
use App\Core\RequestContext;

/**
 * Журнал обміну з зовнішніми системами — головний інструмент L2/L3-підтримки.
 * Зберігає запит і відповідь повністю, але маскує секрети в заголовках.
 */
final class IntegrationLogger
{
    private const SENSITIVE_HEADERS = ['authorization', 'x-api-key', 'x-signature', 'cookie'];
    private const MAX_BODY = 65_000;

    public function __construct(private readonly Database $db)
    {
    }

    /**
     * @param array{direction:string, system:string, operation:string, method:string, url:string,
     *              request_headers?:array, request_body?:?string, response_code?:?int, response_body?:?string,
     *              duration_ms?:int, status:string, error?:?string, order_id?:?int} $entry
     */
    public function log(array $entry): int
    {
        return $this->db->insert('integration_logs', [
            'correlation_id' => RequestContext::correlationId(),
            'direction' => $entry['direction'],
            'system' => $entry['system'],
            'operation' => $entry['operation'],
            'method' => $entry['method'],
            'url' => mb_substr($entry['url'], 0, 500),
            'request_headers' => self::maskHeaders($entry['request_headers'] ?? []),
            'request_body' => self::truncate($entry['request_body'] ?? null),
            'response_code' => $entry['response_code'] ?? null,
            'response_body' => self::truncate($entry['response_body'] ?? null),
            'duration_ms' => $entry['duration_ms'] ?? 0,
            'status' => $entry['status'],
            'error' => isset($entry['error']) ? mb_substr((string) $entry['error'], 0, 500) : null,
            'order_id' => $entry['order_id'] ?? null,
        ]);
    }

    /** Маскування: «Bearer abcdef123456» → «Bearer ****3456». */
    public static function maskHeaders(array $headers): array
    {
        $masked = [];
        foreach ($headers as $name => $value) {
            $value = (string) $value;
            if (in_array(strtolower((string) $name), self::SENSITIVE_HEADERS, true)) {
                $prefix = str_contains($value, ' ') ? strstr($value, ' ', true) . ' ' : '';
                $value = $prefix . '****' . substr($value, -4);
            }
            $masked[$name] = $value;
        }

        return $masked;
    }

    private static function truncate(?string $body): ?string
    {
        if ($body === null || strlen($body) <= self::MAX_BODY) {
            return $body;
        }

        return mb_strcut($body, 0, self::MAX_BODY) . "\n…[обрізано]";
    }
}
