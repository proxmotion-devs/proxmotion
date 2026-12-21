<?php

declare(strict_types=1);

namespace App\Domain\Installation;

use Illuminate\Support\Str;

final class ReleaseNotes
{
    public static function render(string $markdown): string
    {
        return Str::markdown($markdown, [
            'html_input' => 'strip',
            'allow_unsafe_links' => false,
        ]);
    }
}
