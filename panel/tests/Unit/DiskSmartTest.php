<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Proxmox\Data\DiskSmart;
use PHPUnit\Framework\TestCase;

/**
 * Temperatures from GET /nodes/{node}/disks/smart (docs/adr/0059 §2).
 */
class DiskSmartTest extends TestCase
{
    /**
     * @param  list<array<string, mixed>>  $attributes
     */
    private static function ata(array $attributes): DiskSmart
    {
        return DiskSmart::fromArray(['health' => 'passed', 'type' => 'ata', 'attributes' => $attributes]);
    }

    private static function text(string $text): DiskSmart
    {
        return DiskSmart::fromArray(['health' => 'PASSED', 'type' => 'text', 'text' => $text]);
    }

    public function test_sata_temperature_celsius()
    {
        $smart = self::ata([
            ['id' => '  9', 'name' => 'Power_On_Hours', 'raw' => '12000'],
            ['id' => '190', 'name' => 'Airflow_Temperature_Cel', 'raw' => '33'],
            ['id' => '194', 'name' => 'Temperature_Celsius', 'raw' => '35 (Min/Max 21/45)'],
        ]);

        $this->assertSame('PASSED', $smart->health);
        $this->assertSame(35, $smart->temperatureCelsius);
    }

    public function test_sata_falls_back_to_airflow_and_attribute_numbers()
    {
        $this->assertSame(33, self::ata([['id' => '190', 'name' => 'Airflow_Temperature_Cel', 'raw' => '33']])->temperatureCelsius);
        $this->assertSame(38, self::ata([['id' => '194', 'name' => 'Unknown_Attribute', 'raw' => '38']])->temperatureCelsius);
    }

    public function test_packed_raw_values_use_their_lowest_byte()
    {
        // 0x0000_2D00_1400_0024: current 36 °C in the lowest byte.
        $this->assertSame(36, self::ata([['id' => '194', 'name' => 'Temperature_Celsius', 'raw' => (string) 0x2D00140024]])->temperatureCelsius);
    }

    public function test_nvme_prefers_the_composite_temperature()
    {
        $this->assertSame(41, self::text("Temperature:                        41 Celsius\nTemperature Sensor 1:               41 Celsius\nTemperature Sensor 2:               47 Celsius\n")->temperatureCelsius);
    }

    public function test_nvme_falls_back_to_a_sensor()
    {
        $this->assertSame(44, self::text("Available Spare:   100%\nTemperature Sensor 1:               44 Celsius\n")->temperatureCelsius);
    }

    public function test_sas_drive_temperature()
    {
        $this->assertSame(34, self::text("Current Drive Temperature:     34 C\nDrive Trip Temperature:        65 C\n")->temperatureCelsius);
    }

    public function test_nothing_readable_is_null()
    {
        $this->assertNull(self::text("Warning Comp. Temperature Time:     0\n")->temperatureCelsius);
        $this->assertNull(self::ata([['id' => '194', 'name' => 'Temperature_Celsius', 'raw' => '0']])->temperatureCelsius);
        $this->assertNull(DiskSmart::fromArray([])->temperatureCelsius);
        $this->assertNull(DiskSmart::fromArray([])->health);
    }

    public function test_ata_counters_are_read_by_number_and_missing_ones_left_out()
    {
        $this->assertSame(['power_on_hours' => 100, 'pending_sectors' => 3], self::ata([
            ['id' => '  9', 'name' => 'Power_On_Hours', 'raw' => (string) ((7 << 32) + 100)],
            ['id' => '197', 'name' => 'Current_Pending_Sector', 'raw' => '3'],
            ['id' => '241', 'name' => 'Total_LBAs_Written', 'raw' => '999'],
        ])->details);
        $this->assertSame([], DiskSmart::fromArray([])->details);
    }

    public function test_nvme_and_sas_counters()
    {
        $this->assertSame([
            'power_on_hours' => 8760,
            'power_cycles' => 12,
            'written_bytes' => 2_000_000 * 512_000,
            'uncorrectable_errors' => 0,
            'spare_percent' => 100,
        ], self::text("Available Spare:                    100%\nAvailable Spare Threshold:          10%\nData Units Written:                 2,000,000 [1.02 TB]\nPower Cycles:                       12\nPower On Hours:                     8,760\nMedia and Data Integrity Errors:    0\n")->details);
        $this->assertSame(['power_on_hours' => 500, 'reallocated_sectors' => 4], self::text("Accumulated power on time, hours:minutes 500:12\nElements in grown defect list: 4\n")->details);
    }
}
