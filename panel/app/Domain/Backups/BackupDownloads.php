<?php

declare(strict_types=1);

namespace App\Domain\Backups;

use App\Domain\Access\AccessScope;
use App\Domain\Settings\PanelSettings;
use App\Enums\ApiScope;
use App\Enums\Permission;
use App\Models\ApiToken;
use App\Models\AuditLog;
use App\Models\Backup;
use App\Models\BackupExport;
use App\Models\Server;
use App\Models\User;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

class BackupDownloads
{
    /** Large archives over a slow line take hours. */
    private const int LIFETIME = 21600;

    /** The backup stays pinned and the slot taken this long after the last sign of life. */
    private const int LEASE = 600;

    private const array HEADERS = ['Cache-Control' => 'private, no-store', 'Referrer-Policy' => 'no-referrer', 'X-Content-Type-Options' => 'nosniff', 'X-Accel-Buffering' => 'no', 'Accept-Ranges' => 'none'];

    /** @return array{Backup,BackupExport|null,User|ApiToken} */
    private function consume(string $digest): array
    {
        return DB::transaction(function () use ($digest) {
            $query = DB::table('backup_downloads')->where('digest', $digest)->whereNull('pinned_until')->where('expires_at', '>', now());
            $grant = $query->lockForUpdate()->first() ?? throw new TransferUnavailable;
            // Take the server lock before any snapshot read. Otherwise a concurrent
            // TaskRunner commit could be invisible at MySQL REPEATABLE READ.
            $server = Server::query()->lockForUpdate()->findOrFail((int) $grant->server_id);
            $actor = $grant->user_id !== null ? User::query()->findOrFail((int) $grant->user_id) : ApiToken::usableFor($grant->api_token_id, ApiScope::ServersSecrets);
            if (! $actor || ($actor instanceof User && (! $actor->hasPermission(Permission::ServersBackupsDownload) || ! AccessScope::for($actor)->allows($server)))) {
                throw new TransferUnavailable;
            }
            $backup = BackupTransfers::lock($server, $grant->backup_id, $actor);
            if ($grant->billing_system_id !== $backup->server->billing_system_id) {
                throw new TransferUnavailable;
            }
            $uuid = $grant->backup_export_id === null ? null : $backup->exports()->findOrFail((int) $grant->backup_export_id)->uuid;
            $export = BackupTransfers::ready($backup, $uuid, $actor);
            if ($query->update(['pinned_until' => now()->addSeconds(self::LEASE)]) !== 1) {
                throw new TransferUnavailable;
            }
            AuditLog::record('backup.download_redeemed', $actor, $backup->server, ['backup' => $backup->uuid, 'export' => $uuid]);

            return [$backup, $export, $actor];
        });
    }

    public function redeem(string $nonce): Response
    {
        $digest = hash('sha256', $nonce);
        $limit = min(50, max(1, (int) PanelSettings::get('backup_downloads')));
        $counting = Cache::lock('backup-downloads', 30);
        try {
            $counting->block(5);
        } catch (LockTimeoutException) {
            return $this->busy();
        }
        try {
            if (DB::table('backup_downloads')->where('pinned_until', '>', now())->count() >= $limit) {
                return $this->busy();
            }
            [$backup, $export, $actor] = $this->consume($digest);
        } catch (Throwable) {
            return response(__('This download link is no longer valid.'), 403, self::HEADERS);
        } finally {
            $counting->release();
        }

        $finish = static function (bool $ok) use ($digest, $actor, $backup, $export): void {
            DB::table('backup_downloads')->where('digest', $digest)->delete();
            AuditLog::record('backup.download_finished', $actor, $backup->server, ['backup' => $backup->uuid, 'export' => $export?->uuid], result: $ok ? 'succeeded' : 'failed');
        };
        $renew = static function () use ($digest): void {
            // Gone once the lease ended: the backup may be deleted by now.
            if (DB::table('backup_downloads')->where('digest', $digest)->where('pinned_until', '>', now())->update(['pinned_until' => now()->addSeconds(self::LEASE)]) !== 1) {
                throw new TransferUnavailable;
            }
        };
        $deadline = microtime(true) + self::LIFETIME;
        try {
            if ($export === null && BackupReader::onBackupServer($backup)) {
                $server = BackupReader::backupServer($backup);
                $pieces = $server->chunks($server->disks());
                [$size, $suffix] = [null, '.tar.gz'];
            } else {
                $archive = $export ? app(ExportDrivers::class)->for($export)->open() : BackupReader::open($backup);
                $pieces = $archive->chunks();
                [$size, $suffix] = [$archive->size, strstr((string) BackupReader::file($backup), '.vma') ?: '.vma'];
            }
        } catch (Throwable) {
            $finish(false);

            return response(__('The backup could not be read. Request a new link.'), 503, self::HEADERS);
        }

        $host = preg_replace('/[^a-z0-9.-]/i', '_', $backup->hostname);
        $name = 'backup-'.$host.'-'.$backup->created_at?->format('Y-m-d-His').$suffix;

        return response()->streamDownload(function () use ($pieces, $size, $finish, $renew, $deadline): void {
            $old = ignore_user_abort(true);
            $whole = false;
            $renewed = microtime(true);
            try {
                set_time_limit(self::LIFETIME);
                foreach ($pieces as $piece) {
                    if ($this->disconnected() || microtime(true) >= $deadline) {
                        return;
                    }
                    echo $piece;
                    flush();
                    if (microtime(true) - $renewed > 60) {
                        $renew();
                        $renewed = microtime(true);
                    }
                }
                $whole = true;
            } catch (Throwable) {
                // Headers are out. A short response reports failure without appending an error page.
            } finally {
                $finish($whole && ! $this->disconnected());
                ignore_user_abort((bool) $old);

                if (! $whole && $size === null) {
                    $this->cut();
                }
            }
        }, $name, [...self::HEADERS, 'Content-Type' => 'application/octet-stream', ...($size === null ? [] : ['Content-Length' => (string) $size])]);
    }

    private function busy(): Response
    {
        return response(__('All download slots are busy. Please try again shortly.'), 503, [...self::HEADERS, 'Retry-After' => '5']);
    }

    /**
     * Without a length only a connection that breaks tells the browser that the file
     * is not whole. PHP always ends its answer properly, so its worker is ended;
     * php-fpm starts another one.
     */
    protected function cut(): void
    {
        if (PHP_SAPI === 'fpm-fcgi') {
            posix_kill((int) getmypid(), 9);
        }
    }

    protected function disconnected(): bool
    {
        return connection_aborted() !== 0;
    }
}
