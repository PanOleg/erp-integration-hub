<?php

declare(strict_types=1);

namespace App\Integration\Outbox;

use App\Core\Container;
use App\Core\RequestContext;
use App\Integration\IntegrationException;

/** Виконує задачі з outbox: маршрутизує за типом на обробник і фіксує результат. */
final class OutboxProcessor
{
    /** Тип задачі → обробник. */
    public const HANDLERS = [
        'carrier.create_shipment' => Handler\CreateShipmentHandler::class,
        'shop.status_callback' => Handler\ShopStatusCallbackHandler::class,
    ];

    public function __construct(
        private readonly Outbox $outbox,
        private readonly Container $container,
    ) {
    }

    /** @return list<array{id:int, type:string, result:string}> */
    public function processBatch(int $limit = 10): array
    {
        $report = [];
        foreach ($this->outbox->claimDue($limit) as $job) {
            // Відновлюємо correlation ID ланцюжка, у якому задачу було створено.
            RequestContext::set($job['correlation_id']);
            $report[] = ['id' => $job['id'], 'type' => $job['type'], 'result' => $this->run($job)];
        }

        return $report;
    }

    private function run(array $job): string
    {
        $handlerClass = self::HANDLERS[$job['type']] ?? null;
        if ($handlerClass === null) {
            return $this->outbox->markFailed($job, "Немає обробника для типу {$job['type']}", false);
        }

        try {
            $result = $this->container->get($handlerClass)->handle($job);
            $this->outbox->markDone($job['id']);

            return 'done: ' . $result;
        } catch (IntegrationException $e) {
            return $this->outbox->markFailed($job, $e->getMessage(), $e->retryable);
        } catch (\Throwable $e) {
            // Неочікувана помилка коду/даних — повтор не допоможе.
            return $this->outbox->markFailed($job, $e::class . ': ' . $e->getMessage(), false);
        }
    }
}
