<?php

declare(strict_types=1);

namespace App\Domain\Settings;

use Illuminate\Mail\MailManager;
use Throwable;

/**
 * The mail server saved on Panel settings in place of the one of .env
 * (docs/adr/0081). Applied to Laravel's own configuration when something
 * first sends mail in a request, and again before every queue job, since a
 * worker outlives a change.
 */
final class PanelMail
{
    /** Laravel's name of the mailer saved in the panel. */
    private const string MAILER = 'panel';

    /** Where the values of .env are kept while others are applied. */
    private const string ENVIRONMENT = 'proxmotion.mail_environment';

    /** The mailer in use: smtp, sendmail, log or another one of .env. */
    public static function mailer(): string
    {
        self::apply();
        $mailer = (string) config('mail.default');

        return $mailer === self::MAILER ? (string) config('mail.mailers.'.self::MAILER.'.transport') : $mailer;
    }

    /** How mail leaves the panel, whatever the mailer is called in .env. */
    public static function transport(): string
    {
        self::apply();

        return (string) config('mail.mailers.'.config('mail.default').'.transport');
    }

    public static function apply(): void
    {
        try {
            $saved = Connections::saved('mail');
        } catch (Throwable) {
            return; // No database yet (an installation) or none right now: .env stays in use.
        }

        $environment = config(self::ENVIRONMENT);

        if (! is_array($environment)) {
            if ($saved === null) {
                return;
            }

            $environment = ['default' => config('mail.default'), 'from' => config('mail.from')];
            config([self::ENVIRONMENT => $environment]);
        }

        $wanted = $saved === null ? ['mail.default' => $environment['default'], 'mail.from' => $environment['from']] : [
            'mail.default' => self::MAILER,
            'mail.mailers.'.self::MAILER => self::settings($saved),
            'mail.from' => [
                'address' => $saved['from_address'] ?? $environment['from']['address'] ?? null,
                'name' => filled($saved['from_name'] ?? null) ? (string) $saved['from_name'] : $environment['from']['name'] ?? null,
            ],
        ];

        $changed = array_filter($wanted, static fn (mixed $value, string $key): bool => config($key) !== $value, ARRAY_FILTER_USE_BOTH);

        if ($changed === []) {
            return;
        }

        config($changed);
        $manager = app()->resolved('mail.manager') ? app('mail.manager') : null;

        if ($manager instanceof MailManager) {
            $manager->forgetMailers(); // Built from the previous values.
        }
    }

    /**
     * @return array<string, mixed>
     */
    public static function fromEnvironment(): array
    {
        $environment = config(self::ENVIRONMENT);
        $default = (string) (is_array($environment) ? $environment['default'] : config('mail.default'));
        $from = is_array($environment) ? $environment['from'] : config('mail.from');
        $smtp = config('mail.mailers.smtp');

        return [
            'mailer' => $default,
            'host' => $smtp['host'] ?? null,
            'port' => (int) ($smtp['port'] ?? 587),
            'encryption' => ($smtp['scheme'] ?? null) === 'smtps' ? 'tls' : 'auto',
            'username' => $smtp['username'] ?? null,
            'from_address' => $from['address'] ?? null,
            'from_name' => $from['name'] ?? null,
        ];
    }

    /**
     * @param  array<string, mixed>  $saved
     * @return array<string, mixed>
     */
    private static function settings(array $saved): array
    {
        return match ($saved['mailer']) {
            'smtp' => [
                'transport' => 'smtp',
                'scheme' => $saved['encryption'] === 'tls' ? 'smtps' : 'smtp',
                // Refuse to send when the server offers no STARTTLS, instead of falling back to plain text.
                'require_tls' => $saved['encryption'] === 'starttls',
                'host' => (string) $saved['host'],
                'port' => (int) $saved['port'],
                'username' => $saved['username'] ?? null,
                'password' => $saved['password'] ?? null,
                'timeout' => 30,
                'local_domain' => config('mail.mailers.smtp.local_domain'),
            ],
            'sendmail' => ['transport' => 'sendmail', 'path' => config('mail.mailers.sendmail.path')],
            default => ['transport' => 'log', 'channel' => config('mail.mailers.log.channel')],
        };
    }
}
