<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Enums\BulkOperationKind;
use App\Enums\PowerAction;
use App\Models\BulkOperation;
use App\Models\Node;
use App\Provisioning\Bulk\BulkSpec;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/** The plan of a bulk operation (GET) and its start (POST) take the same choices (docs/adr/0093). */
class BulkOperationRequest extends FormRequest
{
    /** Actions offered for many servers at once; cutting the power is not. */
    public const array ACTIONS = [PowerAction::Start, PowerAction::Shutdown, PowerAction::Reboot];

    protected function prepareForValidation(): void
    {
        $servers = $this->input('servers');

        // The page's address holds them in one parameter.
        if (is_string($servers)) {
            $this->merge(['servers' => $servers === '' ? [] : explode(',', $servers)]);
        }
    }

    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        $starts = $this->isMethod('POST');

        return [
            'kind' => ['required', Rule::enum(BulkOperationKind::class)],
            'action' => ['nullable', 'required_if:kind,power', Rule::enum(PowerAction::class)->only(self::ACTIONS)],
            'servers' => [$starts ? 'required' : 'nullable', 'array', 'list', 'max:'.BulkOperation::MAX_SERVERS],
            'servers.*' => ['required', 'uuid', 'distinct:ignore_case'],
            'target' => ['nullable', 'uuid'],
            'storage' => ['nullable', 'string', 'max:100'],
            'node' => ['nullable', 'uuid'],
            'source_storage' => ['nullable', 'string', 'max:100'],
            'routed_confirmed' => ['boolean'],
            ...($starts ? [
                'request_uuid' => ['required', 'uuid'],
                'concurrency' => ['required', 'integer', 'min:1', 'max:'.BulkOperation::MAX_CONCURRENCY],
                'maintenance' => ['boolean'],
                'confirmation' => ['nullable', 'string', 'max:100'],
            ] : []),
        ];
    }

    /** @return array<int, Closure> */
    public function after(): array
    {
        return [function ($validator): void {
            $phrase = Lang::string('I CONFIRM');

            if ($this->isMethod('POST') && $validator->errors()->isEmpty()
                && $this->string('action')->toString() !== PowerAction::Start->value
                && trim($this->string('confirmation')->toString()) !== $phrase) {
                $validator->errors()->add('confirmation', __('Type :phrase to confirm.', ['phrase' => $phrase]));
            }
        }];
    }

    public function spec(): BulkSpec
    {
        $kind = BulkOperationKind::from($this->string('kind')->toString());

        return new BulkSpec(
            kind: $kind,
            action: $kind === BulkOperationKind::Power ? PowerAction::from($this->string('action')->toString()) : null,
            target: $kind === BulkOperationKind::Move ? $this->node('target') : null,
            storage: $kind === BulkOperationKind::Power ? null : $this->text('storage'),
            routedConfirmed: $this->boolean('routed_confirmed'),
            sourceNode: $kind === BulkOperationKind::Power ? null : $this->node('node'),
            sourceStorage: $kind === BulkOperationKind::MoveDisk ? $this->text('source_storage') : null,
        );
    }

    /** @return list<string> */
    public function serverUuids(): array
    {
        return array_values(array_map(fn ($uuid) => Str::lower((string) $uuid), (array) $this->validated('servers', [])));
    }

    /** One outside the administrator's scope looks like one that does not exist. */
    private function node(string $key): ?Node
    {
        return $this->filled($key) ? Node::query()->inScope()->where('uuid', $this->string($key)->toString())->firstOrFail() : null;
    }

    private function text(string $key): ?string
    {
        return $this->filled($key) ? $this->string($key)->toString() : null;
    }
}
