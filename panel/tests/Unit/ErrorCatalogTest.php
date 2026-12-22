<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Domain\Errors\ErrorCatalog;
use App\Domain\Errors\ErrorCode;
use PHPUnit\Framework\TestCase;

/**
 * Every error has an explanation and steps, in English and Turkish, that use
 * only parameters the error carries (docs/adr/0073 §3).
 */
class ErrorCatalogTest extends TestCase
{
    public function test_every_code_is_explained_and_translated(): void
    {
        /** @var array<string, string> $turkish */
        $turkish = json_decode((string) file_get_contents(__DIR__.'/../../lang/tr.json'), true, flags: JSON_THROW_ON_ERROR);

        foreach (ErrorCode::cases() as $code) {
            $entry = ErrorCatalog::entry($code);
            $this->assertNotEmpty($entry['steps'], $code->value);

            foreach ([$entry['title'], $entry['explanation'], ...$entry['steps']] as $text) {
                $this->assertArrayHasKey($text, $turkish, $code->value);
                $this->assertSame($this->placeholders($text), $this->placeholders($turkish[$text]), $text);
                $this->assertSame([], array_diff($this->placeholders($text), $code->parameters()), $text);
            }
        }
    }

    public function test_guides_and_help_sections_exist(): void
    {
        $help = (string) file_get_contents(__DIR__.'/../../themes/default/pages/admin/Help.vue');

        foreach (ErrorCode::cases() as $code) {
            $entry = ErrorCatalog::entry($code);

            if ($entry['guide'] !== null) {
                $this->assertFileExists(__DIR__.'/../../../'.$entry['guide'], $code->value);
            }

            if ($entry['help'] !== null) {
                $this->assertStringContainsString('id="'.$entry['help'].'"', $help, $code->value);
            }
        }
    }

    /**
     * @return list<string>
     */
    private function placeholders(string $text): array
    {
        preg_match_all('/(?<!\w):([a-z_]+)/', $text, $matches);
        $names = array_unique($matches[1]);
        sort($names);

        return $names;
    }
}
