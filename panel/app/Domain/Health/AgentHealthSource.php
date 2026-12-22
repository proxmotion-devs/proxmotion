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
        $compose = PanelUpdates::inContainer();
        // The updater of a Compose install is optional, and nothing is missing without it.
        if ($compose && ! $this->agent->present()) {
            return [];
        }

        try {
            $health = $this->agent->request('health.read');
            $checks = [new HealthCheck('host_agent', 'ok', 'Host agent is available.', 'No action required.')];
            foreach ($health['services'] ?? [] as $unit => $service) {
                $active = ($service['ActiveState'] ?? null) === 'active';
                $checks[] = new HealthCheck('host_'.$unit, $active ? 'ok' : 'critical', 'Host service :unit: :state; restarts: :restarts.', $compose ? 'Read the container\'s log with docker compose logs.' : 'Inspect the service journal on the host.', ['unit' => $unit, 'state' => $service['ActiveState'] ?? 'unknown', 'restarts' => $service['NRestarts'] ?? 'unknown']);
            }

            return $checks;
        } catch (Throwable) {
            if ($compose) {
                return [new HealthCheck('host_agent', 'unknown', 'The updater container does not answer.', 'Read its log with docker compose logs updater.', guide: 'docs/guides/docker-install.md')];
            }

            return [new HealthCheck('host_agent', 'unknown', 'Host agent is not installed.', 'Install the native agent with sudo bash install.sh --with-agent.', guide: 'docs/guides/native-install.md')];
        }
    }
}
