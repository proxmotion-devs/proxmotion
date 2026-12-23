<?php

declare(strict_types=1);

namespace App\Support\Time;

use App\Domain\Settings\PanelSettings;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Asks well-known web servers what time it is (docs/adr/0077): the Date
 * header of their answers over HTTPS. Unlike NTP it passes every firewall
 * the panel's other requests pass, and a certificate proves who answered.
 * Two of them have to agree before their time counts.
 */
final class InternetTime
{
    /** Two answers this close to each other agree: each is known to about half a second. */
    private const int AGREE_MS = 1500;

    public static function enabled(): bool
    {
        return (bool) PanelSettings::get('internet_time') && self::sources() !== [];
    }

    /**
     * Measure this host's clock.
     *
     * @return bool whether two sources agreed
     */
    public static function measure(): bool
    {
        $answers = [];

        foreach (self::sources() as $source) {
            $offset = self::ask($source);

            if ($offset === null) {
                continue;
            }

            foreach ($answers as $other => $known) {
                if (abs($known - $offset) <= self::AGREE_MS) {
                    InternetClock::record(intdiv($known + $offset, 2), $other.', '.self::name($source));

                    return true;
                }
            }

            $answers[self::name($source)] = $offset;
        }

        return false;
    }

    /** How far the host's clock is off by one server's answer, in milliseconds. */
    private static function ask(string $url): ?int
    {
        try {
            $start = InternetClock::wallMs();
            $steady = hrtime(true);
            $response = Http::withUserAgent('Proxmotion')->withoutRedirecting()->connectTimeout(3)->timeout(4)->head($url);
            $took = (hrtime(true) - $steady) / 1_000_000;

            $date = $response->header('Date');
            // A cache may repeat an old answer with its old date.
            if ($date === '' || (int) $response->header('Age') > 0) {
                return null;
            }

            // The server wrote the date between the request leaving and the first byte coming back.
            $stats = $response->handlerStats();
            $sent = is_numeric($stats['pretransfer_time'] ?? null) ? (float) $stats['pretransfer_time'] * 1000 : 0.0;
            $answered = is_numeric($stats['starttransfer_time'] ?? null) ? (float) $stats['starttransfer_time'] * 1000 : $took;

            // A date header has whole seconds: on average half of one had passed.
            return (int) round(CarbonImmutable::parse($date)->getTimestampMs() + 500 - ($start + ($sent + $answered) / 2));
        } catch (Throwable) {
            return null;
        }
    }

    /** @return list<string> */
    private static function sources(): array
    {
        return array_values(array_filter(
            (array) PanelSettings::get('time_sources'),
            fn (mixed $url): bool => is_string($url) && str_starts_with($url, 'https://'),
        ));
    }

    private static function name(string $url): string
    {
        return (string) parse_url($url, PHP_URL_HOST);
    }
}
