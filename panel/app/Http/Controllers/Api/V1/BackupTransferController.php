<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Domain\Backups\BackupTransfers;
use App\Domain\Backups\TransferUnavailable;
use App\Models\BackupTarget;
use App\Models\Server;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class BackupTransferController extends ApiController
{
    public function index(Server $server, string $backup): JsonResponse
    {
        $source = $server->backups()->where('uuid', $backup)->firstOrFail();
        $exports = $source->exports()->whereIn('backup_target_id', BackupTarget::available($server)->select('id'))->with('target')->latest('id')->get();

        return response()->json(['data' => $exports->map->describe()]);
    }

    public function store(Request $request, Server $server, string $backup): JsonResponse
    {
        $source = $server->backups()->where('uuid', $backup)->firstOrFail();
        $request->validate(['target' => ['required', 'uuid']]);
        try {
            $export = BackupTransfers::copy($source, $request->string('target')->value(), $this->token($request));

            return response()->json(['data' => $export->describe()], 202);
        } catch (TransferUnavailable $e) {
            return $this->refused($e);
        }
    }

    public function download(Request $request, Server $server, string $backup): JsonResponse
    {
        $source = $server->backups()->where('uuid', $backup)->firstOrFail();
        $data = $request->validate(['export' => ['sometimes', 'required', 'uuid']]);
        try {
            return response()->json(['data' => BackupTransfers::issue($source, $data['export'] ?? null, $this->token($request))], 201, ['Cache-Control' => 'no-store']);
        } catch (TransferUnavailable $e) {
            return $this->refused($e);
        }
    }

    private function refused(TransferUnavailable $e): JsonResponse
    {
        return response()->json(['message' => $e->error, 'error' => $e->error], $e->status);
    }
}
