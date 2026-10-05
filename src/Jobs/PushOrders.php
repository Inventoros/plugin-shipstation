<?php

declare(strict_types=1);

namespace Inventoros\Plugins\ShipStation\Jobs;

use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Support\Carbon;
use Inventoros\Plugins\ShipStation\Kit\Exceptions\PermanentError;
use Inventoros\Plugins\ShipStation\Kit\Jobs\DeadLetterQueue;
use Inventoros\Plugins\ShipStation\Kit\Jobs\IntegrationJob;
use Inventoros\Plugins\ShipStation\Kit\Kit;
use Inventoros\Plugins\ShipStation\Kit\Models\Connection;
use Inventoros\Plugins\ShipStation\Kit\Models\OutboxEntry;
use Inventoros\Plugins\ShipStation\Kit\Models\SyncLog;
use Inventoros\Plugins\ShipStation\Kit\Outbox\Outbox;
use Inventoros\Plugins\ShipStation\Kit\Sync\SyncRecorder;
use Inventoros\Plugins\ShipStation\Sync\Entities;
use Inventoros\Plugins\ShipStation\Sync\OrderPusher;
use Throwable;

/**
 * Drains the connection's order outbox: every order that changed since the
 * last push, in its current state.
 *
 * At most one is queued per connection at a time (unique until it starts),
 * so a burst of order edits becomes one delayed push. An order ShipStation
 * refuses (a validation error) fails on its own: it is logged and kept in
 * the failed list as a PushOrder job, and the other orders still go. Rate
 * limits and server errors stop the batch; the rows not sent stay in the
 * outbox and the kit retries the job.
 */
class PushOrders extends IntegrationJob implements ShouldBeUniqueUntilProcessing
{
    public const KIND = 'order';

    public const BATCH = 50;

    public int $uniqueFor = 600;

    public function __construct(public int $connectionKey) {}

    public static function subject(int $orderId): string
    {
        return 'o'.$orderId;
    }

    public function connectionId(): int
    {
        return $this->connectionKey;
    }

    public function arguments(): array
    {
        return [$this->connectionKey];
    }

    public function uniqueId(): string
    {
        return Kit::key('push', self::KIND, $this->connectionKey);
    }

    public function reference(): ?string
    {
        return 'order push';
    }

    protected function perform(Connection $connection): void
    {
        $outbox = app(Outbox::class);
        $entries = $outbox->due($connection, self::KIND, self::BATCH);

        if ($entries->isEmpty()) {
            $this->scheduleNext($connection);

            return;
        }

        $recorder = app(SyncRecorder::class);
        $pusher = app(OrderPusher::class);
        $run = $recorder->start($connection, 'push', 'orders', 'hook');

        try {
            foreach ($entries as $entry) {
                $orderId = (int) substr($entry->subject, 1);
                $recorder->count($run, 'processed');

                try {
                    $outcome = $pusher->push($connection, $orderId, $run);
                    $recorder->count($run, match ($outcome) {
                        OrderPusher::PUSHED => 'updated',
                        OrderPusher::CANCELLED, OrderPusher::MARKED_SHIPPED => 'updated',
                        default => 'skipped',
                    });
                } catch (PermanentError $error) {
                    if ($error->authentication) {
                        throw $error;
                    }

                    $recorder->count($run, 'failed');
                    $recorder->log($connection, $run, SyncLog::ERROR, $error->getMessage(), [
                        'entity' => Entities::ORDER, 'internal_id' => $orderId, 'action' => 'push',
                    ]);

                    $letter = app(DeadLetterQueue::class)->record($connection, new PushOrder($connection->id, $orderId), SyncRecorder::scrub($connection, $error->getMessage()));
                    Kit::fire('sync_failed', $connection, $letter);
                }

                $outbox->done($entry);
            }
        } catch (Throwable $error) {
            $recorder->finish($run, $error);

            throw $error;
        }

        $recorder->finish($run);

        $this->scheduleNext($connection);
    }

    /**
     * Queue the next push when rows are waiting: now when due, else when the
     * earliest becomes due.
     */
    private function scheduleNext(Connection $connection): void
    {
        $next = OutboxEntry::query()
            ->where('connection_id', $connection->id)
            ->where('kind', self::KIND)
            ->orderBy('available_at')
            ->value('available_at');

        if ($next === null) {
            return;
        }

        $delay = max(0, (int) ceil(now()->diffInSeconds(Carbon::parse($next), false)));

        // The sync driver cannot wait: rows not due yet are left for the
        // scheduled sync command instead of looping here.
        if ($delay > 0 && config('queue.connections.'.($this->connection ?? config('queue.default')).'.driver', config('queue.default')) === 'sync') {
            return;
        }

        dispatch((new static($this->connectionKey))->delay(now()->addSeconds($delay)));
    }
}
