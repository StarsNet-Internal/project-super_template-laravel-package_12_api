<?php

namespace StarsNet\Project\TcgBid\App\Models;

use MongoDB\Laravel\Eloquent\Model;

/** Private proxy ceiling in HKD cents. This collection is not returned by lot details. */
class CardbaseBidCeiling extends Model
{
    protected $connection = 'mongodb';

    protected $collection = 'cardbase_bid_ceilings';

    protected $guarded = [];
}
