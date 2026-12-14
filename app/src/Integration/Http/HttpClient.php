<?php

declare(strict_types=1);

namespace App\Integration\Http;

use App\Core\RequestContext;
use App\Integration\IntegrationException;

/**
 * HTTP-клієнт на cURL з автоматичним журналюванням кожного виклику.
 * Передає X-Correlation-Id, щоб зв'язати логи обох систем.
 */
final class HttpClient
{
    public function __construct(private readonly IntegrationLogger $logger)
    {
    }

    /**
     * @param array{headers?:array<string,string>, json?:array, form?:array, body?:string,
     *              system:string, operation:string, order_id?:?int, timeout?:int, log?:bool} $options
     */
    public function request(string $method, string $url, array $options): HttpResponse
    {
        $headers = ['Accept' => 'application/json', 'X-Correlation-Id' => RequestContext::correlationId(), ...($options['headers'] ?? [])];
        $body = null;
        if (isset($options['json'])) {
            $body = json_encode($options['json'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            $headers['Content-Type'] = 'application/json';
        } elseif (isset($options['form'])) {
            $body = http_build_query($options['form']);
            $headers['Content-Type'] = 'application/x-www-form-urlencoded';
        } elseif (isset($options['body'])) {
            $body = $options['body'];
        }

        $responseHeaders = [];
        $curl = curl_init($url);
        curl_setopt_array($curl, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => $options['timeout'] ?? 10,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_HTTPHEADER => array_map(static fn ($k, $v) => "{$k}: {$v}", array_keys($headers), $headers),
            CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$responseHeaders): int {
                if (str_contains($line, ':')) {
                    [$name, $value] = explode(':', $line, 2);
                    $responseHeaders[strtolower(trim($name))] = trim($value);
                }

                return strlen($line);
            },
        ]);
        if ($body !== null) {
            curl_setopt($curl, CURLOPT_POSTFIELDS, $body);
        }

        $started = microtime(true);
        $raw = curl_exec($curl);
        $durationMs = (int) round((microtime(true) - $started) * 1000);
        $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        $curlError = $raw === false ? curl_error($curl) : null;

        $logEntry = [
            'direction' => 'out',
            'system' => $options['system'],
            'operation' => $options['operation'],
            'method' => $method,
            'url' => $url,
            'request_headers' => $headers,
            'request_body' => $body,
            'response_code' => $curlError ? null : $status,
            'response_body' => $curlError ? null : (string) $raw,
            'duration_ms' => $durationMs,
            'order_id' => $options['order_id'] ?? null,
        ];

        if ($curlError !== null) {
            if ($options['log'] ?? true) {
                $this->logger->log([...$logEntry, 'status' => 'error', 'error' => 'Мережева помилка: ' . $curlError]);
            }
            throw new IntegrationException("Мережева помилка ({$options['system']}): {$curlError}", true);
        }

        $response = new HttpResponse($status, (string) $raw, $responseHeaders);
        if ($options['log'] ?? true) {
            $this->logger->log([
                ...$logEntry,
                'status' => $response->isOk() ? 'success' : 'error',
                'error' => $response->isOk() ? null : "HTTP {$status}: " . $response->errorSummary(),
            ]);
        }

        return $response;
    }
}
