<?php

declare(strict_types=1);

namespace Tests\Feature\Servers;

use App\Domain\Servers\GuestScripts;
use App\Http\Requests\Admin\ChangeResourcesRequest as AdminChange;
use App\Http\Requests\Admin\CustomScriptRequest;
use App\Http\Requests\Admin\GuestScriptRequest;
use App\Http\Requests\Api\V1\ChangeResourcesRequest as ApiChange;
use Illuminate\Support\Facades\Validator;
use Tests\TestCase;

class SharedRequestRulesTest extends TestCase
{
    public function test_resource_units_and_optional_overrides_keep_their_own_bounds(): void
    {
        $admin = (new AdminChange)->rules();
        $api = (new ApiChange)->rules();
        foreach ([
            ['disk_gib', 'disk_mib', 1, 65536, 1024],
            ['traffic_gb', 'traffic_bytes', 1, 10000000, 1000000000],
            ['cpu_cores', 'cpu_cores', 1, 512, 1],
            ['memory_mib', 'memory_mib', 128, 4194304, 1],
            ['port_speed_mbps', 'port_speed_mbps', 1, 400000, 1],
            ['ipv4_count', 'ipv4_count', 0, 64, 1],
            ['ipv6_count', 'ipv6_count', 0, 64, 1],
        ] as [$field, $override, $min, $max, $scale]) {
            foreach ([[$admin[$field], $min, $max], [$api['resources.'.$override], $field === 'disk_gib' ? $scale : $min, $max * $scale]] as [$rules, $lower, $upper]) {
                $valid = fn (int $value): bool => Validator::make(['value' => $value], ['value' => $rules])->passes();
                $this->assertTrue($valid($lower), $field);
                $this->assertTrue($valid($upper), $field);
                $this->assertFalse($valid($lower - 1), $field);
                $this->assertFalse($valid($upper + 1), $field);
            }
        }
        $this->assertTrue(Validator::make([], $api)->passes());
        $this->assertTrue(Validator::make([], $admin)->errors()->has('cpu_cores'));
    }

    public function test_both_script_forms_count_bytes_after_normalizing_line_endings(): void
    {
        $line = str_repeat('a', GuestScripts::MAX_SCRIPT_BYTES - 1);
        foreach ([new GuestScriptRequest, new CustomScriptRequest] as $request) {
            $request->merge(['script' => $line."\r\n"]);
            $rules = ['script' => $request->rules()['script']];
            $this->assertSame($line."\n", $request->script());
            $this->assertTrue(Validator::make($request->all(), $rules)->passes());
            $request->merge(['script' => $line.'é']);
            $this->assertTrue(Validator::make($request->all(), $rules)->fails());
        }
    }
}
