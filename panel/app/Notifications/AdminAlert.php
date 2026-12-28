<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Domain\Settings\Branding;
use App\Enums\NotificationEvent;
use App\Models\NoticeDelivery;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\DB;

/**
 * An email to administrators about an event (docs/adr/0044), sent by
 * AdminNotifier. Texts are English keys with their replacements, translated
 * when the mail is written, in the recipient's language. Mails never carry
 * secrets.
 */
class AdminAlert extends Notification implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** new, reminder or recovered; with defaults, so alerts queued by an older release still work. */
    public string $kind = 'new';

    /** Its notice's uuid and the row that says how this message ended (docs/adr/0096). */
    public ?string $notice = null;

    public ?int $delivery = null;

    /** @var list<int> */
    public array $backoff = [60, 300];

    /**
     * @param  NotificationEvent|null  $event  null for a test mail
     * @param  array<string, string|int>  $replace  replacements of the subject
     * @param  list<array{0: string, 1?: array<string, string|int>}>  $lines  paragraphs with their replacements
     */
    public function __construct(
        public readonly ?NotificationEvent $event,
        public readonly string $subject,
        public readonly array $replace = [],
        public readonly array $lines = [],
        public readonly ?string $url = null,
    ) {
        $this->afterCommit();
    }

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function shouldSend(object $notifiable, string $channel): bool
    {
        return $this->deliverable();
    }

    /**
     * DeviceAlerts enqueues before committing the notice. A locking read waits
     * for that decision. A job left behind by a rollback has no delivery.
     */
    public function deliverable(): bool
    {
        if ($this->event !== NotificationEvent::DeviceUnhealthy) {
            return true;
        }

        return DB::transaction(fn (): bool => NoticeDelivery::query()->whereKey($this->delivery)
            ->where('status', 'queued')->lockForUpdate()->first() !== null);
    }

    public function toMail(object $notifiable): MailMessage
    {
        $mail = (new MailMessage)
            ->subject('['.Branding::name().'] '.$this->title());

        if ($this->kind === 'recovered') {
            $mail->line(__('This is over.'));
        }

        foreach ($this->lines as $line) {
            $mail->line(__($line[0], self::literal(self::translated($line[1] ?? []))));
        }

        if ($this->url !== null) {
            $mail->action(__('Open in the panel'), $this->url);
        }

        if ($this->event !== null) {
            $mail->line(__('You get this email because notifications about ":event" are turned on.', ['event' => __($this->event->label())]));
        }

        return $mail;
    }

    /**
     * The same as plain text, for a chat (docs/adr/0082).
     *
     * @return list<string> the subject, then its paragraphs
     */
    public function text(string $locale): array
    {
        return [
            '['.Branding::name().'] '.$this->title($locale),
            ...$this->paragraphs($locale),
        ];
    }

    /** What it is about, saying so when it is a reminder or over. */
    public function title(?string $locale = null): string
    {
        $subject = (string) __($this->subject, self::translated($this->replace, $locale), $locale);

        return match ($this->kind) {
            'reminder' => (string) __('Still open: :subject', ['subject' => $subject], $locale),
            'recovered' => (string) __('Over: :subject', ['subject' => $subject], $locale),
            default => $subject,
        };
    }

    /** @return list<string> */
    public function paragraphs(?string $locale = null): array
    {
        return array_map(fn (array $line): string => (string) __($line[0], self::translated($line[1] ?? [], $locale), $locale), $this->lines);
    }

    /** Given up after its last attempt; the queue keeps the details. */
    public function failed(): void
    {
        NoticeDelivery::finish($this->delivery, 'The mail server did not take it.');
    }

    /**
     * Replacements that are English keys (labels like "Traffic quota") are
     * translated too; names and errors without a translation stay as they are.
     *
     * @param  array<string, string|int>  $replace
     * @return array<string, string|int>
     */
    private static function translated(array $replace, ?string $locale = null): array
    {
        return array_map(fn (string|int $value) => is_string($value) ? (string) __($value, [], $locale) : $value, $replace);
    }

    /**
     * Replacements in paragraphs are text, never Markdown: errors come from guests
     * (an app's status.json) and Proxmox, so "[Log in](https://…)" in one must not
     * become a link in the mail. Blade escapes HTML and the mail joins lines, so
     * escaping link brackets (and backslashes, which could undo that) is enough.
     *
     * @param  array<string, string|int>  $replace
     * @return array<string, string|int>
     */
    private static function literal(array $replace): array
    {
        return array_map(fn (string|int $value) => is_string($value) ? addcslashes($value, '\\[]') : $value, $replace);
    }
}
