<?php

declare(strict_types=1);

namespace App\Http\Controller;

use App\Core\Database;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Domain\Document\DocumentService;
use App\Domain\Order\OrderRepository;
use App\Domain\Order\OrderService;
use App\Domain\Order\StatusRepository;

/** REST-ресурс «Замовлення». */
final class OrderController
{
    public function __construct(
        private readonly OrderRepository $orders,
        private readonly OrderService $service,
        private readonly StatusRepository $statuses,
        private readonly DocumentService $documents,
        private readonly Database $db,
    ) {
    }

    /** GET /orders?status=&source=&q= */
    public function index(Request $request): Response
    {
        return Response::data($this->orders->list([
            'status' => $request->query('status'),
            'source' => $request->query('source'),
            'q' => $request->query('q'),
        ]));
    }

    /** GET /orders/{id} — повна картка: дані, хронологія, документи, інтеграції. */
    public function show(Request $request): Response
    {
        $id = $request->intParam('id');
        $order = $this->orders->find($id) ?? throw HttpException::notFound('Замовлення');

        $order['allowed_next'] = $this->statuses->get($order['status'])['allowed_next'];
        $order['timeline'] = array_map(static fn (array $e) => [
            ...$e,
            'details' => $e['details'] !== null ? json_decode((string) $e['details'], true) : null,
        ], $this->orders->timeline($id));
        $order['documents'] = $this->documents->documentsFor($id);
        $order['integration_logs'] = $this->db->fetchAll(
            'SELECT id, correlation_id, direction, `system`, operation, method, response_code, status, error, duration_ms, created_at
               FROM integration_logs WHERE order_id = ? ORDER BY id DESC LIMIT 50',
            [$id],
        );
        $order['jobs'] = $this->db->fetchAll(
            'SELECT id, type, status, attempts, max_attempts, last_error, next_attempt_at, correlation_id
               FROM outbox_jobs WHERE order_id = ? ORDER BY id DESC',
            [$id],
        );

        return Response::data($order);
    }

    /** POST /orders — ручне створення (менеджер, B2B-замовлення). */
    public function create(Request $request): Response
    {
        $input = $request->json();
        if (empty($input['customer']['name']) || empty($input['items'])) {
            throw new HttpException(422, 'Потрібні customer.name та items', 'validation_failed');
        }
        $result = $this->service->create($input, (string) ($input['source'] ?? 'manual'), 'api');

        return Response::data($this->orders->find($result['id']), $result['created'] ? 201 : 200);
    }

    /** PUT /orders/{id} — доставка, оплата, знижка, кастомні поля. */
    public function update(Request $request): Response
    {
        return Response::data($this->service->update($request->intParam('id'), $request->json()));
    }

    /** POST /orders/{id}/status {"status": "paid", "comment": "..."} */
    public function changeStatus(Request $request): Response
    {
        $id = $request->intParam('id');
        $input = $request->json();
        $status = (string) ($input['status'] ?? '');
        if ($status === '') {
            throw new HttpException(422, 'Поле status обов\'язкове', 'validation_failed');
        }

        $changed = $this->service->changeStatus($id, $status, 'user', $input['comment'] ?? null);

        return Response::data(['changed' => $changed, 'order' => $this->orders->find($id)]);
    }

    /** POST /orders/{id}/recalculate — перерахунок розраховуваних полів, повертає diff. */
    public function recalculate(Request $request): Response
    {
        return Response::data(['changed' => $this->service->recalculate($request->intParam('id'))]);
    }

    /** POST /orders/{id}/documents/{template} — сформувати друковану форму. */
    public function generateDocument(Request $request): Response
    {
        $doc = $this->documents->generate($request->intParam('id'), $request->param('template'));

        return Response::data(['id' => $doc['id'], 'title' => $doc['title']], 201);
    }

    /** GET /documents/{id} — HTML документа для друку. */
    public function document(Request $request): Response
    {
        return Response::html($this->documents->document($request->intParam('id'))['html']);
    }
}
