<?php

namespace StarsNet\Project\TcgBid\App\Models;

use MongoDB\Laravel\Eloquent\Model;

class CardbaseEvent extends Model
{
    protected $connection = 'mongodb';

    protected $collection = 'cardbase_events';

    protected $guarded = [];

    public static function ensureIndexes(): void
    {
        static $ready = false;
        if ($ready) {
            return;
        }

        static::raw(function ($collection) {
            $collection->createIndex(['dedupe_key' => 1], ['unique' => true]);
        });
        $ready = true;
    }
}
