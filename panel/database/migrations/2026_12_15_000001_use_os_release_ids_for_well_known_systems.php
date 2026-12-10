<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Operating systems named like a well-known distribution got a slug made from
 * the name ("Rocky Linux" → rocky-linux), so their templates had the family
 * `other` and API v1 named them so. New ones get the os-release ID; this gives
 * existing ones theirs, with the family their templates copy, unless another
 * system already has that ID. The mapping is fixed here on purpose.
 */
return new class extends Migration
{
    /** @var array<string, array{0: string, 1: string}> old slug => [os-release ID, family] */
    private const array SLUGS = [
        'linux-mint' => ['linuxmint', 'debian'],
        'kali-linux' => ['kali', 'debian'],
        'rocky-linux' => ['rocky', 'rhel'],
        'centos-stream' => ['centos', 'rhel'],
        'red-hat-enterprise-linux' => ['rhel', 'rhel'],
        'oracle-linux' => ['ol', 'rhel'],
        'arch-linux' => ['arch', 'arch'],
    ];

    public function up(): void
    {
        foreach (self::SLUGS as $old => [$id, $family]) {
            if (! DB::table('operating_systems')->where('slug', $old)->exists()
                || DB::table('operating_systems')->where('slug', $id)->exists()) {
                continue;
            }

            DB::transaction(function () use ($old, $id, $family) {
                DB::table('operating_systems')->where('slug', $old)->update(['slug' => $id]);
                DB::table('os_templates')->where('distribution', $old)->where('platform', '!=', 'windows')
                    ->update(['distribution' => $id, 'family' => $family]);
            });
        }
    }

    public function down(): void
    {
        // A data correction: the slugs made from names are not restored.
    }
};
