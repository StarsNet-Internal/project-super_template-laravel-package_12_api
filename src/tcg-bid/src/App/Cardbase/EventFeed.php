<?php

namespace StarsNet\Project\TcgBid\App\Cardbase;

/** Turn one GET /events row into the webhook envelope WebhookApplier already accepts. */
class EventFeed
{
    /**
     * @param  array<string, mixed>  $item
     * @return array<string, mixed>|null
     */
    public static function envelope(array $item): ?array
    {
        $dedupe = $item['dedupe_key'] ?? null;
        $type = $item['event_type'] ?? null;
        if (!is_string($dedupe) || $dedupe === '' || strlen($dedupe) > 200 || !is_string($type) || $type === '') {
            return null;
        }

        $event = [
            'dedupe_key' => $dedupe,
            'event_type' => $type,
            'data' => is_array($item['data'] ?? null) ? $item['data'] : [],
        ];
        if (is_string($item['event_id'] ?? null)) {
            $event['event_id'] = $item['event_id'];
        }
        if (is_array($item['broadcast_on'] ?? null)) {
            $event['broadcast_on'] = $item['broadcast_on'];
        }

        return $event;
    }

    /**
     * @param  array<string, mixed>  $page
     */
    public static function cursor(array $page, int $previous): ?int
    {
        $next = $page['next_after_id'] ?? $page['next_cursor'] ?? null;
        if (is_string($next) && preg_match('/\A\d+\z/', $next)) {
            $next = (int) $next;
        }
        if (!is_int($next) || $next < $previous) {
            return null;
        }

        return $next;
    }
}
