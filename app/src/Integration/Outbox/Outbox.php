<?php

declare(strict_types=1);

namespace App\Integration\Outbox;

use App\Core\Database;
use App\Core\RequestContext;

/**
 * Transactional outbox — черга вихідних інтеграційних задач у тій самій БД.
 *
 * Навіщо: зміна в ERP і «повідомлення» зовнішній системі мають бути узгоджені.
 * Задача пишеться в БД разом зі зміною, а воркер доставляє її з повторами.
 *
 * Життєвий цикл:  pending → processing → done
 *                                      ↘ retry (backoff 5s, 10s, 20s, 40s…) → … → dead
 */
final class Outbox
{
    public const MAX_ATTEMPTS = 5;
    private const BASE_DELAY_SECONDS = 5;
    private const MAX_DELAY_SECONDS = 300;
    private const STUCK_AFTER_MINUTES = 2;

    public function __construct(private readonly Database $db)
    {
    }

    /**
     * Ставить задачу в чергу. Якщо така сама активна задача для замовлення вже є —
     * повертає null (захист від дублів при повторному спрацюванні правила).
     */
    public function enqueue(string $type, array $payload, ?int $orderId = null): ?int
    {
        if ($orderId !== null) {
            $active = $this->db->fetchValue(
                "SELECT id FROM outbox_jobs WHERE type = ? AND order_id = ? AND status IN ('pending','processing','retry') LIMIT 1",
                [$type, $orderId],
            );
            if ($active !== null) {
                return null;
            }
        }

        return $this->db->insert('outbox_jobs', [
            'type' => $type,
            'payload' => $payload,
            'order_id' => $orderId,
            'max_attempts' => self::MAX_ATTEMPTS,
            'correlation_id' => RequestContext::correlationId(),
        ]);
    }

    /**
     * Забирає задачі до виконання. FOR UPDATE SKIP LOCKED (MySQL 8+) дозволяє запускати
     * кілька воркерів паралельно без подвійної обробки однієї задачі.
     * На MySQL 5.7 (буває на віртуальному хостингу) — звичайний FOR UPDATE: паралельний
     * обробник просто чекає завершення транзакції, а потім бачить задачі вже в processing.
     *
     * @return list<array<string, mixed>>
     */
    public function claimDue(int $limit = 10): array
    {
        // Самовідновлення: задачі, що «зависли» в processing (воркер упав), повертаємо в чергу.
        $this->db->execute(
            "UPDATE outbox_jobs SET status = 'retry', last_error = CONCAT(COALESCE(last_error, ''), ' [відновлено після зависання]')
              WHERE status = 'processing' AND updated_at < NOW() - INTERVAL " . self::STUCK_AFTER_MINUTES . ' MINUTE'
        );

        return $this->db->transaction(function () use ($limit): array {
            $jobs = $this->db->fetchAll(
                "SELECT * FROM outbox_jobs
                  WHERE status IN ('pending','retry') AND next_attempt_at <= NOW()
               ORDER BY id
                  LIMIT " . max(1, $limit) . '
             FOR UPDATE' . ($this->supportsSkipLocked() ? ' SKIP LOCKED' : '')
            );
            if ($jobs === []) {
                return [];
            }

            $ids = array_column($jobs, 'id');
            $this->db->execute(
                "UPDATE outbox_jobs SET status = 'processing', attempts = attempts + 1
                  WHERE id IN (" . implode(',', array_fill(0, count($ids), '?')) . ')',
                $ids,
            );

            return array_map(static fn (array $j) => [
                ...$j,
                'id' => (int) $j['id'],
                'attempts' => (int) $j['attempts'] + 1,
                'max_attempts' => (int) $j['max_attempts'],
                'payload' => json_decode((string) $j['payload'], true),
            ], $jobs);
        });
    }

    private ?bool $skipLocked = null;

    private function supportsSkipLocked(): bool
    {
        return $this->skipLocked ??= version_compare(
            (string) preg_replace('/[^0-9.].*$/', '', (string) $this->db->fetchValue('SELECT VERSION()')),
            '8.0.1',
            '>=',
        );
    }

    public function markDone(int $id): void
    {
        $this->db->update('outbox_jobs', ['status' => 'done', 'last_error' => null], ['id' => $id]);
    }

    /** Невдала спроба: або повтор із затримкою, або dead (вичерпано спроби / помилка даних). */
    public function markFailed(array $job, string $error, bool $retryable): string
    {
        $isDead = !$retryable || $job['attempts'] >= $job['max_attempts'];
        if ($isDead) {
            $this->db->update('outbox_jobs', ['status' => 'dead', 'last_error' => $error], ['id' => $job['id']]);

            return 'dead';
        }

        $delay = self::backoffSeconds($job['attempts']);
        $this->db->execute(
            "UPDATE outbox_jobs SET status = 'retry', last_error = ?, next_attempt_at = NOW() + INTERVAL ? SECOND WHERE id = ?",
            [$error, $delay, $job['id']],
        );

        return "retry +{$delay}s";
    }

    /** Експоненційний backoff: 5, 10, 20, 40, 80 … але не більше 5 хвилин. */
    public static function backoffSeconds(int $attempt): int
    {
        return (int) min(self::MAX_DELAY_SECONDS, self::BASE_DELAY_SECONDS * 2 ** max(0, $attempt - 1));
    }

    /** Ручний перезапуск задачі після усунення причини (кнопка в UI / API). */
    public function retry(int $id): bool
    {
        return $this->db->execute(
            "UPDATE outbox_jobs SET status = 'pending', attempts = 0, next_attempt_at = NOW(), last_error = NULL
              WHERE id = ? AND status IN ('dead','retry')",
            [$id],
        ) === 1;
    }

    public function list(int $limit = 100): array
    {
        return array_map(static fn (array $j) => [
            ...$j,
            'payload' => json_decode((string) $j['payload'], true),
        ], $this->db->fetchAll(
            'SELECT j.*, o.number AS order_number FROM outbox_jobs j LEFT JOIN orders o ON o.id = j.order_id
          ORDER BY j.id DESC LIMIT ' . max(1, min(500, $limit))
        ));
    }

    public function stats(): array
    {
        $rows = $this->db->fetchAll('SELECT status, COUNT(*) AS cnt FROM outbox_jobs GROUP BY status');

        return array_map('intval', array_column($rows, 'cnt', 'status'));
    }
}
