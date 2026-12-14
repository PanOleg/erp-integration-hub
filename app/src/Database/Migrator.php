<?php

declare(strict_types=1);

namespace App\Database;

use App\Core\Database;

/**
 * Простий мігратор: застосовує database/migrations/*.sql по порядку один раз.
 * Версії зберігаються в таблиці schema_migrations.
 */
final class Migrator
{
    public function __construct(private readonly Database $db)
    {
    }

    /** Чекає на доступність БД (контейнер MySQL може ще ініціалізуватися). */
    public function waitForDatabase(int $attempts = 30): void
    {
        for ($i = 1; $i <= $attempts; $i++) {
            try {
                $this->db->fetchValue('SELECT 1');

                return;
            } catch (\PDOException $e) {
                if ($i === $attempts) {
                    throw $e;
                }
                fwrite(STDERR, "БД недоступна, спроба {$i}/{$attempts}…\n");
                sleep(2);
            }
        }
    }

    /** @return list<string> застосовані міграції */
    public function migrate(): array
    {
        $this->db->pdo()->exec('CREATE TABLE IF NOT EXISTS schema_migrations (version VARCHAR(100) PRIMARY KEY, applied_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP)');
        $applied = array_column($this->db->fetchAll('SELECT version FROM schema_migrations'), 'version');

        $files = glob(dirname(__DIR__, 2) . '/database/migrations/*.sql') ?: [];
        sort($files);

        $done = [];
        foreach ($files as $file) {
            $version = basename($file, '.sql');
            if (in_array($version, $applied, true)) {
                continue;
            }
            foreach (self::statements((string) file_get_contents($file)) as $sql) {
                $this->db->pdo()->exec($sql);   // DDL у MySQL не транзакційний — виконуємо по одному
            }
            $this->db->insert('schema_migrations', ['version' => $version]);
            $done[] = $version;
        }

        return $done;
    }

    /** Розбиває SQL-файл на інструкції за «;» у кінці рядка, ігноруючи коментарі. */
    private static function statements(string $sql): array
    {
        $lines = array_filter(
            explode("\n", $sql),
            static fn (string $line) => !str_starts_with(ltrim($line), '--'),
        );

        return array_values(array_filter(
            array_map('trim', preg_split('/;\s*$/m', implode("\n", $lines)) ?: []),
            static fn (string $s) => $s !== '',
        ));
    }
}
