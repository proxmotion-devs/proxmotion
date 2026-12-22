<?php

declare(strict_types=1);

namespace Tests\Unit\Backups;

use App\Domain\Backups\ResumableHash;
use ArrayObject;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class ResumableHashTest extends TestCase
{
    public function test_a_saved_hash_goes_on_where_it_stopped(): void
    {
        $hash = ResumableHash::load(null);
        hash_update($hash, 'hel');
        $hash = ResumableHash::load(ResumableHash::save($hash));
        hash_update($hash, 'lo');

        $this->assertSame(hash('sha256', 'hello'), hash_final($hash));
    }

    public function test_no_other_object_is_ever_loaded(): void
    {
        $this->expectException(RuntimeException::class);
        ResumableHash::load(base64_encode(serialize(new ArrayObject(['x']))));
    }
}
