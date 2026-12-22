<?php

declare(strict_types=1);

namespace App\Domain\Backups;

use App\Domain\Errors\OperationErrors;
use App\Enums\BackupTargetType;
use App\Models\ApiToken;
use App\Models\AuditLog;
use App\Models\BackupExport;
use App\Models\User;
use RuntimeException;
use Throwable;

final readonly class BackupExports
{
    private const int CHUNK = 1048576;

    public function __construct(private ExportDrivers $drivers, private OperationErrors $errors) {}

    /**
     * Copies or verifies part after part until the copy is complete or the job
     * has worked long enough. The checkpoint is saved after each part.
     */
    public function run(BackupExport $export, float $seconds): void
    {
        $until = microtime(true) + $seconds;
        $backup = $export->backup ?? throw new RuntimeException;
        if (! $export->target->is_active || $export->size_bytes !== $backup->size_bytes) {
            throw new RuntimeException;
        }
        $driver = $this->drivers->for($export);
        $source = $copy = null;
        do {
            if (isset($export->checkpoint['complete'])) {
                $this->complete($export, $driver);

                continue;
            }
            $archive = isset($export->checkpoint['verify']) ? $copy ??= $driver->open() : $source ??= BackupReader::open($backup);
            $this->step($export, $driver, $archive);
        } while ($export->status !== 'completed' && microtime(true) < $until);
    }

    /** One seekable multipart body or one verification range. */
    private function step(BackupExport $export, ExportDriver $driver, Archive $archive): void
    {
        $state = $export->checkpoint ?? [];
        $verify = isset($state['verify']);
        $offset = $verify ? $state['verify'] : $export->bytes_done;
        // S3 permits at most 10,000 parts. Only a large S3 part needs spill space.
        $partSize = ! $verify && $export->target->type === BackupTargetType::S3
            ? max(8, (int) ceil($export->size_bytes / 10000 / self::CHUNK)) * self::CHUNK
            : 8 * self::CHUNK;
        $end = min($offset + $partSize, $export->size_bytes);
        $hash = ResumableHash::load($state['hash'] ?? null);
        // The SDK needs a rewindable request body to sign an S3 part.
        $stream = $verify ? null : fopen('php://temp/maxmemory:8388609', 'w+b');
        try {
            for ($pos = $offset; $pos < $end; $pos += self::CHUNK) {
                $data = $archive->read($pos, min(self::CHUNK, $end - $pos));
                hash_update($hash, $data);
                if (! $verify && (! $stream || fwrite($stream, $data) !== strlen($data))) {
                    throw new RuntimeException;
                }
            }
            if (! $verify && $stream) {
                rewind($stream);
                $driver->write(intdiv($offset, $partSize) + 1, $offset, $stream);
                $state = $export->checkpoint ?? [];
                $export->bytes_done = $end;
            }
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }
        if ($end < $export->size_bytes) {
            $state['hash'] = ResumableHash::save($hash);
            if ($verify) {
                $state['verify'] = $end;
            }
        } elseif (! $verify) {
            // Saved first: when the answer to complete() is lost, the last part must not
            // be sent again to an upload that has already ended.
            unset($state['hash']);
            $export->forceFill(['status' => 'running', 'sha256' => hash_final($hash), 'checkpoint' => [...$state, 'complete' => true]])->save();
            $this->complete($export, $driver);

            return;
        } else {
            if (! hash_equals((string) $export->sha256, hash_final($hash))) {
                throw new RuntimeException;
            }
            $days = $export->target->retention_days;
            $export->forceFill(['status' => 'completed', 'completed_at' => now(), 'expires_at' => $days ? now()->addDays($days) : null, 'checkpoint' => null])->save();
            $this->record($export, true);

            return;
        }
        $export->forceFill(['status' => 'running', 'checkpoint' => $state])->save();
    }

    /** Ends the upload, then the copy is read back and verified. */
    private function complete(BackupExport $export, ExportDriver $driver): void
    {
        $driver->complete();
        $export->forceFill(['checkpoint' => ['verify' => 0]])->save();
    }

    public function fail(BackupExport $export): void
    {
        $export->forceFill(['status' => 'failed', 'error' => 'backup_export_failed', 'checkpoint' => $export->checkpoint ?? []])->save();
        $this->record($export, false);
        $this->clean($export);
    }

    private function record(BackupExport $export, bool $ok): void
    {
        $actor = $export->user_id ? User::query()->find($export->user_id) : ApiToken::query()->find($export->api_token_id);
        $this->errors->backupExport($export, $ok);
        AuditLog::record($ok ? 'backup.export_finished' : 'backup.export_failed', $actor, $export->server, [
            'backup' => $export->backup?->uuid, 'target' => $export->target->uuid, 'export' => $export->uuid,
        ], result: $ok ? 'succeeded' : 'failed');
    }

    public function clean(BackupExport $export): void
    {
        try {
            $this->drivers->for($export)->remove();
            $export->forceFill(['status' => $export->status === 'completed' ? 'deleted' : 'failed', 'checkpoint' => null])->save();
        } catch (Throwable) {
            // Keep the multipart id for the next sweep. Never report a provider's response.
        }
    }
}
