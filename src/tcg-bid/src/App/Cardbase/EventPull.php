<?php

namespace StarsNet\Project\TcgBid\App\Cardbase;

use StarsNet\Project\TcgBid\App\Models\CardbaseCursor;

/** Replay GET /events through the webhook applier. Dedupe makes a repeated cursor safe. */
class EventPull
{
    private const TYPES = 'bid.placed,bid.outbid,lot.extended,lot.published,lot.closed,lot.cancelled';

    public function __construct(private PartnerClient $client, private WebhookApplier $applier)
    {
    }

    /**
     * @return array{ok: bool, reason: ?string, applied: int, after_id: int}
     */
    public function run(): array
    {
        if (!$this->client->configured()) {
            return ['ok' => false, 'reason' => 'not_configured', 'applied' => 0, 'after_id' => 0];
        }

        $saved = CardbaseCursor::where('key', 'events')->first();
        $after = is_numeric($saved->value ?? null) ? (int) $saved->value : 0;
        $applied = 0;
        $pages = 0;
        do {
            $page = $this->client->get('/events', [
                'after_id' => $after,
                'limit' => 100,
                'types' => self::TYPES,
            ]);
            $rows = is_array($page['data'] ?? null) ? $page['data'] : [];
            foreach ($rows as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $event = EventFeed::envelope($row);
                if ($event === null) {
                    continue;
                }
                $result = $this->applier->apply($event);
                if (!$result['ok']) {
                    return ['ok' => false, 'reason' => $result['reason'] ?? 'apply_failed', 'applied' => $applied, 'after_id' => $after];
                }
                $applied++;
                $id = $row['id'] ?? null;
                if (is_numeric($id) && (int) $id > $after) {
                    $after = (int) $id;
                    CardbaseCursor::updateOrCreate(['key' => 'events'], ['value' => $after]);
                }
            }
            $next = EventFeed::cursor($page, $after);
            if ($next !== null && $next > $after) {
                $after = $next;
                CardbaseCursor::updateOrCreate(['key' => 'events'], ['value' => $after]);
            }
            $more = ($page['has_more'] ?? false) === true && $rows !== [];
            $pages++;
        } while ($more && $pages < 500);

        return ['ok' => true, 'reason' => null, 'applied' => $applied, 'after_id' => $after];
    }
}
