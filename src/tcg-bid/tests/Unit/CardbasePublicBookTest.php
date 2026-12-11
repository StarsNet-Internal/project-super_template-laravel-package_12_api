<?php

namespace Tests\Unit;

use StarsNet\Project\TcgBid\App\Cardbase\PublicBook;
use PHPUnit\Framework\TestCase;

class CardbasePublicBookTest extends TestCase
{
    public function test_a_later_lower_bid_does_not_rewind_the_standing_price(): void
    {
        $kept = PublicBook::keep([
            'current_bid' => 12500,
            'min_next_bid' => 13000,
            'end_datetime' => '2026-12-12T08:00:00Z',
            'extended' => false,
            'winning_bid_customer_id' => '69fcaa44cd5148942e028701',
            'is_closed' => false,
        ], 13500, 'bid.placed');

        $this->assertSame(['is_closed' => false], $kept);
    }

    public function test_a_relist_may_lower_the_price(): void
    {
        $kept = PublicBook::keep(['current_bid' => 12000, 'min_next_bid' => 12500], 16000, 'lot.published');

        $this->assertSame(12000, $kept['current_bid']);
    }

    public function test_a_close_keeps_the_closed_flag_when_the_hammer_is_older(): void
    {
        $kept = PublicBook::keep([
            'current_bid' => 12000,
            'is_closed' => true,
            'end_datetime' => '2026-12-12T09:00:00Z',
        ], 16000, 'lot.closed');

        $this->assertSame([
            'is_closed' => true,
            'end_datetime' => '2026-12-12T09:00:00Z',
        ], $kept);
    }

    public function test_public_history_is_the_executed_price_oldest_first_without_a_ceiling(): void
    {
        $rows = PublicBook::historyRows([
            [
                '_id' => 'bid-2',
                'seq' => 2,
                'bid' => 12500,
                'type' => 'MAX',
                'is_hidden' => false,
                'is_partner_member' => true,
                'customer_id' => '69FCAA44CD5148942E028701',
                'paddle_id' => 9001,
                'max_minor' => 9_999_900,
                'created_at' => '2026-12-10T08:01:00Z',
            ],
            [
                '_id' => 'hidden',
                'seq' => 3,
                'bid' => 50_000_000,
                'is_hidden' => true,
                'is_partner_member' => true,
                'customer_id' => '69fcaa44cd5148942e028701',
            ],
            [
                '_id' => 'bid-1',
                'seq' => 1,
                'bid' => 12000,
                'type' => 'MAX',
                'is_hidden' => false,
                'is_partner_member' => false,
                'customer_id' => 'not-our-customer',
                'created_at' => '2026-12-10T08:00:00Z',
            ],
        ]);

        $this->assertSame([
            [
                '_id' => 'bid-1',
                'winning_bid_customer_id' => null,
                'current_bid' => 12000,
                'created_at' => '2026-12-10T08:00:00Z',
            ],
            [
                '_id' => 'bid-2',
                'winning_bid_customer_id' => '69fcaa44cd5148942e028701',
                'current_bid' => 12500,
                'created_at' => '2026-12-10T08:01:00Z',
            ],
        ], $rows);
        $this->assertArrayNotHasKey('max_minor', $rows[1]);
        $this->assertArrayNotHasKey('paddle_id', $rows[1]);
        $this->assertArrayNotHasKey('type', $rows[1]);
    }
}
