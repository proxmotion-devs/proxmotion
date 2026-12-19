<?php

namespace Tests\Unit;

use App\Domain\Networking\AddressInput;
use App\Enums\IpVersion;
use App\Support\Network\Cidr;
use PHPUnit\Framework\TestCase;

class AddressInputTest extends TestCase
{
    private function v4(string $input, string $network = '203.0.113.0/24'): AddressInput
    {
        return AddressInput::parse($input, IpVersion::V4, Cidr::parse($network));
    }

    public function test_single_addresses_and_lists_with_any_separator()
    {
        $this->assertSame(
            ['203.0.113.1', '203.0.113.2', '203.0.113.3', '203.0.113.4'],
            $this->v4("203.0.113.1, 203.0.113.2;203.0.113.3\n203.0.113.4 203.0.113.1")->addresses,
        );
    }

    public function test_full_and_short_ranges()
    {
        $this->assertSame(['203.0.113.10', '203.0.113.11', '203.0.113.12'], $this->v4('203.0.113.10-203.0.113.12')->addresses);
        $this->assertSame(['203.0.113.10', '203.0.113.11', '203.0.113.12'], $this->v4('203.0.113.10-12')->addresses);
    }

    public function test_blocks_expand_to_every_address()
    {
        $this->assertSame(
            ['203.0.113.144', '203.0.113.145', '203.0.113.146', '203.0.113.147'],
            $this->v4('203.0.113.144/30')->addresses,
        );
    }

    public function test_problems_are_reported()
    {
        $input = $this->v4('203.0.113.5, 198.51.100.1, banana, 203.0.113.20-203.0.113.10');

        $this->assertSame(['203.0.113.5'], $input->addresses);
        $this->assertSame(['banana', '203.0.113.20-203.0.113.10'], $input->invalid);
        $this->assertSame(['198.51.100.1'], $input->outside);
    }

    public function test_ipv6_accepts_single_addresses_only()
    {
        $input = AddressInput::parse('2001:DB8:100::10, 2001:db8:100::11-12', IpVersion::V6, Cidr::parse('2001:db8:100::/64'));

        $this->assertSame(['2001:db8:100::10'], $input->addresses);
        $this->assertSame(['2001:db8:100::11-12'], $input->invalid);
    }

    public function test_ipv4_addresses_are_rejected_in_ipv6_pools()
    {
        $input = AddressInput::parse('203.0.113.5', IpVersion::V6, Cidr::parse('2001:db8:100::/64'));

        $this->assertSame([], $input->addresses);
        $this->assertSame(['203.0.113.5'], $input->invalid);
    }

    public function test_huge_inputs_are_refused()
    {
        $this->assertTrue($this->v4('198.18.0.0/20, 198.18.16.0/20', '198.18.0.0/15')->tooMany);
    }

    public function test_addresses_outside_the_network_are_kept_bounded_and_unique()
    {
        // Sixteen /20 blocks outside the pool: 65,536 addresses that are never stored.
        $blocks = implode(' ', array_map(fn (int $i) => "198.51.{$i}.0/20", range(0, 240, 16)));
        $parsed = AddressInput::parse("198.51.0.0 198.51.0.0 {$blocks} 203.0.113.10", IpVersion::V4, Cidr::parse('203.0.113.0/24'));

        $this->assertSame(['203.0.113.10'], $parsed->addresses);
        $this->assertFalse($parsed->tooMany);
        $this->assertCount(6, $parsed->outside);
        $this->assertSame($parsed->outside, array_values(array_unique($parsed->outside)));
        $this->assertSame('198.51.0.0', $parsed->outside[0]);
    }

    public function test_many_disjoint_outside_blocks_do_not_exhaust_cpu()
    {
        $blocks = [];
        for ($second = 0; $second < 32; $second++) {
            for ($third = 0; $third < 256; $third += 16) {
                $blocks[] = "10.{$second}.{$third}.0/20";
            }
        }

        $parsed = AddressInput::parse(implode(' ', $blocks).' 203.0.113.10', IpVersion::V4, Cidr::parse('203.0.113.0/24'));

        $this->assertSame(['203.0.113.10'], $parsed->addresses);
        $this->assertFalse($parsed->tooMany);
        $this->assertCount(6, $parsed->outside);
    }

    public function test_partially_overlapping_and_non_canonical_blocks_are_clamped_and_deduplicated()
    {
        // Many non-canonical tokens referencing the same /20 that only partially overlaps the /24 pool.
        $tokens = array_map(fn (int $host) => "203.0.112.{$host}/20", range(1, 250));
        $parsed = AddressInput::parse(implode(' ', $tokens), IpVersion::V4, Cidr::parse('203.0.113.0/24'));

        $this->assertCount(256, $parsed->addresses);
        $this->assertFalse($parsed->tooMany);
        $this->assertCount(6, $parsed->outside);
        $this->assertSame('203.0.112.0', $parsed->outside[0]);
    }
}
