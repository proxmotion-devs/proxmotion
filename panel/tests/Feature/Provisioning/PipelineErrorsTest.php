<?php

namespace Tests\Feature\Provisioning;

use App\Jobs\RunServerTask;
use App\Provisioning\Exceptions\ProvisioningException;
use App\Provisioning\ServerCreator;
use Illuminate\Database\UniqueConstraintViolationException;
use ReflectionMethod;
use RuntimeException;
use Tests\TestCase;

class PipelineErrorsTest extends TestCase
{
    private function messageFor(\Throwable $e): string
    {
        $method = new ReflectionMethod(RunServerTask::class, 'messageFor');
        $job = (new \ReflectionClass(RunServerTask::class))->newInstanceWithoutConstructor();

        return $method->invoke($job, $e);
    }

    public function test_a_provisioning_error_keeps_its_guidance_with_the_placeholders_filled_in()
    {
        $this->app->setLocale('tr');

        $this->assertSame(
            'Proxmox reports the VM on pve2 instead of pve1.',
            $this->messageFor(new ProvisioningException('Proxmox reports the VM on :node instead of :target.', ['node' => 'pve2', 'target' => 'pve1'])),
        );
        $this->assertSame('Unexpected error (RuntimeException). See the application log.', $this->messageFor(new RuntimeException('internal detail')));
    }

    public function test_two_orders_meeting_in_the_database_get_a_readable_error()
    {
        $recorded = new ReflectionMethod(ServerCreator::class, 'recorded');

        try {
            $recorded->invoke(null, fn () => throw new UniqueConstraintViolationException('sqlite', 'insert', [], new RuntimeException('UNIQUE constraint failed: servers.cluster_id, servers.vmid')));
            $this->fail('Expected an exception.');
        } catch (ProvisioningException $e) {
            $this->assertSame('Another order took the same service id or VMID at the same time. Try again.', $e->getMessage());
        }
    }
}
