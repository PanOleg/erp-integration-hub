<?php

declare(strict_types=1);

namespace App\Domain\CustomField;

use App\Core\Database;
use App\Core\DomainError;

/**
 * Кастомні поля (EAV): нові атрибути сутностей без зміни схеми БД —
 * так само, як додаткові поля в OneBox/Odoo/1С.
 */
final class CustomFieldRepository
{
    public function __construct(private readonly Database $db)
    {
    }

    /** @return list<array{id:int, entity:string, code:string, name:string, type:string, options:?array}> */
    public function definitions(?string $entity = null): array
    {
        $rows = $entity === null
            ? $this->db->fetchAll('SELECT * FROM custom_fields ORDER BY entity, id')
            : $this->db->fetchAll('SELECT * FROM custom_fields WHERE entity = ? ORDER BY id', [$entity]);

        return array_map(static fn (array $r) => [
            ...$r,
            'id' => (int) $r['id'],
            'options' => $r['options'] !== null ? json_decode((string) $r['options'], true) : null,
        ], $rows);
    }

    /** @return array<string, string|null> код поля => значення */
    public function valuesFor(string $entity, int $entityId): array
    {
        $rows = $this->db->fetchAll(
            'SELECT cf.code, cfv.value
               FROM custom_fields cf
          LEFT JOIN custom_field_values cfv ON cfv.field_id = cf.id AND cfv.entity_id = ?
              WHERE cf.entity = ?
           ORDER BY cf.id',
            [$entityId, $entity],
        );

        return array_column($rows, 'value', 'code');
    }

    public function setValue(string $entity, int $entityId, string $code, mixed $value): void
    {
        $field = $this->db->fetchOne('SELECT * FROM custom_fields WHERE entity = ? AND code = ?', [$entity, $code])
            ?? throw new DomainError("Кастомне поле «{$code}» не існує для сутності «{$entity}»");

        $value = $value === null || $value === '' ? null : (string) $value;
        $this->validate($field, $value);

        $this->db->execute(
            'INSERT INTO custom_field_values (field_id, entity_id, value) VALUES (?, ?, ?)
             ON DUPLICATE KEY UPDATE value = VALUES(value)',
            [$field['id'], $entityId, $value],
        );
    }

    private function validate(array $field, ?string $value): void
    {
        if ($value === null) {
            return;
        }

        $ok = match ($field['type']) {
            'number' => is_numeric($value),
            'bool' => in_array($value, ['0', '1'], true),
            'select' => in_array($value, json_decode((string) $field['options'], true) ?? [], true),
            default => mb_strlen($value) <= 500,
        };

        if (!$ok) {
            throw new DomainError("Некоректне значення «{$value}» для поля «{$field['name']}» ({$field['type']})");
        }
    }
}
