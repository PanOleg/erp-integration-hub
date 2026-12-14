<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Domain\Customer\CustomerRepository;
use App\Integration\Http\IntegrationLogger;
use App\Integration\Outbox\Outbox;
use App\Integration\Shop\WebhookSignature;
use App\Integration\Supplier\SupplierFeedImporter;
use PHPUnit\Framework\TestCase;

/** Дрібні, але критичні для інтеграцій функції. */
final class IntegrationPrimitivesTest extends TestCase
{
    public function testWebhookSignatureRoundTrip(): void
    {
        $body = '{"event":"order.created"}';
        $header = WebhookSignature::sign($body, 'secret');

        self::assertStringStartsWith('sha256=', $header);
        self::assertTrue(WebhookSignature::verify($body, $header, 'secret'));
        self::assertFalse(WebhookSignature::verify($body . ' ', $header, 'secret'), 'Будь-яка зміна тіла ламає підпис');
        self::assertFalse(WebhookSignature::verify($body, $header, 'other-secret'));
        self::assertFalse(WebhookSignature::verify($body, null, 'secret'));
    }

    public function testExponentialBackoffIsCapped(): void
    {
        self::assertSame([5, 10, 20, 40, 80], array_map(Outbox::backoffSeconds(...), [1, 2, 3, 4, 5]));
        self::assertSame(300, Outbox::backoffSeconds(20));
    }

    public function testPhoneNormalization(): void
    {
        self::assertSame('380671234567', CustomerRepository::normalizePhone('(067) 123-45-67'));
        self::assertSame('380671234567', CustomerRepository::normalizePhone('+38 067 123 45 67'));
        self::assertSame('380671234567', CustomerRepository::normalizePhone('380671234567'));
        self::assertNull(CustomerRepository::normalizePhone(''));
        self::assertNull(CustomerRepository::normalizePhone(null));
    }

    public function testSecretsAreMaskedInLogs(): void
    {
        $masked = IntegrationLogger::maskHeaders([
            'Authorization' => 'Bearer abcdef123456',
            'X-Api-Key' => 'demo-api-key',
            'Content-Type' => 'application/json',
        ]);

        self::assertSame('Bearer ****3456', $masked['Authorization']);
        self::assertSame('****-key', $masked['X-Api-Key']);
        self::assertSame('application/json', $masked['Content-Type']);
    }

    public function testRetailPriceEndsWithNine(): void
    {
        self::assertSame(12999.0, SupplierFeedImporter::retailPrice(10000));
        self::assertSame(1309.0, SupplierFeedImporter::retailPrice(1000.5));
    }
}
