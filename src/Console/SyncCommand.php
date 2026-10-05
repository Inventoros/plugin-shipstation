<?php

declare(strict_types=1);

namespace Inventoros\Plugins\ShipStation\Console;

use Illuminate\Console\Command;
use Inventoros\Plugins\ShipStation\Jobs\ProcessWebhook;
use Inventoros\Plugins\ShipStation\Jobs\PushOrders;
use Inventoros\Plugins\ShipStation\Jobs\RunSync;
use Inventoros\Plugins\ShipStation\Kit\Models\Connection;
use Inventoros\Plugins\ShipStation\Kit\Models\WebhookInboxEntry;
use Inventoros\Plugins\ShipStation\Kit\Outbox\Outbox;

/**
 * shipstation:sync, every 15 minutes: for each connection that can sync,
 * queue an incremental shipment poll (the safety net under SHIP_NOTIFY),
 * re-queue inbox entries left unprocessed (a worker died, the connection
 * was paused) and drain due order pushes. Only queues work.
 */
final class SyncCommand extends Command
{
    protected $signature = 'shipstation:sync {--connection= : Only this connection id}';

    protected $description = 'Queue the ShipStation shipment poll and pick up waiting webhook and push work';

    public function handle(Outbox $outbox): int
    {
        $connections = Connection::query()
            ->where('status', Connection::CONNECTED)
            ->when($this->option('connection'), fn ($q, $id) => $q->whereKey((int) $id))
            ->get();

        foreach ($connections as $connection) {
            if (! $connection->canSync()) {
                $this->line("{$connection->name}: paused, skipped.");

                continue;
            }

            RunSync::dispatch($connection->id, ['shipments'], 'incremental', 'schedule');

            $waiting = WebhookInboxEntry::query()
                ->where('connection_id', $connection->id)
                ->whereIn('status', [WebhookInboxEntry::RECEIVED, WebhookInboxEntry::FAILED])
                ->where('updated_at', '<', now()->subMinutes(2))
                ->orderBy('id')
                ->limit(500)
                ->pluck('id');

            foreach ($waiting as $entryId) {
                ProcessWebhook::dispatch($connection->id, (int) $entryId);
            }

            if ($outbox->hasDue($connection, PushOrders::KIND)) {
                PushOrders::dispatch($connection->id);
            }

            $this->line("{$connection->name}: shipment poll queued, {$waiting->count()} webhook(s) re-queued.");
        }

        return self::SUCCESS;
    }
}
