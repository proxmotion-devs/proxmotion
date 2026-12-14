<?php

declare(strict_types=1);

use App\Support\ThemeBuild;

it('selects registered builds and recovers from missing or incompatible themes', function () {
    $public = sys_get_temp_dir().'/theme-'.bin2hex(random_bytes(8));
    $path = $public.'/build/themes/demo';
    mkdir($path, 0700, true);

    try {
        file_put_contents($path.'/theme.json', '{"id":"demo","api":"1.0"}');
        expect(ThemeBuild::directory('demo', $public))->toBe('build');
        file_put_contents($path.'/manifest.json', '{}');
        expect(ThemeBuild::directory('demo', $public))->toBe('build/themes/demo')
            ->and(ThemeBuild::directory('default', $public))->toBe('build')
            ->and(ThemeBuild::directory('../demo', $public))->toBe('build')
            ->and(ThemeBuild::directory('missing', $public))->toBe('build');

        file_put_contents($path.'/theme.json', '{"id":"demo","api":"2.0"}');
        expect(ThemeBuild::directory('demo', $public))->toBe('build');
    } finally {
        foreach (glob($path.'/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($path);
        rmdir($public.'/build/themes');
        rmdir($public.'/build');
        rmdir($public);
    }
});
