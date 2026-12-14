<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Core\Config;
use App\Core\HttpException;
use App\Core\Middleware;
use App\Core\Request;
use App\Core\Response;

/**
 * Авторизація REST API ключем у заголовку X-Api-Key.
 * Для посилань «Друк» (нове вікно браузера) допускається ?api_key=.
 */
final class ApiKeyMiddleware implements Middleware
{
    public function handle(Request $request, callable $next): Response
    {
        $provided = $request->header('x-api-key') ?? $request->query('api_key');
        $expected = (string) Config::get('API_KEY', 'demo-api-key');

        if (!is_string($provided) || !hash_equals($expected, $provided)) {
            throw new HttpException(401, 'Невірний або відсутній API-ключ (заголовок X-Api-Key)', 'unauthorized');
        }

        return $next($request);
    }
}
