<?php

namespace StarsNet\Project\TcgBid\App\Cardbase;

use App\Models\Customer;
use App\Models\Store;
use Starsnet\Project\TcgBid\App\Models\AuctionLot;
use Starsnet\Project\TcgBid\App\Models\BidHistory;

/**
 * Copy Cardbase's public lot onto our document during the bid.
 * The change-stream listener then fans the price and history out.
 * Orders are not created here.
 */
class LivePublisher
{
    public function __construct(private PartnerClient $client, private BidHistoryWriter $history)
    {
    }

    /**
     * @return array{wrote: bool, current_bid: ?int, min_next_bid: ?int}
     */
    public function publish(AuctionLot $lot): array
    {
        $empty = [
            'wrote' => false,
            'current_bid' => is_numeric($lot->current_bid ?? null) ? (int) $lot->current_bid : null,
            'min_next_bid' => is_numeric($lot->min_next_bid ?? null) ? (int) $lot->min_next_bid : null,
        ];
        if (!empty($lot->is_closed) || !$this->client->configured()) {
            return $empty;
        }

        $uuid = is_string($lot->cardbase_auction_lot_id ?? null) ? strtolower($lot->cardbase_auction_lot_id) : '';
        if (!preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/', $uuid)) {
            return $empty;
        }

        $remote = $this->lotBody($this->client->get('/auction-lots/' . $uuid . '/details'));
        $plan = CatalogLot::plan($remote, [
            '_id' => (string) $lot->_id,
            'cardbase_auction_lot_id' => $lot->cardbase_auction_lot_id ?? null,
            'reserve_price' => $lot->reserve_price ?? 0,
            'owned_by_customer_id' => isset($lot->owned_by_customer_id) ? (string) $lot->owned_by_customer_id : null,
            'bid_incremental_settings' => json_decode(json_encode($lot->bid_incremental_settings ?? []), true),
        ]);
        if ($plan['action'] === 'skip') {
            return $empty;
        }

        $fields = array_intersect_key($plan['fields'], array_flip([
            'current_bid',
            'min_next_bid',
            'is_bid_placed',
            'is_reserve_price_met',
            'is_no_reserve_lot',
            'is_closed',
            'end_datetime',
            'bid_incremental_settings',
            'winning_bid_customer_id',
            'latest_bid_customer_id',
        ]));
        if (is_bool($remote['extended'] ?? null)) {
            $fields['extended'] = $remote['extended'];
        }

        $previousBid = is_numeric($lot->current_bid ?? null) ? (int) $lot->current_bid : null;
        $previousWinner = is_string($lot->winning_bid_customer_id ?? null)
            ? strtolower($lot->winning_bid_customer_id)
            : null;
        $fields = PublicBook::keep($fields, $previousBid, 'bid.placed');
        $incoming = $fields['current_bid'] ?? null;
        if (!is_int($incoming)) {
            return $empty;
        }

        if (is_string($fields['winning_bid_customer_id'] ?? null) && Customer::find($fields['winning_bid_customer_id']) === null) {
            unset($fields['winning_bid_customer_id']);
        }
        if (is_string($fields['latest_bid_customer_id'] ?? null) && Customer::find($fields['latest_bid_customer_id']) === null) {
            $fields['latest_bid_customer_id'] = null;
        }

        $lot->update($fields);
        $productId = isset($lot->product_id) ? (string) $lot->product_id : null;
        SocketPublisher::send((string) $lot->_id, $productId, $fields);
        $winner = array_key_exists('winning_bid_customer_id', $fields)
            ? (is_string($fields['winning_bid_customer_id']) ? $fields['winning_bid_customer_id'] : null)
            : $previousWinner;
        $rows = $this->publicHistory($uuid);
        if ($rows === []) {
            $this->history->record($lot->_id, $incoming, $winner, $previousBid, $previousWinner);
        } else {
            $this->replaceHistory($lot->_id, $incoming, $this->knownCustomers($rows));
        }

        $end = is_string($fields['end_datetime'] ?? null) ? $fields['end_datetime'] : null;
        $store = Store::find($lot->store_id);
        $later = LotUpdate::laterStoreEnd($store->end_datetime ?? null, $end);
        if ($store && is_string($later)) {
            $store->update(['end_datetime' => $later]);
        }

        return [
            'wrote' => true,
            'current_bid' => $incoming,
            'min_next_bid' => is_int($fields['min_next_bid'] ?? null) ? $fields['min_next_bid'] : $empty['min_next_bid'],
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function publicHistory(string $uuid): array
    {
        $bids = [];
        $page = 1;
        do {
            $body = $this->client->get('/auction-lots/' . $uuid . '/bids/all', [
                'per_page' => 100,
                'page' => $page,
            ]);
            $data = is_array($body['data'] ?? null) ? $body['data'] : [];
            foreach ($data as $row) {
                if (is_array($row)) {
                    $bids[] = $row;
                }
            }
            $more = ($body['has_more'] ?? false) === true;
            $page++;
        } while ($more && $page <= 20);

        return PublicBook::historyRows($bids);
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @return array<int, array<string, mixed>>
     */
    private function knownCustomers(array $rows): array
    {
        $known = [];
        foreach ($rows as $index => $row) {
            $id = $row['winning_bid_customer_id'] ?? null;
            if (!is_string($id)) {
                continue;
            }
            if (!array_key_exists($id, $known)) {
                $known[$id] = Customer::find($id) !== null;
            }
            if (!$known[$id]) {
                $rows[$index]['winning_bid_customer_id'] = null;
            }
        }

        return $rows;
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     */
    private function replaceHistory(mixed $auctionLotId, int $price, array $rows): void
    {
        $history = BidHistory::where('auction_lot_id', $auctionLotId)->first();
        if (!$history) {
            BidHistory::create([
                'auction_lot_id' => $auctionLotId,
                'current_bid' => $price,
                'histories' => $rows,
            ]);

            return;
        }

        // Set current_bid even when the number is unchanged, so the listener
        // includes the history list in the socket frame.
        BidHistory::where('_id', $history->_id)->update([
            'current_bid' => $price,
            'histories' => $rows,
            'updated_at' => new \MongoDB\BSON\UTCDateTime(),
        ]);
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     */
    private function lotBody(array $body): array
    {
        if (is_string($body['auction_lot_id'] ?? $body['_id'] ?? null)) {
            return $body;
        }
        $data = $body['data'] ?? null;

        return is_array($data) ? $data : $body;
    }
}
