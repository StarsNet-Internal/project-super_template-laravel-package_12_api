<?php

namespace Tests\Unit;

use StarsNet\Project\TcgBid\App\Cardbase\EventFeed;
use PHPUnit\Framework\TestCase;

class CardbaseEventFeedTest extends TestCase
{
    public function test_a_pull_row_becomes_the_webhook_envelope(): void
    {
        $event = EventFeed::envelope([
            'id' => 1042,
            'event_id' => 'a1b2c3d4-1111-4222-8333-555566667777',
            'event_type' => 'bid.placed',
            'dedupe_key' => 'bid:1',
            'data' => ['lot_id' => '2c8b9104-1111-4222-8333-444444444444', 'max_minor' => 5000000, 'current_bid' => 48000],
            'broadcast_on' => ['data' => []],
            'partner' => 'tcgbid',
        ]);

        $this->assertSame('bid.placed', $event['event_type']);
        $this->assertSame('bid:1', $event['dedupe_key']);
        $this->assertSame(5000000, $event['data']['max_minor']);
        $this->assertArrayNotHasKey('max_minor', $event);
        $this->assertArrayNotHasKey('partner', $event);
        $this->assertIsArray($event['broadcast_on']);
    }

    public function test_a_row_without_a_dedupe_key_is_dropped(): void
    {
        $this->assertNull(EventFeed::envelope(['event_type' => 'bid.placed', 'data' => []]));
        $this->assertSame(1042, EventFeed::cursor(['next_after_id' => 1042], 10));
        $this->assertNull(EventFeed::cursor(['next_after_id' => 3], 10));
    }
}
