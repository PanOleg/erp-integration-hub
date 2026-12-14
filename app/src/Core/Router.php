<?php

declare(strict_types=1);

namespace App\Core;

/**
 * Простий роутер: шаблони виду /api/v1/orders/{id}, групи з префіксом і middleware.
 * Обробник — пара [Клас, 'метод'], клас створюється через контейнер.
 */
final class Router
{
    /** @var list<array{method:string, regex:string, handler:array{0:class-string,1:string}, middleware:list<class-string<Middleware>>}> */
    private array $routes = [];

    private string $prefix = '';

    /** @var list<class-string<Middleware>> */
    private array $groupMiddleware = [];

    public function __construct(private readonly Container $container)
    {
    }

    public function get(string $path, array $handler): void
    {
        $this->add('GET', $path, $handler);
    }

    public function post(string $path, array $handler): void
    {
        $this->add('POST', $path, $handler);
    }

    public function put(string $path, array $handler): void
    {
        $this->add('PUT', $path, $handler);
    }

    /** @param list<class-string<Middleware>> $middleware */
    public function group(string $prefix, array $middleware, callable $define): void
    {
        [$prevPrefix, $prevMiddleware] = [$this->prefix, $this->groupMiddleware];
        $this->prefix .= $prefix;
        $this->groupMiddleware = [...$this->groupMiddleware, ...$middleware];

        $define($this);

        [$this->prefix, $this->groupMiddleware] = [$prevPrefix, $prevMiddleware];
    }

    public function add(string $method, string $path, array $handler): void
    {
        $pattern = preg_replace('#\{(\w+)\}#', '(?P<$1>[^/]+)', $this->prefix . $path);
        $this->routes[] = [
            'method' => $method,
            'regex' => '#^' . $pattern . '$#u',
            'handler' => $handler,
            'middleware' => $this->groupMiddleware,
        ];
    }

    public function dispatch(Request $request): Response
    {
        $pathMatched = false;

        foreach ($this->routes as $route) {
            if (preg_match($route['regex'], $request->path, $matches) !== 1) {
                continue;
            }
            $pathMatched = true;
            if ($route['method'] !== $request->method) {
                continue;
            }

            $params = array_filter($matches, 'is_string', ARRAY_FILTER_USE_KEY);
            $request = $request->withParams(array_map('rawurldecode', $params));

            return $this->runPipeline($route, $request);
        }

        throw $pathMatched
            ? new HttpException(405, 'Метод не підтримується', 'method_not_allowed')
            : new HttpException(404, 'Маршрут не знайдено', 'route_not_found');
    }

    private function runPipeline(array $route, Request $request): Response
    {
        [$class, $method] = $route['handler'];
        $core = fn (Request $r): Response => $this->container->get($class)->{$method}($r);

        // Middleware загортають обробник «цибулею»: перший у списку виконується першим.
        $pipeline = array_reduce(
            array_reverse($route['middleware']),
            fn (callable $next, string $mw) => fn (Request $r): Response => $this->container->get($mw)->handle($r, $next),
            $core,
        );

        return $pipeline($request);
    }
}
