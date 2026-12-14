<?php

declare(strict_types=1);

namespace App\Domain\Order;

use App\Core\Database;
use App\Core\DomainError;

/** Довідник статусів і дозволених переходів між ними. */
final class StatusRepository
{
    /** @var array<string, array<string, mixed>>|null */
    private ?array $cache = null;

    public function __construct(private readonly Database $db)
    {
    }

    /** @return array<string, array{code:string, name:string, color:string, sort:int, is_final:bool, allowed_next:list<string>}> */
    public function all(): array
    {
        if ($this->cache === null) {
            $this->cache = [];
            foreach ($this->db->fetchAll('SELECT * FROM order_statuses ORDER BY sort') as $row) {
                $row['is_final'] = (bool) $row['is_final'];
                $row['sort'] = (int) $row['sort'];
                $row['allowed_next'] = json_decode((string) $row['allowed_next'], true);
                $this->cache[$row['code']] = $row;
            }
        }

        return $this->cache;
    }

    public function get(string $code): array
    {
        return $this->all()[$code] ?? throw new DomainError("Невідомий статус «{$code}»");
    }

    public function assertTransition(string $from, string $to): void
    {
        $this->get($to);
        if (!in_array($to, $this->get($from)['allowed_next'], true)) {
            $fromName = $this->get($from)['name'];
            $toName = $this->get($to)['name'];
            throw new DomainError("Перехід «{$fromName}» → «{$toName}» заборонено статусною моделлю");
        }
    }
}
