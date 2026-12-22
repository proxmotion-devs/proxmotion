<?php

declare(strict_types=1);

namespace App\Domain\Errors;

use App\Domain\Audit\AuditSnapshot;
use App\Enums\Permission;
use App\Models\BillingSystem;
use App\Models\Cluster;
use App\Models\IpPool;
use App\Models\Node;
use App\Models\Server;
use App\Models\Task;
use App\Models\WebhookEndpoint;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Throwable;

/**
 * One failure as an adapter hands it to ErrorRecorder (docs/adr/0073 §1).
 * Everything in it is already sanitized: make() is the only way in, so it
 * can go to the database, the spool or a mail as it is.
 */
final readonly class ErrorEvent
{
    /**
     * @param  array<string, string>  $parameters
     * @param  array{subject_type: string|null, subject_uuid: string|null, subject_label: string|null, billing_system_id: int|null, location_id: int|null, cluster_id: int|null, node_id: int|null}  $subject
     */
    private function __construct(
        public string $uuid,
        public ErrorCode $code,
        public string $source,
        public ?string $operation,
        public ?string $summary,
        public ?string $sample,
        public array $parameters,
        public string $discriminator,
        public string $permission,
        public array $subject,
        public ?string $correlation,
        public ?string $key,
        public ?string $task,
        public ?string $stage,
        public string $release,
        public string $occurredAt,
        public bool $condition,
    ) {}

    /**
     * @param  array<string, string|int|float|null>  $parameters  only the names the catalog entry lists are kept
     * @param  Model|null  $about  the record it is about; null for the panel itself
     * @param  string  $discriminator  tells apart failures of the same code and record that need different fixes
     * @param  string|null  $key  the same for every observer of one failure
     * @param  bool  $condition  a state that lasts until it recovers: seeing it again is not a new occurrence
     * @param  array<string, string|int|float|null>  $phrase  the values of a message that is one of the panel's own sentences,
     *                                                        kept beside it so that each administrator reads it in their language
     */
    public static function make(
        ErrorCode $code,
        string $source,
        ?string $operation = null,
        ?Model $about = null,
        ?string $message = null,
        array $parameters = [],
        string $discriminator = '',
        ?string $correlation = null,
        ?string $key = null,
        ?Task $task = null,
        ?int $billingSystem = null,
        bool $condition = false,
        array $phrase = [],
    ): self {
        $snapshot = self::snapshot($about);
        $kept = [];

        if ($message !== null && $phrase !== []) {
            $kept['text'] = $message;

            foreach ($phrase as $name => $value) {
                $kept['text.'.$name] = ErrorSanitizer::text((string) $value, 200);
            }

            $message = self::phrase($kept);
        }

        $sample = $message === null ? null : ErrorSanitizer::text($message, ErrorSanitizer::SAMPLE_BYTES);

        foreach ($code->parameters() as $name) {
            $value = $parameters[$name] ?? null;
            $kept[$name] = $value === null || $value === '' ? '—' : ErrorSanitizer::text((string) $value, 200);
        }

        return new self(
            uuid: (string) Str::uuid(),
            code: $code,
            source: $source,
            operation: $operation === null ? null : Str::limit($operation, 117),
            summary: $sample === null ? null : Str::limit(strtok($sample, "\n") ?: $sample, 990),
            sample: $sample,
            parameters: $kept,
            // An unknown failure is told apart by what it says, without the values that change every time.
            discriminator: $discriminator.($code->groupsByMessage() && $sample !== null ? '|'.ErrorSanitizer::normalize($sample) : ''),
            permission: (self::permissionFor($about) ?? $code->permission())->value,
            subject: [
                'subject_type' => $about === null ? null : class_basename($about),
                'subject_uuid' => $snapshot['subject_uuid'] ?? ($about?->getKey() === null ? null : (string) $about->getKey()),
                'subject_label' => $snapshot['subject_label'],
                'billing_system_id' => $billingSystem ?? match (true) {
                    $about instanceof BillingSystem => $about->id,
                    $about instanceof WebhookEndpoint => $about->billing_system_id,
                    default => $snapshot['server_billing_system_id'],
                },
                'location_id' => $snapshot['location_id'],
                'cluster_id' => $snapshot['cluster_id'],
                'node_id' => $snapshot['node_id'],
            ],
            correlation: $correlation ?? ($task === null ? null : $task->uuid) ?? ErrorContext::correlation(),
            key: $key === null ? null : hash('sha256', $key),
            task: $task?->uuid,
            stage: $task?->stage,
            release: Str::limit((string) config('proxmotion.version'), 40, ''),
            occurredAt: now()->toIso8601String(),
            condition: $condition,
        );
    }

    /**
     * The panel's own sentence with its values, in the language of the request when asked for.
     *
     * @param  array<string, string>  $parameters
     */
    public static function phrase(array $parameters, bool $translate = false): ?string
    {
        if (! isset($parameters['text'])) {
            return null;
        }

        $values = [];

        foreach ($parameters as $name => $value) {
            if (str_starts_with($name, 'text.')) {
                $values[':'.substr($name, 5)] = $value;
            }
        }

        $text = $translate ? __($parameters['text']) : $parameters['text'];

        return strtr(is_string($text) ? $text : $parameters['text'], $values);
    }

    /**
     * The parameters of the catalog entry, without the sentence and its values.
     *
     * @param  array<string, string>  $parameters
     * @return array<string, string>
     */
    public static function named(array $parameters): array
    {
        return array_filter($parameters, fn (string $name): bool => $name !== 'text' && ! str_starts_with($name, 'text.'), ARRAY_FILTER_USE_KEY);
    }

    /**
     * Algorithm 1 (docs/adr/0073 §2): change the prefix with the inputs, or
     * old groups would be continued by different errors.
     */
    public function fingerprint(): string
    {
        return hash('sha256', implode("\x1f", [
            'v1', $this->code->value, $this->source, $this->operation ?? '',
            $this->subject['subject_type'] ?? '', $this->subject['subject_uuid'] ?? '',
            (string) $this->subject['billing_system_id'], $this->discriminator,
        ]));
    }

    public function occurredAt(): Carbon
    {
        return Carbon::parse($this->occurredAt);
    }

    public function toJson(): string
    {
        return json_encode([...get_object_vars($this), 'code' => $this->code->value], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    /**
     * A line of the spool; null when it is damaged.
     */
    public static function fromJson(string $line): ?self
    {
        $data = json_decode($line, true);

        if (! is_array($data) || ! is_string($data['code'] ?? null)) {
            return null;
        }

        try {
            return new self(...[...$data, 'code' => ErrorCode::from($data['code'])]);
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * The record and where it is. While the database is down, what the
     * loaded record says itself: an error must not depend on more.
     *
     * @return array{subject_uuid: string|null, subject_label: string|null, server_billing_system_id: int|null, location_id: int|null, cluster_id: int|null, node_id: int|null}
     */
    private static function snapshot(?Model $about): array
    {
        try {
            $snapshot = AuditSnapshot::subject($about);

            if ($about instanceof WebhookEndpoint) {
                $snapshot['subject_label'] = $about->billingSystem->name;
            }

            return $snapshot;
        } catch (Throwable) {
            $id = function (string $name) use ($about): ?int {
                $value = $about?->getAttribute($name);

                return is_numeric($value) ? (int) $value : null;
            };
            $text = function (string ...$names) use ($about): ?string {
                foreach ($names as $name) {
                    $value = $about?->getAttribute($name);

                    if (is_string($value) && $value !== '') {
                        return Str::limit($value, 250);
                    }
                }

                return null;
            };

            return [
                'subject_uuid' => $text('uuid'),
                'subject_label' => $text('hostname', 'name', 'label'),
                'server_billing_system_id' => $about instanceof Server ? $about->billing_system_id : null,
                'location_id' => $id('location_id'),
                'cluster_id' => $about instanceof Cluster ? $about->id : $id('cluster_id'),
                'node_id' => $about instanceof Node ? $about->id : $id('node_id'),
            ];
        }
    }

    private static function permissionFor(?Model $about): ?Permission
    {
        return match (true) {
            $about instanceof Server, $about instanceof Task => Permission::ServersView,
            $about instanceof Cluster => Permission::ClustersView,
            $about instanceof Node => Permission::NodesView,
            $about instanceof IpPool => Permission::IpPoolsView,
            $about instanceof BillingSystem, $about instanceof WebhookEndpoint => Permission::BillingView,
            default => null,
        };
    }
}
