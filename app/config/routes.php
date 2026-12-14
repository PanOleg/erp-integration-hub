<?php

declare(strict_types=1);

/**
 * Карта HTTP API.
 *
 *  /api/health            — публічна перевірка живості
 *  /api/webhooks/*        — вхідні вебхуки (авторизація підписом HMAC)
 *  /api/v1/*              — REST API для UI, Postman та інтеграцій (заголовок X-Api-Key)
 *  /mock/*                — імітація зовнішніх систем: перевізник, постачальник, магазин
 */

use App\Core\Router;
use App\Http\Controller;
use App\Http\Middleware\ApiKeyMiddleware;
use App\Mock;

return static function (Router $r): void {
    $r->get('/api/health', [Controller\HealthController::class, 'health']);
    $r->post('/api/webhooks/shop/orders', [Controller\ShopWebhookController::class, 'orderCreated']);

    $r->group('/api/v1', [ApiKeyMiddleware::class], static function (Router $r): void {
        $r->get('/dashboard', [Controller\DashboardController::class, 'summary']);

        // Замовлення
        $r->get('/orders', [Controller\OrderController::class, 'index']);
        $r->post('/orders', [Controller\OrderController::class, 'create']);
        $r->get('/orders/{id}', [Controller\OrderController::class, 'show']);
        $r->put('/orders/{id}', [Controller\OrderController::class, 'update']);
        $r->post('/orders/{id}/status', [Controller\OrderController::class, 'changeStatus']);
        $r->post('/orders/{id}/recalculate', [Controller\OrderController::class, 'recalculate']);
        $r->post('/orders/{id}/documents/{template}', [Controller\OrderController::class, 'generateDocument']);
        $r->get('/documents/{id}', [Controller\OrderController::class, 'document']);

        // Каталог, склад, довідники
        $r->get('/products', [Controller\CatalogController::class, 'products']);
        $r->put('/products/{id}', [Controller\CatalogController::class, 'updateProduct']);
        $r->get('/dictionaries', [Controller\CatalogController::class, 'dictionaries']);

        // Автоматизації
        $r->get('/automations', [Controller\AutomationController::class, 'index']);
        $r->put('/automations/{id}', [Controller\AutomationController::class, 'update']);
        $r->get('/automations/runs', [Controller\AutomationController::class, 'runs']);

        // Інтеграції
        $r->get('/integrations/logs', [Controller\IntegrationController::class, 'logs']);
        $r->get('/integrations/logs/{id}', [Controller\IntegrationController::class, 'log']);
        $r->get('/integrations/outbox', [Controller\IntegrationController::class, 'outbox']);
        $r->post('/integrations/outbox/process', [Controller\IntegrationController::class, 'processOutbox']);
        $r->post('/integrations/outbox/{id}/retry', [Controller\IntegrationController::class, 'retryJob']);
        $r->post('/integrations/supplier/import', [Controller\IntegrationController::class, 'importSupplier']);
        $r->get('/integrations/supplier/last-import', [Controller\IntegrationController::class, 'lastImport']);
        $r->post('/integrations/carrier/sync-tracking', [Controller\IntegrationController::class, 'syncTracking']);
        $r->get('/integrations/settings', [Controller\IntegrationController::class, 'settings']);
        $r->put('/integrations/settings', [Controller\IntegrationController::class, 'updateSettings']);

        // Шаблони друкованих форм
        $r->get('/templates', [Controller\TemplateController::class, 'index']);
        $r->get('/templates/{code}', [Controller\TemplateController::class, 'show']);
        $r->put('/templates/{code}', [Controller\TemplateController::class, 'update']);
        $r->post('/templates/preview', [Controller\TemplateController::class, 'preview']);

        // Діагностика та демо-сценарії
        $r->get('/diagnostics', [Controller\DiagnosticsController::class, 'index']);
        $r->post('/simulate/shop-order', [Controller\SimulationController::class, 'shopOrder']);
        $r->post('/demo/reset', [Controller\SimulationController::class, 'reset']);
    });

    // ---- Мок-сервіси зовнішніх систем ----
    $r->post('/mock/carrier/oauth/token', [Mock\CarrierMockController::class, 'token']);
    $r->post('/mock/carrier/shipments', [Mock\CarrierMockController::class, 'createShipment']);
    $r->get('/mock/carrier/shipments/{ttn}', [Mock\CarrierMockController::class, 'tracking']);
    $r->get('/mock/supplier/price-list.xml', [Mock\SupplierMockController::class, 'priceList']);
    $r->post('/mock/shop/callback', [Mock\ShopMockController::class, 'callback']);
};
