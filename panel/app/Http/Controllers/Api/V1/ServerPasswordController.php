<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Domain\Servers\ServerPasswords;
use App\Enums\ServerStatus;
use App\Http\Middleware\HandleIdempotency;
use App\Models\AuditLog;
use App\Models\IdempotencyKey;
use App\Models\Server;
use App\Provisioning\Exceptions\ProvisioningException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Root passwords (docs/adr/0007, 0008): a reset is queued like any other
 * operation; the new password (or the initial one) is handed out once.
 */
class ServerPasswordController extends ApiController
{
    /**
     * A random password (fetch it once with GET), or the one chosen in the
     * billing system ("root_password"), which then is not handed out again.
     */
    public function reset(Request $request, Server $server, ServerPasswords $passwords): JsonResponse
    {
        $chosen = $request->validate(['root_password' => ['nullable', 'string', 'min:12', 'max:128', 'regex:/^[^\p{C}]+$/u']])['root_password'] ?? null;

        if ($server->status !== ServerStatus::Active) {
            return $this->notPossible($server);
        }

        try {
            $record = $request->attributes->get(HandleIdempotency::REQUEST_RECORD);
            if (! $record instanceof IdempotencyKey) {
                return $this->accepted($passwords->requestReset($server, $this->token($request), $request->ip(), $chosen));
            }

            return DB::transaction(function () use ($request, $server, $passwords, $chosen, $record): JsonResponse {
                // A retry may have reclaimed a pending request before it entered this transaction.
                if (IdempotencyKey::query()->whereKey($record->id)->lockForUpdate()->first() === null) {
                    return response()->json(['message' => 'The first request with this Idempotency-Key failed. Try again.'], 409);
                }

                $response = $this->accepted($passwords->requestReset($server, $this->token($request), $request->ip(), $chosen));
                $record->forceFill(['status_code' => $response->getStatusCode(), 'response' => $response->getContent()])->save();

                return $response;
            });
        } catch (ProvisioningException $e) {
            return $this->conflict($e->translatedMessage());
        }
    }

    /**
     * The current root password, if the billing system has not fetched it yet.
     * Only one of several concurrent requests gets it.
     */
    public function show(Request $request, Server $server): JsonResponse
    {
        $password = DB::transaction(function () use ($request, $server): ?string {
            $current = Server::query()->whereKey($server->id)->lockForUpdate()->firstOrFail();
            if (! $current->root_password_unrevealed || $current->root_password === null) {
                return null;
            }

            $password = $current->root_password;
            $current->forceFill(['root_password_unrevealed' => false])->save();
            AuditLog::record('server.password_fetched', $this->token($request), $current, ['hostname' => $current->hostname], $request->ip());

            return $password;
        });

        if ($password === null) {
            return response()->json(['message' => 'The root password has already been fetched. Reset it to get a new one.'], 410);
        }

        // Never kept by a cache between the panel and the billing system.
        return response()->json(['data' => ['root_password' => $password]])
            ->header('Cache-Control', 'no-store, private');
    }
}
