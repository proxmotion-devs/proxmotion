<?php

declare(strict_types=1);

/**
 * The repository behind env() refuses to change variables it did not set itself (APP_ENV
 * comes from phpunit.xml), so the values go straight into what it reads.
 *
 * @param  array<string, string|null>  $values
 * @return list<string>
 */
function reverbAllowedOriginsWith(array $values): array
{
    $previous = [];

    foreach ($values as $key => $value) {
        $previous[$key] = [$_SERVER[$key] ?? null, $_ENV[$key] ?? null, getenv($key)];
        if ($value === null) {
            unset($_SERVER[$key], $_ENV[$key]);
            putenv($key);
        } else {
            $_SERVER[$key] = $_ENV[$key] = $value;
            putenv("{$key}={$value}");
        }
    }

    try {
        return (require dirname(__DIR__, 3).'/config/reverb.php')['apps']['apps'][0]['allowed_origins'];
    } finally {
        foreach ($previous as $key => [$server, $env, $process]) {
            if ($server === null) {
                unset($_SERVER[$key]);
            } else {
                $_SERVER[$key] = $server;
            }
            if ($env === null) {
                unset($_ENV[$key]);
            } else {
                $_ENV[$key] = $env;
            }
            putenv($process === false ? $key : "{$key}={$process}");
        }
    }
}

it('refuses every origin in production when neither REVERB_ALLOWED_ORIGINS nor APP_URL names one', function (): void {
    expect(reverbAllowedOriginsWith(['APP_ENV' => 'production', 'REVERB_ALLOWED_ORIGINS' => '', 'APP_URL' => '']))->toBe([])
        ->and(reverbAllowedOriginsWith(['APP_ENV' => 'production', 'REVERB_ALLOWED_ORIGINS' => null, 'APP_URL' => null]))->toBe([])
        ->and(reverbAllowedOriginsWith(['APP_ENV' => null, 'REVERB_ALLOWED_ORIGINS' => null, 'APP_URL' => 'not a url']))->toBe([]);
});

it('allows the host of APP_URL in production', function (): void {
    expect(reverbAllowedOriginsWith(['APP_ENV' => 'production', 'REVERB_ALLOWED_ORIGINS' => '', 'APP_URL' => 'https://panel.example.com']))
        ->toBe(['panel.example.com']);
});

it('keeps the listed origins over APP_URL', function (): void {
    expect(reverbAllowedOriginsWith(['APP_ENV' => 'production', 'REVERB_ALLOWED_ORIGINS' => 'a.example.com, b.example.com', 'APP_URL' => 'https://panel.example.com']))
        ->toBe(['a.example.com', 'b.example.com']);
});

it('allows any origin outside production when nothing names one', function (): void {
    expect(reverbAllowedOriginsWith(['APP_ENV' => 'local', 'REVERB_ALLOWED_ORIGINS' => '', 'APP_URL' => '']))->toBe(['*']);
});
