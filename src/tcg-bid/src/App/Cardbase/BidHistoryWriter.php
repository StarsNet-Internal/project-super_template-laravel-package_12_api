<?php

namespace StarsNet\Project\TcgBid\App\Cardbase;

use Starsnet\Project\TcgBid\App\Models\BidHistory;

/**
 * Append a public bid-history row so the existing outbid listener can email.
 * The listener emails only when an update changes current_bid and the last two winners differ.
 * max_minor and paddle_id are never written.
 */
class BidHistoryWriter
{
    /**
     * @param  array<int, array{winning_bid_customer_id: ?string, current_bid: int}>  $existing
     * @return array<int, array{winning_bid_customer_id: ?string, current_bid: int}>|null
     */
    public static function additions(
        array $existing,
        int $currentBid,
        ?string $winner,
        ?int $previousBid,
        ?string $previousWinner
    ): ?array {
        $last = $existing === [] ? null : $existing[array_key_last($existing)];
        if (
            $last !== null
            && (int) $last['current_bid'] === $currentBid
            && ($last['winning_bid_customer_id'] ?? null) === $winner
        ) {
            return null;
        }

        $add = [];
        if ($existing === [] && $previousWinner !== null && $previousWinner !== $winner && $previousBid !== null) {
            $add[] = [
                'winning_bid_customer_id' => $previousWinner,
                'current_bid' => $previousBid,
            ];
        }
        $add[] = [
            'winning_bid_customer_id' => $winner,
            'current_bid' => $currentBid,
        ];

        return $add;
    }

    public function record(
        mixed $auctionLotId,
        int $currentBid,
        ?string $winner,
        ?int $previousBid,
        ?string $previousWinner
    ): void {
        $history = BidHistory::where('auction_lot_id', $auctionLotId)->first();
        $existing = [];
        if ($history) {
            foreach ($history->histories ?? [] as $item) {
                $winnerId = is_array($item) ? ($item['winning_bid_customer_id'] ?? null) : ($item->winning_bid_customer_id ?? null);
                $bid = is_array($item) ? ($item['current_bid'] ?? null) : ($item->current_bid ?? null);
                $existing[] = [
                    'winning_bid_customer_id' => is_string($winnerId) ? $winnerId : null,
                    'current_bid' => is_numeric($bid) ? (int) $bid : 0,
                ];
            }
        }

        $add = self::additions($existing, $currentBid, $winner, $previousBid, $previousWinner);
        if ($add === null) {
            return;
        }

        if (!$history) {
            $history = BidHistory::create([
                'auction_lot_id' => $auctionLotId,
                'current_bid' => $previousBid ?? $currentBid,
                'histories' => $add,
            ]);
            if (($previousBid ?? $currentBid) !== $currentBid) {
                $history->update(['current_bid' => $currentBid]);
            }

            return;
        }

        foreach ($add as $item) {
            $history->histories()->create($item);
        }
        $history->update(['current_bid' => $currentBid]);
    }
}
