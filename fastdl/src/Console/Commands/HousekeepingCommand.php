<?php

namespace GabeHirakawa\Fastdl\Console\Commands;

use GabeHirakawa\Fastdl\Services\RunService;
use Illuminate\Console\Command;

class HousekeepingCommand extends Command
{
    protected $signature = 'fastdl:housekeeping';

    protected $description = 'Fail FastDL syncs that stopped responding, prune old history and start scheduled syncs.';

    public function handle(RunService $runs): int
    {
        $runs->housekeeping();

        $started = $runs->startDue();
        if ($started > 0) {
            $this->info("Started $started scheduled FastDL sync(s).");
        }

        return self::SUCCESS;
    }
}
