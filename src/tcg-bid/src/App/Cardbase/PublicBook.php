<?php

namespace StarsNet\Project\TcgBid\App\Cardbase;

/**
 * Public price and bid history shared with every client.
 * A proxy ceiling, paddle, and Cardbase status are never part of this book.
 */
class PublicBook
{
    /**
     * Drop a lower price from an event that is not a relist. A later webhook
     * must not move the standing price backwards after the bid already wrote it.
     *
     * @param  array<string, mixed>  $fields
     * @return array<string, mixed>
     */
    public static function keep(array $fields, ?int $previousBid, string $eventType): array
    {
        if ($eventType === 'lot.published') {
            return $fields;
        }

        $incoming = $fields['current_bid'] ?? null;
        if (!is_int($incoming) || $previousBid === null || $incoming >= $previousBid) {
            return $fields;
        }

        foreach ([
            'current_bid',
            'is_bid_placed',
            'is_reserve_price_met',
            'min_next_bid',
            'winning_bid_customer_id',
            'latest_bid_customer_id',
        ] as $key) {
            unset($fields[$key]);
        }
        if ($eventType !== 'lot.closed') {
            unset($fields['end_datetime'], $fields['extended']);
        }

        return $fields;
    }

    /**
     * Cardbase public bid rows, oldest first. Hidden rows are skipped.
     * The amount is the executed public price, including a public MAX row.
     *
     * @param  array<int, array<string, mixed>>  $bids
     * @return array<int, array{_id: string, winning_bid_customer_id: ?string, current_bid: int, created_at?: string}>
     */
    public static function historyRows(array $bids): array
    {
        $rows = [];
        foreach ($bids as $row) {
            if (!is_array($row) || ($row['is_hidden'] ?? false) === true) {
                continue;
            }
            $bid = $row['bid'] ?? null;
            if (!is_int($bid) || $bid < 0 || $bid > 100_000_000) {
                continue;
            }
            $id = $row['_id'] ?? null;
            if (!is_string($id) || $id === '' || strlen($id) > 80) {
                continue;
            }
            $partner = ($row['is_partner_member'] ?? false) === true;
            $customer = $partner ? self::objectId($row['customer_id'] ?? null) : null;
            $item = [
                '_id' => $id,
                'winning_bid_customer_id' => $customer,
                'current_bid' => $bid,
                '_seq' => is_int($row['seq'] ?? null) ? $row['seq'] : 0,
                '_at' => is_string($row['created_at'] ?? null) ? $row['created_at'] : '',
            ];
            if (is_string($row['created_at'] ?? null) && $row['created_at'] !== '') {
                $item['created_at'] = $row['created_at'];
            }
            $rows[] = $item;
        }

        usort($rows, function (array $left, array $right): int {
            $seq = $left['_seq'] <=> $right['_seq'];
            if ($seq !== 0) {
                return $seq;
            }

            return strcmp($left['_at'], $right['_at']);
        });

        foreach ($rows as $index => $row) {
            unset($rows[$index]['_seq'], $rows[$index]['_at']);
        }

        return array_values($rows);
    }

    private static function objectId(mixed $value): ?string
    {
        if (!is_string($value) || !preg_match('/\A[a-f0-9]{24}\z/i', $value)) {
            return null;
        }

        return strtolower($value);
    }
}
