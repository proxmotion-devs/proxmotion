<?php

declare(strict_types=1);

namespace App\Domain\PanelBackups;

use App\Domain\Errors\OperationErrors;
use App\Domain\Settings\PanelSettings;
use App\Jobs\PanelBackups\EmailPanelBackup;
use App\Models\PanelBackup;
use Illuminate\Mail\Message;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/** Opt-in copies of verified archives, independent of failure alerts (ADR 0068 §9). */
final class BackupEmail
{
    public const string FAILED = 'The panel could not send the backup email. Check the mail settings and message size limit.';

    public const string MAILER = 'Backup email requires SMTP or sendmail. With the log mailer no mail leaves the panel.';

    public const string KEY = 'Backup email requires a valid PROXMOTION_BACKUP_KEY. Only encrypted archives can be sent.';

    /** Longer than the job's 30 minutes of retries and the queue's retry_after (1860 s). */
    private const int LOST_AFTER_HOURS = 2;

    public function __construct(private readonly OperationErrors $errors) {}

    public static function recipient(): ?string
    {
        $address = PanelSettings::get('panel_backup_email');

        return is_string($address) && filter_var($address, FILTER_VALIDATE_EMAIL) !== false ? $address : null;
    }

    public static function mailerReady(): bool
    {
        // Only streaming transports. The bundled failover mailer falls back to the log.
        $mailer = (string) config('mail.default');

        return ! in_array($mailer, ['log', 'array'], true)
            && in_array(config("mail.mailers.{$mailer}.transport"), ['smtp', 'sendmail'], true);
    }

    private static function limit(): int
    {
        return min(50, max(1, (int) PanelSettings::get('panel_backup_email_max_mb')));
    }

    private static function verified(PanelBackup $backup): bool
    {
        return in_array($backup->kind, ['manual', 'scheduled'], true)
            && $backup->status === 'succeeded' && $backup->verify_ok && $backup->verified_at !== null
            && $backup->file !== null && PanelBackupStore::validName($backup->file)
            && $backup->size_bytes > 0 && $backup->sha256 !== null;
    }

    /** A delivery the queue lost never ends by itself; the job gives up long before this. */
    public static function waiting(PanelBackup $backup): bool
    {
        return $backup->email_status === 'queued' && $backup->updated_at?->gt(now()->subHours(self::LOST_AFTER_HOURS)) === true;
    }

    public static function canSend(PanelBackup $backup): bool
    {
        return self::verified($backup) && $backup->hasFile() && ! self::waiting($backup)
            && ($backup->email_notice_at === null || $backup->size_bytes <= self::limit() * 1048576)
            && self::recipient() !== null && BackupKeys::configured() && self::mailerReady();
    }

    public function queue(PanelBackup $backup, bool $again = false): bool
    {
        if (! self::verified($backup) || ($again && ! self::canSend($backup))) {
            return false;
        }

        $recipient = self::recipient();

        if ($recipient === null) {
            return false;
        }

        $id = (string) Str::uuid();
        $claimed = PanelBackup::query()->whereKey($backup->id)->where('verify_ok', true)
            ->where('email_id', $again ? $backup->email_id : null)
            ->update(['email_id' => $id, 'email_status' => 'queued', 'email_error' => null, 'email_sent_at' => null]);

        if (! $claimed) {
            return false;
        }

        try {
            EmailPanelBackup::dispatch($backup->uuid, $id, hash('sha256', $recipient));

            return true;
        } catch (Throwable $error) {
            $this->fail($backup->uuid, $id, self::FAILED, $error);

            return false;
        }
    }

    public function fail(string $uuid, string $id, string $reason, ?Throwable $cause = null): void
    {
        if (PanelBackup::query()->where('uuid', $uuid)->where('email_id', $id)->where('email_status', 'queued')
            ->update(['email_status' => 'failed', 'email_error' => $reason])) {
            $this->errors->panelBackupEmailFailed($id, $reason, $cause);
        }
    }

    public function deliver(string $uuid, string $id, string $recipientHash): void
    {
        $pending = PanelBackup::query()->where('uuid', $uuid)->where('email_id', $id)->where('email_status', 'queued');
        $backup = (clone $pending)->first();

        if ($backup === null) {
            return;
        }

        $recipient = self::recipient();

        if ($recipient === null || ! hash_equals($recipientHash, hash('sha256', $recipient))) {
            $pending->update(['email_status' => 'failed', 'email_error' => 'Backup email cancelled because the recipient changed.']);

            return;
        }

        if (! BackupKeys::configured() || ! self::mailerReady()) {
            $this->fail($uuid, $id, BackupKeys::configured() ? self::MAILER : self::KEY);

            return;
        }

        $limit = self::limit();
        $large = $backup->size_bytes > $limit * 1048576;
        $stream = self::verified($backup) ? $this->archive($backup) : false;

        if ($stream === false) {
            $this->fail($uuid, $id, 'The verified encrypted archive is missing or has changed.');

            return;
        }

        try {
            // Claim before SMTP. An ambiguous acknowledgement must never repeat a notice.
            if ($large && ! (clone $pending)->whereNull('email_notice_at')->update(['email_notice_at' => now()])) {
                $this->fail($uuid, $id, self::FAILED);

                return;
            }

            $sent = Mail::raw($this->text($backup, $large, $limit), function (Message $mail) use ($backup, $recipient, $large, $stream): void {
                $mail->to($recipient)->subject(__('Encrypted panel backup'));

                if (! $large) {
                    $mail->getSymfonyMessage()->attach($stream, $backup->file, 'application/octet-stream');
                }
            });

            if ($sent === null) {
                throw new RuntimeException(self::FAILED);
            }
        } finally {
            fclose($stream);
        }

        if ($pending->update(['email_status' => $large ? 'too_large' : 'sent', 'email_sent_at' => now()])) {
            $this->errors->panelBackupEmailed();
        }
    }

    /**
     * Check the bytes against the verified archive, then send from the same
     * open handle. Never load the archive or its base64 representation into a string.
     *
     * @return resource|false
     */
    private function archive(PanelBackup $backup)
    {
        $file = @fopen((string) $backup->path(), 'rb');

        if ($file === false) {
            return false;
        }

        $hash = hash_init('sha256');

        if (fread($file, strlen(BackupCipher::MAGIC)) !== BackupCipher::MAGIC || ! rewind($file)
            || hash_update_stream($hash, $file) !== $backup->size_bytes
            || hash_final($hash) !== $backup->sha256 || ! rewind($file)) {
            fclose($file);

            return false;
        }

        return $file;
    }

    private function text(PanelBackup $backup, bool $large, int $limit): string
    {
        $lines = [
            $large
                ? __('The archive exceeds the :limit MiB attachment limit. Download it from Panel backups.', ['limit' => $limit])
                : __('The verified encrypted panel backup is attached.'),
            (string) $backup->file,
            __('Archive size in bytes: :size', ['size' => (string) $backup->size_bytes]),
            'SHA-256: '.$backup->sha256,
            __('Opening the archive requires PROXMOTION_BACKUP_KEY. Reading stored secrets requires the original APP_KEY. Neither key is included in this email.'),
            __('On the matching panel version, check the SHA-256 and run php artisan panel-backups:restore :file from the panel directory. Restoring replaces the panel data.', ['file' => $backup->file]),
        ];
        $docs = PanelSettings::get('docs_url');

        if (is_string($docs) && str_starts_with(strtolower($docs), 'https://') && filter_var($docs, FILTER_VALIDATE_URL)
            && parse_url($docs, PHP_URL_USER) === null && parse_url($docs, PHP_URL_QUERY) === null && parse_url($docs, PHP_URL_FRAGMENT) === null) {
            $lines[] = rtrim($docs, '/').'/guides/panel-backups.md';
        }

        return implode("\n\n", $lines);
    }
}
