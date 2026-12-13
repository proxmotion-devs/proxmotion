<?php

declare(strict_types=1);

namespace App\Proxmox\Data;

/**
 * GET /nodes/{node}/disks/smart: smartctl's attributes of an ATA disk, or its
 * text output for NVMe and SAS disks (docs/adr/0059 §2). Only what the panel
 * shows is kept: the overall result and the temperature.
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
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        $health = is_string($data['health'] ?? null) && trim($data['health']) !== '' ? strtoupper(trim($data['health'])) : null;
        $attributes = is_array($data['attributes'] ?? null) ? $data['attributes'] : [];
        $text = is_string($data['text'] ?? null) ? $data['text'] : '';

        return new self($health, self::fromAttributes($attributes) ?? self::fromText($text));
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
