<?php

declare(strict_types=1);

namespace App\Domain\Extensions;

/**
 * One request an extension may send to its device, as its manifest declares it and
 * the administrator approved it: "GET /redfish/v1/*" (docs/adr/0109 §3).
 *
 * `*` in the path stands for anything but a query; in a query for one value.
 * A POST names its path exactly, so nothing unexpected can be changed on a device.
 */
final readonly class AllowedRequest
{
    private function __construct(public string $method, public string $pattern) {}

    public static function parse(string $rule): ?self
    {
        if (preg_match('~\A(GET|POST) (/[A-Za-z0-9._\~!$&\'()+,;=:@%/?*-]*)\z~', $rule, $m) !== 1 || ! self::safe($m[2]) || substr_count($m[2], '?') > 1) {
            return null;
        }

        return $m[1] === 'POST' && str_contains($m[2], '*') ? null : new self($m[1], $m[2]);
    }

    public function allows(string $method, string $target): bool
    {
        if ($method !== $this->method || ! self::safe($target)) {
            return false;
        }
        $parts = explode('?', $this->pattern, 2);
        $path = $parts[0];
        $query = $parts[1] ?? null;
        $regex = str_replace('\*', '[^?#]*', preg_quote($path, '~'));
        if ($query !== null) {
            $regex .= '\?'.str_replace('\*', '[^&?#]*', preg_quote($query, '~'));
        }

        return preg_match('~\A'.$regex.'\z~', $target) === 1;
    }

    /** No way out of the allowed path: no dot segments, encoded slashes or control characters. */
    private static function safe(string $target): bool
    {
        $path = explode('?', $target, 2)[0];

        return strlen($target) <= 2000 && str_starts_with($target, '/') && ! str_starts_with($target, '//')
            && preg_match('/[^\x21-\x7E]|[\\\\#]/', $target) !== 1
            && preg_match('/%(2e|2f|5c|0|1|7f)/i', $path) !== 1
            && preg_match('~(\A|/)\.\.?(/|;|\z)~', $path) !== 1;
    }
}
