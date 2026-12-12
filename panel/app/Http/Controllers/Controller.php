<?php

namespace App\Http\Controllers;

use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

abstract class Controller
{
    /**
     * Show a toast after the next page load. Pass an English translation key.
     *
     * @param  'success'|'info'|'warning'|'error'  $type
     * @param  array<string, string>  $replace
     */
    protected function toast(string $type, string $message, array $replace = []): void
    {
        Inertia::flash('toast', ['type' => $type, 'message' => __($message, $replace)]);
    }

    /**
     * A page showing a secret once (a new token, a signing secret, revealed
     * app outputs) is kept by no browser cache or proxy.
     */
    protected function secretPage(Response $page, bool $secret): Response|SymfonyResponse
    {
        if (! $secret) {
            return $page;
        }

        $response = $page->toResponse(request());
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }
}
