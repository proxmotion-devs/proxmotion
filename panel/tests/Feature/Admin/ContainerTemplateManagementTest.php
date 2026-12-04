<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Domain\Infrastructure\ContainerCatalog;
use App\Enums\KernelFamily;
use App\Models\ContainerArchive;
use App\Models\ContainerTemplate;
use App\Models\OperatingSystem;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\BuildsInfrastructure;
use Tests\TestCase;

class ContainerTemplateManagementTest extends TestCase
{
    use BuildsInfrastructure, RefreshDatabase;

    public function test_admin_can_manage_an_lxc_template_and_its_node_mappings(): void
    {
        $this->buildInfrastructure();
        $this->node->update(['lxc_provisioning_enabled' => true]);
        $storage = $this->node->storages()->forceCreate([
            'name' => 'local',
            'type' => 'dir',
            'content' => ['vztmpl'],
            'is_available' => true,
        ]);
        $first = ContainerArchive::query()->create([
            'storage_id' => $storage->id,
            'volume' => 'local:vztmpl/debian.tar.zst',
            'status' => ContainerArchive::AVAILABLE,
        ]);
        $second = ContainerArchive::query()->create([
            'storage_id' => $storage->id,
            'volume' => 'local:vztmpl/debian-new.tar.zst',
            'status' => ContainerArchive::AVAILABLE,
        ]);
        $debian = OperatingSystem::query()->create(['name' => 'Debian', 'kernel_family' => KernelFamily::Linux]);
        $version = $debian->versions()->create(['version' => '13']);
        $windows = OperatingSystem::query()->create(['name' => 'Windows', 'kernel_family' => KernelFamily::Windows]);
        $windowsVersion = $windows->versions()->create(['version' => '2025']);
        $freeBsd = OperatingSystem::query()->create(['name' => 'Storage appliance', 'kernel_family' => KernelFamily::FreeBsd]);
        $freeBsdVersion = $freeBsd->versions()->create(['version' => '14']);
        $payload = ['name' => 'Debian 13', 'operating_system_version_id' => $version->id, 'is_active' => true, 'archive_ids' => [$first->id]];
        $catalog = route('admin.os-templates.index', ['section' => 'lxc']);
        $this->actingAs(User::factory()->withTwoFactor()->create());

        $this->post(route('admin.container-templates.store'), [...$payload, 'operating_system_version_id' => $windowsVersion->id])
            ->assertSessionHasErrors('operating_system_version_id');
        $this->post(route('admin.container-templates.store'), [...$payload, 'operating_system_version_id' => $freeBsdVersion->id])
            ->assertSessionHasErrors('operating_system_version_id');
        $this->post(route('admin.container-templates.store'), [...$payload, 'archive_ids' => [$first->id, $second->id]])
            ->assertSessionHasErrors('archive_ids');
        $this->post(route('admin.container-templates.store'), $payload)->assertRedirect($catalog);
        $template = ContainerTemplate::query()->sole();
        $this->get($catalog)->assertInertia(fn (Assert $page) => $page->component('admin/os-templates/Index')
            ->where('section', 'lxc')
            ->where('containerTemplates.0.archive_ids', [$first->id])
            ->where('systems', fn ($systems) => collect($systems)->pluck('supports_lxc', 'name')->only(['Debian', 'Storage appliance', 'Windows'])->all()
                === ['Debian' => true, 'Storage appliance' => false, 'Windows' => false])
            ->has('containerArchives', 2));

        $options = app(ContainerCatalog::class);
        $this->getJson(route('admin.nodes.container-templates', $this->node))->assertExactJson([['value' => $template->uuid, 'label' => 'Debian 13']]);
        $this->assertSame($first->volume, $options->volume($this->node, $template->uuid));
        $template->update(['operating_system_version_id' => $freeBsdVersion->id]);
        $this->get($catalog)->assertInertia(fn (Assert $page) => $page->where('containerTemplates.0.operating_system_version_id', $freeBsdVersion->id)->etc());
        $this->getJson(route('admin.nodes.container-templates', $this->node))->assertExactJson([]);
        $this->assertNull($options->volume($this->node, $template->uuid));
        $this->put(route('admin.container-templates.update', $template), $payload)->assertRedirect($catalog);

        $this->delete(route('admin.operating-systems.versions.destroy', [$debian, $version]));
        $this->assertModelExists($version);
        $this->put(route('admin.operating-systems.update', $debian), ['name' => 'Debian', 'kernel_family' => 'windows'])->assertSessionHasErrors('kernel_family');

        $alma = OperatingSystem::query()->create(['name' => 'AlmaLinux', 'kernel_family' => KernelFamily::Linux])->versions()->create(['version' => '9']);
        $this->put(route('admin.container-templates.update', $template), [...$payload, 'name' => 'AlmaLinux 9', 'operating_system_version_id' => $alma->id])
            ->assertRedirect($catalog);
        $this->getJson(route('admin.nodes.container-templates', $this->node))->assertExactJson([['value' => $template->uuid, 'label' => 'AlmaLinux 9']]);

        $this->put(route('admin.container-templates.update', $template), [...$payload, 'is_active' => false, 'archive_ids' => [$second->id]])
            ->assertRedirect($catalog);
        $this->assertFalse($template->refresh()->is_active);
        $this->assertSame([$second->id], $template->archives()->get()->modelKeys());
        $this->delete(route('admin.container-templates.destroy', $template))->assertRedirect($catalog);
        $this->assertModelMissing($template);
        $this->assertModelExists($second);
        $this->assertDatabaseHas('audit_logs', ['action' => 'container_template.created']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'container_template.updated']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'container_template.deleted']);
    }
}
