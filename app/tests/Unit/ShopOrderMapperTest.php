<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Integration\Shop\ShopOrderMapper;
use PHPUnit\Framework\TestCase;

final class ShopOrderMapperTest extends TestCase
{
    private function payload(array $override = []): array
    {
        return array_replace_recursive([
            'event' => 'order.created',
            'order' => [
                'id' => 'WEB-1001',
                'payment_method' => 'liqpay',
                'customer' => ['name' => 'Олена Коваленко', 'phone' => '0671234567', 'email' => 'olena@example.com', 'city' => 'Київ'],
                'delivery' => ['city' => 'Київ', 'address' => 'Відділення №5'],
                'items' => [['sku' => 'PHL-AF-4L', 'qty' => 2, 'price' => 5299]],
            ],
        ], $override);
    }

    public function testMapsValidPayload(): void
    {
        $result = (new ShopOrderMapper())->map($this->payload());

        self::assertSame([], $result['errors']);
        self::assertSame('WEB-1001', $result['data']['external_id']);
        self::assertSame('card', $result['data']['payment_method'], 'liqpay → card');
        self::assertSame('Відділення №5', $result['data']['delivery_address']);
        self::assertSame([['sku' => 'PHL-AF-4L', 'qty' => 2, 'price' => 5299.0]], $result['data']['items']);
        self::assertSame('website', $result['data']['custom_fields']['sales_channel']);
    }

    public function testCollectsAllValidationErrorsAtOnce(): void
    {
        $result = (new ShopOrderMapper())->map($this->payload(['order' => [
            'id' => '',
            'payment_method' => 'bitcoin',
            'customer' => ['email' => 'broken'],
            'items' => [['sku' => '', 'qty' => 0]],
        ]]));

        self::assertNull($result['data']);
        $errors = implode("\n", $result['errors']);
        self::assertStringContainsString('order.id', $errors);
        self::assertStringContainsString('order.payment_method', $errors);
        self::assertStringContainsString('order.customer.email', $errors);
        self::assertStringContainsString('order.items[0].sku', $errors);
        self::assertStringContainsString('order.items[0].qty', $errors);
    }

    public function testRequiresPhoneOrEmail(): void
    {
        $payload = $this->payload();
        unset($payload['order']['customer']['phone'], $payload['order']['customer']['email']);

        $result = (new ShopOrderMapper())->map($payload);

        self::assertContains('order.customer: потрібен phone або email', $result['errors']);
    }
}
