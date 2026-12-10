<?php

namespace StarsNet\Project\TcgBid\App\Console\Commands;

use StarsNet\Project\TcgBid\App\Cardbase\EventPull;
use StarsNet\Project\TcgBid\App\Cardbase\PartnerException;
use Illuminate\Console\Command;

class CardbasePullEvents extends Command
{
    protected $signature = 'tcg-bid:cardbase:pull-events';

    protected $description = 'Backfill Cardbase events through the webhook applier';

    public function handle(EventPull $pull): int
    {
        try {
            $result = $pull->run();
        } catch (PartnerException $error) {
            $this->error($error->getMessage());

            return 1;
        }

        if ($result['reason'] === 'not_configured') {
            $this->comment('Cardbase API key is not configured');

            return 0;
        }
        if (!$result['ok']) {
            $this->error('Stopped at event cursor ' . $result['after_id']);

            return 1;
        }

        $this->info('applied ' . $result['applied'] . ', cursor ' . $result['after_id']);

        return 0;
    }
}
