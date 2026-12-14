<?php

declare(strict_types=1);

namespace App;

use App\Core\Config;
use App\Core\Container;
use App\Core\Database;
use App\Core\DomainError;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\RequestContext;
use App\Core\Response;
use App\Core\Router;
use App\Domain\Automation\AutomationEngine;
use App\Domain\Event\EventBus;

/**
 * Збирає застосунок: контейнер, підписка автоматизацій на події, маршрути.
 * Також перетворює винятки на уніфіковані JSON-помилки.
 */
final class Kernel
{
    public function __construct(private readonly Container $container)
    {
    }

    /** Спільний bootstrap для HTTP, воркера, консолі й тестів. */
    public static function boot(): self
    {
        // На віртуальному хостингу php.ini для вебу й CLI (cron) різний: вирівнюємо
        // часовий пояс (інакше cron пише дати в UTC) і точність чисел у JSON.
        date_default_timezone_set((string) Config::get('APP_TIMEZONE', 'Europe/Kyiv'));
        ini_set('serialize_precision', '-1');

        $container = new Container();
        $container->set(Database::class, static fn () => Database::fromEnv());
        $container->set(Router::class, static function (Container $c): Router {
            $router = new Router($c);
            (require dirname(__DIR__) . '/config/routes.php')($router);

            return $router;
        });

        // Автоматизації реагують на всі доменні події.
        $container->get(EventBus::class)->subscribe($container->get(AutomationEngine::class));

        return new self($container);
    }

    public function container(): Container
    {
        return $this->container;
    }

    public function handle(Request $request): Response
    {
        $correlationId = RequestContext::start($request->header('x-correlation-id'));

        try {
            $response = $this->container->get(Router::class)->dispatch($request);
        } catch (HttpException $e) {
            $response = Response::error($e->status, $e->errorCode, $e->getMessage(), $e->details);
        } catch (DomainError $e) {
            $response = Response::error(422, 'business_rule_violation', $e->getMessage());
        } catch (\Throwable $e) {
            error_log(sprintf('[%s] %s: %s in %s:%d', $correlationId, $e::class, $e->getMessage(), $e->getFile(), $e->getLine()));
            $response = Response::error(500, 'internal_error', 'Внутрішня помилка сервера. Correlation ID: ' . $correlationId);
        }

        return $response->withHeader('X-Correlation-Id', $correlationId);
    }
}
