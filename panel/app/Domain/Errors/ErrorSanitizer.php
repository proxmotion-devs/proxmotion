<?php

declare(strict_types=1);

namespace App\Domain\Errors;

/**
 * Removes what must never reach the error center (docs/adr/0073 §4) and
 * shortens the rest. A second line of defence: adapters already pass on
 * messages only, never request bodies, headers, inputs or outputs.
 */
final class ErrorSanitizer
{
    public const int SAMPLE_BYTES = 4096;

    private const string REMOVED = '[removed]';

    public static function text(string $text, int $bytes): string
    {
        // Cut first with room to spare, so a huge message costs no time in the patterns.
        $text = mb_scrub(substr($text, 0, $bytes * 4), 'UTF-8');
        $text = (string) preg_replace('/[^\P{C}\n\t]+/u', '', $text);

        $text = (string) preg_replace([
            // Keys and certificates.
            '/-----BEGIN [A-Z0-9 ]+-----.*?(-----END [A-Z0-9 ]+-----|\z)/s',
            // Proxmox tokens and tickets, panel and webhook secrets, bearer and basic credentials.
            '/PVEAPIToken\s*=\s*\S+/i',
            '/(?<=[\w.-])![\w.-]+\s*[=:]\s*[^\s"\',;]+/',
            '/\bPVE(?:VNC|Auth)?[A-Z]*:[^\s"\']+/',
            '/\b(?:Bearer|Basic)\s+[A-Za-z0-9+\/=._~|-]+/i',
            '/\b(?:whsec|pxm|sk|ghp|gho|ghs|github_pat)_[A-Za-z0-9_]+/',
            '/\bbase64:[A-Za-z0-9+\/=]{20,}/',
            '/\beyJ[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+(?:\.[A-Za-z0-9_-]+)?/',
            // $2y$ and $6$ password hashes.
            '/\$(?:2[aby]|5|6|y|argon2id?)\$[^\s"\']+/',
        ], self::REMOVED, $text);

        // Credentials and query strings of addresses.
        $text = (string) preg_replace('#\b([a-z][a-z0-9+.-]*://)[^/\s:@]*(?::[^/\s@]*)?@#i', '$1', $text);
        $text = (string) preg_replace('#(\b[a-z][a-z0-9+.-]*://[^\s?\#"\'<>]+)[?\#][^\s"\'<>]*#i', '$1', $text);

        // name=value, name: value, name => value and "name":"value" whose name says it is a secret.
        // Cookies, authorizations and passwords may hold spaces and semicolons: unquoted, they end with the line.
        $quoted = '"(?:[^"\\\\]|\\\\.)*"|\'(?:[^\'\\\\]|\\\\.)*\'';
        $text = (string) preg_replace([
            '/(["\']?[\w.-]*(?:passw(?:or)?d|passphrase|authorization|cookie)[\w.-]*["\']?\s*(?:=>|[=:])\s*)(?:(?:'.$quoted.')(?=\s*(?:[,}\])]|$))|[^\n]+)/im',
            '/(["\']?[\w.-]*(?:secret|token|ticket|api[_-]?key|private[_-]?key|app[_-]?key|signature|credential)[\w.-]*["\']?\s*(?:=>|[=:])\s*)(?:'.$quoted.'|[^\s,;&}\]]+)/i',
        ], '$1'.self::REMOVED, $text);

        return trim(mb_strcut($text, 0, $bytes, 'UTF-8'));
    }

    /**
     * The message without what differs between two occurrences of one error.
     */
    public static function normalize(string $text): string
    {
        return mb_strcut((string) preg_replace([
            '/\b[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}\b/i',
            '/\bUPID:\S+/',
            '/\b\d{4}-\d\d-\d\d[T ]\d\d:\d\d(?::\d\d)?(?:[.,]\d+)?(?:Z|[+-]\d\d:?\d\d)?/',
            '/\b(?:[0-9a-f]{2}:){5}[0-9a-f]{2}\b/i',
            '/\b(?:\d{1,3}\.){3}\d{1,3}(?:\/\d{1,2})?\b/',
            '/(?<![\w:])(?:[0-9a-f]{0,4}:){2,7}[0-9a-f]{0,4}(?![\w:])/i',
            '#(?<![\w/])(?:[A-Za-z]:)?(?:[\\\\/][\w.@+-]+){2,}#',
            '/\b[0-9a-f]{16,}\b/i',
            '/\d+/',
        ], ['<uuid>', '<upid>', '<time>', '<mac>', '<ip>', '<ip>', '<path>', '<hex>', '<n>'], $text), 0, 1000, 'UTF-8');
    }
}
