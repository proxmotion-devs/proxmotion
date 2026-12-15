<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\ApiToken;
use App\Models\IdempotencyKey;
use Closure;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Write requests with an Idempotency-Key header (docs/adr/0008): the first
 * answer per token and key is stored and replayed for the same request, so a
 * billing system that retries never starts an operation twice.
 */
class HandleIdempotency
{
    public const REQUEST_RECORD = 'idempotency_record';

    public const HEADER = 'Idempotency-Key';

    private const int PENDING_TTL_MINUTES = 5;

    public function handle(Request $request, Closure $next): Response
    {
        $key = $request->header(self::HEADER);
        $token = $request->attributes->get('api_token');

        if (! is_string($key) || ! $token instanceof ApiToken) {
            return $next($request);
        }

        if (preg_match('/^[\x21-\x7E]{1,255}$/', $key) !== 1) {
            return response()->json(['message' => 'The Idempotency-Key header must be 1 to 255 visible ASCII characters.'], 422);
        }

        // The query string too: the same key with other query parameters is another request.
        $hash = hash('sha256', $request->method()."\n".$request->path()."\n".($request->getQueryString() ?? '')."\n".$request->getContent());
        $record = $this->claim($token, $key, $hash);

        if ($record === null) {
            return $this->replay($token, $key, $hash);
        }

        $request->attributes->set(self::REQUEST_RECORD, $record);

        try {
            $response = $next($request);
        } catch (Throwable $e) {
            IdempotencyKey::query()->whereKey($record->id)->whereNull('status_code')->delete();

            throw $e;
        }

        // Server errors are not stored: the client may try again with the same key.
        if ($response->getStatusCode() >= 500 || ! $response instanceof JsonResponse) {
            IdempotencyKey::query()->whereKey($record->id)->whereNull('status_code')->delete();

            return $response;
        }

        if ($record->status_code !== null) {
            return $response;
        }

        $record->forceFill(['status_code' => $response->getStatusCode(), 'response' => $response->getContent()])->save();

        return $response;
    }

    private function claim(ApiToken $token, string $key, string $hash): ?IdempotencyKey
    {
        try {
            $record = new IdempotencyKey;
            $record->forceFill(['api_token_id' => $token->id, 'key' => $key, 'request_hash' => $hash])->save();

            return $record;
        } catch (UniqueConstraintViolationException) {
            // Reclaim a pending row left behind by a crashed worker after PENDING_TTL_MINUTES.
            $deleted = IdempotencyKey::query()
                ->where('api_token_id', $token->id)
                ->where('key', $key)
                ->whereNull('status_code')
                ->where('created_at', '<', now()->subMinutes(self::PENDING_TTL_MINUTES))
                ->delete();

            if ($deleted === 0) {
                return null;
            }

            try {
                $record = new IdempotencyKey;
                $record->forceFill(['api_token_id' => $token->id, 'key' => $key, 'request_hash' => $hash])->save();

                return $record;
            } catch (UniqueConstraintViolationException) {
                return null;
            }
        }
    }

    private function replay(ApiToken $token, string $key, string $hash): Response
    {
        $record = IdempotencyKey::query()->where('api_token_id', $token->id)->where('key', $key)->first();

        if ($record === null) {
            // Deleted in between (a server error of the first request): ask the client to retry.
            return response()->json(['message' => 'The first request with this Idempotency-Key failed. Try again.'], 409);
        }

        if (! hash_equals($record->request_hash, $hash)) {
            return response()->json(['message' => 'This Idempotency-Key was already used for a different request.'], 422);
        }

        if ($record->status_code === null) {
            return response()->json(['message' => 'A request with this Idempotency-Key is still being processed.'], 409);
        }

        return response((string) $record->response, $record->status_code, [
            'Content-Type' => 'application/json',
            'Idempotent-Replayed' => 'true',
        ]);
    }
}
