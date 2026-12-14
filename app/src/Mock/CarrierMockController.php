<?php

declare(strict_types=1);

namespace App\Mock;

use App\Core\Config;
use App\Core\Database;
use App\Core\Request;
use App\Core\Response;
use App\Core\Settings;

/**
 * МОК служби доставки — імітує зовнішній API, щоб демо працювало без інтернету та ключів.
 *
 * Поведінка, наближена до реальних перевізників:
 *  • OAuth2 client_credentials (Basic-авторизація client_id:secret), токен живе 5 хвилин;
 *  • валідація відправлення (телефон, місто, вага) → 422 з переліком помилок;
 *  • ідемпотентність за reference: повторний запит повертає ту саму ТТН;
 *  • режим збою (settings carrier.chaos_mode = 1) → 503, щоб побачити ретраї й backoff;
 *  • трекінг: через 60 с після створення відправлення — «delivered».
 */
final class CarrierMockController
{
    private const TOKEN_TTL = 300;

    public function __construct(
        private readonly Database $db,
        private readonly Settings $settings,
    ) {
    }

    public function token(Request $request): Response
    {
        $expected = 'Basic ' . base64_encode(Config::get('CARRIER_CLIENT_ID', 'erp-hub') . ':' . Config::get('CARRIER_CLIENT_SECRET', 'carrier-secret'));
        if (!hash_equals($expected, (string) $request->header('authorization'))) {
            return Response::json(['error' => 'invalid_client', 'error_description' => 'Невірні client_id/secret'], 401);
        }
        parse_str($request->body, $form);
        if (($form['grant_type'] ?? null) !== 'client_credentials') {
            return Response::json(['error' => 'unsupported_grant_type'], 400);
        }

        $token = 'cr_' . bin2hex(random_bytes(16));
        $this->settings->set('mock.carrier.token', $token);
        $this->settings->set('mock.carrier.token_expires_at', (string) (time() + self::TOKEN_TTL));

        return Response::json(['access_token' => $token, 'token_type' => 'Bearer', 'expires_in' => self::TOKEN_TTL, 'scope' => 'shipments']);
    }

    public function createShipment(Request $request): Response
    {
        if (($denied = $this->authorize($request)) !== null) {
            return $denied;
        }
        if ($this->settings->get('carrier.chaos_mode') === '1') {
            usleep(300_000);

            return Response::json(['error' => ['message' => 'Service temporarily unavailable']], 503);
        }

        $data = json_decode($request->body, true) ?: [];
        $errors = [];
        if (empty($data['reference'])) {
            $errors[] = 'reference: обов\'язкове поле';
        }
        if (!preg_match('/^380\d{9}$/', (string) ($data['recipient']['phone'] ?? ''))) {
            $errors[] = 'recipient.phone: потрібен номер у форматі 380XXXXXXXXX';
        }
        if (trim((string) ($data['recipient']['city'] ?? '')) === '') {
            $errors[] = 'recipient.city: обов\'язкове поле';
        }
        if ((float) ($data['parcel']['weight_kg'] ?? 0) <= 0) {
            $errors[] = 'parcel.weight_kg: має бути > 0';
        }
        if ($errors !== []) {
            return Response::json(['error' => ['message' => 'Validation failed'], 'errors' => $errors], 422);
        }

        // Ідемпотентність: та сама reference → та сама ТТН.
        $existing = $this->db->fetchOne('SELECT ttn FROM mock_carrier_shipments WHERE reference = ?', [$data['reference']]);
        if ($existing !== null) {
            return Response::json(['ttn' => $existing['ttn'], 'status' => 'created', 'duplicate' => true]);
        }

        $ttn = '2045' . str_pad((string) random_int(0, 9_999_999_999), 10, '0', STR_PAD_LEFT);
        $this->db->insert('mock_carrier_shipments', ['ttn' => $ttn, 'reference' => $data['reference'], 'payload' => $data]);

        return Response::json([
            'ttn' => $ttn,
            'status' => 'created',
            'cost' => round(60 + (float) $data['parcel']['weight_kg'] * 12, 2),
            'estimated_delivery' => date('Y-m-d', strtotime('+2 days')),
        ], 201);
    }

    public function tracking(Request $request): Response
    {
        if (($denied = $this->authorize($request)) !== null) {
            return $denied;
        }

        $shipment = $this->db->fetchOne('SELECT * FROM mock_carrier_shipments WHERE ttn = ?', [$request->param('ttn')]);
        if ($shipment === null) {
            return Response::json(['error' => ['message' => 'ТТН не знайдено']], 404);
        }
        $age = time() - strtotime((string) $shipment['created_at']);

        return Response::json([
            'ttn' => $shipment['ttn'],
            'status' => $age >= 60 ? 'delivered' : 'in_transit',
            'updated_at' => date(DATE_ATOM),
        ]);
    }

    private function authorize(Request $request): ?Response
    {
        $token = $this->settings->get('mock.carrier.token');
        $valid = $token !== null
            && (int) $this->settings->get('mock.carrier.token_expires_at', '0') > time()
            && hash_equals('Bearer ' . $token, (string) $request->header('authorization'));

        return $valid ? null : Response::json(['error' => ['message' => 'invalid_token']], 401);
    }
}
