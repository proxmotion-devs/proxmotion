<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\HasPublicUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int|null $backup_id
 * @property int $backup_target_id
 * @property int|null $api_token_id
 * @property int|null $user_id
 * @property string $uuid
 * @property string $status
 * @property int $bytes_done
 * @property int $size_bytes
 * @property string|null $error
 * @property string|null $sha256
 * @property string|null $remote_id the ID of the copy in Google Drive
 * @property array<string,mixed>|null $checkpoint
 * @property Carbon|null $expires_at
 * @property Carbon|null $created_at
 * @property Carbon|null $completed_at
 * @property-read Backup|null $backup
 * @property-read BackupTarget $target
 * @property-read Server $server
 */
class BackupExport extends Model
{
    use HasPublicUuid;

    protected $hidden = ['checkpoint', 'remote_id'];

    protected function casts(): array
    {
        return ['checkpoint' => 'encrypted:array', 'expires_at' => 'datetime', 'completed_at' => 'datetime', 'size_bytes' => 'integer', 'bytes_done' => 'integer'];
    }

    /** @return BelongsTo<BackupTarget,$this> */
    public function target(): BelongsTo
    {
        return $this->belongsTo(BackupTarget::class, 'backup_target_id');
    }

    /** @return BelongsTo<Backup,$this> */
    public function backup(): BelongsTo
    {
        return $this->belongsTo(Backup::class);
    }

    /** @return BelongsTo<Server,$this> */
    public function server(): BelongsTo
    {
        return $this->belongsTo(Server::class);
    }

    /** @return array<string,mixed> */
    public function describe(): array
    {
        return ['id' => $this->uuid, 'target' => $this->target->label(), 'status' => $this->status, 'bytes_done' => $this->bytes_done,
            'size_bytes' => $this->size_bytes, 'error' => $this->error, 'created_at' => $this->created_at?->toIso8601String(),
            'completed_at' => $this->completed_at?->toIso8601String(), 'expires_at' => $this->expires_at?->toIso8601String()];
    }
}
