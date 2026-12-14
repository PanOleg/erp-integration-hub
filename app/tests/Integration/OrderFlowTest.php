<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\Container;
use App\Core\Database;
use App\Core\DomainError;
use App\Database\Migrator;
use App\Database\Seeder;
use App\Domain\Order\OrderRepository;
use App\Domain\Order\OrderService;
use App\Integration\Outbox\Outbox;
use App\Kernel;
use PHPUnit\Framework\TestCase;

/**
 * Наскрізні сценарії на реальній MySQL (база erp_test, див. phpunit.xml).
 * Запуск: make test  (або docker compose exec app vendor/bin/phpunit)
 */
final class OrderFlowTest extends TestCase
{
    private static Container $c;

    public static function setUpBeforeClass(): void
    {
        self::$c = Kernel::boot()->container();
        try {
            self::$c->get(Migrator::class)->migrate();
        } catch (\PDOException $e) {
            self::markTestSkipped('БД erp_test недоступна — запускайте тести в Docker: ' . $e->getMessage());
        }
    }

    protected function setUp(): void
    {
        self::$c->get(Seeder::class)->reset();
    }

    private function db(): Database
    {
        return self::$c->get(Database::class);
    }

    private function createOrder(string $payment, string $phone = '0671112233', ?string $externalId = null): int
    {
        return self::$c->get(OrderService::class)->create([
            'external_id' => $externalId ?? 'T-' . bin2hex(random_bytes(4)),
            'customer' => ['name' => 'Тест Тестович', 'phone' => $phone, 'email' => 'test@example.com', 'city' => 'Київ'],
            'items' => [['sku' => 'GRN-KT-17', 'qty' => 2]],
            'payment_method' => $payment,
            'delivery_city' => 'Київ',
        ], 'shop', 'test')['id'];
    }

    public function testCodOrderRunsFullAutomationCascade(): void
    {
        $id = $this->createOrder('cod');
        $order = self::$c->get(OrderRepository::class)->find($id);

        // created → (правило) confirmed → (правило) assembling
        self::assertSame('assembling', $order['status']);
        self::assertSame('reserved', $order['stock_state']);
        self::assertSame('UA', $order['warehouse']['code']);

        $jobs = $this->db()->fetchAll('SELECT type, status FROM outbox_jobs WHERE order_id = ?', [$id]);
        self::assertSame([['type' => 'carrier.create_shipment', 'status' => 'pending']], $jobs);

        $docs = array_column($this->db()->fetchAll('SELECT template_code FROM documents WHERE order_id = ?', [$id]), 'template_code');
        self::assertContains('packing_list', $docs);
        self::assertContains('order_confirmed', $docs);
    }

    public function testSameExternalOrderIsCreatedOnlyOnce(): void
    {
        $service = self::$c->get(OrderService::class);
        $input = [
            'external_id' => 'WEB-DUP-1',
            'customer' => ['name' => 'Дубль', 'phone' => '0670000001'],
            'items' => [['sku' => 'GRN-KT-17', 'qty' => 1]],
            'payment_method' => 'card',
        ];

        $first = $service->create($input, 'shop', 'test');
        $second = $service->create($input, 'shop', 'test');

        self::assertTrue($first['created']);
        self::assertFalse($second['created']);
        self::assertSame($first['id'], $second['id']);
        self::assertSame(1, (int) $this->db()->fetchValue("SELECT COUNT(*) FROM orders WHERE external_id = 'WEB-DUP-1'"));
    }

    public function testAutomationLoopIsBlocked(): void
    {
        // Вмикаємо два навмисно погані правила: confirmed → new і new → confirmed.
        $this->db()->execute("UPDATE automation_rules SET is_active = 1 WHERE name LIKE '⚠ ДЕМО%'");
        $id = $this->createOrder('card');

        self::$c->get(OrderService::class)->changeStatus($id, 'confirmed', 'test');

        $runs = $this->db()->fetchAll('SELECT result FROM automation_runs WHERE order_id = ? ORDER BY id', [$id]);
        $results = array_column($runs, 'result');

        self::assertContains('loop_blocked', $results);
        self::assertLessThan(10, count($runs), 'Каскад має зупинитися за кілька кроків');
        self::assertSame('confirmed', self::$c->get(OrderRepository::class)->find($id)['status']);

        // Резерв зроблено рівно один раз, попри повторні спроби правила.
        self::assertSame(1, (int) $this->db()->fetchValue("SELECT COUNT(*) FROM stock_movements WHERE order_id = ? AND type = 'reserve'", [$id]));
    }

    public function testForbiddenTransitionIsRejected(): void
    {
        $id = $this->createOrder('card');

        $this->expectException(DomainError::class);
        self::$c->get(OrderService::class)->changeStatus($id, 'delivered', 'test');
    }

    public function testCancellationReleasesReservedStock(): void
    {
        $id = $this->createOrder('card');
        $service = self::$c->get(OrderService::class);
        $reserved = fn () => (int) $this->db()->fetchValue(
            "SELECT s.reserved FROM stock s JOIN products p ON p.id = s.product_id WHERE p.sku = 'GRN-KT-17' AND s.warehouse_id = 1"
        );

        $before = $reserved();
        $service->changeStatus($id, 'confirmed', 'test');
        self::assertSame($before + 2, $reserved());

        $service->changeStatus($id, 'cancelled', 'test');
        self::assertSame($before, $reserved());
    }

    public function testOutboxDoesNotDuplicateActiveJobs(): void
    {
        $outbox = self::$c->get(Outbox::class);
        $id = $this->createOrder('card');

        self::assertNotNull($outbox->enqueue('shop.status_callback', ['order_id' => $id], $id));
        self::assertNull($outbox->enqueue('shop.status_callback', ['order_id' => $id], $id));
    }
}
