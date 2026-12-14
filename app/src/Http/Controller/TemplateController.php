<?php

declare(strict_types=1);

namespace App\Http\Controller;

use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Domain\Document\DocumentService;

/** Редактор шаблонів друкованих форм і листів. */
final class TemplateController
{
    public function __construct(private readonly DocumentService $documents)
    {
    }

    public function index(Request $request): Response
    {
        return Response::data($this->documents->templates());
    }

    public function show(Request $request): Response
    {
        return Response::data($this->documents->template($request->param('code')));
    }

    /** PUT /templates/{code} {"body": "...twig...", "subject": "..."} — з перевіркою синтаксису. */
    public function update(Request $request): Response
    {
        $input = $request->json();
        if (!isset($input['body']) || !is_string($input['body'])) {
            throw new HttpException(422, 'Поле body обов\'язкове', 'validation_failed');
        }

        return Response::data($this->documents->saveTemplate($request->param('code'), $input['body'], $input['subject'] ?? null));
    }

    /** POST /templates/preview {"body": "...", "order_id": 1} → HTML */
    public function preview(Request $request): Response
    {
        $input = $request->json();

        return Response::html($this->documents->preview((string) ($input['body'] ?? ''), (int) ($input['order_id'] ?? 0)));
    }
}
