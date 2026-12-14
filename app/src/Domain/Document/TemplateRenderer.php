<?php

declare(strict_types=1);

namespace App\Domain\Document;

use App\Core\DomainError;
use Twig\Environment;
use Twig\Error\Error as TwigError;
use Twig\Error\SyntaxError;
use Twig\Extension\SandboxExtension;
use Twig\Loader\ArrayLoader;
use Twig\Sandbox\SecurityPolicy;
use Twig\Source;
use Twig\TwigFilter;

/**
 * Рендер шаблонів друкованих форм і листів (Twig).
 *
 * Шаблони редагуються користувачами в UI, тому працюють у пісочниці (sandbox):
 * дозволені лише умови, цикли, змінні та безпечні фільтри. Ні include файлів,
 * ні виклику методів об'єктів — у шаблон передаються тільки масиви.
 */
final class TemplateRenderer
{
    private const ALLOWED_TAGS = ['if', 'for', 'set', 'apply'];
    private const ALLOWED_FILTERS = [
        'escape', 'e', 'upper', 'lower', 'title', 'capitalize', 'trim', 'nl2br', 'striptags',
        'number_format', 'round', 'abs', 'date', 'default', 'length', 'join', 'first', 'last',
        'format', 'replace', 'slice', 'sort', 'keys', 'batch', 'split', 'money', 'qty',
    ];
    private const ALLOWED_FUNCTIONS = ['range', 'max', 'min', 'date', 'cycle'];

    private Environment $twig;

    public function __construct()
    {
        $this->twig = new Environment(new ArrayLoader(), [
            'autoescape' => 'html',
            'strict_variables' => false,
            'cache' => false,
        ]);

        // Гроші в українському форматі: 12 999,00 ₴
        $this->twig->addFilter(new TwigFilter(
            'money',
            static fn (mixed $value, string $currency = '₴') => number_format((float) $value, 2, ',', ' ') . ($currency !== '' ? ' ' . $currency : ''),
        ));
        $this->twig->addFilter(new TwigFilter('qty', static fn (mixed $v) => rtrim(rtrim(number_format((float) $v, 2, ',', ' '), '0'), ',') . ' шт.'));

        $policy = new SecurityPolicy(self::ALLOWED_TAGS, self::ALLOWED_FILTERS, [], [], self::ALLOWED_FUNCTIONS);
        $this->twig->addExtension(new SandboxExtension($policy, true));
    }

    public function render(string $template, array $context): string
    {
        try {
            return $this->twig->createTemplate($template)->render($context);
        } catch (TwigError $e) {
            throw new DomainError('Помилка шаблону (рядок ' . $e->getTemplateLine() . '): ' . $e->getRawMessage());
        }
    }

    /** Перевірка синтаксису перед збереженням. null — помилок немає. */
    public function lint(string $template): ?array
    {
        try {
            $this->twig->parse($this->twig->tokenize(new Source($template, 'template')));

            return null;
        } catch (SyntaxError $e) {
            return ['line' => $e->getTemplateLine(), 'message' => $e->getRawMessage()];
        }
    }
}
