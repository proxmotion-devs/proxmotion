<?php

namespace Tests\Unit;

use App\Provisioning\Network\NetworkConfig;
use PHPUnit\Framework\TestCase;

/**
 * The IPv6 link-local address of a server's MAC in its anti-spoofing IP set:
 * the nftables firewall drops what the guest sends from it otherwise.
 */
class LinkLocalAddressTest extends TestCase
{
    public function test_it_is_the_eui64_address_of_the_mac()
    {
        // Seen on a Debian 13 guest (PVE 9.3.1): ip -6 addr shows this address.
        $this->assertSame('fe80::be24:11ff:fef4:c9b0', NetworkConfig::linkLocalAddress('bc:24:11:f4:c9:b0'));
        $this->assertSame('fe80::be24:11ff:feed:525d', NetworkConfig::linkLocalAddress('BC:24:11:ED:52:5D'));
        // The universal/local bit is flipped both ways.
        $this->assertSame('fe80::ff:fe00:1', NetworkConfig::linkLocalAddress('02:00:00:00:00:01'));
    }

    public function test_anything_but_a_mac_gives_none()
    {
        $this->assertNull(NetworkConfig::linkLocalAddress(null));
        $this->assertNull(NetworkConfig::linkLocalAddress(''));
        $this->assertNull(NetworkConfig::linkLocalAddress('bc:24:11:f4:c9'));
        $this->assertNull(NetworkConfig::linkLocalAddress('bc-24-11-f4-c9-b0'));
    }
}
