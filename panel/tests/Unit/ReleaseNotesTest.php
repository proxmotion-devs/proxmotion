<?php

declare(strict_types=1);

use App\Domain\Installation\ReleaseNotes;

it('formats release Markdown and drops raw HTML and unsafe links', function (): void {
    $html = ReleaseNotes::render("# Proxmotion 1.0.7\n\n- **Fixed** updates\n\n[`previous`](1.0.6-beta.7.md)\n\n<b>Text only</b>\n\n<script>alert(1)</script>\n\n[Unsafe](javascript:alert%281%29)");

    expect($html)->toContain('<h1>Proxmotion 1.0.7</h1>', '<ul>', '<strong>Fixed</strong>', '<code>previous</code>', 'href="1.0.6-beta.7.md"', 'Text only')
        ->not->toContain('<b>', '<script', 'javascript:');
});
