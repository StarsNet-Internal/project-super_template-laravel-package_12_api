<?php

namespace Starsnet\Project\Paraqon\App\Http\Controllers\Admin;

// Laravel built-in
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Carbon\Carbon;

// Enums
use App\Enums\Status;
use App\Enums\StoreType;

// Models
use App\Models\Category;
use App\Models\Customer;
use App\Models\Product;
use App\Models\Store;
use Starsnet\Project\Paraqon\App\Http\Controllers\Concerns\CachesEndedAuctionData;
use Starsnet\Project\Paraqon\App\Models\AuctionLot;
use Starsnet\Project\Paraqon\App\Models\Bid;
use Starsnet\Project\Paraqon\App\Models\BidHistory;
use Starsnet\Project\Paraqon\App\Models\LiveBiddingEvent;

class AuctionLotController extends Controller
{
    use CachesEndedAuctionData;

    public function createAuctionLot(Request $request): array
    {
        /** @var ?Customer $customer */
        if (is_string($request->customer_id)) {
            $customer = Customer::find($request->customer_id);
            if (is_null($customer)) abort(404, 'Customer not found');
        }

        /** @var ?Product $product */
        $product = Product::find($request->product_id);
        if (is_null($product)) abort(404, 'Product not found');

        // Get Store
        /** @var ?Store $store */
        $store = Store::find($request->store_id);
        if (is_null($store)) abort(404, 'Store not found');

        $highestLotNumber = AuctionLot::where('store_id', $request->store_id)
            ->get()
            ->max('lot_number')
            ?? 0;
        $lotNumber = $highestLotNumber + 1;

        // Create AuctionLot
        $auctionLotAttributes = [
            'title' => $request->title,
            'short_description' => $request->short_description,
            'long_description' => $request->long_description,

            'product_id' => $request->product_id,
            'product_variant_id' => $request->product_variant_id,
            'store_id' => $request->store_id,
            'owned_by_customer_id' => $request->customer_id,

            'starting_price' => $request->starting_price ?? 0,
            'current_bid' => $request->starting_price ?? 0,
            'reserve_price' => $request->reserve_price ?? 0,

            'auction_time_settings' => $request->auction_time_settings,
            'bid_incremental_settings' => $request->bid_incremental_settings,

            'start_datetime' => $request->start_datetime,
            'end_datetime' => $request->end_datetime,

            'status' => $request->status,

            'documents' => $request->documents ?? [],
            'attributes' => $request->attributes ?? [],
            'shipping_costs' => $request->shipping_costs ?? [],

            'lot_number' => $lotNumber,

            'brand' => $request->brand,
            'saleroom_notice' => $request->saleroom_notice,

            'commission_rate' => $request->commission_rate
        ];
        $auctionLot = AuctionLot::create($auctionLotAttributes);

        // Create BidHistory
        BidHistory::create([
            'auction_lot_id' => $auctionLot->id,
            'current_bid' => $auctionLot->starting_price,
            'histories' => []
        ]);

        return [
            'message' => 'Created AuctionLot successfully',
            '_id' => $auctionLot->id,
        ];
    }

    public function updateAuctionLotDetails(Request $request): array
    {
        /** @var ?AuctionLot $auctionLot */
        $auctionLot = AuctionLot::find($request->route('id'));
        if (is_null($auctionLot)) abort(404, 'AuctionLot not found');

        $auctionLot->update($request->all());

        return ['message' => 'Updated AuctionLot successfully'];
    }

    public function deleteAuctionLots(Request $request): array
    {
        $updatedCount = AuctionLot::whereIn('_id', (array) $request->input('ids'))
            ->update([
                'status' => Status::DELETED->value,
                'deleted_at' => now()
            ]);

        return ['message' => 'Deleted ' . $updatedCount . ' Lot(s) successfully'];
    }

    public function getAllAuctionLots(Request $request): Collection
    {
        // (b) Category-filtered requests resolve to a single derived store and are
        // further narrowed by product category — narrow and infrequent, so query
        // Mongo directly instead of going through the per-store ended cache.
        if (is_null($request->store_id) && !is_null($request->category_id)) {
            $lots = $this->buildAuctionLotsQuery($request)->get();
            $this->decorateAuctionLotStats($lots);
            return $lots->sortBy('lot_number')->values();
        }

        // A single store: serve from the per-store ended cache when its auction
        // has ended (final data), otherwise read it live.
        if (!is_null($request->store_id)) {
            $storeId = (string) $request->store_id;
            $store = Store::find($storeId);
            $lots = $this->isStoreEnded($store)
                ? $this->endedLotsForStore($storeId)
                : $this->activeLotsForStores([$storeId]);
            return $lots->sortBy('lot_number')->values();
        }

        // Unfiltered: split every auction store into ended vs active. Ended-auction
        // lots (and their bid stats) are final, so each store is cached under a
        // stable, per-store key — no changing hash, and an immutable value that
        // can't be corrupted by concurrent writers. Active stores stay live.
        [$endedStores, $activeStores] = Store::where('type', StoreType::OFFLINE->value)
            ->get(['_id', 'end_datetime'])
            ->partition(fn(Store $store) => $this->isStoreEnded($store));

        $endedLots = $endedStores
            ->flatMap(fn(Store $store) => $this->endedLotsForStore((string) $store->_id));

        $activeLots = $this->activeLotsForStores(
            $activeStores->map(fn(Store $store) => (string) $store->_id)->all()
        );

        // Combine and order by lot number for a stable display order.
        return $endedLots->concat($activeLots)
            ->sortBy('lot_number')
            ->values();
    }

    /**
     * Ended-auction lots for one store: final data, cached forever under a stable
     * per-store key. Reused across the unfiltered and single-store requests.
     */
    private function endedLotsForStore(string $storeId): Collection
    {
        $key = $this->mongoCacheKey('admin_auction_lots:ended:store:' . $storeId);

        return $this->rememberChunkedForever($key, function () use ($storeId) {
            $lots = AuctionLot::with(['bids'])
                ->where('status', '!=', Status::DELETED->value)
                ->whereNotNull('lot_number')
                ->where('store_id', $storeId)
                ->get();
            $this->decorateAuctionLotStats($lots);
            return $lots;
        });
    }

    /** Live (uncached) auction lots for the given stores, with bid stats. */
    private function activeLotsForStores(array $storeIds): Collection
    {
        if (empty($storeIds)) {
            return new Collection();
        }

        $lots = AuctionLot::with(['bids'])
            ->where('status', '!=', Status::DELETED->value)
            ->whereNotNull('lot_number')
            ->whereIn('store_id', $storeIds)
            ->get();
        $this->decorateAuctionLotStats($lots);
        return $lots;
    }

    private function buildAuctionLotsQuery(Request $request)
    {
        // Extract attributes from $request
        $categoryID = $request->category_id;
        $storeID = $request->store_id;

        $query = AuctionLot::with(['bids'])
            ->where('status', '!=', Status::DELETED->value)
            ->whereNotNull('lot_number');

        if (!is_null($storeID)) {
            $query->where('store_id', $storeID);
        } else if (!is_null($categoryID)) {
            $derivedStoreID = optional(Category::find($categoryID))->model_type_id;

            $query->whereHas('product', function ($query) use ($categoryID) {
                $query->whereHas('categories', function ($query2) use ($categoryID) {
                    $query2->where('_id', $categoryID);
                });
            })
                ->where('store_id', $derivedStoreID);
        }

        return $query;
    }

    private function decorateAuctionLotStats(Collection $auctionLots): void
    {
        // Get Bids statistics
        foreach ($auctionLots as $lot) {
            $lot->bid_count = $lot->bids->count();
            $lot->participated_user_count = $lot->bids
                ->pluck('customer_id')
                ->unique()
                ->count();

            $lot->last_bid_placed_at = optional(
                $lot->bids
                    ->sortByDesc('created_at')
                    ->first()
            )
                ->created_at;
        }
    }

    public function getAllAuctionLotsTrimmed(Request $request): Collection
    {
        // Reuse the original function to get all auction lots with statistics
        $auctionLots = $this->getAllAuctionLots($request);

        // Return only specified keys
        return $auctionLots->map(function ($lot) {
            return [
                '_id' => $lot->_id,
                'product_id' => $lot->product_id,
                'store_id' => $lot->store_id,
                'starting_price' => $lot->starting_price,
                'reserve_price' => $lot->reserve_price,
                'current_bid' => $lot->current_bid,
                'start_datetime' => $lot->start_datetime,
                'end_datetime' => $lot->end_datetime,
                'title' => $lot->title,
                'lot_number' => $lot->lot_number,
                'bid_count' => $lot->bid_count,
                'participated_user_count' => $lot->participated_user_count,
                'last_bid_placed_at' => $lot->last_bid_placed_at,
                'is_bid_placed' => $lot->is_bid_placed,
                'created_at' => $lot->created_at
            ];
        });
    }

    public function getAuctionLotDetails(Request $request): AuctionLot
    {
        /** @var ?AuctionLot $auctionLot */
        $auctionLot = AuctionLot::find($request->route('id'));
        if (!$auctionLot) abort(404, 'AuctionLot not found');
        if ($auctionLot->status === Status::DELETED->value) abort(404, 'Auction Lot not found');

        return $auctionLot;
    }

    public function getBiddingHistory(Request $request): Collection
    {
        /** @var ?AuctionLot $auctionLot */
        $auctionLot = AuctionLot::find($request->route('id'));
        if (!$auctionLot) abort(404, 'AuctionLot not found');
        if ($auctionLot->status === Status::DELETED->value) abort(404, 'Auction Lot not found');

        // Keep winning_bid_customer_id. The public customer history route removes it.
        $bidHistory = BidHistory::where('auction_lot_id', (string) $request->route('id'))->first();
        if (is_null($bidHistory)) {
            return collect();
        }

        return collect($bidHistory['histories'] ?? []);
    }

    public function getAllAuctionLotBids(Request $request): Collection
    {
        /** @var ?AuctionLot $auctionLot */
        $auctionLot = AuctionLot::find($request->route('id'));
        if (!$auctionLot) abort(404, 'AuctionLot not found');
        if ($auctionLot->status === Status::DELETED->value) abort(404, 'AuctionLot not found');

        return $auctionLot->bids()->with('customer')->get();
    }

    public function massUpdateAuctionLots(Request $request): array
    {
        $lotAttributes = $request->lots;

        foreach ($lotAttributes as $lot) {
            /** @var ?AuctionLot $auctionLot */
            $auctionLot = AuctionLot::find($lot['id']);

            // Check if the AuctionLot exists
            if (!is_null($auctionLot)) {
                $updateAttributes = $lot;
                unset($updateAttributes['id']);
                $auctionLot->update($updateAttributes);
            }
        }

        return ['message' => 'Auction Lots updated successfully'];
    }

    public function createLiveBid(Request $request)
    {
        $now = now();

        // Extract attributes from $request
        $auctionLotId = $request->route('auction_lot_id');
        $requestedBid = $request->bid;
        $bidType = $request->input('type', 'MAX');
        $customer = Customer::find($request->customer_id) ?? $this->customer();

        // Validation for the request body
        if (!in_array($bidType, ['MAX', 'DIRECT', 'ADVANCED'])) abort(400, 'Invalid type');

        // Check AuctionLot
        /** @var ?AuctionLot $auctionLot */
        $auctionLot = AuctionLot::find($auctionLotId);
        if (is_null($auctionLot)) abort(404, 'AuctionLot not found');
        if ($auctionLot->is_disabled == true) abort(404, 'AuctionLot not found');
        if ($auctionLot->status == Status::DELETED->value) abort(404, 'AuctionLot not found');
        if ($auctionLot->owned_by_customer_id == $customer->id) abort(404, 'You cannot place bid on your own auction lot');

        // Check Store/Auction
        /** @var ?Store $store */
        $store = $auctionLot->store;
        if (is_null($store)) abort(404, 'Auction not found');
        if ($store->status == Status::DELETED->value) abort(404, 'Auction not found');

        // Get current_bid place
        $currentBid = $auctionLot->getCurrentBidPrice();

        if (in_array($bidType, ['MAX', 'DIRECT'])) {
            if ($auctionLot->status == Status::ARCHIVED->value) abort(404, 'AuctionLot has been archived');
            if ($store->status == Status::ARCHIVED->value) abort(404, 'Auction has been found');

            $highestAdvancedBid = $auctionLot->bids()
                ->where('is_hidden', false)
                ->where('type', 'ADVANCED')
                ->orderByDesc('bid')
                ->first();
            $highestAdvancedBidValue = optional($highestAdvancedBid)->bid ?? 0;

            if ($requestedBid < $currentBid && $requestedBid < $highestAdvancedBidValue) {
                return response()->json([
                    'message' => 'Your bid cannot be lower than highest advanced bid value of ' . $highestAdvancedBidValue . '.',
                    'error_status' => 1,
                    'bid' => $highestAdvancedBidValue
                ], 400);
            }

            $auctionLot->bids()
                ->where('is_hidden', false)
                ->where('type', 'DIRECT')
                ->where('bid', '>=', $requestedBid)
                ->update(['is_hidden' => true]);
        }

        // Hide previous placed ADVANCED bid, if there's any
        if ($bidType == 'ADVANCED') {
            if ($auctionLot->status == Status::ACTIVE->value) abort(400, 'Auction Lot is now active, no longer accept any ADVANCED bids');

            Bid::where('auction_lot_id', $auctionLotId)
                ->where('customer_id', $customer->_id)
                ->where('is_hidden', false)
                ->update(['is_hidden' => true]);
        }

        // Create Bid
        $bid = Bid::create([
            'auction_lot_id' => $auctionLotId,
            'customer_id' => $customer->_id,
            'store_id' => $auctionLot->store_id,
            'product_id' => $auctionLot->product_id,
            'product_variant_id' => $auctionLot->product_variant_id,
            'bid' => $requestedBid,
            'type' => $bidType
        ]);

        // Update current_bid
        if (in_array($bidType, ['MAX', 'DIRECT'])) {
            // Extend AuctionLot endDateTime
            $currentLotEndDateTime = Carbon::parse($auctionLot->end_datetime);

            $addExtendDays = $auctionLot->auction_time_settings['extension']['days'];
            $addExtendHours = $auctionLot->auction_time_settings['extension']['hours'];
            $addExtendMins = $auctionLot->auction_time_settings['extension']['mins'];

            $extendLotDeadline = $currentLotEndDateTime->copy()
                ->subDays($addExtendDays)
                ->subHours($addExtendHours)
                ->subMinutes($addExtendMins);

            $newLotEndDateTime = $currentLotEndDateTime;
            if ($now >= $extendLotDeadline && $now < $currentLotEndDateTime) {
                $addMaxDays = $auctionLot->auction_time_settings['allow_duration']['days'];
                $addMaxHours = $auctionLot->auction_time_settings['allow_duration']['hours'];
                $addMaxMins = $auctionLot->auction_time_settings['allow_duration']['mins'];

                $newEndDateTime = $currentLotEndDateTime->copy()
                    ->addDays($addExtendDays)
                    ->addHours($addExtendHours)
                    ->addMinutes($addExtendMins);

                $maxEndDateTime = $currentLotEndDateTime->copy()
                    ->addDays($addMaxDays)
                    ->addHours($addMaxHours)
                    ->addMinutes($addMaxMins);

                $newLotEndDateTime = $newEndDateTime >= $maxEndDateTime
                    ? $maxEndDateTime :
                    $newEndDateTime;
            }

            // Update current_bid
            // Find winningCustomerID
            $auctionLotMaximumBid = Bid::where('auction_lot_id', $auctionLotId)
                ->where('is_hidden', false)
                ->orderBy('bid', 'desc')
                ->first();

            $winningCustomerID = null;
            if (!is_null($auctionLotMaximumBid)) {
                $winningCustomerID = $auctionLotMaximumBid->customer_id;
            }

            $newCurrentBid = $auctionLot->getCurrentBidPrice(
                true,
                $bid->customer_id,
                $bid->bid,
                $bid->type
            );

            $auctionLot->update([
                'is_bid_placed' => true,
                'current_bid' => $newCurrentBid,
                'latest_bid_customer_id' => $customer->_id,
                'winning_bid_customer_id' => $winningCustomerID,
                'end_datetime' => $newLotEndDateTime->toISOString()
            ]);

            // Create Bid History Record
            // if ($isBidPlaced == false || $newCurrentBid > $currentBid) {
            $bidHistory = BidHistory::where('auction_lot_id', $auctionLotId)->first();
            if ($bidHistory == null) {
                $bidHistory = BidHistory::create([
                    'auction_lot_id' => $auctionLotId,
                    'current_bid' => $newCurrentBid,
                    'histories' => []
                ]);
            }

            $bidHistoryItemAttributes = [
                'winning_bid_customer_id' => $winningCustomerID,
                'current_bid' => $newCurrentBid
            ];
            $bidHistory->histories()->create($bidHistoryItemAttributes);
            $bidHistory->update(['current_bid' => $newCurrentBid]);

            // Extend Store endDateTime
            $currentStoreEndDateTime = Carbon::parse($store->end_datetime);
            if ($newLotEndDateTime > $currentStoreEndDateTime) {
                $store->update([
                    'end_datetime' => $newLotEndDateTime->toISOString()
                ]);
            }
        }

        if ($bidType == 'ADVANCED') {
            $bidHistory = BidHistory::where('auction_lot_id', $auctionLotId)->first();
            if ($bidHistory == null) {
                $bidHistory = BidHistory::create([
                    'auction_lot_id' => $auctionLotId,
                    'current_bid' => $auctionLot->starting_price,
                    'histories' => []
                ]);
            }

            // get current bid and winner
            $newCurrentBid = $auctionLot->getCurrentBidPrice(
                true,
                $bid->customer_id,
                $bid->bid,
                $bid->type
            );

            // Find winningCustomerID
            $auctionLotMaximumBid = Bid::where('auction_lot_id', $auctionLotId)
                ->where('is_hidden',  false)
                ->orderBy('bid', 'desc')
                ->first();

            $winningCustomerID = null;
            if (!is_null($auctionLotMaximumBid)) {
                $winningCustomerID = $auctionLotMaximumBid->customer_id;
            }

            // Update BidHistory
            $bidHistory->update([
                'current_bid' => $auctionLot->starting_price,
                'histories' => []
            ]);
            $bidHistoryItemAttributes = [
                'winning_bid_customer_id' => $winningCustomerID,
                'current_bid' => $newCurrentBid
            ];
            $bidHistory->histories()->create($bidHistoryItemAttributes);
            $bidHistory->update(['current_bid' => $newCurrentBid]);

            // Update Auction Lot
            $auctionLot->update([
                'is_bid_placed' => true,
                'current_bid' => $newCurrentBid,
                'latest_bid_customer_id' => $winningCustomerID,
                'winning_bid_customer_id' => $winningCustomerID,
            ]);
        }

        return [
            'message' => 'Created New maximum Bid successfully',
            '_id' => $bid->id
        ];
    }

    public function resetAuctionLot(Request $request): array
    {
        /** @var AuctionLot $auctionLot */
        $auctionLot = AuctionLot::find($request->route('auction_lot_id'));
        if (is_null($auctionLot)) abort(404, 'AuctionLot not found');

        /** @var BidHistory $bidHistory */
        $bidHistory = BidHistory::firstWhere('auction_lot_id', $request->route('auction_lot_id'));
        if (is_null($bidHistory)) abort(404, 'BidHistory not found');

        // Reset events
        LiveBiddingEvent::where('store_id', $auctionLot->store_id)
            ->where('value_1', $request->route('auction_lot_id'))
            ->update(['is_hidden' => true]);

        // Hide previous DIRECT bids
        $auctionLot->bids()
            ->where('is_hidden', false)
            ->where('type', 'DIRECT')
            ->update(['is_hidden' => true]);

        // Reset history
        $bidHistory->update(['current_bid' => $auctionLot->starting_price]);
        foreach ($bidHistory['histories'] as $history) {
            $history->update(['is_hidden' => true]);
        }

        // Get current bid and winner
        $auctionLotMaximumBid = $auctionLot->bids()
            ->where('is_hidden',  false)
            ->orderBy('bid', 'desc')
            ->first();

        // Copy from Customer BidController cancelBid START
        if (!is_null($auctionLotMaximumBid)) {
            // get current bid and winner
            $newCurrentBid = $auctionLot->getCurrentBidPrice(
                true,
                $auctionLotMaximumBid->customer_id,
                $auctionLotMaximumBid->bid,
                $auctionLotMaximumBid->type
            );

            $winningCustomerID = null;
            if (!is_null($auctionLotMaximumBid)) {
                $winningCustomerID = $auctionLotMaximumBid->customer_id;
            }

            // Update BidHistory
            $bidHistory->histories()->create([
                'winning_bid_customer_id' => $winningCustomerID,
                'current_bid' => $newCurrentBid
            ]);
            $bidHistory->update(['current_bid' => $newCurrentBid]);

            // Update Auction Lot
            $auctionLot->update([
                'is_bid_placed' => true,
                'current_bid' => $newCurrentBid,
                'latest_bid_customer_id' => $winningCustomerID,
                'winning_bid_customer_id' => $winningCustomerID,
            ]);
        } else {
            $auctionLot->update([
                'is_bid_placed' => false,
                'current_bid' => $auctionLot->starting_price,
                'latest_bid_customer_id' => null,
                'winning_bid_customer_id' => null,
            ]);
        }

        return ['message' => 'Lot reset successfully'];
    }

    public function updateBidHistoryLastItem(Request $request): array
    {
        /** @var AuctionLot $auctionLot */
        $auctionLot = AuctionLot::find($request->route('auction_lot_id'));
        if (is_null($auctionLot)) abort(404, 'AuctionLot not found');

        /** @var Customer $customer */
        $customer = Customer::find($request->winning_bid_customer_id);
        if (is_null($customer)) abort(404, 'Customer not found');

        // Update BidHistory
        $bidHistory = $auctionLot->bidHistory()->first();
        if (is_null($bidHistory)) abort(404, 'BidHistory not found');
        if ($bidHistory->histories()->count() == 0) abort(404, 'BidHistory histories is empty');

        $lastItem = $bidHistory->histories()->last();
        $lastItem->update(['winning_bid_customer_id' => $request->winning_bid_customer_id]);

        return ['message' => 'Updated BidHistory winning_bid_customer_id for the last item'];
    }
}
