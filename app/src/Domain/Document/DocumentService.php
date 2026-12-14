<?php

declare(strict_types=1);

namespace App\Domain\Document;

use App\Core\Database;
use App\Core\DomainError;
use App\Domain\Order\OrderRepository;
use App\Domain\Order\StatusRepository;
use App\Integration\Http\IntegrationLogger;

/**
 * Друковані форми та email: шаблони в БД, контекст із картки замовлення,
 * збереження згенерованих документів в історії замовлення.
 */
final class DocumentService
{
    public const PAYMENT_LABELS = [
        'card' => 'Оплата карткою онлайн',
        'cod' => 'Накладений платіж',
        'invoice' => 'Безготівковий розрахунок за рахунком',
    ];

    public function __construct(
        private readonly Database $db,
        private readonly OrderRepository $orders,
        private readonly StatusRepository $statuses,
        private readonly TemplateRenderer $renderer,
        private readonly IntegrationLogger $logger,
    ) {
    }

    public function templates(): array
    {
        return $this->db->fetchAll('SELECT id, code, name, kind, subject, updated_at, CHAR_LENGTH(body) AS size FROM document_templates ORDER BY kind, id');
    }

    public function template(string $code): array
    {
        return $this->db->fetchOne('SELECT * FROM document_templates WHERE code = ?', [$code])
            ?? throw new DomainError("Шаблон «{$code}» не знайдено");
    }

    public function saveTemplate(string $code, string $body, ?string $subject = null): array
    {
        $this->template($code);
        if (($error = $this->renderer->lint($body)) !== null) {
            throw new DomainError("Синтаксична помилка в рядку {$error['line']}: {$error['message']}");
        }
        $fields = ['body' => $body];
        if ($subject !== null) {
            $fields['subject'] = $subject;
        }
        $this->db->update('document_templates', $fields, ['code' => $code]);

        return $this->template($code);
    }

    /** Рендер довільного (ще не збереженого) тексту шаблону — для live preview в редакторі. */
    public function preview(string $body, int $orderId): string
    {
        return $this->renderer->render($body, $this->context($orderId));
    }

    /** Генерує документ за збереженим шаблоном і зберігає копію в замовленні. */
    public function generate(int $orderId, string $code): array
    {
        $template = $this->template($code);
        $context = $this->context($orderId);
        $html = $this->renderer->render($template['body'], $context);
        $title = $template['name'] . ' ' . $context['order']['number'];

        $id = $this->db->insert('documents', [
            'order_id' => $orderId,
            'template_code' => $code,
            'kind' => $template['kind'],
            'title' => $title,
            'html' => $html,
        ]);

        return ['id' => $id, 'title' => $title, 'html' => $html];
    }

    /** «Надсилання» листа: рендер + запис у документи + журнал інтеграцій (SMTP імітується). */
    public function sendEmail(int $orderId, string $code, string $to): array
    {
        $template = $this->template($code);
        if ($template['kind'] !== 'email') {
            throw new DomainError("Шаблон «{$code}» не є email-шаблоном");
        }
        $context = $this->context($orderId);
        $subject = $this->renderer->render((string) $template['subject'], $context);
        $doc = $this->generate($orderId, $code);

        $this->logger->log([
            'direction' => 'out',
            'system' => 'email',
            'operation' => 'send:' . $code,
            'method' => 'SMTP',
            'url' => 'smtp://mailer.local (simulated)',
            'request_headers' => ['To' => $to, 'Subject' => $subject],
            'request_body' => $doc['html'],
            'response_code' => 250,
            'response_body' => '250 OK: queued (demo)',
            'status' => 'success',
            'order_id' => $orderId,
        ]);

        return [...$doc, 'title' => $subject];
    }

    public function documentsFor(int $orderId): array
    {
        return $this->db->fetchAll('SELECT id, template_code, kind, title, created_at FROM documents WHERE order_id = ? ORDER BY id DESC', [$orderId]);
    }

    public function document(int $id): array
    {
        return $this->db->fetchOne('SELECT * FROM documents WHERE id = ?', [$id]) ?? throw new DomainError('Документ не знайдено');
    }

    /** Контекст шаблону: усе, що доступно у {{ ... }}. Документується в редакторі шаблонів. */
    public function context(int $orderId): array
    {
        $order = $this->orders->find($orderId) ?? throw new DomainError("Замовлення #{$orderId} не знайдено");

        return [
            'order' => [
                ...array_diff_key($order, array_flip(['customer', 'items', 'warehouse', 'cf'])),
                'status_name' => $this->statuses->get($order['status'])['name'],
                'payment_label' => self::PAYMENT_LABELS[$order['payment_method']] ?? $order['payment_method'],
            ],
            'customer' => $order['customer'],
            'items' => $order['items'],
            'warehouse' => $order['warehouse'],
            'cf' => $order['cf'],
            'company' => [
                'name' => 'ТОВ «Демо Інтеграція»',
                'edrpou' => '00000000',
                'iban' => 'UA00 000000 00000 0000000000000',
                'address' => 'м. Київ, вул. Прикладна, 1',
                'phone' => '+380 44 000 00 00',
                'email' => 'sales@example.com',
            ],
            'now' => date('Y-m-d H:i'),
        ];
    }
}
