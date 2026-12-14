<?php

declare(strict_types=1);

/**
 * Фоновий воркер інтеграцій (окремий контейнер `worker`).
 *
 *  • кожні 2 с — обробка черги outbox (ТТН, колбеки в магазин) з ретраями;
 *  • кожні 30 с — синхронізація трекінгу відправлених замовлень.
 *
 * Помилки окремих задач не зупиняють воркер; збій інфраструктури (БД недоступна)
 * логується, і цикл продовжується після паузи.
 */

use App\Core\Database;
use App\Integration\Carrier\TrackingSync;
use App\Integration\Outbox\OutboxProcessor;
use App\Kernel;

require dirname(__DIR__) . '/vendor/autoload.php';

const POLL_INTERVAL_SECONDS = 2;
const TRACKING_INTERVAL_SECONDS = 30;

$log = static fn (string $message) => fwrite(STDOUT, '[' . date('H:i:s') . "] {$message}\n");
$log('Worker запущено');

// Під час першого запуску контейнер app ще застосовує міграції й заповнює демо-дані.
// Чекаємо, доки з'являться задачі сидера (або хоч одне замовлення), щоб не писати в лог хибних помилок.
$waitStarted = time();
while (true) {
    try {
        $db = Kernel::boot()->container()->get(Database::class);
        if ((int) $db->fetchValue('SELECT COUNT(*) FROM orders') > 0) {
            $db->disconnect();
            break;
        }
        $db->disconnect();
    } catch (\PDOException) {
        // таблиць або самої БД ще немає — це очікувано
    }
    if (time() - $waitStarted > 120) {
        $log('Міграції не з\'явилися за 2 хв — продовжую без очікування');
        break;
    }
    sleep(2);
}
$log('База готова, обробляю чергу');

$lastTracking = 0;
$container = null;
while (true) {
    try {
        // Один контейнер (і одне з'єднання з БД) на весь час роботи воркера.
        // Перезбираємо його лише після збою — див. catch.
        $container ??= Kernel::boot()->container();

        foreach ($container->get(OutboxProcessor::class)->processBatch(10) as $row) {
            $log("job #{$row['id']} {$row['type']} → {$row['result']}");
        }

        if (time() - $lastTracking >= TRACKING_INTERVAL_SECONDS) {
            $lastTracking = time();
            $report = $container->get(TrackingSync::class)->run();
            if ($report['delivered'] > 0 || $report['errors'] !== []) {
                $log("tracking: перевірено {$report['checked']}, доставлено {$report['delivered']}" . ($report['errors'] ? ', помилки: ' . implode('; ', $report['errors']) : ''));
            }
        }
    } catch (\Throwable $e) {
        $log('ПОМИЛКА: ' . $e::class . ': ' . $e->getMessage());
        // Явно закриваємо з'єднання й прибираємо цикл посилань контейнера,
        // інакше старі PDO-з'єднання накопичуються («Too many connections»).
        $container?->get(Database::class)->disconnect();
        $container = null;
        gc_collect_cycles();
        sleep(5);
    }

    sleep(POLL_INTERVAL_SECONDS);
}
