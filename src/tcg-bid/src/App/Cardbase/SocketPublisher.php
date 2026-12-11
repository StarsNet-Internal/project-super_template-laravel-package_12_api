<?php

namespace StarsNet\Project\TcgBid\App\Cardbase;

use Illuminate\Support\Facades\Http;

/**
 * Allow-listed price update for our Socket.IO server.
 * Cardbase's script is never loaded. The raw broadcast_on object is not forwarded.
 */
class SocketPublisher
{
    /** @var list<string> */
    private const KEYS = [
        'current_bid',
        'min_next_bid',
        'end_datetime',
        'start_datetime',
        'is_bid_placed',
        'is_closed',
        'is_disabled',
        'is_reserve_price_met',
        'is_no_reserve_lot',
        'winning_bid_customer_id',
        'latest_bid_customer_id',
        'extended',
        'bid_count',
    ];

    /**
     * @param  array<string, mixed>  $fields
     * @return list<array{id: string, vuex: string, update: array<string, mixed>}>
     */
    public static function messages(string $lotId, ?string $productId, array $fields): array
    {
        if (!preg_match('/\A[a-f0-9]{24}\z/i', $lotId)) {
            return [];
        }

        $update = [];
        foreach (self::KEYS as $key) {
            if (!array_key_exists($key, $fields)) {
                continue;
            }
            $value = self::value($key, $fields[$key]);
            if ($value !== null) {
                $update[$key] = $value;
            }
        }
        if ($update === []) {
            return [];
        }

        $messages = [[
            'id' => strtolower($lotId),
            'vuex' => 'auctionLot/SOCKET_UPDATE_AUCTION_LOT',
            'update' => $update,
        ]];
        if (is_string($productId) && preg_match('/\A[a-f0-9]{24}\z/i', $productId)) {
            $product = strtolower($productId);
            $messages[] = [
                'id' => $product,
                'vuex' => 'shop/product/SOCKET_UPDATE_PRODUCT',
                'update' => $update,
            ];
            $messages[] = [
                'id' => $product,
                'vuex' => 'shop/watchlist/SOCKET_UPDATE_AUCTION_LOT',
                'update' => $update,
            ];
        }

        return $messages;
    }

    /**
     * @param  array<string, mixed>  $fields
     */
    public static function send(string $lotId, ?string $productId, array $fields): void
    {
        $data = self::messages($lotId, $productId, $fields);
        if ($data === [] || !function_exists('config')) {
            return;
        }

        $token = (string) config('cardbase.socket_token');
        $base = rtrim((string) config('cardbase.socket_url'), '/');
        if ($token === '' || $base === '') {
            return;
        }

        try {
            Http::timeout(2)
                ->withToken($token)
                ->acceptJson()
                ->post($base . '/api/publish', [
                    'site' => (string) config('cardbase.socket_channel', 'paraqon'),
                    'room' => 'all',
                    'event' => 'broadcastOn',
                    'data' => $data,
                ]);
        } catch (\Throwable $error) {
            // The webhook still returns 200. The change-stream listener remains the backup.
        }
    }

    private static function value(string $key, mixed $value): mixed
    {
        if (in_array($key, ['current_bid', 'min_next_bid', 'bid_count'], true)) {
            return is_int($value) && $value >= 0 && $value <= 100_000_000 ? $value : null;
        }
        if (in_array($key, [
            'is_bid_placed',
            'is_closed',
            'is_disabled',
            'is_reserve_price_met',
            'is_no_reserve_lot',
            'extended',
        ], true)) {
            return is_bool($value) ? $value : null;
        }
        if (in_array($key, ['winning_bid_customer_id', 'latest_bid_customer_id'], true)) {
            return is_string($value) && preg_match('/\A[a-f0-9]{24}\z/i', $value) ? strtolower($value) : null;
        }
        if (in_array($key, ['end_datetime', 'start_datetime'], true)) {
            return is_string($value) && $value !== '' && strlen($value) <= 40 ? $value : null;
        }

        return null;
    }
}
