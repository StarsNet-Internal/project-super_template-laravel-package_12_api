<?php

namespace StarsNet\Project\TcgBid\App\Http\Controllers\Customer;

use App\Enums\ReplyStatus;
use App\Enums\Status;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use StarsNet\Project\TcgBid\App\Cardbase\LivePublisher;
use StarsNet\Project\TcgBid\App\Cardbase\PartnerException;
use Starsnet\Project\TcgBid\App\Models\AuctionLot;
use Starsnet\Project\TcgBid\App\Models\AuctionRegistrationRequest;

/** Refresh one lot's public price and bid history from Cardbase. */
class CardbaseBookController extends Controller
{
    public function store(Request $request, LivePublisher $publisher): \Illuminate\Http\JsonResponse
    {
        $lotId = strtolower((string) $request->route('auction_lot_id'));
        if (!preg_match('/\A[a-f0-9]{24}\z/', $lotId)) {
            abort(404, 'AuctionLot not found');
        }

        $customer = $this->customer();
        $lot = AuctionLot::find($lotId);
        if (!$lot || !is_string($lot->cardbase_auction_lot_id ?? null) || $lot->cardbase_auction_lot_id === '') {
            abort(404, 'AuctionLot not found');
        }

        $storeId = (string) $lot->store_id;
        $approved = AuctionRegistrationRequest::where('requested_by_customer_id', $customer->_id)
            ->where('reply_status', ReplyStatus::APPROVED->value)
            ->where('status', Status::ACTIVE->value)
            ->get()
            ->contains(fn ($form) => (string) $form->store_id === $storeId);
        if (!$approved) {
            abort(403, 'Register and get approved for this auction before bidding');
        }

        try {
            $published = $publisher->publish($lot);
        } catch (PartnerException) {
            return response()->json(['ok' => false, 'reason' => 'cardbase_unavailable'], 502);
        }

        return response()->json([
            'ok' => $published['wrote'],
            'current_bid' => $published['current_bid'],
            'min_next_bid' => $published['min_next_bid'],
        ]);
    }
}
