<?php

declare(strict_types=1);

namespace App\Mock;

use App\Core\Request;
use App\Core\Response;

/**
 * МОК постачальника: XML-прайс у EUR.
 * Ціни «живуть»: кожні 2 хвилини змінюються в межах ±6 %, одна позиція різко дорожчає,
 * з'являється новинка й один битий рядок — щоб імпорт мав що показати.
 */
final class SupplierMockController
{
    /** sku, назва, бренд, категорія, базова ціна EUR, вага кг */
    private const CATALOG = [
        ['BSH-WM-7KG', 'Пральна машина 7 кг Inverter', 'Bosch', 'Велика техніка', 389.0, 63.0],
        ['SMS-FR-NF350', 'Холодильник No Frost 350 л', 'Samsung', 'Велика техніка', 559.0, 72.0],
        ['ELX-DW-60', 'Посудомийна машина 60 см', 'Electrolux', 'Велика техніка', 429.0, 45.0],
        ['PHL-AF-4L', 'Мультипіч Airfryer 4.1 л', 'Philips', 'Дрібна техніка', 89.0, 5.2],
        ['DLG-CM-ECAM', 'Кавомашина автоматична', 'DeLonghi', 'Дрібна техніка', 329.0, 9.5],
        ['XMI-RV-S10', 'Робот-пилосос з вологим прибиранням', 'Xiaomi', 'Дрібна техніка', 239.0, 4.4],
        ['TFL-IR-PRO', 'Праска з парогенератором', 'Tefal', 'Дрібна техніка', 119.0, 3.1],
        ['LG-TV-55UHD', 'Телевізор 55" 4K UHD', 'LG', 'Електроніка', 419.0, 16.0],
        ['SNY-HP-WH1000', 'Навушники з шумопоглинанням', 'Sony', 'Електроніка', 279.0, 0.6],
        ['DSN-V-15', 'Бездротовий пилосос V15', 'Dyson', 'Дрібна техніка', 549.0, 3.1],
    ];

    public function priceList(Request $request): Response
    {
        $window = intdiv(time(), 120);
        $jumpIndex = $window % count(self::CATALOG);

        $doc = new \DOMDocument('1.0', 'UTF-8');
        $doc->formatOutput = true;
        $root = $doc->appendChild($doc->createElement('price_list'));
        $root->setAttribute('supplier', 'EuroTech Distribution');
        $root->setAttribute('currency', 'EUR');
        $root->setAttribute('generated_at', date(DATE_ATOM));

        foreach (self::CATALOG as $i => [$sku, $name, $brand, $category, $price, $weight]) {
            // Детермінований «шум» ціни в межах вікна часу: ±6 %.
            $jitter = (crc32($sku . $window) % 1200) / 10000 - 0.06;
            $factor = $i === $jumpIndex ? 1.15 : 1 + $jitter;
            $this->item($doc, $root, $sku, $name, $brand, $category, round($price * $factor, 2), (crc32($sku) % 40) + 5, $weight);
        }

        // Новинка, якої ще немає в каталозі ERP.
        $this->item($doc, $root, 'BRN-BL-9000', 'Блендер стаціонарний 1.5 л', 'Braun', 'Дрібна техніка', 69.9, 25, 2.8);
        // Битий рядок: порожній SKU — імпорт має його пропустити з поясненням.
        $this->item($doc, $root, '', 'Позиція без артикула', 'NoName', 'Інше', 10.0, 1, 1.0);

        return Response::xml((string) $doc->saveXML());
    }

    private function item(\DOMDocument $doc, \DOMNode $root, string $sku, string $name, string $brand, string $category, float $price, int $stock, float $weight): void
    {
        $item = $root->appendChild($doc->createElement('item'));
        foreach (['sku' => $sku, 'name' => $name, 'brand' => $brand, 'category' => $category, 'price' => number_format($price, 2, '.', ''), 'stock' => (string) $stock, 'weight' => (string) $weight] as $tag => $value) {
            $item->appendChild($doc->createElement($tag))->appendChild($doc->createTextNode($value));
        }
    }
}
