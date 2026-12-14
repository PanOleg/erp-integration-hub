<?php

declare(strict_types=1);

namespace App\Http\Controller;

use App\Core\Database;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Core\Settings;
use App\Integration\Carrier\TrackingSync;
use App\Integration\IntegrationException;
use App\Integration\Outbox\Outbox;
use App\Integration\Outbox\OutboxProcessor;
use App\Integration\Supplier\SupplierFeedImporter;

/** Журнал інтеграцій, черга outbox, імпорт прайсу, трекінг, налаштування збоїв. */
final class IntegrationController
{
    /** Налаштування, які дозволено змінювати через API. */
    private const EDITABLE_SETTINGS = ['carrier.chaos_mode', 'rate.EUR', 'rate.USD'];

    public function __construct(
        private readonly Database $db,
        private readonly Outbox $outbox,
        private readonly OutboxProcessor $processor,
        private readonly SupplierFeedImporter $importer,
        private readonly TrackingSync $tracking,
        private readonly Settings $settings,
    ) {
    }

    /** GET /integrations/logs?system=&status=&correlation_id=&order_id= */
    public function logs(Request $request): Response
    {
        $where = ['1 = 1'];
        $params = [];
        foreach (['system' => '`system`', 'status' => 'status', 'correlation_id' => 'correlation_id', 'order_id' => 'order_id', 'direction' => 'direction'] as $key => $column) {
            if (($value = $request->query($key)) !== null) {
                $where[] = "l.{$column} = ?";
                $params[] = $value;
            }
        }

        $rows = $this->db->fetchAll(
            'SELECT l.id, l.correlation_id, l.direction, l.`system`, l.operation, l.method, l.url, l.response_code,
                    l.status, l.error, l.duration_ms, l.order_id, l.created_at, o.number AS order_number
               FROM integration_logs l
          LEFT JOIN orders o ON o.id = l.order_id
              WHERE ' . implode(' AND ', $where) . '
           ORDER BY l.id DESC
              LIMIT 300',
            $params,
        );

        return Response::data($rows);
    }

    /** GET /integrations/logs/{id} — повний запит і відповідь. */
    public function log(Request $request): Response
    {
        $log = $this->db->fetchOne('SELECT * FROM integration_logs WHERE id = ?', [$request->intParam('id')])
            ?? throw HttpException::notFound('Запис журналу');
        $log['request_headers'] = json_decode((string) $log['request_headers'], true);

        return Response::data($log);
    }

    public function outbox(Request $request): Response
    {
        return Response::data(['jobs' => $this->outbox->list(), 'stats' => $this->outbox->stats()]);
    }

    /** Обробити чергу зараз (не чекаючи воркера) — зручно для демо та Postman. */
    public function processOutbox(Request $request): Response
    {
        return Response::data(['processed' => $this->processor->processBatch(20)]);
    }

    public function retryJob(Request $request): Response
    {
        if (!$this->outbox->retry($request->intParam('id'))) {
            throw new HttpException(409, 'Задачу можна перезапустити лише зі статусу dead або retry', 'invalid_state');
        }

        return Response::data(['retried' => true]);
    }

    public function importSupplier(Request $request): Response
    {
        try {
            return Response::data($this->importer->import());
        } catch (IntegrationException $e) {
            throw new HttpException(502, $e->getMessage(), 'supplier_error');
        }
    }

    public function lastImport(Request $request): Response
    {
        $raw = $this->settings->get('supplier.last_import');

        return Response::data($raw !== null ? json_decode($raw, true) : null);
    }

    public function syncTracking(Request $request): Response
    {
        return Response::data($this->tracking->run());
    }

    public function settings(Request $request): Response
    {
        return Response::data(array_intersect_key($this->settings->all(), array_flip(self::EDITABLE_SETTINGS)));
    }

    /** PUT /integrations/settings {"carrier.chaos_mode": "1"} */
    public function updateSettings(Request $request): Response
    {
        foreach ($request->json() as $key => $value) {
            if (!in_array($key, self::EDITABLE_SETTINGS, true)) {
                throw new HttpException(422, "Налаштування «{$key}» не редагується через API", 'validation_failed');
            }
            $this->settings->set($key, (string) $value);
        }

        return $this->settings($request);
    }
}
