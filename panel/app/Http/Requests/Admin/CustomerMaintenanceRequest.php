<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Support\Time\PanelTime;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Foundation\Http\FormRequest;

final class CustomerMaintenanceRequest extends FormRequest
{
    private const string FORMAT = 'Y-m-d\TH:i';

    private ?CarbonImmutable $until = null;

    /** @return array<string, list<string|Closure>> */
    public function rules(): array
    {
        return [
            'active' => ['required', 'boolean'],
            'message' => ['nullable', 'string', 'max:500'],
            'until' => ['bail', 'nullable', 'string', 'date_format:'.self::FORMAT,
                function (string $attribute, string $value, Closure $fail): void {
                    $local = CarbonImmutable::createFromFormat('!'.self::FORMAT, $value, PanelTime::zone());
                    // A skipped hour at the start of daylight saving time would roll forward.
                    if ($local === null || $local->format(self::FORMAT) !== $value || ! $local->isAfter(now())) {
                        $fail(__('Choose a future time in the panel time zone.'));

                        return;
                    }

                    $this->until = $local;
                },
            ],
        ];
    }

    public function until(): ?CarbonImmutable
    {
        return $this->until;
    }
}
