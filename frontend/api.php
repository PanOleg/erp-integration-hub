<?php

/**
 * Точка входу API для віртуального хостингу (Apache), де немає Nginx із Docker-конфігу.
 * .htaccess спрямовує сюди /api/* та /mock/*; далі працює той самий front controller.
 * У Docker-оточенні цей файл не використовується (Nginx повертає на нього 404).
 */

declare(strict_types=1);

require __DIR__ . '/../app/public/index.php';
