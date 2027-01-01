<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Domain\Installation\ComponentFeed;
use App\Domain\Installation\ProductNotices;
use App\Domain\Settings\PanelSettings;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

final class RefreshProductNotices implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 35;

    public int $uniqueFor = 900;

    public function __construct(public readonly string $product) {}

    public function uniqueId(): string
    {
        return $this->product;
    }

    public function handle(ComponentFeed $feed): void
    {
        if (PanelSettings::get('component_checks')) {
            ProductNotices::refresh($this->product, $feed);
        }
    }
}
