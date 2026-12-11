<?php

namespace Tests\Unit;

use StarsNet\Project\TcgBid\App\Cardbase\SocketPublisher;
use PHPUnit\Framework\TestCase;

class CardbaseSocketPublisherTest extends TestCase
{
    public function test_messages_keep_the_public_price_and_drop_a_proxy_ceiling(): void
    {
        $messages = SocketPublisher::messages('6b1b57c690b49ca9e00b6648', '6b1b57c690b49ca9e00b6649', [
            'current_bid' => 20500,
            'min_next_bid' => 21000,
            'extended' => true,
            'is_reserve_price_met' => false,
            'is_no_reserve_lot' => true,
            'end_datetime' => '2026-12-13T18:30:03Z',
            'winning_bid_customer_id' => '6b1a4fcbaad0dd706501cfbb',
            'max_minor' => 2_500_000,
            'paddle_id' => 9002,
            'sold_price' => 20500,
            'status' => 'CLOSED',
            'email' => 'flow@example.test',
        ]);

        $this->assertCount(3, $messages);
        $this->assertSame('auctionLot/SOCKET_UPDATE_AUCTION_LOT', $messages[0]['vuex']);
        $this->assertSame('6b1b57c690b49ca9e00b6648', $messages[0]['id']);
        $this->assertSame(20500, $messages[0]['update']['current_bid']);
        $this->assertTrue($messages[0]['update']['extended']);
        $this->assertSame('shop/product/SOCKET_UPDATE_PRODUCT', $messages[1]['vuex']);
        $this->assertSame('shop/watchlist/SOCKET_UPDATE_AUCTION_LOT', $messages[2]['vuex']);
        $encoded = json_encode($messages);
        $this->assertStringNotContainsString('max_minor', $encoded);
        $this->assertStringNotContainsString('paddle_id', $encoded);
        $this->assertStringNotContainsString('sold_price', $encoded);
        $this->assertStringNotContainsString('CLOSED', $encoded);
        $this->assertStringNotContainsString('flow@example.test', $encoded);
    }

    public function test_messages_skip_an_invalid_lot_id(): void
    {
        $this->assertSame([], SocketPublisher::messages('not-a-lot', null, ['current_bid' => 100]));
    }
}
