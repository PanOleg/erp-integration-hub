<?php

declare(strict_types=1);

namespace App\Http\Controller;

use App\Core\Request;
use App\Core\Response;
use App\Domain\Automation\ActionRegistry;
use App\Domain\Automation\ConditionEvaluator;
use App\Domain\Automation\RuleRepository;
use App\Domain\Event\DomainEvent;

final class AutomationController
{
    public function __construct(
        private readonly RuleRepository $rules,
        private readonly ActionRegistry $actions,
    ) {
    }

    /** Правила + довідник подій, операторів і дій для конструктора в UI. */
    public function index(Request $request): Response
    {
        return Response::data([
            'rules' => $this->rules->all(),
            'meta' => [
                'events' => DomainEvent::ALL,
                'operators' => ConditionEvaluator::OPERATORS,
                'actions' => $this->actions->describe(),
            ],
        ]);
    }

    /** PUT /automations/{id} — увімкнути/вимкнути, змінити умови, дії, пріоритет. */
    public function update(Request $request): Response
    {
        return Response::data($this->rules->update($request->intParam('id'), $request->json()));
    }

    /** GET /automations/runs?result=loop_blocked */
    public function runs(Request $request): Response
    {
        return Response::data($this->rules->runs((int) $request->query('limit', 100), $request->query('result')));
    }
}
