<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Domain\Errors\ErrorCode;
use App\Domain\Errors\ErrorEvent;
use App\Domain\Errors\ErrorRecorder;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * What failed in an administrator's browser (resources/js/lib/errorReporter.ts,
 * docs/adr/0073 §4): a short message and where in the panel's own scripts.
 * Nothing about the page, its address or its contents.
 */
class BrowserErrorController extends Controller
{
    public function __invoke(Request $request, ErrorRecorder $errors): Response
    {
        $report = $request->validate([
            'message' => ['required', 'string', 'max:1000'],
            'release' => ['nullable', 'string', 'max:40', 'regex:/^[\w.+-]+$/'],
            // The file name of one of the panel's own scripts.
            'asset' => ['nullable', 'string', 'max:120', 'regex:/^[\w.-]+$/'],
            'line' => ['nullable', 'integer', 'min:0', 'max:10000000'],
            'column' => ['nullable', 'integer', 'min:0', 'max:10000000'],
        ]);

        $errors->capture(fn (): ErrorEvent => ErrorEvent::make(
            ErrorCode::BrowserRuntimeFailed, 'browser', null, null, (string) $report['message'],
            ['asset' => $report['asset'] ?? null, 'line' => isset($report['line']) ? $report['line'].':'.($report['column'] ?? 0) : null],
        ));

        return response()->noContent();
    }
}
