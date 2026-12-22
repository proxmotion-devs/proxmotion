<?php

declare(strict_types=1);

namespace Tests\Concerns;

use Illuminate\Cache\ArrayStore;
use Illuminate\Support\Facades\Cache;

/**
 * A cache that gives numbers back as strings, as Redis does.
 */
trait ReadsNumbersAsStrings
{
    protected function useStringNumberCache(): void
    {
        Cache::extend('string-numbers', fn () => Cache::repository(new class extends ArrayStore
        {
            public function get($key)
            {
                $value = parent::get($key);

                return is_int($value) || is_float($value) ? (string) $value : $value;
            }
        }));
        config(['cache.stores.string-numbers' => ['driver' => 'string-numbers'], 'cache.default' => 'string-numbers']);
    }
}
