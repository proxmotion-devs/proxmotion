<?php

declare(strict_types=1);

namespace App\Domain\Google;

use App\Support\Network\OutboundTarget;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use SensitiveParameter;
use Throwable;

/**
 * Requests to Google, only ever to its two API hosts (docs/adr/0083).
 */
final readonly class GoogleApi
{
    /** The panel sees the files it made itself and nothing else in the Drive. */
    public const string SCOPE = 'https://www.googleapis.com/auth/drive.file';

    public const string DRIVE = 'https://www.googleapis.com';

    private const string ACCOUNTS = 'https://oauth2.googleapis.com';

    public function __construct(private OutboundTarget $target) {}

    /**
     * @param  array<string, string|int>  $headers
     *
     * @throws DriveFailed when no answer came
     */
    public function send(string $method, #[SensitiveParameter] string $url, #[SensitiveParameter] array $headers = [], #[SensitiveParameter] string $body = '', string $type = 'application/json', int $timeout = 60): Response
    {
        if (preg_match('~\Ahttps://(?:www|oauth2)\.googleapis\.com/~', $url) !== 1) {
            throw new DriveFailed('Google answered with an unexpected address.');
        }

        $target = $this->target->connectTo($url) ?? throw new DriveFailed('The address of Google could not be found.');
        $request = Http::timeout($timeout)
            ->connectTimeout(10)
            ->withoutRedirecting()
            ->withOptions(['proxy' => '', 'curl' => [CURLOPT_CONNECT_TO => [$target]]])
            ->withUserAgent('Proxmotion/1.0')
            ->withHeaders($headers);

        try {
            return ($body === '' && in_array($method, ['GET', 'DELETE'], true) ? $request : $request->withBody($body, $type))->send($method, $url);
        } catch (Throwable) {
            // The error may name the address, which can be a credential.
            throw new DriveFailed('Google could not be reached.');
        }
    }

    /**
     * A code to enter on Google's page (OAuth 2.0 for limited-input devices):
     * it needs no address Google could send the browser back to.
     *
     * @return array{device_code: string, user_code: string, url: string, interval: int, seconds: int}
     */
    public function code(string $client): array
    {
        $response = $this->form('/device/code', ['client_id' => $client, 'scope' => self::SCOPE]);
        $device = $response->json('device_code');
        $code = $response->json('user_code');
        $url = $response->json('verification_url');

        // The page shows it as a link.
        if (! $response->successful() || ! is_string($device) || ! is_string($code) || ! is_string($url) || preg_match('~\Ahttps://(?:www\.)?google\.com/~', $url) !== 1) {
            throw self::failed($response);
        }

        return ['device_code' => $device, 'user_code' => $code, 'url' => $url, 'interval' => max(5, (int) $response->json('interval')), 'seconds' => max(60, min(3600, (int) $response->json('expires_in')))];
    }

    /** The refresh token once somebody allowed the access, null while nobody has. */
    public function granted(string $client, #[SensitiveParameter] string $secret, #[SensitiveParameter] string $device): ?string
    {
        $response = $this->form('/token', ['client_id' => $client, 'client_secret' => $secret, 'device_code' => $device, 'grant_type' => 'urn:ietf:params:oauth:grant-type:device_code']);

        if (in_array($response->json('error'), ['authorization_pending', 'slow_down'], true)) {
            return null;
        }

        $token = $response->json('refresh_token');

        if (! $response->successful() || ! is_string($token) || $token === '') {
            throw self::failed($response);
        }

        // Google lets people untick what an app asks for.
        if (! in_array(self::SCOPE, explode(' ', (string) $response->json('scope')), true)) {
            throw new DriveFailed('Google Drive was not allowed. Sign in again and tick the access to files.', 400);
        }

        return $token;
    }

    /** @return array{token: string, seconds: int} */
    public function access(string $client, #[SensitiveParameter] string $secret, #[SensitiveParameter] string $refresh): array
    {
        $response = $this->form('/token', ['client_id' => $client, 'client_secret' => $secret, 'refresh_token' => $refresh, 'grant_type' => 'refresh_token']);
        $token = $response->json('access_token');

        if ($response->json('error') === 'invalid_grant') {
            throw new DriveFailed('Google no longer accepts the saved sign-in. An Owner has to sign in to Google again on Panel settings.', $response->status(), 'invalid_grant');
        }

        if (! $response->successful() || ! is_string($token) || $token === '') {
            throw self::failed($response);
        }

        return ['token' => $token, 'seconds' => (int) $response->json('expires_in')];
    }

    /** @param  array<string, string>  $fields */
    private function form(string $path, #[SensitiveParameter] array $fields): Response
    {
        return $this->send('POST', self::ACCOUNTS.$path, body: http_build_query($fields), type: 'application/x-www-form-urlencoded', timeout: 20);
    }

    /** What Google said is wrong, as its short code only. */
    public static function failed(Response $response): DriveFailed
    {
        $error = $response->json('error');
        $reason = is_array($error) ? ($error['errors'][0]['reason'] ?? $error['status'] ?? '') : $error;
        $reason = is_string($reason) && preg_match('/\A\w{1,60}\z/', $reason) === 1 ? $reason : '';

        return new DriveFailed(match ($reason) {
            'storageQuotaExceeded' => 'The Google Drive is full.',
            'accessNotConfigured' => 'The Google Drive API is not switched on in the Google Cloud project.',
            'invalid_client' => 'Google does not know this client ID and secret.',
            'access_denied' => 'The access was refused on the page of Google.',
            'expired_token' => 'The code has expired.',
            default => rtrim("Google answered HTTP {$response->status()} {$reason}"),
        }, $response->status(), $reason);
    }
}
