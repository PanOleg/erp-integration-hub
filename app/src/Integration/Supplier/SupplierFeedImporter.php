<?php

declare(strict_types=1);

namespace App\Integration\Supplier;

use App\Core\Config;
use App\Core\Settings;
use App\Domain\Catalog\ProductRepository;
use App\Integration\Http\HttpClient;
use App\Integration\IntegrationException;

/**
 * Імпорт XML-прайсу постачальника (EUR/USD) у каталог ERP.
 *
 * Що робить:
 *  • конвертує ціну в гривні за курсом із довідника settings;
 *  • оновлює собівартість існуючих товарів і створює нові (роздріб = собівартість × націнка);
 *  • пропускає некоректні рядки з поясненням (не падає на одному битому item);
 *  • попереджає про різке подорожчання та товари, які після імпорту продаються «в мінус».
 */
final class SupplierFeedImporter
{
    private const MARKUP = 1.3;
    private const PRICE_JUMP_WARNING_PCT = 10.0;

    public function __construct(
        private readonly HttpClient $http,
        private readonly ProductRepository $products,
        private readonly Settings $settings,
    ) {
    }

    public function import(): array
    {
        $response = $this->http->request('GET', Config::internalUrl('/mock/supplier/price-list.xml'), [
            'headers' => ['Accept' => 'application/xml'],
            'system' => 'supplier',
            'operation' => 'price_list.import',
        ]);
        if (!$response->isOk()) {
            throw new IntegrationException("Постачальник відповів HTTP {$response->status}", $response->status >= 500);
        }

        $xml = $this->parse($response->body);
        $supplier = (string) ($xml['supplier'] ?? 'Постачальник');
        $currency = strtoupper((string) ($xml['currency'] ?? 'UAH'));
        $rate = $this->rate($currency);

        $report = [
            'supplier' => $supplier,
            'currency' => $currency,
            'rate' => $rate,
            'created' => 0, 'updated' => 0, 'unchanged' => 0,
            'skipped' => [], 'changes' => [], 'warnings' => [],
            'imported_at' => date('Y-m-d H:i:s'),
        ];

        $line = 0;
        foreach ($xml->item as $item) {
            $line++;
            $sku = trim((string) $item->sku);
            $priceRaw = trim((string) $item->price);

            if ($sku === '') {
                $report['skipped'][] = ['line' => $line, 'reason' => 'Порожній <sku>'];
                continue;
            }
            if (!is_numeric($priceRaw) || (float) $priceRaw <= 0) {
                $report['skipped'][] = ['line' => $line, 'sku' => $sku, 'reason' => "Некоректна ціна «{$priceRaw}»"];
                continue;
            }

            $cost = round((float) $priceRaw * $rate, 2);
            $supplierStock = (int) $item->stock;
            $existing = $this->products->findBySku($sku);

            if ($existing === null) {
                $this->products->create([
                    'sku' => $sku,
                    'name' => trim((string) $item->name),
                    'brand' => trim((string) $item->brand),
                    'category' => trim((string) $item->category),
                    'supplier' => $supplier,
                    'cost_price' => $cost,
                    'price' => self::retailPrice($cost),
                    'weight_kg' => (float) $item->weight,
                    'supplier_stock' => $supplierStock,
                ]);
                $report['created']++;
                $report['changes'][] = ['sku' => $sku, 'name' => (string) $item->name, 'type' => 'created', 'old' => null, 'new' => $cost, 'diff_pct' => null];
                continue;
            }

            $oldCost = (float) $existing['cost_price'];
            $this->products->update((int) $existing['id'], ['cost_price' => $cost, 'supplier_stock' => $supplierStock, 'supplier' => $supplier]);

            if (abs($oldCost - $cost) < 0.01) {
                $report['unchanged']++;
                continue;
            }

            $diffPct = $oldCost > 0 ? round(($cost - $oldCost) / $oldCost * 100, 1) : null;
            $report['updated']++;
            $report['changes'][] = ['sku' => $sku, 'name' => $existing['name'], 'type' => 'updated', 'old' => $oldCost, 'new' => $cost, 'diff_pct' => $diffPct];

            if ($diffPct !== null && $diffPct >= self::PRICE_JUMP_WARNING_PCT) {
                $report['warnings'][] = "{$sku}: собівартість зросла на {$diffPct}% — перевірте роздрібну ціну";
            }
            if ($cost >= (float) $existing['price']) {
                $report['warnings'][] = "{$sku}: собівартість {$cost} ≥ ціни продажу {$existing['price']} — продаж у мінус!";
            }
        }

        $this->settings->set('supplier.last_import', json_encode($report, JSON_UNESCAPED_UNICODE));

        return $report;
    }

    /** Роздрібна ціна з «психологічним» закінченням: 12 345 → 12 349. */
    public static function retailPrice(float $cost): float
    {
        return (float) (ceil($cost * self::MARKUP / 10) * 10 - 1);
    }

    private function parse(string $body): \SimpleXMLElement
    {
        $previous = libxml_use_internal_errors(true);
        // LIBXML_NONET: заборона мережевих запитів парсера (захист від XXE).
        $xml = simplexml_load_string($body, \SimpleXMLElement::class, LIBXML_NONET);
        $errors = libxml_get_errors();
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        if ($xml === false) {
            $first = $errors[0] ?? null;
            $detail = $first ? trim($first->message) . " (рядок {$first->line})" : 'невідома помилка';
            throw new IntegrationException("Невалідний XML прайсу: {$detail}", false);
        }

        return $xml;
    }

    private function rate(string $currency): float
    {
        if ($currency === 'UAH') {
            return 1.0;
        }
        $rate = $this->settings->get('rate.' . $currency);
        if ($rate === null || !is_numeric($rate)) {
            throw new IntegrationException("Немає курсу {$currency} у довіднику курсів", false);
        }

        return (float) $rate;
    }
}
