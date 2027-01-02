<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Domain\Errors\ErrorSanitizer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Nothing secret reaches the error center (docs/adr/0073 §4).
 */
class ErrorSanitizerTest extends TestCase
{
    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function secrets(): array
    {
        return [
            'proxmox token' => ['Authorization: PVEAPIToken=panel@pve!t=8d1f-SECRET', 'SECRET'],
            'proxmox ticket' => ['vncticket PVEVNC:65A1::SECRET== refused', 'SECRET'],
            'bearer' => ['sent Bearer SECRET.abc to it', 'SECRET'],
            'webhook secret' => ['key whsec_SECRET1234 refused', 'SECRET'],
            'billing api token' => ['rejected pmx_SECRET1234567890abcdef', 'SECRET'],
            'app key' => ['base64:SECRETSECRETSECRETSECRETSECRET=', 'SECRET'],
            'url credentials' => ['https://user:SECRET@example.com/x', 'SECRET'],
            'query string' => ['GET https://example.com/file?signature=SECRET&x=1 failed', 'SECRET'],
            'json field' => ['{"root_password":"SECRET word","ok":1}', 'SECRET'],
            'assignment' => ['DB_PASSWORD=SECRET', 'SECRET'],
            'later cookies' => ['Cookie: a=1; panel_session=SECRET', 'SECRET'],
            'quoted cookie' => ['Cookie: "a"; panel_session=SECRET', 'SECRET'],
            'password with spaces' => ['password: two; SECRET words', 'SECRET'],
            'bare proxmox token' => ['refused panel@pve!main=SECRET-1', 'SECRET'],
            'dumped array' => ["'password' => 'SECRET'", 'SECRET'],
            'private key' => ["-----BEGIN OPENSSH PRIVATE KEY-----\nSECRET\n-----END OPENSSH PRIVATE KEY-----", 'SECRET'],
            'cut private key' => ["-----BEGIN RSA PRIVATE KEY-----\nSECRET", 'SECRET'],
            'password hash' => ['root:$6$SECRET$abc:19000', 'SECRET'],
        ];
    }

    #[DataProvider('secrets')]
    public function test_secrets_are_removed(string $text, string $secret): void
    {
        $this->assertStringNotContainsString($secret, ErrorSanitizer::text($text, 4096));
    }

    public function test_text_is_bounded_valid_and_keeps_what_helps(): void
    {
        $this->assertSame("bridge 'vmbr9' does not exist", ErrorSanitizer::text("bridge 'vmbr9' does not exist", 4096));
        $this->assertStringContainsString('"node":"pve1"', ErrorSanitizer::text('{"password":"x y","node":"pve1"}', 4096));
        $this->assertLessThanOrEqual(10, strlen(ErrorSanitizer::text(str_repeat('ğ', 100), 10)));
        $this->assertTrue(mb_check_encoding(ErrorSanitizer::text("a\xff\x00b".str_repeat('ğ', 100), 10), 'UTF-8'));
    }

    public function test_messages_that_differ_in_volatile_parts_only_are_the_same(): void
    {
        $this->assertSame(
            ErrorSanitizer::normalize('Task UPID:pve1:0001:x: at 2026-12-22 10:00:01 for 192.0.2.4 (id 41) in /opt/a/b.php'),
            ErrorSanitizer::normalize('Task UPID:pve2:0002:y: at 2026-12-23 11:30:09 for 192.0.2.99 (id 7) in /srv/c/d.php'),
        );
        $this->assertNotSame(ErrorSanitizer::normalize('disk full'), ErrorSanitizer::normalize('disk gone'));
    }
}
