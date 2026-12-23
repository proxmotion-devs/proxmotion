<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Access\PanelNetworks;
use App\Domain\Settings\PanelSettings;
use App\Models\AuditLog;
use App\Support\Network\Cidr;
use Illuminate\Console\Command;

/**
 * The way back in for administrators the panel's own list of allowed
 * networks has locked out (docs/adr/0080).
 */
class ManagePanelNetworks extends Command
{
    protected $signature = 'panel:networks
        {--allow=* : An address or network the panel may be opened from as well}
        {--clear : Empty the list, so the panel opens from everywhere}';

    protected $description = 'Show or change the networks the panel may be opened from';

    public function handle(): int
    {
        /** @var list<string> $allow */
        $allow = array_values(array_map(strval(...), (array) $this->option('allow')));
        $clear = (bool) $this->option('clear');

        foreach ($allow as $entry) {
            if (! Cidr::isAddressOrNetwork($entry)) {
                $this->error("{$entry} is not an address or a network in CIDR notation.");

                return self::FAILURE;
            }
        }

        $current = PanelNetworks::list();

        if (! $clear && $current === [] && $allow !== []) {
            $this->info('The panel opens from everywhere already. Set the list on Panel settings → Security.');

            return self::SUCCESS;
        }

        if ($clear || $allow !== []) {
            $networks = $clear ? [] : $current;
            $networks = array_values(array_unique([...$networks, ...array_map(Cidr::canonical(...), $allow)]));
            $changes = PanelSettings::save(['panel_networks' => $networks]);

            if ($changes !== []) {
                AuditLog::record('settings.updated', null, null, ['changes' => $changes, 'via' => 'panel:networks']);
            }

            $current = $networks;
        }

        if ($current === []) {
            $this->info('The panel opens from everywhere.');
        } else {
            $this->info('The panel opens only from:');

            foreach ($current as $network) {
                $this->line("  {$network}");
            }
        }

        return self::SUCCESS;
    }
}
