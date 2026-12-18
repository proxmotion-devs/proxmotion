<?php

declare(strict_types=1);

namespace App\Http\Responses;

use Illuminate\Contracts\Support\Responsable;
use Illuminate\Http\Request;
use Laravel\Fortify\Contracts\LoginResponse;
use Laravel\Fortify\Contracts\TwoFactorLoginResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * A sign-in with the password (and the TOTP code, when the account has one) has just
 * proved the password: count it as confirmed, as Laravel's password confirmation does.
 * Without this an administrator sent to set up two-factor authentication right after
 * signing in was asked for the same password again. Passkey sign-ins do not pass here
 * and still confirm before secure areas.
 */
final class ConfirmsPasswordOnLogin implements LoginResponse, TwoFactorLoginResponse
{
    public function __construct(private readonly Responsable $inner) {}

    /** @param  Request  $request */
    public function toResponse($request): Response
    {
        $request->session()->passwordConfirmed();

        return $this->inner->toResponse($request);
    }
}
