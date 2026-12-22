<?php

declare(strict_types=1);

namespace Tests\Unit\Backups;

use App\Domain\Backups\S3Export;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class S3TransportTest extends TestCase
{
    /** Guzzle checks the cURL options before it connects, so a fake client never sees a refused one. */
    public function test_guzzle_takes_the_options_and_connects_to_the_checked_address(): void
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $this->assertNotFalse($socket);
        $port = (int) substr((string) strrchr((string) stream_socket_get_name($socket, false), ':'), 1);
        fclose($socket);

        $this->expectException(ConnectException::class);
        $this->expectExceptionMessageMatches('/refused|connect/i');
        S3Export::transport('http', 's3.example.com', $port, '127.0.0.1')(new Request('GET', "http://s3.example.com:{$port}/"), [])->wait();
    }

    public function test_another_host_is_never_reached(): void
    {
        $this->expectException(RuntimeException::class);
        S3Export::transport('https', 's3.example.com', 443, '203.0.113.5')(new Request('GET', 'https://other.example.com/'), []);
    }
}
