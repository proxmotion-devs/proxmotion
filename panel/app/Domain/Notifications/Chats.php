<?php

declare(strict_types=1);

namespace App\Domain\Notifications;

use App\Domain\Settings\Branding;
use App\Domain\Settings\Connections;
use App\Domain\Webhooks\WebhookSignature;
use App\Enums\NotificationEvent;
use App\Jobs\SendChatMessage;
use App\Models\AuditLog;
use App\Notifications\AdminAlert;
use App\Support\Database\Like;
use App\Support\Locales;
use App\Support\Network\OutboundTarget;
use App\Support\Time\PanelTime;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Sends notifications and the activity log to one Telegram chat and one
 * Discord channel (docs/adr/0082), and to a webhook of the provider's own
 * (docs/adr/0096). All are for the whole installation, like
 * the further mail recipients: nobody's permissions or scope apply, so only
 * Owners set them up.
 */
final readonly class Chats
{
    /** Longest text sent; Discord takes 2000 characters, escapes and link included. */
    private const int TEXT_LENGTH = 1500;

    /** Entries of the activity log named in one message; the rest are counted. */
    private const int ACTIVITY_LINES = 15;

    /** What counts as security in the activity log. */
    private const array SECURITY = ['auth.', 'access.', 'user.', 'role.', 'api_token.', 'settings.', 'audit.', 'billing_system.', 'panel.', 'theme.', 'extension.', 'module.', 'maintenance.', 'console.'];

    public function __construct(private OutboundTarget $target) {}

    /** @return list<string> the chats that get this event */
    public static function wanting(NotificationEvent $event): array
    {
        return array_values(array_filter(Connections::CHATS, static fn (string $chat): bool => in_array($event->value, (array) (Connections::saved($chat)['events'] ?? []), true)));
    }

    /**
     * @throws ChatNotSent
     */
    public function test(string $chat): void
    {
        $this->sendAlert($chat, new AdminAlert(
            null,
            'Test message',
            [],
            [['This is a test message from the panel. Notifications arrive here.']],
            route('admin.settings.edit', 'notifications'),
        ));
    }

    /**
     * @throws ChatNotSent
     */
    public function sendAlert(string $chat, AdminAlert $alert): void
    {
        $settings = Connections::saved($chat);

        // Removed since it was queued.
        if ($settings === null) {
            return;
        }

        if ($chat === 'webhook') {
            $locale = self::locale($settings);
            $this->call($settings, [
                'id' => $alert->notice ?? (string) Str::uuid(),
                'type' => $alert->event->value ?? 'test',
                'kind' => $alert->kind,
                'severity' => $alert->event?->severity() ?? 'info',
                'category' => $alert->event?->category() ?? 'panel',
                'subject' => $alert->title($locale),
                'lines' => $alert->paragraphs($locale),
                'url' => $alert->url,
            ]);

            return;
        }

        $this->send($chat, $settings, implode("\n", $alert->text(self::locale($settings))), $alert->url);
    }

    /**
     * @throws ChatNotSent
     */
    public function sendText(string $chat, string $text, ?string $url = null): void
    {
        $settings = Connections::saved($chat);

        if ($settings !== null) {
            $this->send($chat, $settings, $text, $url);
        }
    }

    /** Whether a chat gets the activity log. */
    public static function followActivity(): bool
    {
        return array_filter(Connections::CHATS, static fn (string $chat): bool => (Connections::saved($chat)['activity'] ?? 'none') !== 'none') !== [];
    }

    /**
     * Queue what was added to the activity log since the last run: one
     * message per chat, so a busy panel stays under the services' limits.
     */
    public function queueActivity(): void
    {
        foreach (Connections::CHATS as $chat) {
            $settings = Connections::saved($chat);
            $level = $settings['activity'] ?? 'none';

            if ($settings === null || $level === 'none') {
                continue;
            }

            // A little behind, for entries whose transaction has not ended yet.
            $newest = (int) AuditLog::query()->where('created_at', '<=', now()->subSeconds(10))->max('id');
            $last = Cache::get(self::activityKey($chat));
            Cache::forever(self::activityKey($chat), $newest);

            // The first run only marks where to begin. Redis gives a number back as text.
            if (! is_numeric($last) || $newest <= (int) $last) {
                continue;
            }

            $entries = AuditLog::query()->where('id', '>', (int) $last)->where('id', '<=', $newest);

            if ($level === 'security') {
                $entries->where(function (Builder $query): void {
                    foreach (self::SECURITY as $prefix) {
                        $query->orWhereRaw("action like ? escape '!'", [Like::escape($prefix).'%']);
                    }
                });
            }

            $count = (clone $entries)->count();

            if ($count === 0) {
                continue;
            }

            $locale = self::locale($settings);
            $lines = $entries->orderBy('id')->limit(self::ACTIVITY_LINES)->get()->map(self::line(...))->all();

            if ($count > self::ACTIVITY_LINES) {
                $lines[] = __('and :count more', ['count' => $count - self::ACTIVITY_LINES], $locale);
            }

            SendChatMessage::dispatch($chat, implode("\n", ['['.Branding::name().'] '.__('Activity log', [], $locale), ...$lines]), route('admin.activity.index'));
        }
    }

    /** After a change of its settings, only later entries are sent. */
    public static function forgetActivity(string $chat): void
    {
        Cache::forget(self::activityKey($chat));
    }

    private static function activityKey(string $chat): string
    {
        return "chat-activity:{$chat}";
    }

    /** Who did what to which record; never the details, addresses or browsers of the entry. */
    private static function line(AuditLog $entry): string
    {
        $parts = [
            $entry->created_at === null ? null : PanelTime::local($entry->created_at)->format('H:i:s'),
            $entry->action,
            $entry->subject_label,
            $entry->actor_name ?? $entry->source,
            $entry->result === 'succeeded' ? null : $entry->result,
        ];

        return implode(' · ', array_map(fn (string $part): string => Str::limit($part, 60), array_filter($parts, filled(...))));
    }

    /** @param  array<string, mixed>  $settings */
    private static function locale(array $settings): string
    {
        $locale = $settings['locale'] ?? null;

        return in_array($locale, Locales::SUPPORTED, true) ? $locale : 'en';
    }

    /**
     * @param  array<string, mixed>  $settings
     *
     * @throws ChatNotSent
     */
    private function send(string $chat, array $settings, string $text, ?string $url): void
    {
        $text = Str::limit($text, self::TEXT_LENGTH);

        if ($chat === 'webhook') {
            $this->call($settings, ['id' => (string) Str::uuid(), 'type' => 'activity', 'kind' => 'new', 'severity' => 'info', 'category' => 'security', 'subject' => Str::before($text, "\n"), 'lines' => array_slice(explode("\n", $text), 1), 'url' => $url]);

            return;
        }

        if ($chat === 'telegram') {
            $secret = (string) ($settings['bot_token'] ?? '');
            $address = "https://api.telegram.org/bot{$secret}/sendMessage";
            // Without a parse mode Telegram shows the text as it is.
            $body = array_filter([
                'chat_id' => $settings['chat_id'] ?? null,
                'message_thread_id' => $settings['thread_id'] ?? null,
                'text' => $text.($url === null ? '' : "\n".$url),
                'link_preview_options' => ['is_disabled' => true],
            ], filled(...));
        } else {
            $secret = $address = (string) ($settings['webhook_url'] ?? '');
            // Text from guests and Proxmox must not become links or mentions.
            $escaped = Str::limit((string) preg_replace('/[\\\\*_~`|<>\[\]()#:@-]/', '\\\\$0', $text), 1700);
            $body = [
                'content' => rtrim($escaped, '\\').($url === null ? '' : "\n<{$url}>"),
                'allowed_mentions' => ['parse' => []],
            ];
        }

        $this->post($address, json_encode($body, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE), $secret);
    }

    /**
     * The provider's own receiver, signed like the billing webhooks (docs/adr/0013, 0096 §6).
     *
     * @param  array<string, mixed>  $settings
     * @param  array<string, mixed>  $message
     *
     * @throws ChatNotSent
     */
    private function call(array $settings, array $message): void
    {
        $body = json_encode(['panel' => Branding::name(), 'sent_at' => now()->toIso8601String(), ...$message], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
        $address = (string) ($settings['url'] ?? '');

        $this->post($address, $body, $address, [
            WebhookSignature::HEADER => WebhookSignature::header((string) ($settings['signing_secret'] ?? ''), $body, now()->getTimestamp()),
        ]);
    }

    private const int MAX_RESPONSE_BYTES = 65536;

    /**
     * @param  array<string, string>  $headers
     *
     * @throws ChatNotSent
     */
    private function post(string $address, string $body, string $secret, array $headers = []): void
    {
        $target = $this->target->connectTo($address);

        if ($target === null) {
            throw new ChatNotSent('The address of the service could not be found.');
        }

        try {
            $response = Http::timeout(10)
                ->connectTimeout(5)
                ->withoutRedirecting()
                ->withOptions([
                    'proxy' => '',
                    'curl' => [CURLOPT_CONNECT_TO => [$target]],
                    'progress' => static function (float $total, float $downloaded): void {
                        if (max($total, $downloaded) > self::MAX_RESPONSE_BYTES) {
                            throw new RuntimeException('Response too large.');
                        }
                    },
                ])
                ->withUserAgent('Proxmotion/1.0')
                ->withHeaders($headers)
                ->withBody($body, 'application/json')
                ->post($address);
        } catch (Throwable) {
            // The error names the address, and with it the secret.
            throw new ChatNotSent('The service could not be reached.');
        }

        if (! $response->successful()) {
            // What an unknown receiver answers may repeat parts of its address or our message.
            throw new ChatNotSent($headers === [] ? self::reason($response, $secret) : "HTTP {$response->status()}", self::retryAfter($response));
        }
    }

    /** What the service said, without the secret should it repeat it. */
    private static function reason(Response $response, string $secret): string
    {
        $said = $response->json('description') ?? $response->json('message');
        $said = is_string($said) ? Str::limit(trim((string) preg_replace('/[[:cntrl:]]+/', ' ', str_replace($secret, '***', $said))), 200) : '';

        return rtrim("HTTP {$response->status()} {$said}");
    }

    private static function retryAfter(Response $response): ?int
    {
        if ($response->status() !== 429) {
            return null;
        }

        $seconds = $response->json('parameters.retry_after') ?? $response->json('retry_after');

        return is_numeric($seconds) ? max(1, min(3600, (int) ceil((float) $seconds))) : 30;
    }
}
