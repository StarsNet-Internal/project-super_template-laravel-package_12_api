<?php

namespace StarsNet\Project\TcgBid\App\Cardbase;

/**
 * Public lot fields to write from one Cardbase webhook.
 * Orders are not created here. The auction archive and the admin confirm page
 * read winning_bid_customer_id and current_bid later.
 */
class LotUpdate
{
    /**
     * @param  array<string, mixed>  $event
     * @param  array<string, mixed>  $lot
     * @return array{
     *     fields: array<string, mixed>,
     *     store_end_datetime: ?string,
     *     max_minor: ?int,
     *     ceiling_customer_id: ?string,
     *     reason: ?string
     * }
     */
    public static function from(array $event, array $lot, bool $winnerExists): array
    {
        $empty = [
            'fields' => [],
            'store_end_datetime' => null,
            'max_minor' => null,
            'ceiling_customer_id' => null,
            'reason' => null,
        ];

        $type = is_string($event['event_type'] ?? null) ? $event['event_type'] : '';
        $data = is_array($event['data'] ?? null) ? $event['data'] : [];
        if (!in_array($type, ['bid.placed', 'bid.outbid', 'lot.extended', 'lot.published', 'lot.closed', 'lot.cancelled'], true)) {
            $empty['reason'] = 'ignored';

            return $empty;
        }

        $cardbaseLotId = self::uuid($data['lot_id'] ?? $data['auction_lot_id'] ?? null);
        $ours = is_string($lot['cardbase_auction_lot_id'] ?? null) ? $lot['cardbase_auction_lot_id'] : '';
        if ($cardbaseLotId === null || strcasecmp($ours, $cardbaseLotId) !== 0) {
            $empty['reason'] = 'lot_not_found';

            return $empty;
        }

        $broadcast = self::lotBroadcast($event);
        $ceilingCustomer = self::objectId($data['customer_id'] ?? $data['winner_customer_id'] ?? null);
        $maxMinor = self::minor($data['max_minor'] ?? null);
        if ($ceilingCustomer !== null && $maxMinor !== null) {
            $empty['max_minor'] = $maxMinor;
            $empty['ceiling_customer_id'] = $ceilingCustomer;
        }

        if (in_array($type, ['bid.placed', 'bid.outbid', 'lot.extended', 'lot.published'], true)) {
            return self::withCeiling($empty, self::live($type, $data, $broadcast, $lot));
        }

        if ($type === 'lot.cancelled') {
            return self::withCeiling($empty, self::cancel($data, $broadcast, $lot));
        }

        if ($type === 'lot.closed') {
            return self::withCeiling($empty, self::closed($data, $broadcast, $lot, $winnerExists));
        }

        $empty['reason'] = 'ignored';

        return $empty;
    }

    public static function isSandbox(array $event): bool
    {
        $data = is_array($event['data'] ?? null) ? $event['data'] : [];
        $flag = $data['sandbox'] ?? false;
        $marked = $flag === true || $flag === 1 || $flag === '1' || $flag === 'true';
        $key = $event['dedupe_key'] ?? '';

        return $marked || (is_string($key) && str_starts_with($key, 'sandbox:'));
    }

    /**
     * @param  array<string, mixed>  $ceiling
     * @param  array<string, mixed>  $update
     * @return array<string, mixed>
     */
    private static function withCeiling(array $ceiling, array $update): array
    {
        $update['max_minor'] = $ceiling['max_minor'];
        $update['ceiling_customer_id'] = $ceiling['ceiling_customer_id'];

        return $update;
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $broadcast
     * @param  array<string, mixed>  $lot
     * @return array<string, mixed>
     */
    private static function live(string $type, array $data, array $broadcast, array $lot): array
    {
        if (!empty($lot['is_closed']) && $type !== 'lot.published') {
            return self::blank('lot_closed');
        }

        $fields = [];
        $price = self::price($data, $broadcast);
        if ($price !== null) {
            $fields['current_bid'] = $price;
            $fields['is_bid_placed'] = true;
        }
        self::reserveFlags($broadcast, $fields);

        $next = self::whole($broadcast['min_next_bid'] ?? null);
        if ($next !== null) {
            $fields['min_next_bid'] = $next;
        }

        $end = self::datetime($broadcast['end_datetime'] ?? $data['ends_at'] ?? $data['end_datetime'] ?? null);
        if ($end !== null) {
            $fields['end_datetime'] = $end;
        }

        if (array_key_exists('extended', $broadcast) && is_bool($broadcast['extended'])) {
            $fields['extended'] = $broadcast['extended'];
        }

        $winner = self::leaderId($data, $broadcast, $lot);
        if ($winner !== false) {
            $fields['winning_bid_customer_id'] = $winner;
        }

        if (array_key_exists('latest_bid_customer_id', $broadcast)) {
            $fields['latest_bid_customer_id'] = self::objectId($broadcast['latest_bid_customer_id']);
        }

        if ($fields === []) {
            return self::blank('no_public_fields');
        }

        return [
            'fields' => $fields,
            'store_end_datetime' => self::laterStoreEnd($lot['store_end_datetime'] ?? null, $end),
            'reason' => null,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $broadcast
     * @param  array<string, mixed>  $lot
     * @return array<string, mixed>
     */
    private static function closed(array $data, array $broadcast, array $lot, bool $winnerExists): array
    {
        $hammer = self::fromMinor($data['hammer_minor'] ?? null);
        $broadcastBid = self::whole($broadcast['current_bid'] ?? null);
        $currency = $data['currency'] ?? 'HKD';
        if ($currency !== 'HKD') {
            return self::blank('currency');
        }

        $end = self::datetime($data['closed_at'] ?? $broadcast['end_datetime'] ?? null);
        $fields = ['is_closed' => true];
        if ($end !== null) {
            $fields['end_datetime'] = $end;
        }

        if (($data['outcome'] ?? null) !== 'sold') {
            if ($broadcastBid !== null) {
                $fields['current_bid'] = $broadcastBid;
            }
            self::reserveFlags($broadcast, $fields);

            return [
                'fields' => $fields,
                'store_end_datetime' => self::laterStoreEnd($lot['store_end_datetime'] ?? null, $end),
                'reason' => null,
            ];
        }

        if ($hammer === null || ($broadcastBid !== null && $broadcastBid !== $hammer)) {
            return self::blank('price_mismatch');
        }

        $fields['current_bid'] = $hammer;
        $fields['is_bid_placed'] = true;
        self::reserveFlags($broadcast, $fields);

        $winner = self::objectId($data['winner_customer_id'] ?? $data['winning_bid_customer_id'] ?? null);
        $partner = !array_key_exists('winner_is_partner_member', $data) || $data['winner_is_partner_member'] === true;
        $owner = $data['settlement_owner'] ?? null;
        if (
            $owner === 'partner_invoices_winner'
            && $partner
            && $winnerExists
            && $winner !== null
            && $winner !== ($lot['owned_by_customer_id'] ?? null)
        ) {
            $fields['winning_bid_customer_id'] = $winner;
        }

        return [
            'fields' => $fields,
            'store_end_datetime' => self::laterStoreEnd($lot['store_end_datetime'] ?? null, $end),
            'reason' => null,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $broadcast
     * @param  array<string, mixed>  $lot
     * @return array<string, mixed>
     */
    private static function cancel(array $data, array $broadcast, array $lot): array
    {
        $end = self::datetime($data['closed_at'] ?? $broadcast['end_datetime'] ?? null);

        return [
            'fields' => ['is_closed' => true],
            'store_end_datetime' => self::laterStoreEnd($lot['store_end_datetime'] ?? null, $end),
            'reason' => null,
        ];
    }

    /**
     * @return array{fields: array<string, mixed>, store_end_datetime: null, reason: string}
     */
    private static function blank(string $reason): array
    {
        return [
            'fields' => [],
            'store_end_datetime' => null,
            'reason' => $reason,
        ];
    }

    /**
     * @param  array<string, mixed>  $event
     * @return array<string, mixed>
     */
    private static function lotBroadcast(array $event): array
    {
        $rows = $event['broadcast_on']['data'] ?? null;
        if (!is_array($rows)) {
            return [];
        }

        foreach ($rows as $row) {
            if (!is_array($row) || ($row['vuex'] ?? null) !== 'auctionLot/SOCKET_UPDATE_AUCTION_LOT') {
                continue;
            }
            $update = $row['update'] ?? null;

            return is_array($update) ? self::publicUpdate($update) : [];
        }

        return [];
    }

    /**
     * @param  array<string, mixed>  $update
     * @return array<string, mixed>
     */
    private static function publicUpdate(array $update): array
    {
        $allowed = [
            'current_bid',
            'min_next_bid',
            'end_datetime',
            'is_bid_placed',
            'is_closed',
            'winning_bid_customer_id',
            'latest_bid_customer_id',
            'extended',
            'is_reserve_price_met',
            'is_no_reserve_lot',
        ];
        $kept = [];
        foreach ($allowed as $key) {
            if (array_key_exists($key, $update)) {
                $kept[$key] = $update[$key];
            }
        }

        return $kept;
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $broadcast
     */
    /**
     * Reserve state comes from Cardbase. Our local reserve_price is a different number.
     *
     * @param  array<string, mixed>  $broadcast
     * @param  array<string, mixed>  $fields
     */
    private static function reserveFlags(array $broadcast, array &$fields): void
    {
        if (is_bool($broadcast['is_no_reserve_lot'] ?? null)) {
            $fields['is_no_reserve_lot'] = $broadcast['is_no_reserve_lot'];
        }
        if (is_bool($broadcast['is_reserve_price_met'] ?? null)) {
            $fields['is_reserve_price_met'] = $broadcast['is_reserve_price_met'];
        }
    }

    private static function price(array $data, array $broadcast): ?int
    {
        $fromBroadcast = self::whole($broadcast['current_bid'] ?? null);
        $fromMinor = self::fromMinor($data['new_price_minor'] ?? $data['price_minor'] ?? null);
        $fromData = self::whole($data['current_bid'] ?? null);
        $price = $fromBroadcast ?? $fromMinor ?? $fromData;
        if ($fromBroadcast !== null && $fromMinor !== null && $fromBroadcast !== $fromMinor) {
            return null;
        }
        if ($fromBroadcast !== null && $fromData !== null && $fromBroadcast !== $fromData) {
            return null;
        }

        return $price;
    }

    private static function whole(mixed $value): ?int
    {
        if (!is_int($value) || $value < 0 || $value > 100_000_000) {
            return null;
        }

        return $value;
    }

    private static function minor(mixed $value): ?int
    {
        if (!is_int($value) || $value < 0) {
            return null;
        }

        return $value;
    }

    private static function fromMinor(mixed $value): ?int
    {
        if (!is_int($value) || $value < 0 || $value % 100 !== 0) {
            return null;
        }

        return self::whole(intdiv($value, 100));
    }

    /**
     * A partner leader id, null when Cardbase says the leader is not a partner, or false when the event does not say.
     *
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $broadcast
     * @param  array<string, mixed>  $lot
     */
    private static function leaderId(array $data, array $broadcast, array $lot): string|null|false
    {
        $told = array_key_exists('winning_bid_customer_id', $broadcast)
            || array_key_exists('winning_bid_customer_id', $data)
            || array_key_exists('leader_is_partner_member', $data);
        if (!$told) {
            return false;
        }
        if (($data['leader_is_partner_member'] ?? null) === false) {
            return null;
        }
        $explicitNull = (array_key_exists('winning_bid_customer_id', $broadcast) && $broadcast['winning_bid_customer_id'] === null)
            || (array_key_exists('winning_bid_customer_id', $data) && $data['winning_bid_customer_id'] === null);
        $winner = self::objectId($broadcast['winning_bid_customer_id'] ?? $data['winning_bid_customer_id'] ?? null);
        $owner = self::objectId($lot['owned_by_customer_id'] ?? null);
        if ($winner !== null && $owner !== null && $winner === $owner) {
            return null;
        }
        if ($winner !== null) {
            return $winner;
        }
        if ($explicitNull) {
            return null;
        }

        return false;
    }

    private static function objectId(mixed $value): ?string
    {
        if (!is_string($value) || !preg_match('/\A[a-f0-9]{24}\z/i', $value)) {
            return null;
        }

        return strtolower($value);
    }

    private static function uuid(mixed $value): ?string
    {
        if (!is_string($value) || !preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i', $value)) {
            return null;
        }

        return strtolower($value);
    }

    private static function datetime(mixed $value): ?string
    {
        if (!is_string($value) || strtotime($value) === false) {
            return null;
        }

        return $value;
    }

    public static function laterStoreEnd(mixed $current, ?string $next): ?string
    {
        if ($next === null || !is_string($current) || $current === '') {
            return null;
        }
        $nextTime = strtotime($next);
        $currentTime = strtotime($current);
        if ($nextTime === false || $currentTime === false || $nextTime <= $currentTime) {
            return null;
        }

        return $next;
    }
}
