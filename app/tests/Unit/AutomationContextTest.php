<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Domain\Automation\AutomationContext;
use PHPUnit\Framework\TestCase;

final class AutomationContextTest extends TestCase
{
    public function testChildSharesChainAndFiredSet(): void
    {
        $root = AutomationContext::root();
        $child = $root->child();
        $grandChild = $child->child();

        self::assertSame($root->chainId, $grandChild->chainId);
        self::assertSame(2, $grandChild->depth);

        $fingerprint = AutomationContext::fingerprint(3, 10, 'order.status_changed', ['from' => 'new', 'to' => 'confirmed']);
        $grandChild->markFired($fingerprint);

        self::assertTrue($root->hasFired($fingerprint), 'Множина спрацювань спільна для всього ланцюжка');
    }

    public function testSeparateChainsAreIndependent(): void
    {
        $fingerprint = AutomationContext::fingerprint(1, 1, 'order.created', []);
        $first = AutomationContext::root();
        $first->markFired($fingerprint);

        self::assertFalse(AutomationContext::root()->hasFired($fingerprint));
    }

    public function testFingerprintIgnoresPayloadKeyOrder(): void
    {
        self::assertSame(
            AutomationContext::fingerprint(1, 2, 'order.status_changed', ['from' => 'new', 'to' => 'paid']),
            AutomationContext::fingerprint(1, 2, 'order.status_changed', ['to' => 'paid', 'from' => 'new']),
        );
    }

    public function testDepthLimit(): void
    {
        $ctx = AutomationContext::root();
        for ($i = 0; $i < AutomationContext::MAX_DEPTH; $i++) {
            self::assertFalse($ctx->isTooDeep());
            $ctx = $ctx->child();
        }
        self::assertTrue($ctx->isTooDeep());
    }
}
