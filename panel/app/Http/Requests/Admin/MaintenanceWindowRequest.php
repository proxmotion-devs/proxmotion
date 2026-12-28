<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Enums\Permission;
use App\Models\BulkOperation;
use App\Models\Node;
use App\Support\Time\PanelTime;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Http\FormRequest;

/** A planned maintenance of a node, in the panel's time zone (docs/adr/0100). */
final class MaintenanceWindowRequest extends FormRequest
{
    private const string FORMAT = 'Y-m-d\TH:i';

    /** @var array<string, CarbonImmutable> */
    private array $times = [];

    public function authorize(): bool
    {
        return ! $this->boolean('evacuate') || $this->user()?->hasPermission(Permission::NodesEvacuate) === true;
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        $time = ['bail', 'string', 'date_format:'.self::FORMAT, $this->future(...)];

        return [
            'node' => ['required', 'uuid', function (string $attribute, string $value, Closure $fail): void {
                if (! $this->nodes($value)->exists()) {
                    $fail(__('Choose a node.'));
                }
            }],
            'starts_at' => ['nullable', ...$time],
            'ends_at' => ['required', ...$time],
            'reason' => ['nullable', 'string', 'max:500'],
            'evacuate' => ['required', 'boolean'],
            'concurrency' => ['required', 'integer', 'min:1', 'max:'.BulkOperation::MAX_CONCURRENCY],
            'auto_finish' => ['required', 'boolean'],
        ];
    }

    public function after(): Closure
    {
        return function (Validator $validator): void {
            if ($validator->errors()->isEmpty() && isset($this->times['starts_at']) && $this->endsAt()->lte($this->times['starts_at'])) {
                $validator->errors()->add('ends_at', __('The end must be after the beginning.'));
            }
        };
    }

    public function node(): Node
    {
        return $this->nodes($this->string('node')->toString())->sole();
    }

    public function startsAt(): ?CarbonImmutable
    {
        return $this->times['starts_at'] ?? null;
    }

    public function endsAt(): CarbonImmutable
    {
        return $this->times['ends_at'];
    }

    /** @return Builder<Node> */
    private function nodes(string $uuid): Builder
    {
        return Node::query()->inScope()->where('uuid', $uuid)->whereHas('cluster', fn ($query) => $query->whereNull('deleted_at'));
    }

    private function future(string $attribute, string $value, Closure $fail): void
    {
        $local = CarbonImmutable::createFromFormat('!'.self::FORMAT, $value, PanelTime::zone());

        // A skipped hour at the start of daylight saving time would roll forward.
        if ($local === null || $local->format(self::FORMAT) !== $value || ! $local->isAfter(now())) {
            $fail(__('Choose a future time in the panel time zone.'));

            return;
        }

        $this->times[$attribute] = $local;
    }
}
