<?php

namespace StarsNet\Project\TcgBid\App\Http\Controllers\Customer;

use App\Http\Controllers\Controller;
use StarsNet\Project\TcgBid\App\Models\CardbaseBidCeiling;
use Illuminate\Http\Request;

/** The caller's own proxy ceiling, in whole HKD. Other bidders' ceilings are not returned. */
class CardbaseCeilingController extends Controller
{
    public function show(Request $request): array
    {
        $lotId = strtolower((string) $request->route('auction_lot_id'));
        if (!preg_match('/\A[a-f0-9]{24}\z/', $lotId)) {
            abort(404, 'AuctionLot not found');
        }

        $customer = $this->customer();
        $customerId = strtolower((string) ($customer->_id ?? ''));
        if (!preg_match('/\A[a-f0-9]{24}\z/', $customerId)) {
            abort(401, 'Login required');
        }

        $row = CardbaseBidCeiling::where('auction_lot_id', $lotId)
            ->where('customer_id', $customerId)
            ->first();
        $max = null;
        if ($row && is_int($row->max_minor) && $row->max_minor > 0 && $row->max_minor % 100 === 0) {
            $hkd = intdiv($row->max_minor, 100);
            if ($hkd >= 1 && $hkd <= 100_000_000) {
                $max = $hkd;
            }
        }

        return ['max_bid' => $max];
    }
}
