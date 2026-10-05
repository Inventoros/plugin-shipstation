<?php

declare(strict_types=1);

namespace Inventoros\Plugins\ShipStation\Jobs;

use Inventoros\Plugins\ShipStation\Kit\Exceptions\PermanentError;
use Inventoros\Plugins\ShipStation\Kit\Jobs\IntegrationJob;
use Inventoros\Plugins\ShipStation\Kit\Models\Connection;
use Inventoros\Plugins\ShipStation\Kit\Sync\SyncRecorder;
use Inventoros\Plugins\ShipStation\ShipStation\ClientFactory;
use Inventoros\Plugins\ShipStation\Sync\ShipmentFeed;
use Throwable;

/**
 * Reads the ShipStation shipments matching $filters (one ShipStation order,
 * usually) and records the ones Inventoros does not have yet. This is the
 * job a failed shipment import is kept as, so "Retry" in the failed list
 * fetches it again once the cause is fixed; shipments already recorded are
 * duplicates and change nothing.
 */
class ImportShipments extends IntegrationJob
{
    private const MAX_PAGES = 10;

    /**
     * @param  array<string, string>  $filters  e.g. ['orderId' => '123']
     */
    public function __construct(
        public int $connectionKey,
        public array $filters,
        public ?string $label = null,
    ) {
        $this->filters = array_intersect_key($filters, array_flip(['orderId', 'orderNumber', 'shipDateStart', 'shipDateEnd', 'trackingNumber']));
    }

    public function connectionId(): int
    {
        return $this->connectionKey;
    }

    public function arguments(): array
    {
        return [$this->connectionKey, $this->filters, $this->label];
    }

    public function reference(): ?string
    {
        return $this->label ?? 'shipments '.http_build_query($this->filters);
    }

    protected function perform(Connection $connection): void
    {
        if ($this->filters === []) {
            return;
        }

        $recorder = app(SyncRecorder::class);
        $client = app(ClientFactory::class)->make($connection);
        $feed = app(ShipmentFeed::class);
        $run = $recorder->start($connection, 'manual', 'shipments', 'retry');

        try {
            $page = 1;

            for ($pages = 0; $pages < self::MAX_PAGES; $pages++) {
                $result = $client->shipments($this->filters, $page);
                $feed->apply($connection, $result, $run, deadLetterFailures: false);

                if (($page = $result->nextPage()) === null) {
                    break;
                }
            }
        } catch (Throwable $error) {
            $recorder->finish($run, $error);

            throw $error;
        }

        $run = $recorder->finish($run);

        // A shipment that still cannot be recorded keeps this job in the
        // failed list.
        if ($run->failed > 0) {
            $error = $run->logs()->where('level', 'error')->latest('id')->value('message');

            throw new PermanentError((string) ($error ?? 'A ShipStation shipment could not be recorded.'));
        }
    }
}
