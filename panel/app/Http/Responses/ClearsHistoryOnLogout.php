<?php

declare(strict_types=1);

namespace App\Http\Responses;

use Illuminate\Contracts\Support\Responsable;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Laravel\Fortify\Contracts\LogoutResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * Signing out tells the next page to clear Inertia's history: the key that
 * encrypted pages holding secrets is dropped, so going back after a sign-out
 * cannot show them again in this browser.
 */
final class ClearsHistoryOnLogout implements LogoutResponse
{
    public function __construct(private readonly Responsable $inner) {}

    /** @param  Request  $request */
    public function toResponse($request): Response
    {
        Inertia::clearHistory();

        return $this->inner->toResponse($request);
    }
}
