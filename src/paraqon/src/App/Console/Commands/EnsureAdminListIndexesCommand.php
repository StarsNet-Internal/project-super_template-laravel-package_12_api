<?php

namespace StarsNet\Project\Paraqon\App\Console\Commands;

use Illuminate\Console\Command;
use StarsNet\Project\Paraqon\App\Services\AdminCatalogListService;

class EnsureAdminListIndexesCommand extends Command
{
    protected $signature = 'paraqon:ensure-admin-list-indexes';
    protected $description = 'Create the Mongo and MySQL indexes used by the admin product, lot, and customer lists';

    public function handle(AdminCatalogListService $lists): int
    {
        $lists->ensureIndexes();
        $this->info('Admin list indexes are in place.');
        return self::SUCCESS;
    }
}
