<?php

declare(strict_types=1);

namespace App\Domain\Health;

use App\Domain\Installation\AgentClient;
use App\Domain\Installation\PanelUpdates;
use Throwable;

final class AgentHealthSource implements HealthSource
{
    public function __construct(private AgentClient $agent) {}

    public function checks(): array
    {
        // Native installs only.
        if (PanelUpdates::inContainer()) {
            return [];
        }

        try {
            $health = $this->agent->request('health.read');
            $checks = [new HealthCheck('host_agent', 'ok', 'Host agent is available.', 'No action required.')];
            foreach ($health['services'] ?? [] as $unit => $service) {
                $active = ($service['ActiveState'] ?? null) === 'active';
                $checks[] = new HealthCheck('host_'.$unit, $active ? 'ok' : 'critical', 'Host service :unit: :state; restarts: :restarts.', 'Inspect the service journal on the host.', ['unit' => $unit, 'state' => $service['ActiveState'] ?? 'unknown', 'restarts' => $service['NRestarts'] ?? 'unknown']);
            }

            return $checks;
        } catch (Throwable) {
            return [new HealthCheck('host_agent', 'unknown', 'Host agent is not installed.', 'Install the native agent with sudo bash install.sh --with-agent.', guide: 'docs/guides/native-install.md')];
        }
    }
}
