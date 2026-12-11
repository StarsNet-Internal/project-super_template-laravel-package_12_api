<?php

namespace StarsNet\Project\TcgBid\App\Cardbase;

use StarsNet\Project\TcgBid\App\Models\CardbaseBidCeiling;
use StarsNet\Project\TcgBid\App\Models\CardbaseEvent;
use App\Models\Customer;
use App\Models\Store;
use Starsnet\Project\TcgBid\App\Models\AuctionLot;

class WebhookApplier
{
    public function __construct(private BidHistoryWriter $history)
    {
    }

    /**
     * Record the event and, unless it is a replay or a sandbox event, write the public lot fields.
     *
     * @param  array<string, mixed>  $event
     * @return array{ok: bool, reason: ?string}
     */
    public function apply(array $event): array
    {
        $dedupeKey = $event['dedupe_key'] ?? null;
        if (!is_string($dedupeKey) || $dedupeKey === '' || strlen($dedupeKey) > 200) {
            return ['ok' => false, 'reason' => 'invalid_request'];
        }

        CardbaseEvent::ensureIndexes();
        $existing = CardbaseEvent::where('dedupe_key', $dedupeKey)->first();
        if ($existing && $existing->applied) {
            return ['ok' => true, 'reason' => 'duplicate'];
        }

        if (!$existing) {
            try {
                $existing = CardbaseEvent::create([
                    'dedupe_key' => $dedupeKey,
                    'event_id' => is_string($event['event_id'] ?? null) ? $event['event_id'] : null,
                    'event_type' => is_string($event['event_type'] ?? null) ? $event['event_type'] : null,
                    'sandbox' => LotUpdate::isSandbox($event),
                    'applied' => false,
                ]);
            } catch (\Throwable $error) {
                if (!str_contains($error->getMessage(), 'E11000')) {
                    throw $error;
                }

                return ['ok' => true, 'reason' => 'duplicate'];
            }
        }

        $sandbox = LotUpdate::isSandbox($event);
        if ($sandbox && !config('cardbase.apply_sandbox_events')) {
            $existing->update(['applied' => true, 'reason' => 'sandbox']);

            return ['ok' => true, 'reason' => 'sandbox'];
        }

        $data = is_array($event['data'] ?? null) ? $event['data'] : [];
        $rawLotId = $data['lot_id'] ?? $data['auction_lot_id'] ?? null;
        $lot = null;
        if (is_string($rawLotId)) {
            $lot = AuctionLot::where('cardbase_auction_lot_id', $rawLotId)->first()
                ?? AuctionLot::where('cardbase_auction_lot_id', strtolower($rawLotId))->first();
        }
        if ($lot && AuctionLot::where('cardbase_auction_lot_id', $lot->cardbase_auction_lot_id)->count() !== 1) {
            $existing->update(['applied' => true, 'reason' => 'lot_not_found']);

            return ['ok' => true, 'reason' => 'lot_not_found'];
        }

        $store = $lot ? Store::find($lot->store_id) : null;
        $winnerId = is_array($data) ? ($data['winner_customer_id'] ?? $data['winning_bid_customer_id'] ?? null) : null;
        $winnerExists = is_string($winnerId) && Customer::find($winnerId) !== null;
        $update = LotUpdate::from($event, [
            'cardbase_auction_lot_id' => $lot->cardbase_auction_lot_id ?? null,
            'reserve_price' => $lot->reserve_price ?? 0,
            'is_closed' => (bool) ($lot->is_closed ?? false),
            'owned_by_customer_id' => isset($lot->owned_by_customer_id) ? (string) $lot->owned_by_customer_id : null,
            'store_end_datetime' => $store->end_datetime ?? null,
        ], $winnerExists);

        if (is_string($update['fields']['winning_bid_customer_id'] ?? null)) {
            $winner = Customer::find($update['fields']['winning_bid_customer_id']);
            if ($winner === null) {
                unset($update['fields']['winning_bid_customer_id']);
            }
        }

        $previousBid = $lot && is_numeric($lot->current_bid ?? null) ? (int) $lot->current_bid : null;
        $eventType = is_string($event['event_type'] ?? null) ? $event['event_type'] : '';
        $update['fields'] = PublicBook::keep($update['fields'], $previousBid, $eventType);
        if ($update['reason'] === null && $update['fields'] === []) {
            $update['reason'] = 'stale_price';
        }
        if ($update['reason'] !== null || $update['fields'] === []) {
            $this->storeCeiling($lot, $update);
            $existing->update(['applied' => true, 'reason' => $update['reason'] ?? 'no_public_fields']);

            return ['ok' => true, 'reason' => $update['reason']];
        }
        $previousWinner = $lot && is_string($lot->winning_bid_customer_id ?? null)
            ? strtolower($lot->winning_bid_customer_id)
            : null;
        if ($lot && $update['fields'] !== []) {
            $lot->update($update['fields']);
            $this->recordOutbid($event, $lot, $update['fields'], $previousBid, $previousWinner);
            $productId = isset($lot->product_id) ? (string) $lot->product_id : null;
            SocketPublisher::send((string) $lot->_id, $productId, $update['fields']);
        }
        if ($store && is_string($update['store_end_datetime'])) {
            $store->update(['end_datetime' => $update['store_end_datetime']]);
        }
        $this->storeCeiling($lot, $update);
        $existing->update([
            'applied' => true,
            'reason' => null,
            'auction_lot_id' => $lot ? (string) $lot->_id : null,
        ]);

        return ['ok' => true, 'reason' => null];
    }

    /**
     * @param  array<string, mixed>  $event
     * @param  array<string, mixed>  $fields
     */
    private function recordOutbid(array $event, AuctionLot $lot, array $fields, ?int $previousBid, ?string $previousWinner): void
    {
        $type = is_string($event['event_type'] ?? null) ? $event['event_type'] : '';
        if (!in_array($type, ['bid.placed', 'bid.outbid'], true)) {
            return;
        }
        $price = is_int($fields['current_bid'] ?? null) ? $fields['current_bid'] : $previousBid;
        if (!is_int($price)) {
            return;
        }
        $winner = array_key_exists('winning_bid_customer_id', $fields)
            ? (is_string($fields['winning_bid_customer_id']) ? $fields['winning_bid_customer_id'] : null)
            : $previousWinner;
        if ($price === $previousBid && $winner === $previousWinner) {
            return;
        }

        $this->history->record($lot->_id, $price, $winner, $previousBid, $previousWinner);
    }

    /**
     * @param  array<string, mixed>  $update
     */
    private function storeCeiling(?AuctionLot $lot, array $update): void
    {
        if (!$lot || !is_int($update['max_minor'] ?? null) || !is_string($update['ceiling_customer_id'] ?? null)) {
            return;
        }
        if (Customer::find($update['ceiling_customer_id']) === null) {
            return;
        }

        CardbaseBidCeiling::updateOrCreate(
            [
                'auction_lot_id' => (string) $lot->_id,
                'customer_id' => $update['ceiling_customer_id'],
            ],
            ['max_minor' => $update['max_minor']]
        );
    }
}
