<?php

use App\Http\Middleware\AuthenticateApiToken;
use App\Http\Middleware\AuthenticateConsoleProxy;
use App\Http\Middleware\ScopeToBillingSystem;
use App\Models\ApiToken;
use App\Models\Cluster;
use App\Models\User;
use App\Models\WebhookEndpoint;
use App\Support\Network\OutboundTarget;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Route;
use Symfony\Component\Finder\Finder;

/**
 * Find direct calls to forbidden PHP functions or language constructs under app/.
 *
 * @param  list<string>  $forbidden
 * @return list<string>
 */
function findForbiddenCallsInApp(array $forbidden): array
{
    $forbiddenMap = array_fill_keys(array_map('strtolower', $forbidden), true);
    $violations = [];

    $files = (new Finder)->files()->in(app_path())->name('*.php');

    foreach ($files as $file) {
        $tokens = token_get_all($file->getContents());
        $count = count($tokens);

        for ($i = 0; $i < $count; $i++) {
            $token = $tokens[$i];

            if (! is_array($token)) {
                if ($token === '`' && isset($forbiddenMap['shell_exec'])) {
                    $violations[] = "{$file->getRelativePathname()} uses backtick shell execution";
                }

                continue;
            }

            if ($token[0] === T_EVAL && isset($forbiddenMap['eval'])) {
                $violations[] = "{$file->getRelativePathname()}:{$token[2]} calls eval()";

                continue;
            }

            if ($token[0] !== T_STRING) {
                continue;
            }

            $name = strtolower($token[1]);
            if (! isset($forbiddenMap[$name])) {
                continue;
            }

            // Look ahead for opening parenthesis (skipping whitespace/comments).
            $next = $i + 1;
            while ($next < $count && is_array($tokens[$next]) && in_array($tokens[$next][0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                $next++;
            }

            if ($next >= $count || $tokens[$next] !== '(') {
                continue;
            }

            // Ignore method calls (->exec / ?->exec / ::exec), declarations (function exec), and instantiations (new ...).
            $prev = $i - 1;
            while ($prev >= 0 && is_array($tokens[$prev]) && in_array($tokens[$prev][0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                $prev--;
            }

            if ($prev >= 0 && is_array($tokens[$prev]) && in_array($tokens[$prev][0], [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION, T_NEW], true)) {
                continue;
            }

            $violations[] = "{$file->getRelativePathname()}:{$token[2]} calls {$token[1]}()";
        }
    }

    return $violations;
}

test('app code never leaves debug calls behind', function (): void {
    expect(findForbiddenCallsInApp(['dd', 'dump', 'ray', 'var_dump', 'print_r']))->toBe([]);
});

test('app code never uses dangerous execution or unserialize functions', function (): void {
    $found = findForbiddenCallsInApp(['eval', 'exec', 'shell_exec', 'passthru', 'system', 'proc_open', 'popen', 'unserialize']);

    // Named one by one, so that any other call fails here. ResumableHash loads a HashContext, and nothing else,
    // from an encrypted checkpoint. ExtensionProcess starts PHP itself for the restricted process of an extension
    // and to list its functions: the command as an array, without a shell or environment (docs/adr/0109).
    $found = array_map(fn (string $call): string => (string) preg_replace('/:\d+ /', ' ', $call), $found);
    sort($found);
    expect($found)->toBe([
        'Domain/Backups/ResumableHash.php calls unserialize()',
        'Domain/Extensions/ExtensionProcess.php calls proc_open()',
        'Domain/Extensions/ExtensionProcess.php calls proc_open()',
    ]);
});

test('every billing API v1 route enforces token auth, billing scope, and an explicit API scope', function (): void {
    $apiRoutes = collect(Route::getRoutes()->getRoutes())
        ->filter(fn (RoutingRoute $route): bool => str_starts_with($route->uri(), 'api/v1/'));

    expect($apiRoutes)->not->toBeEmpty();

    foreach ($apiRoutes as $route) {
        $middleware = $route->gatherMiddleware();

        expect($middleware)
            ->toContain(AuthenticateApiToken::class)
            ->toContain(ScopeToBillingSystem::class);

        $hasScope = collect($middleware)->contains(
            fn (mixed $item): bool => is_string($item) && str_starts_with($item, 'api.scope:'),
        );

        expect($hasScope)->toBeTrue("Missing api.scope:* middleware on {$route->uri()}");
    }
});

test('every internal route enforces console proxy authentication', function (): void {
    $internalRoutes = collect(Route::getRoutes()->getRoutes())
        ->filter(fn (RoutingRoute $route): bool => str_starts_with($route->uri(), 'internal/'));

    expect($internalRoutes)->not->toBeEmpty();

    foreach ($internalRoutes as $route) {
        expect($route->gatherMiddleware())
            ->toContain(AuthenticateConsoleProxy::class);
    }
});

test('every admin route enforces authentication, email verification, and 2FA', function (): void {
    $adminRoutes = collect(Route::getRoutes()->getRoutes())
        ->filter(fn (RoutingRoute $route): bool => $route->uri() === 'admin' || str_starts_with($route->uri(), 'admin/'));

    expect($adminRoutes)->not->toBeEmpty();

    foreach ($adminRoutes as $route) {
        $middleware = $route->gatherMiddleware();

        expect($middleware)
            ->toContain('auth')
            ->toContain('verified')
            ->toContain('2fa');
    }
});

test('sensitive model attributes remain hidden from serialization', function (): void {
    expect((new Cluster)->getHidden())
        ->toContain('token_secret')
        ->toContain('incoming_token_secret');

    expect((new ApiToken)->getHidden())
        ->toContain('token_hash');

    expect((new WebhookEndpoint)->getHidden())
        ->toContain('secret');

    expect((new User)->getHidden())
        ->toContain('password')
        ->toContain('two_factor_secret')
        ->toContain('two_factor_recovery_codes')
        ->toContain('remember_token');
});

test('session configuration enforces hardened defaults', function (): void {
    expect((string) file_get_contents(config_path('session.php')))
        ->toContain("env('SESSION_ENCRYPT', true)");
    expect(config('session.http_only'))->toBeTrue();
    expect(config('session.same_site'))->toBe('lax');
    expect(config('session.serialization'))->toBe('json');
});

test('outbound SSRF guard blocks loopback, metadata, reserved, and tunnel ranges', function (): void {
    $target = app(OutboundTarget::class);

    foreach ([
        'http://127.0.0.1/hook',
        'http://169.254.169.254/latest/meta-data/',
        'http://240.0.0.1/hook',
        'http://[::1]/hook',
        'http://[2001::1]/hook',
        'http://[2002:7f00:1::1]/hook',
    ] as $url) {
        expect($target->connectTo($url))->toBeNull();
    }
});

test('baseline security headers and the enforced nonce CSP are sent on responses', function (): void {
    $response = $this->get('/admin');

    $response->assertRedirect('/login')
        ->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertHeader('X-Frame-Options', 'SAMEORIGIN');

    expect((string) $response->headers->get('Content-Security-Policy'))
        ->toContain("frame-ancestors 'self'")
        ->toContain("object-src 'none'")
        ->toMatch("/'nonce-[A-Za-z0-9+\\/=]+'/")
        ->toContain("'strict-dynamic'");

    expect($response->headers->has('Content-Security-Policy-Report-Only'))->toBeFalse();
});
