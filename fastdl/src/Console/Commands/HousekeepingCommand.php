<?php

namespace GabeHirakawa\Fastdl\Console\Commands;

use GabeHirakawa\Fastdl\Services\RunService;
use Illuminate\Console\Command;

class HousekeepingCommand extends Command
{
    protected $signature = 'fastdl:housekeeping';

    protected $description = 'Fail FastDL syncs that stopped responding and prune old sync history.';

    public function handle(RunService $runs): int
    {
        $runs->housekeeping();

        return self::SUCCESS;
    }
}
