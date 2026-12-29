<?php

declare(strict_types=1);

namespace App\Domain\Extensions;

use App\Domain\Backups\StorageConnection;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;
use SensitiveParameter;

/**
 * The one device an extension may talk to. The panel sends the requests itself:
 * only to this address, without redirects or proxies, with the credentials the
 * extension never sees (docs/adr/0109 §3).
 */
final class DeviceConnection implements DeviceTransport
{
    /** Headers an extension may set. */
    private const array HEADERS = ['accept', 'content-type', 'cookie', 'x-auth-token', 'odata-version', 'x-requested-with', 'st2', 'referer'];

    private ?string $address = null;

    /** @param string|null $publicKey the device's TLS key, "sha256//…"; null asks the system's certificate authorities */
    public function __construct(
        private readonly ExtensionManifest $manifest,
        private readonly string $host,
        private readonly int $port,
        #[SensitiveParameter] private readonly string $username = '',
        #[SensitiveParameter] private readonly string $password = '',
        private readonly ?string $publicKey = null,
        private readonly int $requestSeconds = 20,
    ) {}

    public function send(string $method, string $target, array $headers, string $body): array
    {
        $kept = [];
        foreach ($headers as $name => $value) {
            if (! in_array(strtolower($name), self::HEADERS, true)) {
                throw new RequestRefused("The extension may not set the header {$name}.");
            }
            // The device's own page: some web interfaces refuse requests that do not come from one.
            $value = strtolower($name) === 'referer' ? $this->page($value) : $this->fill($value);
            if (preg_match('/[\x00-\x08\x0A-\x1F\x7F]/', $value) === 1) {
                throw new RequestRefused("The header {$name} holds characters that are not allowed.");
            }
            $kept[$name] = $value;
        }

        try {
            // Looked up once: every request of a reading goes to the address that was checked.
            $this->address ??= app(DeviceAddress::class)->of($this->host);
        } catch (RuntimeException) {
            throw new ConnectionException('The address of the device cannot be used or was not found.');
        }

        $request = Http::withHeaders($kept)->withoutRedirecting()->setHandler(new DeviceHandler(
            trim($this->host, '[]'), $this->port, StorageConnection::literal($this->address), $this->manifest->scheme === 'https' ? $this->publicKey : null, $this->requestSeconds,
        ));
        $request = match ($this->manifest->auth) {
            'basic' => $request->withBasicAuth($this->username, $this->password),
            'digest' => $request->withDigestAuth($this->username, $this->password),
            default => $request,
        };
        if ($method === 'POST') {
            $request = $request->withBody(Utils::streamFor($this->fill($body)), $kept['Content-Type'] ?? $kept['content-type'] ?? 'application/x-www-form-urlencoded');
        }

        $response = $request->send($method, $this->manifest->scheme.'://'.StorageConnection::literal(trim($this->host, '[]')).":{$this->port}{$target}");

        return [
            'status' => $response->status(),
            'headers' => collect($response->headers())->mapWithKeys(fn (array $values, string $name): array => [strtolower($name) => implode('; ', $values)])->all(),
            'body' => $response->body(),
        ];
    }

    /** A device may echo the connection details in a sensor name or another displayed field. */
    public function publicText(string $text): string
    {
        $private = array_filter([$this->password, $this->username, trim($this->host, '[]'), $this->address ?? ''],
            // Shorter ones are part of ordinary names, such as the 1 of "Fan 1".
            fn (string $value): bool => strlen($value) >= 4);

        return strtr($text, array_fill_keys($private, '…'));
    }

    /** The extension names only a path, as it does not know the address and must not name another. */
    private function page(string $path): string
    {
        if (preg_match('~\A/(?!/)[A-Za-z0-9._/-]*\z~', $path) !== 1) {
            throw new RequestRefused('The header Referer takes only a path of the device.');
        }

        $port = $this->port === ($this->manifest->scheme === 'https' ? 443 : 80) ? '' : ":{$this->port}";

        return $this->manifest->scheme.'://'.StorageConnection::literal(trim($this->host, '[]')).$port.$path;
    }

    private function fill(string $text): string
    {
        return (string) preg_replace_callback('/\{\{(username|password)\|(raw|json|form|base64|base64form)\}\}/', function (array $m): string {
            // Without a sign-in nothing is filled in, whatever was saved for an earlier version.
            $value = $this->manifest->auth === 'none' ? '' : ($m[1] === 'username' ? $this->username : $this->password);

            return match ($m[2]) {
                'json' => Str::substr((string) json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 1, -1),
                'form' => rawurlencode($value),
                'base64' => base64_encode($value),
                'base64form' => rawurlencode(base64_encode($value)),
                default => $value,
            };
        }, $text);
    }
}
