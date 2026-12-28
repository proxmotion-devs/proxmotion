<?php

declare(strict_types=1);

namespace App\Proxmox\Data;

/**
 * GET /nodes/{node}/disks/smart: smartctl's attributes of an ATA disk, or its
 * text output for NVMe and SAS disks (docs/adr/0059 §2). Only what the panel
 * shows is kept: the overall result, the temperature and a few counters
 * (docs/adr/0101). A counter the disk does not report is left out, never 0.
 *
 * @phpstan-type SmartDetails array{power_on_hours?: int, power_cycles?: int, written_bytes?: int, reallocated_sectors?: int, pending_sectors?: int, uncorrectable_errors?: int, spare_percent?: int}
 */
final readonly class DiskSmart
{
    /** Temperatures outside this range are read errors, not heat. */
    private const int MIN_CELSIUS = 1;

    private const int MAX_CELSIUS = 120;

    /** ATA attributes that hold the temperature, best first. */
    private const array ATA_TEMPERATURE = ['Temperature_Celsius', 'Temperature_Internal', 'Airflow_Temperature_Cel', 'Drive_Temperature'];

    /** Their attribute numbers, for disks whose names smartctl does not know. */
    private const array ATA_TEMPERATURE_IDS = ['194', '190'];

    public function __construct(
        public ?string $health,
        public ?int $temperatureCelsius,
        /** @var SmartDetails */
        public array $details = [],
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        $health = is_string($data['health'] ?? null) && trim($data['health']) !== '' ? strtoupper(trim($data['health'])) : null;
        $attributes = is_array($data['attributes'] ?? null) ? $data['attributes'] : [];
        $text = is_string($data['text'] ?? null) ? $data['text'] : '';

        return new self($health, self::fromAttributes($attributes) ?? self::fromText($text), self::attributeDetails($attributes) + self::textDetails($text));
    }

    /**
     * ATA counters by attribute number. Written data is left out: the unit of
     * its raw value differs per manufacturer.
     *
     * @param  array<mixed>  $attributes
     * @return SmartDetails
     */
    private static function attributeDetails(array $attributes): array
    {
        $raw = [];

        foreach ($attributes as $attribute) {
            if (is_array($attribute) && is_scalar($attribute['id'] ?? null) && is_scalar($attribute['raw'] ?? null)
                && preg_match('/^\s*(\d{1,18})/', (string) $attribute['raw'], $match) === 1) {
                $raw[(int) trim((string) $attribute['id'])] ??= (int) $match[1];
            }
        }

        $details = [];

        if (isset($raw[9])) {
            // Some disks pack minutes or milliseconds above the lowest 32 bits.
            $details['power_on_hours'] = $raw[9] & 0xFFFFFFFF;
        }
        if (isset($raw[12])) {
            $details['power_cycles'] = $raw[12];
        }
        if (isset($raw[5])) {
            $details['reallocated_sectors'] = $raw[5];
        }
        if (isset($raw[197])) {
            $details['pending_sectors'] = $raw[197];
        }
        if (isset($raw[198])) {
            $details['uncorrectable_errors'] = $raw[198];
        }

        return $details;
    }

    /**
     * NVMe: smartctl's health log. SAS: its power-on time and grown defects.
     *
     * @return SmartDetails
     */
    private static function textDetails(string $text): array
    {
        $number = static fn (string $pattern): ?int => preg_match($pattern, $text, $match) === 1
            ? (int) preg_replace('/\D/', '', $match[1])
            : null;
        // One data unit is 1000 blocks of 512 bytes.
        $units = $number('/^\s*Data Units Written:\s+([\d.,\x{2019}\x{00A0}\x{202F}]+)/mu');

        return array_filter([
            'power_on_hours' => $number('/^\s*Power On Hours:\s+([\d.,]+)/mi') ?? $number('/^\s*Accumulated power on time, hours:minutes\s+(\d+)/mi'),
            'power_cycles' => $number('/^\s*Power Cycles:\s+([\d.,]+)/mi'),
            'written_bytes' => $units === null || $units > intdiv(PHP_INT_MAX, 512_000) ? null : $units * 512_000,
            'reallocated_sectors' => $number('/^\s*Elements in grown defect list:\s+(\d+)/mi'),
            'uncorrectable_errors' => $number('/^\s*Media and Data Integrity Errors:\s+([\d.,]+)/mi'),
            'spare_percent' => $number('/^\s*Available Spare:\s+(\d+)%/mi'),
        ], static fn (?int $value): bool => $value !== null);
    }

    /**
     * @param  array<mixed>  $attributes
     */
    private static function fromAttributes(array $attributes): ?int
    {
        $byName = [];

        foreach ($attributes as $attribute) {
            if (! is_array($attribute)) {
                continue;
            }

            $name = is_scalar($attribute['name'] ?? null) ? (string) $attribute['name'] : '';
            $id = is_scalar($attribute['id'] ?? null) ? ltrim(trim((string) $attribute['id']), '0') : '';
            $celsius = self::raw($attribute['raw'] ?? null);

            if ($celsius !== null) {
                $byName[$name] ??= $celsius;
                $byName["#{$id}"] ??= $celsius;
            }
        }

        foreach (self::ATA_TEMPERATURE as $name) {
            if (isset($byName[$name])) {
                return $byName[$name];
            }
        }

        foreach (self::ATA_TEMPERATURE_IDS as $id) {
            if (isset($byName["#{$id}"])) {
                return $byName["#{$id}"];
            }
        }

        return null;
    }

    /**
     * NVMe: "Temperature:  38 Celsius", else the first "Temperature Sensor N:
     * 40 Celsius"; SAS: "Current Drive Temperature:  34 C".
     */
    private static function fromText(string $text): ?int
    {
        $patterns = [
            '/^\s*Temperature:\s+(\d+)\s*(?:Celsius|C)\b/mi',
            '/^\s*Current Drive Temperature:\s+(\d+)\s*(?:Celsius|C)\b/mi',
            '/^\s*Temperature Sensor \d+:\s+(\d+)\s*(?:Celsius|C)\b/mi',
        ];

        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $text, $match) === 1 && ($celsius = self::celsius((int) $match[1])) !== null) {
                return $celsius;
            }
        }

        return null;
    }

    /**
     * The raw value is "35", "35 (Min/Max 21/45)" or, on some disks, several
     * temperatures packed into one number whose lowest byte is the current one.
     */
    private static function raw(mixed $raw): ?int
    {
        if (! is_scalar($raw) || preg_match('/^\s*(\d+)/', (string) $raw, $match) !== 1) {
            return null;
        }

        $value = (int) $match[1];

        return self::celsius($value > 255 ? $value & 0xFF : $value);
    }

    private static function celsius(int $value): ?int
    {
        return $value >= self::MIN_CELSIUS && $value <= self::MAX_CELSIUS ? $value : null;
    }
}
