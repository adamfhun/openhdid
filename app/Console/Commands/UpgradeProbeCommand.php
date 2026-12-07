<?php

namespace App\Console\Commands;

use App\System\UpgradeProbe;
use Illuminate\Console\Command;

/**
 * The read-only probes of the guided upgrade (UpgradeProbe), run by install.sh upgrade with the
 * new image against the installation before anything changes. One line per probe:
 * "probe <id> <0|1> <value>"; an unknown probe answers "unknown".
 */
class UpgradeProbeCommand extends Command
{
    protected $signature = 'hdid:upgrade-probe {probes* : Probe ids (api_key_mobile, audit_hot_days, demo_data, ids_template_quoted, pending_jobs, running_sync, valkey_used_memory)}';

    protected $description = 'Read-only checks of the guided upgrade (install.sh upgrade); one line per probe: probe <id> <0|1> <value>';

    public function handle(UpgradeProbe $probe): int
    {
        foreach ((array) $this->argument('probes') as $id) {
            $id = (string) $id;
            $known = array_key_exists($id, UpgradeProbe::PROBES);
            $result = $known ? $probe->probe($id) : ['active' => false, 'value' => 'unknown'];
            $this->line(sprintf('probe %s %d %s', preg_replace('/[^a-z0-9_]/', '', $id), $result['active'] ? 1 : 0, $result['value']));
        }

        return self::SUCCESS;
    }
}
