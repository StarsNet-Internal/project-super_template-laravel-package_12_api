<?php

namespace StarsNet\Project\TcgBid\App\Console\Commands;

use StarsNet\Project\TcgBid\App\Cardbase\CatalogSync;
use StarsNet\Project\TcgBid\App\Cardbase\PartnerException;
use Illuminate\Console\Command;

class CardbaseSyncLots extends Command
{
    protected $signature = 'tcg-bid:cardbase:sync-lots {--full : Page the whole catalog instead of the saved cursor}';

    protected $description = 'Link Cardbase lots by external id and refresh public prices';

    public function handle(CatalogSync $sync): int
    {
        try {
            $result = $sync->run((bool) $this->option('full'));
        } catch (PartnerException $error) {
            $this->error($error->getMessage());

            return 1;
        }

        if ($result['reason'] === 'not_configured') {
            $this->comment('Cardbase API key is not configured');

            return 0;
        }

        $this->info(sprintf(
            'linked %d, refreshed %d, skipped %d',
            $result['linked'],
            $result['refreshed'],
            $result['skipped']
        ));

        return 0;
    }
}
