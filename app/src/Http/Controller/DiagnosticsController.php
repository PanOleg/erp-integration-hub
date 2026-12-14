<?php

declare(strict_types=1);

namespace App\Http\Controller;

use App\Core\Request;
use App\Core\Response;
use App\Domain\Diagnostics\DiagnosticsService;

final class DiagnosticsController
{
    public function __construct(private readonly DiagnosticsService $diagnostics)
    {
    }

    public function index(Request $request): Response
    {
        return Response::data($this->diagnostics->run());
    }
}
