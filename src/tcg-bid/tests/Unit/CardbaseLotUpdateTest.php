<?php

namespace Tests\Unit;

use StarsNet\Project\TcgBid\App\Cardbase\LotUpdate;
use PHPUnit\Framework\TestCase;

class CardbaseLotUpdateTest extends TestCase
{
    private const LOT_UUID = '2c8b9104-1111-4222-8333-444444444444';

    public function test_sold_close_writes_the_hammer_and_winner_without_creating_an_order_price(): void
    {
        $update = LotUpdate::from($this->event('lot.closed', [
            'outcome' => 'sold',
            'settlement_owner' => 'partner_invoices_winner',
            'winner_is_partner_member' => true,
            'winner_customer_id' => '69fcaa44cd5148942e028701',
            'hammer_minor' => 4_800_000,
            'currency' => 'HKD',
            'closed_at' => '2026-11-29T15:17:00Z',
            'max_minor' => 5_000_000,
        ], [
            'current_bid' => 48000,
            'sold_price' => 48000,
            'status' => 'CLOSED',
            'winning_bid_customer_id' => '69fcaa44cd5148942e028701',
            'is_closed' => true,
            'username' => 'alice@example.test',
        ]), $this->lot(), true);

        $this->assertSame(48000, $update['fields']['current_bid']);
        $this->assertSame('69fcaa44cd5148942e028701', $update['fields']['winning_bid_customer_id']);
        $this->assertTrue($update['fields']['is_closed']);
        $this->assertArrayNotHasKey('sold_price', $update['fields']);
        $this->assertArrayNotHasKey('status', $update['fields']);
        $this->assertArrayNotHasKey('max_minor', $update['fields']);
        $this->assertArrayNotHasKey('username', $update['fields']);
        $this->assertSame(5_000_000, $update['max_minor']);
        $this->assertNull($update['reason']);
    }

    public function test_sold_close_is_skipped_when_the_broadcast_price_disagrees_with_the_hammer(): void
    {
        $update = LotUpdate::from($this->event('lot.closed', [
            'outcome' => 'sold',
            'settlement_owner' => 'partner_invoices_winner',
            'winner_customer_id' => '69fcaa44cd5148942e028701',
            'hammer_minor' => 4_800_000,
        ], ['current_bid' => 47000]), $this->lot(), true);

        $this->assertSame([], $update['fields']);
        $this->assertSame('price_mismatch', $update['reason']);
    }

    public function test_unsold_close_does_not_keep_a_winner(): void
    {
        $update = LotUpdate::from($this->event('lot.closed', [
            'outcome' => 'unsold',
            'hammer_minor' => 2_500_000,
            'closed_at' => '2026-11-29T15:17:00Z',
        ], [
            'current_bid' => 25000,
            'winning_bid_customer_id' => '69fcaa44cd5148942e028701',
        ]), $this->lot(['reserve_price' => 30000]), true);

        $this->assertTrue($update['fields']['is_closed']);
        $this->assertSame(25000, $update['fields']['current_bid']);
        $this->assertArrayNotHasKey('winning_bid_customer_id', $update['fields']);
    }

    public function test_a_winner_is_omitted_unless_this_side_invoices(): void
    {
        $update = LotUpdate::from($this->event('lot.closed', [
            'outcome' => 'sold',
            'settlement_owner' => 'cardbase_invoices_winner',
            'winner_customer_id' => '69fcaa44cd5148942e028701',
            'hammer_minor' => 4_800_000,
        ], ['current_bid' => 48000]), $this->lot(), true);

        $this->assertSame(48000, $update['fields']['current_bid']);
        $this->assertArrayNotHasKey('winning_bid_customer_id', $update['fields']);
    }

    public function test_bid_keeps_the_public_price_and_drops_the_ceiling(): void
    {
        $update = LotUpdate::from($this->event('bid.placed', [
            'customer_id' => '69fcaa44cd5148942e028701',
            'max_minor' => 2_000_000,
            'new_price_minor' => 1_250_000,
        ], [
            'current_bid' => 12500,
            'end_datetime' => '2026-12-01T12:02:00Z',
            'extended' => true,
            'max_minor' => 2_000_000,
            'username' => 'Alice',
        ]), $this->lot(['store_end_datetime' => '2026-12-01T12:00:00Z']), true);

        $this->assertSame(12500, $update['fields']['current_bid']);
        $this->assertTrue($update['fields']['extended']);
        $this->assertSame('2026-12-01T12:02:00Z', $update['store_end_datetime']);
        $this->assertArrayNotHasKey('max_minor', $update['fields']);
        $this->assertArrayNotHasKey('username', $update['fields']);
        $this->assertSame(2_000_000, $update['max_minor']);
    }

    public function test_outbid_clears_the_winner_when_the_new_leader_is_not_a_partner(): void
    {
        $update = LotUpdate::from($this->event('bid.outbid', [
            'customer_id' => '69fcaa44cd5148942e028701',
            'leader_is_partner_member' => false,
            'winning_bid_customer_id' => null,
            'new_price_minor' => 1_300_000,
        ], [
            'current_bid' => 13000,
            'winning_bid_customer_id' => null,
        ]), $this->lot(), false);

        $this->assertSame(13000, $update['fields']['current_bid']);
        $this->assertNull($update['fields']['winning_bid_customer_id']);
        $this->assertArrayNotHasKey('max_minor', $update['fields']);
    }

    public function test_reserve_flags_are_copied_and_a_low_local_reserve_does_not_mark_it_met(): void
    {
        $update = LotUpdate::from($this->event('bid.placed', [
            'new_price_minor' => 2_500_000,
        ], [
            'current_bid' => 25000,
            'is_reserve_price_met' => false,
            'is_no_reserve_lot' => false,
        ]), $this->lot(['reserve_price' => 120]), true);

        $this->assertSame(25000, $update['fields']['current_bid']);
        $this->assertFalse($update['fields']['is_reserve_price_met']);
        $this->assertFalse($update['fields']['is_no_reserve_lot']);
    }

    public function test_an_email_is_not_accepted_as_a_customer_id(): void
    {
        $update = LotUpdate::from($this->event('bid.placed', [
            'current_bid' => 100,
        ], [
            'current_bid' => 100,
            'winning_bid_customer_id' => 'alice@example.test',
        ]), $this->lot(), true);

        $this->assertArrayNotHasKey('winning_bid_customer_id', $update['fields']);
    }

    public function test_ping_and_sandbox_markers_do_not_change_a_lot(): void
    {
        $ping = LotUpdate::from([
            'event_type' => 'webhook.ping',
            'dedupe_key' => 'ping:1',
        ], $this->lot(), false);

        $this->assertSame('ignored', $ping['reason']);
        $this->assertSame([], $ping['fields']);
        $this->assertTrue(LotUpdate::isSandbox([
            'dedupe_key' => 'sandbox:lot_closed:1',
            'data' => [],
        ]));
        $this->assertTrue(LotUpdate::isSandbox([
            'dedupe_key' => 'lot_closed:1',
            'data' => ['sandbox' => true],
        ]));
        $this->assertFalse(LotUpdate::isSandbox([
            'dedupe_key' => 'lot_closed:1',
            'data' => [],
        ]));
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $broadcast
     * @return array<string, mixed>
     */
    private function event(string $type, array $data, array $broadcast): array
    {
        return [
            'event_type' => $type,
            'dedupe_key' => $type . ':' . self::LOT_UUID,
            'data' => array_merge(['lot_id' => self::LOT_UUID], $data),
            'broadcast_on' => [
                'data' => [[
                    'id' => self::LOT_UUID,
                    'vuex' => 'auctionLot/SOCKET_UPDATE_AUCTION_LOT',
                    'update' => $broadcast,
                ]],
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    private function lot(array $extra = []): array
    {
        return array_merge([
            'cardbase_auction_lot_id' => self::LOT_UUID,
            'reserve_price' => 0,
            'is_closed' => false,
            'owned_by_customer_id' => null,
            'store_end_datetime' => '2026-12-01T12:00:00Z',
        ], $extra);
    }
}
