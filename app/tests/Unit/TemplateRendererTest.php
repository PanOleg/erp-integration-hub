<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Core\DomainError;
use App\Domain\Document\TemplateRenderer;
use PHPUnit\Framework\TestCase;

final class TemplateRendererTest extends TestCase
{
    public function testLoopsConditionsAndMoneyFilter(): void
    {
        $html = (new TemplateRenderer())->render(
            '{% for i in items %}{{ loop.index }}. {{ i.name }} — {{ i.line_total|money }}; {% endfor %}'
            . '{% if order.discount > 0 %}Знижка {{ order.discount|money }}{% else %}Без знижки{% endif %}',
            [
                'items' => [['name' => 'Чайник', 'line_total' => 1499], ['name' => 'Праска', 'line_total' => 6999.5]],
                'order' => ['discount' => 0],
            ],
        );

        self::assertSame('1. Чайник — 1 499,00 ₴; 2. Праска — 6 999,50 ₴; Без знижки', $html);
    }

    public function testOutputIsHtmlEscaped(): void
    {
        $html = (new TemplateRenderer())->render('{{ customer.name }}', ['customer' => ['name' => '<script>alert(1)</script>']]);

        self::assertStringNotContainsString('<script>', $html);
    }

    public function testSandboxBlocksDangerousTags(): void
    {
        $this->expectException(DomainError::class);
        $this->expectExceptionMessage('include');

        (new TemplateRenderer())->render('{% include "/etc/passwd" %}', []);
    }

    public function testLintReportsLineOfSyntaxError(): void
    {
        $error = (new TemplateRenderer())->lint("<p>ok</p>\n{% if order.total > 0 %}\nбез endif");

        self::assertNotNull($error);
        self::assertSame(3, $error['line']);
        self::assertNull((new TemplateRenderer())->lint('{% if a %}x{% endif %}'));
    }
}
