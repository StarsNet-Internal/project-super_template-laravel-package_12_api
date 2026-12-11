<?php

namespace StarsNet\Project\TcgBid\App\Cardbase;

use StarsNet\Project\TcgBid\App\Models\CardbaseCursor;
use App\Models\Customer;
use App\Models\Store;
use Starsnet\Project\TcgBid\App\Models\AuctionLot;

/** Link lots by external_lot_id and refresh public prices. Does not create stores or products. */
class CatalogSync
{
    public function __construct(private PartnerClient $client, private BidHistoryWriter $history)
    {
    }

    /**
     * @return array{ok: bool, reason: ?string, linked: int, refreshed: int, skipped: int}
     */
    public function run(bool $full): array
    {
        $counts = ['ok' => true, 'reason' => null, 'linked' => 0, 'refreshed' => 0, 'skipped' => 0];
        if (!$this->client->configured()) {
            $counts['ok'] = false;
            $counts['reason'] = 'not_configured';

            return $counts;
        }

        $cursor = CardbaseCursor::where('key', 'lots')->first();
        $since = !$full && is_string($cursor->value ?? null) && $cursor->value !== '' ? $cursor->value : null;
        $query = ['owner' => 'all', 'per_page' => 100];
        if ($since !== null) {
            $query['updated_since'] = $since;
        } elseif (!$full) {
            $query['status'] = 'ACTIVE';
        }

        $maxUpdated = $since;
        $page = 1;
        do {
            $body = $this->client->get('/auction-lots/all', $query + ['page' => $page]);
            $rows = is_array($body['data'] ?? null) ? $body['data'] : [];
            foreach ($rows as $row) {
                if (!is_array($row)) {
                    $counts['skipped']++;
                    continue;
                }
                $result = $this->applyOne($row);
                if ($result === 'link') {
                    $counts['linked']++;
                } elseif ($result === 'refresh') {
                    $counts['refreshed']++;
                } else {
                    $counts['skipped']++;
                }
                $updated = $row['updated_at'] ?? null;
                if (is_string($updated) && ($maxUpdated === null || strtotime($updated) > strtotime((string) $maxUpdated))) {
                    $maxUpdated = $updated;
                }
            }
            $more = ($body['has_more'] ?? false) === true;
            $page++;
        } while ($more && $page <= 500);

        if (is_string($maxUpdated) && $maxUpdated !== '') {
            CardbaseCursor::updateOrCreate(['key' => 'lots'], ['value' => $maxUpdated]);
        }

        return $counts;
    }

    /**
     * @param  array<string, mixed>  $remote
     */
    private function applyOne(array $remote): string
    {
        $uuid = is_string($remote['auction_lot_id'] ?? $remote['_id'] ?? null)
            ? strtolower($remote['auction_lot_id'] ?? $remote['_id'])
            : '';
        $external = is_string($remote['external_lot_id'] ?? null) ? strtolower($remote['external_lot_id']) : '';
        $local = null;
        if (preg_match('/\A[a-f0-9]{24}\z/', $external)) {
            $local = AuctionLot::find($external);
        }
        if (!$local && preg_match('/\A[0-9a-f-]{36}\z/', $uuid)) {
            $matches = AuctionLot::where('cardbase_auction_lot_id', $uuid)->get();
            if ($matches->count() !== 1) {
                return 'skip';
            }
            $local = $matches->first();
        }
        if (!$local) {
            return 'skip';
        }

        $plan = CatalogLot::plan($remote, [
            '_id' => (string) $local->_id,
            'cardbase_auction_lot_id' => $local->cardbase_auction_lot_id ?? null,
            'reserve_price' => $local->reserve_price ?? 0,
            'owned_by_customer_id' => isset($local->owned_by_customer_id) ? (string) $local->owned_by_customer_id : null,
            'bid_incremental_settings' => json_decode(json_encode($local->bid_incremental_settings ?? []), true),
        ]);
        if ($plan['action'] === 'skip') {
            return 'skip';
        }

        $fields = $plan['fields'];
        if ($plan['action'] === 'link' && is_string($plan['cardbase_auction_lot_id'])) {
            $fields['cardbase_auction_lot_id'] = $plan['cardbase_auction_lot_id'];
        }
        if (is_string($fields['winning_bid_customer_id'] ?? null) && Customer::find($fields['winning_bid_customer_id']) === null) {
            unset($fields['winning_bid_customer_id']);
        }

        $previousBid = is_numeric($local->current_bid ?? null) ? (int) $local->current_bid : null;
        $previousWinner = is_string($local->winning_bid_customer_id ?? null)
            ? strtolower($local->winning_bid_customer_id)
            : null;
        if ($fields !== []) {
            $local->update($fields);
        }

        $price = is_int($fields['current_bid'] ?? null) ? $fields['current_bid'] : null;
        $winner = array_key_exists('winning_bid_customer_id', $fields)
            ? (is_string($fields['winning_bid_customer_id']) ? $fields['winning_bid_customer_id'] : null)
            : $previousWinner;
        if ($price !== null && ($price !== $previousBid || $winner !== $previousWinner)) {
            $this->history->record($local->_id, $price, $winner, $previousBid, $previousWinner);
        }

        $end = is_string($fields['end_datetime'] ?? null) ? $fields['end_datetime'] : null;
        $store = Store::find($local->store_id);
        $later = LotUpdate::laterStoreEnd($store->end_datetime ?? null, $end);
        if ($store && is_string($later)) {
            $store->update(['end_datetime' => $later]);
        }

        return $plan['action'];
    }
}
