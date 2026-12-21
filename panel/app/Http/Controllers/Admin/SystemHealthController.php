<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Domain\Health\SystemHealth;
use App\Http\Controllers\Controller;
use Inertia\Inertia;
use Inertia\Response;

final class SystemHealthController extends Controller
{
    public function __invoke(SystemHealth $health): Response
    {
        return Inertia::render('admin/SystemHealth', ['checks' => $health->checks()]);
    }
}
