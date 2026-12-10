<?php

namespace Tests\Unit;

use StarsNet\Project\TcgBid\App\Cardbase\BidHistoryWriter;
use PHPUnit\Framework\TestCase;

class CardbaseBidHistoryWriterTest extends TestCase
{
    public function test_an_outbid_seeds_the_previous_winner_without_a_ceiling(): void
    {
        $add = BidHistoryWriter::additions([], 13000, null, 12500, '69fcaa44cd5148942e028701');

        $this->assertSame([
            ['winning_bid_customer_id' => '69fcaa44cd5148942e028701', 'current_bid' => 12500],
            ['winning_bid_customer_id' => null, 'current_bid' => 13000],
        ], $add);
        $this->assertArrayNotHasKey('max_minor', $add[1]);
        $this->assertArrayNotHasKey('paddle_id', $add[1]);
    }

    public function test_the_same_public_price_and_winner_are_not_appended_again(): void
    {
        $existing = [
            ['winning_bid_customer_id' => '69fcaa44cd5148942e028701', 'current_bid' => 12500],
        ];

        $this->assertNull(BidHistoryWriter::additions($existing, 12500, '69fcaa44cd5148942e028701', 10000, null));
    }
}
