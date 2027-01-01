<?php

declare(strict_types=1);

namespace App\Models;

use App\Domain\PanelBackups\PanelBackupStore;
use App\Models\Concerns\HasPublicUuid;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One backup of the panel itself (docs/adr/0068 §5), not of a VM. Written
 * only by PanelBackups, never mass-assigned. Panel backups leave this table
 * out and a restore keeps it, so it is this installation's history.
 *
 * @property int $id
 * @property string $uuid
 * @property string $kind manual, scheduled, pre_update or pre_restore
 * @property string $status running, succeeded or failed
 * @property string|null $file the archive's file name in the local directory
 * @property int|null $size_bytes the encrypted archive's size
 * @property string|null $sha256 the encrypted archive's SHA-256
 * @property string $panel_version
 * @property array{tables?: array<string, int>, rows?: int, files?: int, migrations?: int, driver?: string, schema_version?: string}|null $summary
 * @property array<string, array{status: string, at: string, error?: array{key: string, replace: array<string, string|int>}}>|null $copies per remote target
 * @property array{key: string, replace: array<string, string|int>}|null $error
 * @property int|null $user_id who started it (null: the schedule or an upgrade)
 * @property string|null $user_name
 * @property Carbon|null $started_at
 * @property Carbon|null $finished_at
 * @property string|null $email_id
 * @property string|null $email_status queued, sent, too_large or failed
 * @property string|null $email_error
 * @property Carbon|null $email_sent_at
 * @property Carbon|null $email_notice_at
 * @property Carbon|null $verified_at
 * @property bool|null $verify_ok
 * @property array{key: string, replace: array<string, string|int>}|null $verify_error
 * @property Carbon|null $restore_tested_at
 * @property bool|null $restore_test_ok
 * @property array{key: string, replace: array<string, string|int>}|null $restore_test_error
 * @property Carbon|null $restored_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class PanelBackup extends Model
{
    use HasPublicUuid;

    public const array KINDS = ['manual', 'scheduled', 'pre_update', 'pre_restore'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'size_bytes' => 'integer',
            'summary' => 'array',
            'copies' => 'array',
            'error' => 'array',
            'user_id' => 'integer',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
            'email_sent_at' => 'datetime',
            'email_notice_at' => 'datetime',
            'verified_at' => 'datetime',
            'verify_ok' => 'boolean',
            'verify_error' => 'array',
            'restore_tested_at' => 'datetime',
            'restore_test_ok' => 'boolean',
            'restore_test_error' => 'array',
            'restored_at' => 'datetime',
        ];
    }

    /**
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeSucceeded(Builder $query): Builder
    {
        return $query->where('status', 'succeeded');
    }

    public const string FILE_PATTERN = '/\A[A-Za-z0-9._-]+\.pmxbackup\z/';

    public static function isValidFile(?string $file): bool
    {
        return is_string($file)
            && preg_match(self::FILE_PATTERN, $file) === 1
            && ! str_contains($file, '..');
    }

    public function path(): ?string
    {
        return self::isValidFile($this->file) ? PanelBackupStore::directory().'/'.$this->file : null;
    }

    public function hasFile(): bool
    {
        $path = $this->path();

        return $path !== null && is_file($path);
    }
}
