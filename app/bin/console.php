<?php

declare(strict_types=1);

/**
 * CLI-команди:
 *   php bin/console.php migrate [--seed]   — міграції (+ демо-дані, якщо БД порожня)
 *   php bin/console.php demo:reset         — очистити й наповнити демо-дані заново
 *   php bin/console.php outbox:process     — одноразово обробити чергу інтеграцій
 *   php bin/console.php cron:tick          — черга + трекінг; для хостингу без фонових процесів
 *                                            (cron щохвилини замість контейнера worker)
 */

use App\Database\Migrator;
use App\Database\Seeder;
use App\Integration\Carrier\TrackingSync;
use App\Integration\Outbox\OutboxProcessor;
use App\Kernel;

require dirname(__DIR__) . '/vendor/autoload.php';

$container = Kernel::boot()->container();
$command = $argv[1] ?? 'help';

switch ($command) {
    case 'migrate':
        $migrator = $container->get(Migrator::class);
        $migrator->waitForDatabase();
        $applied = $migrator->migrate();
        echo $applied === [] ? "Міграції актуальні\n" : 'Застосовано: ' . implode(', ', $applied) . "\n";

        if (in_array('--seed', $argv, true)) {
            $seeder = $container->get(Seeder::class);
            if ($seeder->isSeeded()) {
                echo "Демо-дані вже є — пропускаю\n";
            } else {
                $seeder->seed();
                echo "Демо-дані створено\n";
            }
        }
        break;

    case 'demo:reset':
        $container->get(Seeder::class)->reset();
        echo "Демо-дані скинуто й створено заново\n";
        break;

    case 'outbox:process':
        foreach ($container->get(OutboxProcessor::class)->processBatch(50) as $row) {
            echo "#{$row['id']} {$row['type']}: {$row['result']}\n";
        }
        break;

    case 'cron:tick':
        foreach ($container->get(OutboxProcessor::class)->processBatch(50) as $row) {
            echo date('H:i:s') . " job #{$row['id']} {$row['type']}: {$row['result']}\n";
        }
        $report = $container->get(TrackingSync::class)->run();
        if ($report['delivered'] > 0 || $report['errors'] !== []) {
            echo date('H:i:s') . " tracking: доставлено {$report['delivered']}" . ($report['errors'] ? ', помилки: ' . implode('; ', $report['errors']) : '') . "\n";
        }
        break;

    default:
        echo "Команди: migrate [--seed], demo:reset, outbox:process, cron:tick\n";
}
