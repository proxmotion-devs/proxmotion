<?php

namespace Tests\Feature\Infrastructure;

use App\Enums\KernelFamily;
use App\Enums\OsFamily;
use App\Models\OperatingSystem;
use App\Models\OsTemplate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Systems named like a well-known distribution get its os-release ID and
 * their templates its family; others keep their slug.
 */
class WellKnownSystemSlugsMigrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_slugs_made_from_names_become_os_release_ids_unless_taken()
    {
        $template = function (string $slug, string $name): OsTemplate {
            $system = OperatingSystem::query()->forceCreate(['slug' => $slug, 'name' => $name, 'kernel_family' => KernelFamily::Linux]);

            return OsTemplate::factory()->create(['operating_system_version_id' => $system->versions()->create(['version' => '9'])->id]);
        };

        $rocky = $template('rocky-linux', 'Rocky Linux');
        $oracle = $template('oracle-linux', 'Oracle Linux');
        $template('ol', 'Oracle Linux (new)');
        $mine = $template('my-os', 'My OS');
        $this->assertSame(OsFamily::Other, $rocky->family);

        (require database_path('migrations/2026_12_15_000001_use_os_release_ids_for_well_known_systems.php'))->up();

        $this->assertSame(['rocky', 'oracle-linux', 'ol', 'my-os'], DB::table('operating_systems')->orderBy('id')->pluck('slug')->all());
        $this->assertSame(['rocky', OsFamily::Rhel], [$rocky->fresh()->distribution, $rocky->fresh()->family]);
        $this->assertSame(['oracle-linux', OsFamily::Other], [$oracle->fresh()->distribution, $oracle->fresh()->family], 'ol is taken.');
        $this->assertSame('my-os', $mine->fresh()->distribution);
    }
}
