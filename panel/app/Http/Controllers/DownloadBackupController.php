<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Domain\Backups\BackupDownloads;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class DownloadBackupController extends Controller
{
    public function __invoke(Request $request, BackupDownloads $downloads): Response
    {
        $headers = ['Cache-Control' => 'no-store', 'Referrer-Policy' => 'no-referrer'];
        if (! $request->hasValidRelativeSignature()) {
            return response(__('This download link is no longer valid.'), 403, $headers);
        }
        if ($request->isMethod('HEAD') || $request->hasHeader('Range')) {
            return response('', 416, $headers);
        }

        return $downloads->redeem($request->string('nonce')->value());
    }
}
