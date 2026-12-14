<?php

declare(strict_types=1);

namespace App\Integration\Carrier;

use App\Core\Config;
use App\Core\Settings;
use App\Integration\Http\HttpClient;
use App\Integration\Http\HttpResponse;
use App\Integration\IntegrationException;

/**
 * Клієнт служби доставки (у демо — мок /mock/carrier, за API схожий на типового перевізника).
 *
 * Авторизація: OAuth2 client_credentials. Токен кешується в settings до закінчення
 * терміну дії; на 401 токен скидається й запит повторюється один раз.
 */
final class CarrierClient
{
    private const TOKEN_KEY = 'carrier.access_token';
    private const TOKEN_EXPIRES_KEY = 'carrier.access_token_expires_at';

    public function __construct(
        private readonly HttpClient $http,
        private readonly Settings $settings,
    ) {
    }

    /** Створює відправлення й повертає номер ТТН. */
    public function createShipment(array $order): string
    {
        $payload = [
            'reference' => $order['number'],               // ключ ідемпотентності на боці перевізника
            'sender_warehouse' => $order['warehouse']['code'] ?? 'UA',
            'recipient' => [
                'name' => $order['customer']['name'],
                'phone' => $order['customer']['phone'],
                'city' => $order['delivery_city'],
                'address' => $order['delivery_address'],
            ],
            'parcel' => [
                'weight_kg' => $order['weight_kg'],
                'declared_value' => $order['total'],
                'description' => 'Побутова техніка, ' . $order['items_count'] . ' од.',
            ],
            'cod_amount' => $order['payment_method'] === 'cod' ? $order['total'] : 0,
        ];

        $response = $this->authorized('POST', '/shipments', 'create_shipment', $order['id'], $payload);
        $ttn = $response->json()['ttn'] ?? null;
        if (!is_string($ttn) || $ttn === '') {
            throw new IntegrationException('Перевізник повернув відповідь без ТТН', false, $response);
        }

        return $ttn;
    }

    /** Статус відправлення: created / in_transit / delivered. */
    public function tracking(string $ttn, ?int $orderId = null): array
    {
        return $this->authorized('GET', '/shipments/' . rawurlencode($ttn), 'tracking', $orderId)->json();
    }

    private function authorized(string $method, string $path, string $operation, ?int $orderId, ?array $json = null, bool $isRetry = false): HttpResponse
    {
        $options = [
            'headers' => ['Authorization' => 'Bearer ' . $this->accessToken()],
            'system' => 'carrier',
            'operation' => $operation,
            'order_id' => $orderId,
        ];
        if ($json !== null) {
            $options['json'] = $json;
        }

        $response = $this->http->request($method, $this->url($path), $options);

        if ($response->status === 401 && !$isRetry) {
            $this->settings->delete(self::TOKEN_KEY);

            return $this->authorized($method, $path, $operation, $orderId, $json, true);
        }
        if ($response->status >= 500 || $response->status === 429) {
            throw new IntegrationException("Перевізник тимчасово недоступний (HTTP {$response->status})", true, $response);
        }
        if (!$response->isOk()) {
            throw new IntegrationException("Перевізник відхилив запит (HTTP {$response->status}): " . $response->errorSummary(), false, $response);
        }

        return $response;
    }

    private function accessToken(): string
    {
        $token = $this->settings->get(self::TOKEN_KEY);
        $expiresAt = (int) $this->settings->get(self::TOKEN_EXPIRES_KEY, '0');
        if ($token !== null && $expiresAt > time()) {
            return $token;
        }

        $credentials = Config::get('CARRIER_CLIENT_ID', 'erp-hub') . ':' . Config::get('CARRIER_CLIENT_SECRET', 'carrier-secret');
        $response = $this->http->request('POST', $this->url('/oauth/token'), [
            'headers' => ['Authorization' => 'Basic ' . base64_encode($credentials)],
            'form' => ['grant_type' => 'client_credentials', 'scope' => 'shipments'],
            'system' => 'carrier',
            'operation' => 'oauth.token',
        ]);
        $data = $response->json();
        if (!$response->isOk() || empty($data['access_token'])) {
            throw new IntegrationException('Не вдалося отримати OAuth-токен перевізника: ' . $response->errorSummary(), $response->status >= 500);
        }

        // Оновлюємо на 30 секунд раніше фактичного закінчення.
        $this->settings->set(self::TOKEN_KEY, (string) $data['access_token']);
        $this->settings->set(self::TOKEN_EXPIRES_KEY, (string) (time() + (int) ($data['expires_in'] ?? 300) - 30));

        return (string) $data['access_token'];
    }

    private function url(string $path): string
    {
        return Config::internalUrl('/mock/carrier' . $path);
    }
}
