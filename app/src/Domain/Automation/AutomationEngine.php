<?php

declare(strict_types=1);

namespace App\Domain\Automation;

use App\Core\Database;
use App\Domain\Event\DomainEvent;
use App\Domain\Event\EventListener;
use App\Domain\Order\OrderRepository;

/**
 * Рушій автоматизацій: подія → відбір правил → перевірка умов → виконання дій.
 *
 * Гарантії:
 *  • правила виконуються в порядку priority, кожне бачить свіжий стан замовлення;
 *  • помилка однієї дії не ламає решту правил (результат failed у журналі);
 *  • зациклення блокується (див. AutomationContext) і фіксується як loop_blocked;
 *  • кожне спрацювання пишеться в automation_runs — повний аудит «хто і чому змінив».
 */
final class AutomationEngine implements EventListener
{
    public function __construct(
        private readonly RuleRepository $rules,
        private readonly ActionRegistry $actions,
        private readonly ConditionEvaluator $evaluator,
        private readonly OrderRepository $orders,
        private readonly Database $db,
    ) {
    }

    public function handle(DomainEvent $event): void
    {
        $context = $event->context ?? AutomationContext::root();

        foreach ($this->rules->activeForEvent($event->name) as $rule) {
            $order = $this->orders->find($event->orderId);
            if ($order === null) {
                return;
            }

            $facts = ['order' => $order, 'customer' => $order['customer'] ?? [], 'event' => $event->payload];
            if (!$this->evaluator->matches($rule['conditions'], $facts)) {
                continue;
            }

            $fingerprint = AutomationContext::fingerprint($rule['id'], $event->orderId, $event->name, $event->payload);
            if ($context->isTooDeep() || $context->hasFired($fingerprint)) {
                $this->log($rule, $event, $context, 'loop_blocked', [
                    'reason' => $context->isTooDeep()
                        ? 'Перевищено максимальну глибину каскаду (' . AutomationContext::MAX_DEPTH . ')'
                        : 'Правило вже спрацювало на цю саму подію в цьому ланцюжку — ймовірне зациклення',
                    'event' => $event->payload,
                ]);
                continue;
            }
            $context->markFired($fingerprint);

            // Пишемо запис ДО виконання дій: каскадні правила з'являться в журналі після батьківського.
            $runId = $this->log($rule, $event, $context, 'running', []);
            $results = [];
            try {
                foreach ($rule['actions'] as $action) {
                    $results[] = $this->actions
                        ->get($action['type'])
                        ->execute($order, $action['params'] ?? [], $context->child(), $rule);
                    // Наступна дія має бачити зміни попередньої.
                    $order = $this->orders->find($event->orderId) ?? $order;
                }
                $this->finish($runId, 'executed', ['event' => $event->payload, 'actions' => $results]);
            } catch (\Throwable $e) {
                $this->finish($runId, 'failed', ['event' => $event->payload, 'actions' => $results, 'error' => $e->getMessage()]);
            }
        }
    }

    private function log(array $rule, DomainEvent $event, AutomationContext $context, string $result, array $details): int
    {
        return $this->db->insert('automation_runs', [
            'chain_id' => $context->chainId,
            'rule_id' => $rule['id'],
            'order_id' => $event->orderId,
            'event' => $event->name,
            'depth' => $context->depth,
            'result' => $result,
            'details' => $details,
        ]);
    }

    private function finish(int $runId, string $result, array $details): void
    {
        $this->db->update('automation_runs', ['result' => $result, 'details' => $details], ['id' => $runId]);
    }
}
