<?php

declare(strict_types=1);

namespace App\Domain\Automation;

use App\Core\Database;
use App\Core\DomainError;
use App\Domain\Event\DomainEvent;

final class RuleRepository
{
    public function __construct(
        private readonly Database $db,
        private readonly ActionRegistry $actions,
    ) {
    }

    /** Активні правила для події в порядку пріоритету (менше число — раніше). */
    public function activeForEvent(string $event): array
    {
        return array_map(
            self::decode(...),
            $this->db->fetchAll('SELECT * FROM automation_rules WHERE event = ? AND is_active = 1 ORDER BY priority, id', [$event]),
        );
    }

    public function all(): array
    {
        $rows = $this->db->fetchAll(
            "SELECT r.*,
                    (SELECT COUNT(*) FROM automation_runs x WHERE x.rule_id = r.id AND x.result = 'executed') AS runs_executed,
                    (SELECT COUNT(*) FROM automation_runs x WHERE x.rule_id = r.id AND x.result = 'failed') AS runs_failed,
                    (SELECT COUNT(*) FROM automation_runs x WHERE x.rule_id = r.id AND x.result = 'loop_blocked') AS runs_blocked
               FROM automation_rules r
           ORDER BY r.event, r.priority, r.id"
        );

        return array_map(self::decode(...), $rows);
    }

    public function find(int $id): ?array
    {
        $row = $this->db->fetchOne('SELECT * FROM automation_rules WHERE id = ?', [$id]);

        return $row === null ? null : self::decode($row);
    }

    /** Оновлення правила з валідацією структури умов і дій. */
    public function update(int $id, array $data): array
    {
        $fields = array_intersect_key($data, array_flip(['name', 'description', 'event', 'conditions', 'actions', 'priority', 'is_active']));
        $this->validate($fields);
        if ($fields !== []) {
            $this->db->update('automation_rules', $fields, ['id' => $id]);
        }

        return $this->find($id) ?? throw new DomainError("Правило #{$id} не знайдено");
    }

    public function runs(int $limit = 100, ?string $result = null): array
    {
        $sql = 'SELECT r.*, ar.name AS rule_name, o.number AS order_number
                  FROM automation_runs r
                  JOIN automation_rules ar ON ar.id = r.rule_id
             LEFT JOIN orders o ON o.id = r.order_id';
        $params = [];
        if ($result !== null) {
            $sql .= ' WHERE r.result = ?';
            $params[] = $result;
        }
        $sql .= ' ORDER BY r.id DESC LIMIT ' . max(1, min(500, $limit));

        return array_map(static fn (array $r) => [
            ...$r,
            'details' => $r['details'] !== null ? json_decode((string) $r['details'], true) : null,
        ], $this->db->fetchAll($sql, $params));
    }

    private function validate(array $fields): void
    {
        if (isset($fields['event']) && !isset(DomainEvent::ALL[$fields['event']])) {
            throw new DomainError("Невідома подія «{$fields['event']}»");
        }
        if (isset($fields['conditions'])) {
            if (!is_array($fields['conditions'])) {
                throw new DomainError('conditions має бути масивом');
            }
            foreach ($fields['conditions'] as $c) {
                $list = $c['any'] ?? [$c];
                foreach ($list as $one) {
                    if (!isset($one['field'], $one['op']) || !isset(ConditionEvaluator::OPERATORS[$one['op']])) {
                        throw new DomainError('Кожна умова має містити field і коректний op');
                    }
                }
            }
        }
        if (isset($fields['actions'])) {
            if (!is_array($fields['actions']) || $fields['actions'] === []) {
                throw new DomainError('Правило має містити хоча б одну дію');
            }
            foreach ($fields['actions'] as $action) {
                $this->actions->get((string) ($action['type'] ?? ''));
            }
        }
    }

    private static function decode(array $row): array
    {
        return [
            ...$row,
            'id' => (int) $row['id'],
            'priority' => (int) $row['priority'],
            'is_active' => (bool) $row['is_active'],
            'conditions' => json_decode((string) $row['conditions'], true),
            'actions' => json_decode((string) $row['actions'], true),
        ];
    }
}
