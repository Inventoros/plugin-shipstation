<?php

declare(strict_types=1);

namespace Inventoros\Plugins\ShipStation\Sync;

use Inventoros\Plugins\ShipStation\Jobs\ImportShipments;
use Inventoros\Plugins\ShipStation\Kit\Exceptions\PermanentError;
use Inventoros\Plugins\ShipStation\Kit\Jobs\DeadLetterQueue;
use Inventoros\Plugins\ShipStation\Kit\Kit;
use Inventoros\Plugins\ShipStation\Kit\Models\Connection;
use Inventoros\Plugins\ShipStation\Kit\Models\SyncLog;
use Inventoros\Plugins\ShipStation\Kit\Models\SyncRun;
use Inventoros\Plugins\ShipStation\Kit\Sync\SyncRecorder;
use Inventoros\Plugins\ShipStation\ShipStation\Page;

/**
 * Applies a page of ShipStation shipments (from a webhook's resource URL,
 * the poll, or a retry) through ShipmentImporter, one shipment at a time.
 *
 * A shipment that cannot be recorded (its order was cancelled, a line is
 * unknown) fails on its own: it is logged, counted, and kept in the failed
 * list as an ImportShipments job for its ShipStation order, so it can be
 * retried after the cause is fixed. The other shipments still import.
 * Transient errors (ShipStation down, rate limits) are thrown to the job,
 * which retries the whole page; shipments already recorded are then
 * recognised as duplicates.
 */
final class ShipmentFeed
{
    public function __construct(
        private readonly ShipmentImporter $importer,
        private readonly SyncRecorder $recorder,
    ) {}

    /**
     * @param  Page<array<string, mixed>>  $page
     * @return \Carbon\CarbonInterface|null the latest ship date on the page
     */
    public function apply(Connection $connection, Page $page, SyncRun $run, bool $deadLetterFailures = true): ?\Carbon\CarbonInterface
    {
        $latest = null;

        foreach ($page->items as $shipment) {
            $this->recorder->count($run, 'processed');

            if ($shipment['ship_date'] !== null) {
                $day = \Illuminate\Support\Carbon::parse($shipment['ship_date'], 'UTC')->startOfDay();
                $latest = $latest === null || $day->gt($latest) ? $day : $latest;
            }

            try {
                $outcome = $this->importer->import($connection, $shipment, $run);
                $this->recorder->count($run, $outcome === ShipmentImporter::CREATED ? 'created' : 'skipped');
            } catch (PermanentError $error) {
                $this->recorder->count($run, 'failed');
                $this->recorder->log($connection, $run, SyncLog::ERROR, $error->getMessage(), [
                    'entity' => Entities::SHIPMENT, 'external_id' => (string) $shipment['id'], 'action' => 'import',
                ]);

                if ($deadLetterFailures && $shipment['order_id'] !== null) {
                    $this->deadLetter($connection, $shipment, $error->getMessage());
                }
            }
        }

        return $latest;
    }

    /**
     * Keep the failure in the failed list once: the poll reads the same
     * shipment again until it is fixed, and must not add it every time.
     *
     * @param  array<string, mixed>  $shipment
     */
    private function deadLetter(Connection $connection, array $shipment, string $error): void
    {
        $job = new ImportShipments($connection->id, ['orderId' => (string) $shipment['order_id']], 'shipment '.$shipment['id']);

        $open = app(DeadLetterQueue::class)->open($connection)
            ->where('kind', $job->kind())
            ->where('reference', $job->reference())
            ->exists();

        if ($open) {
            return;
        }

        $letter = app(DeadLetterQueue::class)->record($connection, $job, SyncRecorder::scrub($connection, $error));
        Kit::fire('sync_failed', $connection, $letter);
    }
}
