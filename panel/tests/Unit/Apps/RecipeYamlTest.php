<?php

declare(strict_types=1);

use App\Domain\Apps\RecipeYaml;
use Symfony\Component\Yaml\Exception\ParseException;

it('rejects scalar alias expansion exceeding the byte budget', function () {
    $chunk = str_repeat('a', 1024);
    $lines = ["anchor: &s \"{$chunk}\"", 'list:'];
    for ($i = 0; $i < 300; $i++) {
        $lines[] = '  - *s';
    }

    expect(fn () => RecipeYaml::parse(implode("\n", $lines)))
        ->toThrow(ParseException::class, 'bytes');
});

it('parses normal recipes within the byte budget', function () {
    $parsed = RecipeYaml::parse("slug: demo\nname: Demo\nitems:\n  - one\n  - two\n");

    expect($parsed)->toBe([
        'slug' => 'demo',
        'name' => 'Demo',
        'items' => ['one', 'two'],
    ]);
});
