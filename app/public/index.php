<?php

declare(strict_types=1);

/**
 * Front controller: єдина точка входу для /api/* та /mock/*.
 * Nginx віддає статичний фронтенд сам, а сюди проксіює лише HTTP API.
 */

use App\Core\Request;
use App\Kernel;

require dirname(__DIR__) . '/vendor/autoload.php';

$kernel = Kernel::boot();
$kernel->handle(Request::fromGlobals())->send();
