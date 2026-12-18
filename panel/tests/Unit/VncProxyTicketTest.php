<?php

namespace Tests\Unit;

use App\Proxmox\Data\VncProxyTicket;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use UnexpectedValueException;

/**
 * The vncproxy answer is checked like termproxy's before it reaches the console proxy.
 */
class VncProxyTicketTest extends TestCase
{
    public function test_a_valid_answer_is_read()
    {
        $ticket = VncProxyTicket::fromApi(['port' => '5900', 'ticket' => 'PVEVNC:abc', 'password' => 'test-password']);

        $this->assertSame(5900, $ticket->port);
        $this->assertSame('PVEVNC:abc', $ticket->ticket);
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function invalid(): array
    {
        $valid = ['port' => 5900, 'ticket' => 'PVEVNC:abc', 'password' => 'test-password'];

        return [
            'port 0' => [[...$valid, 'port' => 0]],
            'port too high' => [[...$valid, 'port' => 65536]],
            'fractional port' => [[...$valid, 'port' => '5900.5']],
            'negative port' => [[...$valid, 'port' => -1]],
            'ticket with a line break' => [[...$valid, 'ticket' => "PVEVNC:abc\r\nX-Injected: 1"]],
            'password with a line break' => [[...$valid, 'password' => "test-password\n"]],
            'empty ticket' => [[...$valid, 'ticket' => '']],
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    #[DataProvider('invalid')]
    public function test_an_invalid_answer_is_refused(array $data)
    {
        $this->expectException(UnexpectedValueException::class);

        VncProxyTicket::fromApi($data);
    }
}
