<?php

namespace Tests\Unit;

use StarsNet\Project\TcgBid\App\Cardbase\CatalogLot;
use PHPUnit\Framework\TestCase;

class CardbaseCatalogLotTest extends TestCase
{
    private const UUID = '2c8b9104-1111-4222-8333-444444444444';

    private const LOT = '69fcaa44cd5148942e028701';

    public function test_an_external_id_links_our_lot_and_keeps_only_public_prices(): void
    {
        $plan = CatalogLot::plan([
            '_id' => self::UUID,
            'external_lot_id' => self::LOT,
            'store_id' => '9f1a4d22-1111-4222-8333-444444444444',
            'status' => 'CLOSED',
            'current_bid' => 45650,
            'min_next_bid' => 46650,
            'is_bid_placed' => true,
            'is_closed' => false,
            'is_reserve_price_met' => true,
            'leader_is_partner_member' => true,
            'winning_bid_customer_id' => '69fcaa44cd5148942e028702',
            'end_datetime' => '2026-11-29T15:15:00Z',
            'images' => ['https://img.cardbase.io/secret'],
            'paddle_id' => 101,
            'product' => ['title' => 'hidden'],
        ], [
            '_id' => self::LOT,
            'reserve_price' => 40000,
            'owned_by_customer_id' => '69fcaa44cd5148942e028703',
        ]);

        $this->assertSame('link', $plan['action']);
        $this->assertSame(self::UUID, $plan['cardbase_auction_lot_id']);
        $this->assertSame(45650, $plan['fields']['current_bid']);
        $this->assertTrue($plan['fields']['is_reserve_price_met']);
        $this->assertSame('69fcaa44cd5148942e028702', $plan['fields']['winning_bid_customer_id']);
        $this->assertArrayNotHasKey('status', $plan['fields']);
        $this->assertArrayNotHasKey('images', $plan['fields']);
        $this->assertArrayNotHasKey('paddle_id', $plan['fields']);
        $this->assertArrayNotHasKey('product', $plan['fields']);
        $this->assertArrayNotHasKey('store_id', $plan['fields']);
    }

    public function test_a_non_member_leader_clears_the_winner_and_a_foreign_lot_is_skipped(): void
    {
        $refresh = CatalogLot::plan([
            'auction_lot_id' => self::UUID,
            'current_bid' => 50000,
            'leader_is_partner_member' => false,
            'winning_bid_customer_id' => null,
        ], [
            '_id' => self::LOT,
            'cardbase_auction_lot_id' => self::UUID,
            'reserve_price' => 1000,
        ]);

        $this->assertSame('refresh', $refresh['action']);
        $this->assertNull($refresh['fields']['winning_bid_customer_id']);

        $foreign = CatalogLot::plan([
            '_id' => self::UUID,
            'external_lot_id' => null,
            'current_bid' => 100,
        ], [
            '_id' => self::LOT,
        ]);
        $this->assertSame('skip', $foreign['action']);
    }

    public function test_a_different_cardbase_id_is_not_overwritten(): void
    {
        $plan = CatalogLot::plan([
            '_id' => self::UUID,
            'external_lot_id' => self::LOT,
            'current_bid' => 100,
        ], [
            '_id' => self::LOT,
            'cardbase_auction_lot_id' => 'aaaaaaaa-1111-4222-8333-444444444444',
        ]);

        $this->assertSame('skip', $plan['action']);
        $this->assertSame('id_conflict', $plan['reason']);
        $this->assertSame([], $plan['fields']);
    }

    public function test_reserve_flags_come_from_cardbase_and_not_the_local_reserve(): void
    {
        $plan = CatalogLot::plan([
            'auction_lot_id' => self::UUID,
            'current_bid' => 25000,
            'min_next_bid' => 25000,
            'is_bid_placed' => false,
            'is_no_reserve_lot' => false,
            'is_reserve_price_met' => false,
            'bid_incremental_settings' => [
                'increments' => [
                    ['from' => 0, 'to' => 100, 'increment' => 5],
                    ['from' => 10000, 'to' => null, 'increment' => 500],
                ],
            ],
        ], [
            '_id' => self::LOT,
            'cardbase_auction_lot_id' => self::UUID,
            'reserve_price' => 120,
            'bid_incremental_settings' => [
                'estimate_price' => ['min' => 20, 'max' => 40],
                'increments' => [['from' => 0, 'to' => 100, 'increment' => 10]],
            ],
        ]);

        $this->assertFalse($plan['fields']['is_reserve_price_met']);
        $this->assertFalse($plan['fields']['is_no_reserve_lot']);
        $this->assertSame(20, $plan['fields']['bid_incremental_settings']['estimate_price']['min']);
        $this->assertSame(500, $plan['fields']['bid_incremental_settings']['increments'][1]['increment']);
        $this->assertNull($plan['fields']['bid_incremental_settings']['increments'][1]['to']);
    }

    public function test_a_missing_reserve_flag_is_not_invented_from_the_local_reserve(): void
    {
        $plan = CatalogLot::plan([
            'auction_lot_id' => self::UUID,
            'current_bid' => 50000,
        ], [
            '_id' => self::LOT,
            'cardbase_auction_lot_id' => self::UUID,
            'reserve_price' => 1000,
        ]);

        $this->assertArrayNotHasKey('is_reserve_price_met', $plan['fields']);
        $this->assertArrayNotHasKey('is_no_reserve_lot', $plan['fields']);
    }
}
