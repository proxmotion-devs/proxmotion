<?php

namespace Tests\Unit\Support;

use App\Support\Images\SvgSanitizer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** What stays of an uploaded SVG icon (docs/adr/0114). */
class SvgSanitizerTest extends TestCase
{
    private function svg(string $content, string $attributes = ''): string
    {
        return '<svg xmlns="http://www.w3.org/2000/svg" xmlns:xlink="http://www.w3.org/1999/xlink" viewBox="0 0 24 24"'.$attributes.'>'.$content.'</svg>';
    }

    public function test_a_drawing_stays_as_it_is()
    {
        $clean = (string) SvgSanitizer::clean('<?xml version="1.0"?>'.$this->svg(
            '<defs><linearGradient id="g"><stop offset="0" stop-color="#fff"/></linearGradient></defs><style>.a{fill:url(#g)}</style>'
            .'<g transform="translate(1 2)"><path class="a" d="M0 0h24v24z" fill="url(#g)"/></g><use xlink:href="#g"/>'));

        foreach (['viewBox="0 0 24 24"', '<linearGradient id="g">', '<style>.a{fill:url(#g)}</style>', 'd="M0 0h24v24z"', 'fill="url(#g)"', 'href="#g"', 'transform="translate(1 2)"'] as $kept) {
            $this->assertStringContainsString($kept, $clean);
        }
    }

    /** @return array<string, array{string}> */
    public static function active(): array
    {
        return [
            'script' => ['<script>alert(1)</script>'],
            'script of another prefix' => ['<x:script xmlns:x="http://www.w3.org/2000/svg">alert(1)</x:script>'],
            'event handler' => ['<rect width="1" height="1" onload="alert(1)"/>'],
            'foreign html' => ['<foreignObject><body xmlns="http://www.w3.org/1999/xhtml" onload="alert(1)"/></foreignObject>'],
            'link' => ['<a href="javascript:alert(1)"><rect width="1" height="1"/></a>'],
            'outside use' => ['<use href="https://evil.example.com/a.svg#alert"/>'],
            'image' => ['<image href="https://evil.example.com/alert.png"/>'],
            'animation' => ['<animate attributeName="href" to="javascript:alert(1)"/>'],
            'css import' => ['<style>@import "https://evil.example.com/alert.css";</style>'],
            'css url' => ['<rect style="fill:url(https://evil.example.com/alert)"/>'],
            'escaped css url' => ['<style>rect{fill:u\72l(https://evil.example.com/alert)}</style>'],
            'commented css url' => ['<style>rect{fill:url(/**/"//evil.example.com/alert")}</style>'],
            'comment' => ['<!-- alert -->'],
            'processing instruction' => ['<?xml-stylesheet href="https://evil.example.com/alert.css"?>'],
        ];
    }

    #[DataProvider('active')]
    public function test_everything_that_acts_or_loads_is_removed(string $content)
    {
        $clean = (string) SvgSanitizer::clean($this->svg($content.'<circle r="4"/>', ' onclick="alert(1)"'));

        $this->assertStringContainsString('<circle r="4"/>', $clean);
        $this->assertStringNotContainsString('alert', $clean);
        $this->assertStringNotContainsString('evil', $clean);
    }

    public function test_entities_are_neither_loaded_nor_expanded()
    {
        $clean = SvgSanitizer::clean('<!DOCTYPE svg [<!ENTITY f SYSTEM "file:///etc/passwd"><!ENTITY t "alert">]>'.$this->svg('<text x="1">&f;&t;</text>'));

        $this->assertStringNotContainsString('root:', (string) $clean);
        $this->assertStringNotContainsString('ENTITY', (string) $clean);
        $this->assertStringNotContainsString('alert', (string) $clean);
    }

    public function test_anything_else_is_refused()
    {
        foreach (['', 'text', '<html><svg/></html>', '<svg><rect/></svg>', $this->svg(''), $this->svg('<script>1</script>'), "\xff\xfe".$this->svg('<rect/>'), $this->svg(str_repeat('<g>', 300))] as $refused) {
            $this->assertNull(SvgSanitizer::clean($refused), substr($refused, 0, 60));
        }
    }
}
