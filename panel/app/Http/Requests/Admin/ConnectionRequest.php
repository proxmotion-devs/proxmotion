<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Domain\Backups\SmbShare;
use App\Domain\Backups\StorageConnection;
use App\Domain\Settings\Connections;
use App\Enums\NotificationEvent;
use App\Support\Locales;
use App\Support\Network\OutboundTarget;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;
use phpseclib3\Crypt\PublicKeyLoader;
use Throwable;

/** A server the panel signs in to (docs/adr/0081). */
final class ConnectionRequest extends FormRequest
{
    /** Whoever changes the mail server could read everyone's password reset mail. */
    public function authorize(): bool
    {
        return $this->user()?->isOwner() === true;
    }

    /**
     * @return array<string, array<mixed>>
     */
    public function rules(): array
    {
        $host = ['string', 'max:253', 'regex:/\A[a-zA-Z0-9.:-]+\z/'];

        return match ($this->name()) {
            'mail' => [
                'mailer' => ['required', Rule::in(['smtp', 'sendmail', 'log'])],
                'from_address' => ['required_unless:mailer,log', 'nullable', 'string', 'max:254', 'email:filter'],
                'from_name' => ['nullable', 'string', 'max:100', 'not_regex:/[\r\n]/'],
            ] + ($this->input('mailer') !== 'smtp' ? [] : [
                'host' => ['required', ...$host],
                'port' => ['required', 'integer', 'between:1,65535'],
                'encryption' => ['required', Rule::in(['starttls', 'tls', 'auto'])],
                'username' => ['nullable', 'string', 'max:256', 'not_regex:/[\r\n]/'],
                'password' => ['nullable', 'string', 'max:1024'],
            ]),
            's3' => [
                'endpoint' => ['nullable', 'string', 'max:300', 'url:https', 'regex:~\Ahttps://[a-zA-Z0-9.-]+(?::[0-9]{1,5})?\z~', $this->reachable(...)],
                'region' => ['required', 'string', 'max:60', 'regex:/\A[a-z0-9-]+\z/'],
                'bucket' => ['required', 'string', 'regex:/\A[a-z0-9][a-z0-9.-]{1,61}[a-z0-9]\z/'],
                'prefix' => ['nullable', 'string', 'max:200', 'regex:~\A[a-zA-Z0-9_-][a-zA-Z0-9_./-]*\z~', 'not_regex:~\.\.~'],
                'key' => ['required', 'string', 'max:256'],
                'secret' => ['nullable', 'string', 'max:512'],
                'path_style' => ['required', 'boolean'],
            ],
            'smb' => [
                'host' => [...BackupStorageRequest::smb()['host'], $this->reachable(...)],
                'password' => ['nullable', 'string', 'max:1024'],
            ] + BackupStorageRequest::smb(),
            'google' => [
                'client_id' => ['required', 'string', 'max:200', 'regex:/\A[0-9]+-[a-z0-9]+\.apps\.googleusercontent\.com\z/'],
                'client_secret' => ['nullable', 'string', 'max:200', 'regex:/\A[\w.-]+\z/'],
            ],
            'telegram' => [
                'bot_token' => ['nullable', 'string', 'regex:/\A[0-9]{5,20}:[A-Za-z0-9_-]{30,100}\z/'],
                'chat_id' => ['required', 'string', 'regex:/\A(?:-?[0-9]{1,20}|@[A-Za-z][A-Za-z0-9_]{3,31})\z/'],
                'thread_id' => ['nullable', 'integer', 'between:1,2147483647'],
            ] + $this->chatRules(),
            'discord' => [
                'webhook_url' => ['nullable', 'string', 'max:300', 'regex:~\Ahttps://(?:(?:ptb|canary)\.)?discord(?:app)?\.com/api/(?:v[0-9]{1,2}/)?webhooks/[0-9]{5,25}/[A-Za-z0-9_-]{30,100}\z~'],
            ] + $this->chatRules(),
            'webhook' => [
                'url' => ['nullable', 'string', 'max:500', 'url:https', 'regex:~\Ahttps://[^/?#@\s]+(?:[/?][^\s#]*)?\z~', static function (string $attribute, mixed $value, Closure $fail): void {
                    // Like the billing webhooks: a receiver may be in the provider's own network.
                    if (app(OutboundTarget::class)->connectTo((string) $value) === null) {
                        $fail(__('This server cannot be found, or its address is not allowed.'));
                    }
                }],
                'signing_secret' => ['nullable', 'string', 'min:24', 'max:200', 'regex:/\A[\x21-\x7e]+\z/'],
            ] + $this->chatRules(),
            default => [
                'host' => ['required', ...$host, $this->reachable(...)],
                'port' => ['required', 'integer', 'between:1,65535'],
                'username' => ['required', 'string', 'max:128'],
                'password' => ['nullable', 'string', 'max:1024'],
                'private_key' => ['nullable', 'string', 'max:16384', static function (string $attribute, mixed $value, Closure $fail): void {
                    try {
                        PublicKeyLoader::loadPrivateKey((string) $value);
                    } catch (Throwable) {
                        $fail(__('This is not a private key without a passphrase.'));
                    }
                }],
                'root' => ['required', 'string', 'max:500', 'regex:~\A/?[a-zA-Z0-9_-][a-zA-Z0-9_./ -]*\z~', 'not_regex:~\.\.~'],
                'host_fingerprint' => ['required', 'string', 'regex:~\A(?:SHA256:)?[A-Za-z0-9+/]{43}=?\z~'],
            ],
        };
    }

    /** @return array<string, array<mixed>> */
    private function chatRules(): array
    {
        return [
            'locale' => ['required', Rule::in(Locales::SUPPORTED)],
            'events' => ['present', 'array', 'list', 'max:50', static function (string $attribute, mixed $value, Closure $fail): void {
                foreach ((array) $value as $event) {
                    if (! is_string($event) || NotificationEvent::tryFrom($event) === null) {
                        $fail('validation.in')->translate();

                        return;
                    }
                }
            }],
            'activity' => ['required', Rule::in(['none', 'security', 'all'])],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $name = $this->name();
            $values = $this->values();

            // Without a user name nothing signs in, so no password goes anywhere.
            if ($this->moved() && ! ($name === 'mail' && blank($values['username'] ?? null))) {
                foreach (Connections::storedSecrets($name) as $field) {
                    if (array_key_exists($field, $validator->getRules()) && ! $this->replacesSecret()) {
                        $validator->errors()->add($field, __('Enter it again: the saved one is not sent to another server or account.'));

                        return;
                    }
                }
            }

            if ($name === 'mail' && filled($values['username'] ?? null) && blank($values['password'] ?? null)) {
                $validator->errors()->add('password', __('Enter the password.'));
            }

            if ($name === 'smb' && blank($values['password'] ?? null)) {
                $validator->errors()->add('password', __('Enter the password.'));
            }

            if ($name === 'smb' && ! app(SmbShare::class, ['config' => []])::supported()) {
                $validator->errors()->add('host', __('The PHP extension smbclient is not installed on the panel server.'));
            }

            if ($name === 'google' && blank($values['client_secret'] ?? null)) {
                $validator->errors()->add('client_secret', __('Enter the client secret.'));
            }

            if ($name === 'telegram' && blank($values['bot_token'] ?? null)) {
                $validator->errors()->add('bot_token', __('Enter the bot token.'));
            }

            if ($name === 'discord' && blank($values['webhook_url'] ?? null)) {
                $validator->errors()->add('webhook_url', __('Enter the webhook address.'));
            }

            if ($name === 'webhook' && blank($values['url'] ?? null)) {
                $validator->errors()->add('url', __('Enter the webhook address.'));
            }

            if ($name === 'webhook' && blank($values['signing_secret'] ?? null)) {
                $validator->errors()->add('signing_secret', __('Enter the signing secret.'));
            }

            if ($name === 's3' && blank($values['secret'] ?? null)) {
                $validator->errors()->add('secret', __('Enter the secret key.'));
            }

            if ($name === 'sftp' && blank($values['password'] ?? null) && blank($values['private_key'] ?? null)) {
                $validator->errors()->add('password', __('Enter a password or a private key.'));
            }
        });
    }

    /**
     * Everything to save: a secret left empty keeps the saved one while the
     * server and the account stay the same.
     *
     * @return array<string, mixed>
     */
    public function values(): array
    {
        /** @var array<string, mixed> $values */
        $values = array_map(static fn (mixed $value): mixed => is_string($value) && trim($value) === '' ? null : $value, $this->only(array_keys($this->rules())));

        if (isset($values['port'])) {
            $values['port'] = (int) $values['port'];
        }

        if (isset($values['thread_id'])) {
            $values['thread_id'] = (int) $values['thread_id'];
        }

        if (isset($values['events'])) {
            $values['events'] = array_values(array_unique((array) $values['events'], SORT_REGULAR));
        }

        if (array_key_exists('path_style', $values)) {
            $values['path_style'] = $this->boolean('path_style');
        }

        if (isset($values['host_fingerprint'])) {
            $values['host_fingerprint'] = rtrim((string) preg_replace('/\ASHA256:/', '', (string) $values['host_fingerprint']), '=');
        }

        $name = $this->name();

        if (! $this->replacesSecret() && ! $this->moved()) {
            $saved = Connections::saved($name) ?? [];

            foreach (Connections::SECRETS[$name] as $field) {
                if (array_key_exists($field, $this->rules())) {
                    $values[$field] = $saved[$field] ?? null;
                }
            }
        }

        // The sign-in belongs to the client, whatever its secret; another one needs its own.
        if ($name === 'google') {
            $saved = Connections::saved($name) ?? [];

            if (($saved['client_id'] ?? null) === ($values['client_id'] ?? '')) {
                $values += array_intersect_key($saved, array_flip(['refresh_token', 'account_id', 'account_email']));
            }
        }

        if ($name === 'mail' && blank($values['username'] ?? null)) {
            unset($values['password']);
        }

        return $values;
    }

    /** Whether a new secret was typed: it replaces every saved one, e.g. a key in place of a password. */
    private function replacesSecret(): bool
    {
        foreach (Connections::SECRETS[$this->name()] as $field) {
            if (filled($this->input($field))) {
                return true;
            }
        }

        return false;
    }

    /** Whether the saved secrets would go to another server or account. */
    private function moved(): bool
    {
        $saved = Connections::saved($this->name());

        if ($saved === null) {
            return false;
        }

        foreach (Connections::DESTINATIONS[$this->name()] as $field) {
            if (array_key_exists($field, $this->rules()) && (string) ($saved[$field] ?? '') !== $this->typed($field)) {
                return true;
            }
        }

        return false;
    }

    private function typed(string $field): string
    {
        $value = $this->input($field);
        $value = is_scalar($value) ? trim((string) $value) : '';

        return $field === 'host_fingerprint' ? rtrim((string) preg_replace('/\ASHA256:/', '', $value), '=') : $value;
    }

    private function name(): string
    {
        return (string) $this->route('connection');
    }

    /** Never this host, link-local or cloud metadata addresses. */
    private function reachable(string $attribute, mixed $value, Closure $fail): void
    {
        $value = is_string($value) ? $value : '';
        $host = $attribute === 'endpoint' ? parse_url($value, PHP_URL_HOST) : $value;

        try {
            // Shares are reached by IPv4 only (docs/adr/0084).
            StorageConnection::address((string) $host, ipv4: $this->name() === 'smb');
        } catch (Throwable) {
            $fail(__('This server cannot be found, or its address is not allowed.'));
        }
    }
}
