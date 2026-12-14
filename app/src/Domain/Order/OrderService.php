<?php

declare(strict_types=1);

namespace App\Domain\Order;

use App\Core\Database;
use App\Core\DomainError;
use App\Domain\Automation\AutomationContext;
use App\Domain\Catalog\InventoryService;
use App\Domain\Catalog\ProductRepository;
use App\Domain\Customer\CustomerRepository;
use App\Domain\CustomField\CustomFieldRepository;
use App\Domain\Event\DomainEvent;
use App\Domain\Event\EventBus;

/**
 * Сценарії роботи із замовленням. Кожна зміна стану публікує доменну подію,
 * на яку реагують автоматизації. Сервіс нічого не знає про конкретні правила.
 */
final class OrderService
{
    public const PAYMENT_METHODS = ['card', 'cod', 'invoice'];

    public function __construct(
        private readonly Database $db,
        private readonly OrderRepository $orders,
        private readonly CustomerRepository $customers,
        private readonly ProductRepository $products,
        private readonly CustomFieldRepository $customFields,
        private readonly StatusRepository $statuses,
        private readonly InventoryService $inventory,
        private readonly OrderCalculator $calculator,
        private readonly EventBus $events,
    ) {
    }

    /**
     * Створює замовлення з нормалізованих даних.
     * Ідемпотентно за (source, external_id): повторний виклик поверне існуюче замовлення.
     *
     * @param array{external_id?:string, customer:array, items:list<array{sku:string, qty:int, price?:float}>,
     *              payment_method:string, discount?:float, delivery_city?:string, delivery_address?:string,
     *              custom_fields?:array<string, mixed>} $input
     * @return array{id:int, created:bool}
     */
    public function create(array $input, string $source, string $actor): array
    {
        $externalId = $input['external_id'] ?? null;
        if ($externalId !== null && ($existingId = $this->orders->findIdByExternal($source, $externalId)) !== null) {
            return ['id' => $existingId, 'created' => false];
        }
        if (!in_array($input['payment_method'] ?? '', self::PAYMENT_METHODS, true)) {
            throw new DomainError('Невідомий спосіб оплати');
        }

        $orderId = $this->db->transaction(function () use ($input, $source, $externalId, $actor): int {
            $items = $this->resolveItems($input['items']);
            $totals = $this->calculator->calculate($items, (float) ($input['discount'] ?? 0));
            $customerId = $this->customers->upsert($input['customer']);

            $id = $this->orders->insert([
                'source' => $source,
                'external_id' => $externalId,
                'customer_id' => $customerId,
                'status' => 'new',
                'payment_method' => $input['payment_method'],
                'delivery_city' => $input['delivery_city'] ?? ($input['customer']['city'] ?? ''),
                'delivery_address' => $input['delivery_address'] ?? '',
                ...$totals,
            ]);
            $this->orders->insertItems($id, $items);
            foreach ($input['custom_fields'] ?? [] as $code => $value) {
                $this->customFields->setValue('order', $id, (string) $code, $value);
            }
            $this->orders->addHistory($id, null, 'new', $actor, 'Замовлення створено (' . $source . ')');

            return $id;
        });

        // Подію публікуємо ПІСЛЯ коміту: автоматизації бачать уже збережені дані.
        $this->events->publish(new DomainEvent(DomainEvent::ORDER_CREATED, $orderId, ['source' => $source]));

        return ['id' => $orderId, 'created' => true];
    }

    /**
     * Зміна статусу з перевіркою статусної моделі.
     * $context передається з автоматизацій — щоб рушій бачив глибину каскаду.
     */
    public function changeStatus(int $orderId, string $to, string $actor, ?string $comment = null, ?AutomationContext $context = null): bool
    {
        $order = $this->mustFind($orderId);
        $from = $order['status'];
        if ($from === $to) {
            return false;
        }
        $this->statuses->assertTransition($from, $to);

        $this->db->transaction(function () use ($orderId, $from, $to, $actor, $comment): void {
            $fields = ['status' => $to];
            if ($to === 'paid') {
                $fields['payment_status'] = 'paid';
            }
            $this->orders->updateFields($orderId, $fields);
            $this->orders->addHistory($orderId, $from, $to, $actor, $comment);
        });

        $this->events->publish(new DomainEvent(
            DomainEvent::ORDER_STATUS_CHANGED,
            $orderId,
            ['from' => $from, 'to' => $to],
            $context,
        ));

        return true;
    }

    /** Редагування замовлення з перерахунком розраховуваних полів. */
    public function update(int $orderId, array $data): array
    {
        $order = $this->mustFind($orderId);
        if ($this->statuses->get($order['status'])['is_final']) {
            throw new DomainError('Замовлення у фінальному статусі не редагується');
        }

        $this->db->transaction(function () use ($orderId, $data): void {
            $fields = array_intersect_key($data, array_flip(['delivery_city', 'delivery_address', 'payment_method', 'discount']));
            if (isset($fields['payment_method']) && !in_array($fields['payment_method'], self::PAYMENT_METHODS, true)) {
                throw new DomainError('Невідомий спосіб оплати');
            }
            $this->orders->updateFields($orderId, $fields);
            foreach ($data['custom_fields'] ?? [] as $code => $value) {
                $this->customFields->setValue('order', $orderId, (string) $code, $value);
            }
            $this->recalculate($orderId);
        });

        return $this->mustFind($orderId);
    }

    /**
     * Перераховує суми з позицій. Повертає «було/стало» — корисно для виправлення
     * розбіжностей, знайдених діагностикою.
     */
    public function recalculate(int $orderId): array
    {
        $order = $this->mustFind($orderId);
        $totals = $this->calculator->calculate($order['items'], $order['discount']);
        $this->orders->updateFields($orderId, $totals);

        $changed = [];
        foreach ($totals as $field => $value) {
            if (abs((float) $order[$field] - (float) $value) > 0.001) {
                $changed[$field] = ['before' => $order[$field], 'after' => $value];
            }
        }

        return $changed;
    }

    /** Реєструє ТТН, списує товар і публікує подію shipment.created. */
    public function registerShipment(int $orderId, string $ttn): void
    {
        $this->db->transaction(function () use ($orderId, $ttn): void {
            $this->customFields->setValue('order', $orderId, 'ttn', $ttn);
            $this->inventory->ship($orderId);
            $this->orders->addComment($orderId, 'integration:carrier', "Створено ТТН {$ttn}");
        });

        $this->events->publish(new DomainEvent(DomainEvent::SHIPMENT_CREATED, $orderId, ['ttn' => $ttn]));
    }

    /** @return list<array<string, mixed>> */
    private function resolveItems(array $lines): array
    {
        if ($lines === []) {
            throw new DomainError('Замовлення без товарів');
        }

        $items = [];
        foreach ($lines as $line) {
            $product = $this->products->findBySku((string) $line['sku'])
                ?? throw new DomainError("Товар з SKU «{$line['sku']}» не знайдено в каталозі");
            if (!(bool) $product['is_active']) {
                throw new DomainError("Товар {$line['sku']} виведено з продажу");
            }
            $items[] = [
                'product_id' => (int) $product['id'],
                'sku' => $product['sku'],
                'name' => $product['name'],
                'qty' => max(1, (int) $line['qty']),
                'price' => isset($line['price']) ? (float) $line['price'] : (float) $product['price'],
                'cost_price' => (float) $product['cost_price'],
                'weight_kg' => (float) $product['weight_kg'],
            ];
        }

        return $items;
    }

    private function mustFind(int $orderId): array
    {
        return $this->orders->find($orderId) ?? throw new DomainError("Замовлення #{$orderId} не знайдено");
    }
}
