<?php

declare(strict_types=1);

namespace Inventoros\Plugins\ShipStation\Jobs;

use App\Enums\OrderStatus;
use Illuminate\Support\Carbon;
use Inventoros\Plugins\ShipStation\Kit\Jobs\IntegrationJob;
use Inventoros\Plugins\ShipStation\Kit\Models\Connection;
use Inventoros\Plugins\ShipStation\Kit\Models\SyncLog;
use Inventoros\Plugins\ShipStation\Kit\Models\SyncRun;
use Inventoros\Plugins\ShipStation\Kit\Outbox\Outbox;
use Inventoros\Plugins\ShipStation\Kit\Sync\CursorStore;
use Inventoros\Plugins\ShipStation\Kit\Sync\SyncRecorder;
use Inventoros\Plugins\ShipStation\ShipStation\ClientFactory;
use Inventoros\Plugins\ShipStation\ShipStation\SyncPolicy;
use Inventoros\Plugins\ShipStation\Support\Core;
use Inventoros\Plugins\ShipStation\Sync\OrderPusher;
use Inventoros\Plugins\ShipStation\Sync\ShipmentFeed;
use Inventoros\Plugins\ShipStation\Sync\Stores;
use Throwable;

/**
 * Initial, incremental and manual sync of one or more resources, in order:
 * stores, orders, shipments.
 *
 *  stores     read the ShipStation stores and ship-from warehouses into
 *             the mapping list
 *  orders     queue a push of every open Inventoros order (initial and
 *             manual only; day to day, order changes push themselves)
 *  shipments  the polling safety net under the SHIP_NOTIFY webhook:
 *             GET /shipments from the ship-date cursor (less a day of
 *             overlap) and record the ones Inventoros does not have yet
 *
 * Pages are applied one at a time and the cursor advances after each, so
 * a run that stops resumes where it left off. After MAX_PAGES pages the
 * job queues its own continuation, so one job never runs for long.
 */
class RunSync extends IntegrationJob
{
    public const RESOURCES = ['stores', 'orders', 'shipments'];

    public const MODES = ['initial', 'incremental', 'manual'];

    private const MAX_PAGES = 10;

    /** ShipStation ship dates are days: re-read the cursor day and the one before. */
    private const OVERLAP_DAYS = 1;

    /**
     * @param  array<int, string>  $resources
     */
    public function __construct(
        public int $connectionKey,
        public array $resources,
        public string $mode = 'incremental',
        public string $trigger = 'schedule',
        public ?int $userId = null,
        public ?int $nextPage = null,
    ) {
        $this->resources = array_values(array_intersect(self::RESOURCES, $resources));
    }

    public function connectionId(): int
    {
        return $this->connectionKey;
    }

    public function arguments(): array
    {
        return [$this->connectionKey, $this->resources, $this->mode, 'retry', $this->userId, $this->nextPage];
    }

    public function reference(): ?string
    {
        return $this->mode.' sync of '.implode(', ', $this->resources);
    }

    protected function perform(Connection $connection): void
    {
        $resource = $this->resources[0] ?? null;

        if ($resource === null) {
            return;
        }

        $recorder = app(SyncRecorder::class);
        $run = $recorder->start($connection, $this->mode, $resource, $this->trigger, $this->userId);

        try {
            $next = match ($resource) {
                'stores' => $this->stores($connection, $run),
                'orders' => $this->orders($connection, $run),
                'shipments' => $this->shipments($connection, $run),
            };
        } catch (Throwable $error) {
            $recorder->finish($run, $error);

            throw $error;
        }

        $recorder->finish($run);

        if ($next !== null) {
            dispatch(new static($this->connectionKey, $this->resources, $this->mode, $this->trigger, $this->userId, $next));

            return;
        }

        $rest = array_slice($this->resources, 1);
        if ($rest !== []) {
            dispatch(new static($this->connectionKey, $rest, $this->mode, $this->trigger, $this->userId));
        }
    }

    private function stores(Connection $connection, SyncRun $run): ?int
    {
        app(Stores::class)->sync($connection, $run);

        return null;
    }

    /**
     * Queue every open order for a push; the pusher decides, per order,
     * whether it is ready (trigger, approval, warehouse) and skips the ones
     * that did not change.
     */
    private function orders(Connection $connection, SyncRun $run): ?int
    {
        if ($this->mode === 'incremental') {
            return null;
        }

        $policy = SyncPolicy::for($connection);
        $outbox = app(Outbox::class);
        $pusher = app(OrderPusher::class);
        $recorder = app(SyncRecorder::class);
        $queued = 0;

        Core::orders((int) $connection->organization_id)
            ->whereIn('status', [OrderStatus::PENDING->value, OrderStatus::PROCESSING->value])
            ->orderBy('id')
            ->select('*')
            ->chunk(200, function ($orders) use ($connection, $outbox, $pusher, $recorder, $run, &$queued) {
                foreach ($orders as $order) {
                    $recorder->count($run, 'processed');

                    if ($pusher->readiness($connection, $order) !== null) {
                        $recorder->count($run, 'skipped');

                        continue;
                    }

                    $outbox->put($connection, PushOrders::KIND, PushOrders::subject((int) $order->id));
                    $recorder->count($run, 'updated');
                    $queued++;
                }
            });

        $recorder->log($connection, $run, SyncLog::INFO, "Queued {$queued} open order(s) ready to ship for a push to ShipStation (trigger: {$policy->trigger()}).", ['action' => 'queue_push']);

        if ($queued > 0) {
            PushOrders::dispatch($connection->id);
        }

        return null;
    }

    /**
     * @return int|null the page to continue from
     */
    private function shipments(Connection $connection, SyncRun $run): ?int
    {
        $policy = SyncPolicy::for($connection);

        if (! $policy->importsShipments()) {
            return null;
        }

        $client = app(ClientFactory::class)->make($connection);
        $cursors = app(CursorStore::class);
        $feed = app(ShipmentFeed::class);

        // A continuation reads the same query it started (the position may
        // have moved on since): the start date travels in the cursor.
        $saved = explode('|', (string) $cursors->get($connection, 'shipments')?->cursor);
        $start = $this->nextPage !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', $saved[0]) === 1
            ? $saved[0]
            : $this->startDate($connection, $policy, $cursors);
        $page = $this->nextPage ?? 1;

        for ($pages = 0; $pages < self::MAX_PAGES; $pages++) {
            $result = $client->shipments(['shipDateStart' => $start], $page);
            $latest = $feed->apply($connection, $result, $run);

            $cursors->advance($connection, 'shipments', $start.'|'.$page, $latest);

            if (($page = $result->nextPage()) === null) {
                $cursors->advance($connection, 'shipments', null, null);

                return null;
            }
        }

        return $page;
    }

    private function startDate(Connection $connection, SyncPolicy $policy, CursorStore $cursors): string
    {
        $position = $this->mode === 'incremental' ? $cursors->position($connection, 'shipments') : null;

        if ($position !== null) {
            return Carbon::instance($position)->subDays(self::OVERLAP_DAYS)->toDateString();
        }

        return $policy->shipmentsSince() ?? ($connection->created_at ?? now())->copy()->subDay()->toDateString();
    }
}
