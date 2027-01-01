<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Domain\Extensions\ExtensionPackages;
use App\Domain\Extensions\ExtensionProcess;
use App\Domain\Extensions\ModuleFiles;
use App\Domain\Extensions\Modules;
use App\Domain\Extensions\ModuleServices;
use App\Domain\Extensions\ModuleStore;
use App\Enums\Permission;
use App\Models\AuditLog;
use App\Models\Extension;
use App\Models\User;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Vite;
use Inertia\Inertia;
use Inertia\Response as Page;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

final readonly class ModuleController
{
    public function __construct(private Modules $modules) {}

    public function show(Request $request, #[CurrentUser] User $user, Extension $extension, string $path = ''): Page
    {
        return Inertia::render('admin/modules/Show', $this->modules->page($extension, '/'.$path, $user, $request->query('resource')));
    }

    public function frame(#[CurrentUser] User $user, Extension $extension, string $page): Response
    {
        abort_unless($extension->admits($user), 403);
        $manifest = $this->modules->open($extension)->manifest;
        $selected = array_find($manifest->module->pages ?? [], fn (array $item): bool => $item['key'] === $page) ?? abort(404);
        $token = ModuleFiles::token($extension, $user);
        $source = route('module-files', [$token, 'ui']).'/';
        $nonce = Vite::cspNonce();
        $policy = implode('; ', [
            'sandbox allow-scripts allow-forms', "default-src 'none'",
            "script-src 'nonce-{$nonce}' {$source}", "style-src {$source}", "img-src {$source} data:", "font-src {$source}",
            "connect-src 'none'", "worker-src 'none'", "form-action 'none'", "base-uri 'none'", "frame-ancestors 'self'",
        ]);

        return response()->view('module-frame', [
            'nonce' => $nonce, 'title' => $selected['title'][app()->getLocale()] ?? $selected['title']['en'],
            'entry' => route('module-files', [$token, $selected['entry']]),
            'style' => $selected['style'] === null ? null : route('module-files', [$token, $selected['style']]),
        ], 200, ['Content-Security-Policy' => $policy, 'Cache-Control' => 'no-store', 'Referrer-Policy' => 'no-referrer']);
    }

    public function call(Request $request, #[CurrentUser] User $user, Extension $extension, string $path, ExtensionPackages $packages, ExtensionProcess $process): JsonResponse
    {
        abort_unless($extension->admits($user), 403);
        $manifest = $this->modules->open($extension)->manifest;
        $module = $manifest->module ?? abort(404);
        $route = $module->match($request->method(), '/'.$path) ?? abort(404);
        $result = 'failed';
        $status = 502;
        try {
            abort_if($route['manage'] && ! $user->hasPermission(Permission::ModulesAct), 403);
            foreach ($module->requiredPermissions($route['name']) as $permission) {
                abort_unless($user->hasPermission(Permission::from($permission)), 403);
            }
            // Laravel exempts GET from CSRF. A cross-site navigation must never run a management action.
            if ($route['manage'] && $request->isMethod('GET')) {
                $site = $request->headers->get('Sec-Fetch-Site');
                abort_unless($site === 'same-origin' || ($site === null && $request->expectsJson()), 403);
            }
            $body = self::body($request);
            abort_unless($module->accepts($route['name'], $body), 422);
            $services = new ModuleServices($user, $module, new ModuleStore($extension, $user->id), $route['manage']);
            $directory = $packages->path($extension->key, $manifest->version);
            $answer = $process->call($directory, $manifest, $services, $route, $request->method(), $body);
            $response = response()->json($answer, 200, ['Cache-Control' => 'no-store'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if (strlen((string) $response->getContent()) <= ExtensionProcess::MAX_ANSWER) {
                $status = $answer['status'];
                $result = $status < 400 ? 'succeeded' : 'failed';

                return $response;
            }
        } catch (HttpExceptionInterface $e) {
            $status = $e->getStatusCode();
            $result = 'refused';
            throw $e;
        } catch (Throwable) {
            // Neither PHP diagnostics nor anything the child printed belongs in the response.
        } finally {
            if ($route['manage']) {
                AuditLog::record('module.route_called', $user, $extension, [
                    'module' => $extension->key, 'route' => $route['name'], 'result' => $status,
                ], $request->ip(), $result);
            }
        }

        return response()->json(['message' => __('The module failed or took too long to answer.')], 502, ['Cache-Control' => 'no-store']);
    }

    private static function body(Request $request): mixed
    {
        $raw = $request->getContent();
        abort_if(strlen($raw) > 262144 || $request->allFiles() !== [] || (! $request->isJson() && $request->request->count() > 0), 422);
        if ($raw === '') {
            return null;
        }
        abort_unless($request->isJson(), 422);
        $body = json_decode($raw, true, 60);
        abort_if(json_last_error() !== JSON_ERROR_NONE || (is_array($body) && array_key_exists('_token', $body)), 422);

        return $body;
    }
}
