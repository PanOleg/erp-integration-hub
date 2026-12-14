<?php

declare(strict_types=1);

namespace App\Http\Controller;

use App\Core\Request;
use App\Core\Response;
use App\Domain\Dashboard\DashboardService;

final class DashboardController
{
    public function __construct(private readonly DashboardService $dashboard)
    {
    }

    public function summary(Request $request): Response
    {
        return Response::data($this->dashboard->summary());
    }
}
