<?php

namespace StarsNet\Project\TcgBid\App\Models;

use MongoDB\Laravel\Eloquent\Model;

/** Saved Cardbase poll cursors. `lots` is an RFC 3339 timestamp. `events` is an integer after_id. */
class CardbaseCursor extends Model
{
    protected $connection = 'mongodb';

    protected $collection = 'cardbase_cursors';

    protected $guarded = [];
}
