<?php

declare(strict_types=1);

namespace Inventoros\Plugins\ShipStation\Jobs;

use Inventoros\Plugins\ShipStation\Kit\Jobs\IntegrationJob;
use Inventoros\Plugins\ShipStation\Kit\Models\Connection;
use Inventoros\Plugins\ShipStation\Kit\Sync\SyncRecorder;
use Inventoros\Plugins\ShipStation\Sync\OrderPusher;
use Throwable;

/**
 * Pushes one order now: the "Push to ShipStation" and "Resync" buttons, and
 * a retry from the failed list. $force pushes an order the trigger setting
 * would still hold back (a person decided it is ready); it never pushes an
 * order that is waiting for approval, cancelled or shipped.
 */
class PushOrder extends IntegrationJob
{
    public function __construct(
        public int $connectionKey,
        public int $orderId,
        public bool $force = false,
        public ?int $userId = null,
    ) {}

    public function connectionId(): int
    {
        return $this->connectionKey;
    }

    public function arguments(): array
    {
        return [$this->connectionKey, $this->orderId, $this->force, $this->userId];
    }

    public function reference(): ?string
    {
        return "order #{$this->orderId}";
    }

    protected function perform(Connection $connection): void
    {
        $recorder = app(SyncRecorder::class);
        $run = $recorder->start($connection, 'manual', 'orders', $this->userId === null ? 'retry' : 'user', $this->userId);
        $recorder->count($run, 'processed');

        try {
            $outcome = app(OrderPusher::class)->push($connection, $this->orderId, $run, $this->force);
        } catch (Throwable $error) {
            $recorder->count($run, 'failed');
            $recorder->finish($run, $error);

            throw $error;
        }

        $recorder->count($run, in_array($outcome, [OrderPusher::PUSHED, OrderPusher::CANCELLED, OrderPusher::MARKED_SHIPPED], true) ? 'updated' : 'skipped');
        $recorder->finish($run);
    }
}
