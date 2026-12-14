<?php

declare(strict_types=1);

namespace App\Core;

use PDO;

/**
 * Тонка обгортка над PDO: лінива конфігурація, хелпери для типових запитів
 * і вкладені транзакції (реальна транзакція відкривається лише на зовнішньому рівні).
 */
final class Database
{
    private ?PDO $pdo = null;
    private int $transactionLevel = 0;

    public function __construct(
        private readonly string $dsn,
        private readonly string $user,
        private readonly string $password,
    ) {
    }

    public static function fromEnv(): self
    {
        $dsn = sprintf(
            'mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4',
            Config::get('DB_HOST', '127.0.0.1'),
            Config::get('DB_PORT', '3306'),
            Config::get('DB_NAME', 'erp'),
        );

        return new self($dsn, (string) Config::get('DB_USER', 'erp'), (string) Config::get('DB_PASSWORD', 'erp'));
    }

    public function pdo(): PDO
    {
        if ($this->pdo === null) {
            $this->pdo = new PDO($this->dsn, $this->user, $this->password, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
            ]);
            // Узгоджуємо часовий пояс MySQL із PHP, щоб NOW() і date() збігалися.
            $this->pdo->exec(sprintf("SET time_zone = '%s'", date('P')));
        }

        return $this->pdo;
    }

    /** Закриває з'єднання; наступний запит відкриє нове. */
    public function disconnect(): void
    {
        $this->pdo = null;
        $this->transactionLevel = 0;
    }

    /** @return list<array<string, mixed>> */
    public function fetchAll(string $sql, array $params = []): array
    {
        $stmt = $this->pdo()->prepare($sql);
        $stmt->execute($params);

        return $stmt->fetchAll();
    }

    /** @return array<string, mixed>|null */
    public function fetchOne(string $sql, array $params = []): ?array
    {
        $stmt = $this->pdo()->prepare($sql);
        $stmt->execute($params);
        $row = $stmt->fetch();

        return $row === false ? null : $row;
    }

    public function fetchValue(string $sql, array $params = []): mixed
    {
        $stmt = $this->pdo()->prepare($sql);
        $stmt->execute($params);
        $value = $stmt->fetchColumn();

        return $value === false ? null : $value;
    }

    /** Виконує запит і повертає кількість змінених рядків. */
    public function execute(string $sql, array $params = []): int
    {
        $stmt = $this->pdo()->prepare($sql);
        $stmt->execute($params);

        return $stmt->rowCount();
    }

    /** @param array<string, mixed> $data */
    public function insert(string $table, array $data): int
    {
        $columns = array_keys($data);
        $sql = sprintf(
            'INSERT INTO `%s` (%s) VALUES (%s)',
            $table,
            implode(', ', array_map(static fn (string $c) => "`{$c}`", $columns)),
            implode(', ', array_fill(0, count($columns), '?')),
        );
        $this->execute($sql, array_values(array_map(self::normalize(...), $data)));

        return (int) $this->pdo()->lastInsertId();
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed> $where рівності, об'єднані через AND
     */
    public function update(string $table, array $data, array $where): int
    {
        $set = implode(', ', array_map(static fn (string $c) => "`{$c}` = ?", array_keys($data)));
        $cond = implode(' AND ', array_map(static fn (string $c) => "`{$c}` = ?", array_keys($where)));

        return $this->execute(
            "UPDATE `{$table}` SET {$set} WHERE {$cond}",
            [...array_values(array_map(self::normalize(...), $data)), ...array_values($where)],
        );
    }

    /**
     * Виконує callback у транзакції. Вкладені виклики приєднуються до зовнішньої транзакції.
     *
     * @template T
     * @param callable(): T $callback
     * @return T
     */
    public function transaction(callable $callback): mixed
    {
        $isOuter = $this->transactionLevel === 0;
        if ($isOuter) {
            $this->pdo()->beginTransaction();
        }
        $this->transactionLevel++;

        try {
            $result = $callback();
            $this->transactionLevel--;
            if ($isOuter) {
                $this->pdo()->commit();
            }

            return $result;
        } catch (\Throwable $e) {
            $this->transactionLevel--;
            if ($isOuter && $this->pdo()->inTransaction()) {
                $this->pdo()->rollBack();
            }
            throw $e;
        }
    }

    /** Масиви зберігаємо як JSON, bool — як 0/1. */
    private static function normalize(mixed $value): mixed
    {
        return match (true) {
            is_array($value) => json_encode($value, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            is_bool($value) => (int) $value,
            default => $value,
        };
    }
}
