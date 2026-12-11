<?php

namespace StarsNet\Project\TcgBid\App\Cardbase;

/**
 * Decide whether one Cardbase catalog row links or refreshes one of our lots.
 * Syndicated rows with no external id and no existing link are ignored.
 */
class CatalogLot
{
    /**
     * @param  array<string, mixed>  $remote
     * @param  array<string, mixed>|null  $local
     * @return array{action: string, cardbase_auction_lot_id: ?string, fields: array<string, mixed>, reason: ?string}
     */
    public static function plan(array $remote, ?array $local): array
    {
        $skip = ['action' => 'skip', 'cardbase_auction_lot_id' => null, 'fields' => [], 'reason' => 'not_ours'];
        $uuid = self::uuid($remote['auction_lot_id'] ?? $remote['_id'] ?? null);
        if ($uuid === null || $local === null) {
            return $skip;
        }

        $external = self::objectId($remote['external_lot_id'] ?? null);
        $localId = self::objectId($local['_id'] ?? null);
        $linked = self::uuid($local['cardbase_auction_lot_id'] ?? null);
        $externalMatches = $external !== null && $localId !== null && $external === $localId;
        $uuidMatches = $linked !== null && $linked === $uuid;
        if (!$externalMatches && !$uuidMatches) {
            return $skip;
        }
        if ($linked !== null && $linked !== $uuid) {
            return ['action' => 'skip', 'cardbase_auction_lot_id' => null, 'fields' => [], 'reason' => 'id_conflict'];
        }

        return [
            'action' => $linked === null ? 'link' : 'refresh',
            'cardbase_auction_lot_id' => $uuid,
            'fields' => self::fields($remote, $local),
            'reason' => null,
        ];
    }

    /**
     * @param  array<string, mixed>  $remote
     * @param  array<string, mixed>  $local
     * @return array<string, mixed>
     */
    private static function fields(array $remote, array $local): array
    {
        $fields = [];
        $price = self::whole($remote['current_bid'] ?? null);
        if ($price !== null) {
            $fields['current_bid'] = $price;
        }
        if (is_bool($remote['is_no_reserve_lot'] ?? null)) {
            $fields['is_no_reserve_lot'] = $remote['is_no_reserve_lot'];
        }
        if (is_bool($remote['is_reserve_price_met'] ?? null)) {
            $fields['is_reserve_price_met'] = $remote['is_reserve_price_met'];
        }
        $increments = self::increments($remote['bid_incremental_settings']['increments'] ?? null);
        if ($increments !== null) {
            $settings = is_array($local['bid_incremental_settings'] ?? null) ? $local['bid_incremental_settings'] : [];
            $settings['increments'] = $increments;
            $fields['bid_incremental_settings'] = $settings;
        }
        $next = self::whole($remote['min_next_bid'] ?? null);
        if ($next !== null) {
            $fields['min_next_bid'] = $next;
        }
        if (is_bool($remote['is_bid_placed'] ?? null)) {
            $fields['is_bid_placed'] = $remote['is_bid_placed'];
        }
        if (is_bool($remote['is_closed'] ?? null)) {
            $fields['is_closed'] = $remote['is_closed'];
        }
        $end = self::datetime($remote['end_datetime'] ?? null);
        if ($end !== null) {
            $fields['end_datetime'] = $end;
        }

        if (array_key_exists('winning_bid_customer_id', $remote) || array_key_exists('leader_is_partner_member', $remote)) {
            $fields['winning_bid_customer_id'] = self::leader($remote, $local);
        }
        if (array_key_exists('latest_bid_customer_id', $remote) || array_key_exists('leader_is_partner_member', $remote)) {
            $latest = ($remote['leader_is_partner_member'] ?? true) === false
                ? null
                : self::objectId($remote['latest_bid_customer_id'] ?? null);
            $fields['latest_bid_customer_id'] = $latest;
        }

        return $fields;
    }

    /**
     * @param  array<string, mixed>  $remote
     * @param  array<string, mixed>  $local
     */
    private static function leader(array $remote, array $local): ?string
    {
        if (($remote['leader_is_partner_member'] ?? true) === false) {
            return null;
        }
        $winner = self::objectId($remote['winning_bid_customer_id'] ?? null);
        $owner = self::objectId($local['owned_by_customer_id'] ?? null);
        if ($winner !== null && $owner !== null && $winner === $owner) {
            return null;
        }

        return $winner;
    }

    private static function whole(mixed $value): ?int
    {
        if (!is_int($value) || $value < 0 || $value > 100_000_000) {
            return null;
        }

        return $value;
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

    /**
     * @return array<int, array{from: int, to: int|null, increment: int}>|null
     */
    private static function increments(mixed $rows): ?array
    {
        if (!is_array($rows) || $rows === [] || count($rows) > 30) {
            return null;
        }
        $out = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                return null;
            }
            $from = $row['from'] ?? null;
            $increment = $row['increment'] ?? null;
            $to = array_key_exists('to', $row) ? $row['to'] : null;
            if (!is_int($from) || $from < 0 || !is_int($increment) || $increment <= 0) {
                return null;
            }
            if ($to !== null && !is_int($to)) {
                return null;
            }
            $out[] = ['from' => $from, 'to' => $to, 'increment' => $increment];
        }

        return $out;
    }

    private static function datetime(mixed $value): ?string
    {
        if (!is_string($value) || strtotime($value) === false) {
            return null;
        }

        return $value;
    }
}
