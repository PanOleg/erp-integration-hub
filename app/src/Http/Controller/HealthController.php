<?php

declare(strict_types=1);

namespace App\Http\Controller;

use App\Core\Database;
use App\Core\Request;
use App\Core\Response;

final class HealthController
{
    public function __construct(private readonly Database $db)
    {
    }

    public function health(Request $request): Response
    {
        try {
            $this->db->fetchValue('SELECT 1');
            $db = 'ok';
        } catch (\Throwable) {
            $db = 'down';
        }

        return Response::json(['status' => $db === 'ok' ? 'ok' : 'degraded', 'db' => $db, 'time' => date(DATE_ATOM)], $db === 'ok' ? 200 : 503);
    }
}
