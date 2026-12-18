<?php

declare(strict_types=1);

namespace App\Support\Images;

/**
 * Removes metadata from PNG, JPEG and WebP files without decoding them
 * (docs/adr/0053): EXIF, XMP, IPTC and comments can carry the camera, the
 * place a photo was taken or its author. Colour profiles stay, so the image
 * looks the same. Only whole metadata blocks are dropped; the image data is
 * copied byte for byte.
 */
final class ImageMetadata
{
    private const string PNG_SIGNATURE = "\x89PNG\r\n\x1a\n";

    /** PNG chunks holding text or EXIF. */
    private const array PNG_DROPPED = ['tEXt', 'zTXt', 'iTXt', 'eXIf', 'tIME'];

    /**
     * JPEG markers holding EXIF/XMP (APP1), Ducky (APP12), IPTC (APP13) and comments
     * (COM). APP2 is dropped too unless it holds an ICC profile, which stays.
     */
    private const array JPEG_DROPPED = [0xE1, 0xEC, 0xED, 0xFE];

    private const string JPEG_ICC = "ICC_PROFILE\0";

    /** WebP chunks holding EXIF and XMP, and the VP8X flags announcing them. */
    private const array WEBP_DROPPED = ['EXIF', 'XMP '];

    private const int WEBP_FLAG_EXIF = 0x08;

    private const int WEBP_FLAG_XMP = 0x04;

    /**
     * The file without its metadata, or null when it is not a well-formed
     * file of the type.
     */
    public static function strip(string $bytes, string $type): ?string
    {
        return match ($type) {
            'image/png' => self::png($bytes),
            'image/jpeg' => self::jpeg($bytes),
            'image/webp' => self::webp($bytes),
            default => null,
        };
    }

    private static function png(string $bytes): ?string
    {
        if (! str_starts_with($bytes, self::PNG_SIGNATURE)) {
            return null;
        }

        $out = self::PNG_SIGNATURE;
        $offset = strlen(self::PNG_SIGNATURE);

        while ($offset + 12 <= strlen($bytes)) {
            $length = self::uint32be($bytes, $offset);
            $type = substr($bytes, $offset + 4, 4);
            // Length, type, data and CRC.
            $size = 12 + $length;

            if ($offset + $size > strlen($bytes)) {
                return null;
            }

            if (! in_array($type, self::PNG_DROPPED, true)) {
                $out .= substr($bytes, $offset, $size);
            }

            $offset += $size;

            if ($type === 'IEND') {
                return $out;
            }
        }

        return null;
    }

    private static function jpeg(string $bytes): ?string
    {
        if (! str_starts_with($bytes, "\xFF\xD8")) {
            return null;
        }

        $out = "\xFF\xD8";
        $offset = 2;
        $size = strlen($bytes);

        while ($offset + 2 <= $size) {
            if ($bytes[$offset] !== "\xFF") {
                return null;
            }

            $marker = ord($bytes[$offset + 1]);

            // Fill bytes before a marker.
            if ($marker === 0xFF) {
                $offset++;

                continue;
            }

            // End of image: anything after it (appended metadata, another file) is left out.
            if ($marker === 0xD9) {
                return $out."\xFF\xD9";
            }

            // Markers without a length: TEM and restart markers.
            if ($marker === 0x01 || ($marker >= 0xD0 && $marker <= 0xD7)) {
                $out .= substr($bytes, $offset, 2);
                $offset += 2;

                continue;
            }

            if ($offset + 4 > $size) {
                return null;
            }

            // Segment length, itself included.
            $length = (ord($bytes[$offset + 2]) << 8) | ord($bytes[$offset + 3]);

            if ($length < 2 || $offset + 2 + $length > $size) {
                return null;
            }

            $icc = $marker === 0xE2 && substr($bytes, $offset + 4, strlen(self::JPEG_ICC)) === self::JPEG_ICC;

            if (! in_array($marker, self::JPEG_DROPPED, true) && ($marker !== 0xE2 || $icc)) {
                $out .= substr($bytes, $offset, 2 + $length);
            }

            $offset += 2 + $length;

            // Start of scan: compressed data follows up to the next marker that is not
            // a stuffed 0xFF00 or a restart marker. Progressive files have several scans,
            // with more segments (and possibly metadata) between them.
            if ($marker === 0xDA) {
                $scan = $offset;

                while (true) {
                    $next = strpos($bytes, "\xFF", $scan);

                    // A file cut short in its scan holds no marker after it, so no metadata.
                    if ($next === false || $next + 1 >= $size) {
                        return $out.substr($bytes, $offset);
                    }

                    $following = ord($bytes[$next + 1]);

                    if ($following === 0x00 || $following === 0xFF || ($following >= 0xD0 && $following <= 0xD7)) {
                        $scan = $next + 1;

                        continue;
                    }

                    break;
                }

                $out .= substr($bytes, $offset, $next - $offset);
                $offset = $next;
            }
        }

        return null;
    }

    private static function webp(string $bytes): ?string
    {
        if (strlen($bytes) < 12 || ! str_starts_with($bytes, 'RIFF') || substr($bytes, 8, 4) !== 'WEBP') {
            return null;
        }

        $chunks = '';
        $offset = 12;

        while ($offset + 8 <= strlen($bytes)) {
            $type = substr($bytes, $offset, 4);
            $length = self::uint32le($bytes, $offset + 4);
            // Chunks are padded to an even length.
            $size = 8 + $length + ($length % 2);

            if ($offset + 8 + $length > strlen($bytes)) {
                return null;
            }

            $chunk = substr($bytes, $offset, $size);

            if ($type === 'VP8X' && $length >= 1) {
                $flags = ord($chunk[8]) & ~(self::WEBP_FLAG_EXIF | self::WEBP_FLAG_XMP);
                $chunk[8] = chr($flags);
            }

            if (! in_array($type, self::WEBP_DROPPED, true)) {
                $chunks .= $chunk;
            }

            $offset += $size;
        }

        if ($chunks === '') {
            return null;
        }

        return 'RIFF'.pack('V', 4 + strlen($chunks)).'WEBP'.$chunks;
    }

    private static function uint32be(string $bytes, int $offset): int
    {
        /** @var array{1: int} $value */
        $value = unpack('N', $bytes, $offset);

        return $value[1];
    }

    private static function uint32le(string $bytes, int $offset): int
    {
        /** @var array{1: int} $value */
        $value = unpack('V', $bytes, $offset);

        return $value[1];
    }
}
