<?php

declare(strict_types=1);

namespace Inventoros\Plugins\ShipStation\Http\Controllers;

use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inventoros\Plugins\ShipStation\Jobs\Disconnect;
use Inventoros\Plugins\ShipStation\Jobs\PushOrder;
use Inventoros\Plugins\ShipStation\Jobs\RunSync;
use Inventoros\Plugins\ShipStation\Kit\Connections\ConnectionHealth;
use Inventoros\Plugins\ShipStation\Kit\Jobs\DeadLetterQueue;
use Inventoros\Plugins\ShipStation\Kit\Jobs\TestConnection;
use Inventoros\Plugins\ShipStation\Kit\Mapping\MappingConflict;
use Inventoros\Plugins\ShipStation\Kit\Mapping\MappingStore;
use Inventoros\Plugins\ShipStation\Kit\Models\Connection;
use Inventoros\Plugins\ShipStation\Kit\Models\DeadLetter;
use Inventoros\Plugins\ShipStation\Kit\Models\Mapping;
use Inventoros\Plugins\ShipStation\ShipStation\Account;
use Inventoros\Plugins\ShipStation\ShipStation\SyncPolicy;
use Inventoros\Plugins\ShipStation\ShipStationPlugin;
use Inventoros\Plugins\ShipStation\Support\Core;
use Inventoros\Plugins\ShipStation\Support\Permissions;
use Inventoros\Plugins\ShipStation\Sync\Entities;
use Inventoros\Plugins\ShipStation\Sync\Stores;
use InvalidArgumentException;

/**
 * Every write the pages make, under /p/shipstation/actions (web group:
 * session, CSRF, sign-in). Each one checks shipstation.manage on the
 * server and loads records only from the user's organization (another
 * organization's id is a 404). Nothing here calls ShipStation: tests,
 * pushes, syncs and disconnects are queued.
 */
final class ActionsController extends Controller
{
    public function storeConnection(Request $request): RedirectResponse
    {
        $user = $this->authorizeManage($request);
        $data = $this->validateConnection($request, null);
        $organizationId = (int) $user->organization_id;
        $account = Account::fingerprint($data['api_key']);

        if (Connection::query()->forOrganization($organizationId)->where('shop_domain', $account)->exists()) {
            throw ValidationException::withMessages(['api_key' => __('shipstation::messages.account_taken')]);
        }

        $connection = Connection::create([
            'organization_id' => $organizationId,
            'acting_user_id' => $user->id,
            'name' => $data['name'],
            'shop_domain' => $account,
            'credentials' => [
                'api_key' => trim($data['api_key']),
                'api_secret' => trim($data['api_secret']),
                'webhook_token' => Str::random(40),
            ],
            'status' => Connection::PENDING,
            'settings' => SyncPolicy::sanitize($data + ['shipments_since' => $data['shipments_since'] ?? now()->toDateString()]),
        ]);

        TestConnection::dispatch($connection->id, $user->id);

        return back()->with('success', __('shipstation::messages.connection_saved'));
    }

    public function updateConnection(Request $request, int $connection): RedirectResponse
    {
        $user = $this->authorizeManage($request);
        $record = $this->connection($request, $connection);
        $data = $this->validateConnection($request, $record);

        $credentials = $record->credentials ?? [];
        $retest = false;

        if (($data['api_key'] ?? '') !== '' || ($data['api_secret'] ?? '') !== '') {
            if (($data['api_key'] ?? '') === '' || ($data['api_secret'] ?? '') === '') {
                throw ValidationException::withMessages(['api_secret' => __('shipstation::messages.key_and_secret')]);
            }

            $account = Account::fingerprint($data['api_key']);
            $taken = Connection::query()->forOrganization((int) $record->organization_id)
                ->where('shop_domain', $account)->whereKeyNot($record->id)->exists();

            if ($taken) {
                throw ValidationException::withMessages(['api_key' => __('shipstation::messages.account_taken')]);
            }

            $credentials['api_key'] = trim($data['api_key']);
            $credentials['api_secret'] = trim($data['api_secret']);
            $record->shop_domain = $account;
            $retest = true;
        }

        // Pushed orders are found again by their orderKey, so the prefix is
        // fixed once the first order went out.
        $prefix = (string) ($data['order_key_prefix'] ?? '');
        if (array_key_exists('order_key_prefix', $data)
            && $prefix !== SyncPolicy::for($record)->all()['order_key_prefix']
            && Mapping::query()->where('connection_id', $record->id)->where('entity', Entities::ORDER)->exists()) {
            throw ValidationException::withMessages(['order_key_prefix' => __('shipstation::messages.prefix_locked')]);
        }

        $credentials['webhook_token'] ??= Str::random(40);

        $record->forceFill([
            'name' => $data['name'],
            'acting_user_id' => $user->id,
            'credentials' => $credentials,
            'settings' => SyncPolicy::sanitize($data, $record->settings ?? []),
        ]);

        if ($retest) {
            $record->status = Connection::PENDING;
        }

        $record->save();

        if ($retest) {
            TestConnection::dispatch($record->id, $user->id);
        }

        return back()->with('success', __('shipstation::messages.connection_updated'));
    }

    public function testConnection(Request $request, int $connection): RedirectResponse
    {
        $user = $this->authorizeManage($request);
        $record = $this->connection($request, $connection);

        TestConnection::dispatch($record->id, $user->id);

        return back()->with('success', __('shipstation::messages.test_queued'));
    }

    public function resumeConnection(Request $request, int $connection): RedirectResponse
    {
        $this->authorizeManage($request);
        app(ConnectionHealth::class)->resume($this->connection($request, $connection));

        return back()->with('success', __('shipstation::messages.resumed'));
    }

    /**
     * Stop syncing at once, then unsubscribe the webhooks and delete the
     * connection in the background. Orders and shipments stay.
     */
    public function destroyConnection(Request $request, int $connection): RedirectResponse
    {
        $this->authorizeManage($request);
        $record = $this->connection($request, $connection);

        $record->forceFill(['status' => Connection::DISCONNECTED])->save();
        Disconnect::dispatch($record->id);

        return redirect()->route(ShipStationPlugin::ROUTE.'overview')->with('success', __('shipstation::messages.connection_removed'));
    }

    public function sync(Request $request, int $connection): RedirectResponse
    {
        $user = $this->authorizeManage($request);
        $record = $this->connection($request, $connection);

        $data = $request->validate([
            'resource' => ['required', Rule::in(['all', ...RunSync::RESOURCES])],
            'mode' => ['nullable', Rule::in(RunSync::MODES)],
        ]);

        if (! $record->canSync()) {
            return back()->with('error', __('shipstation::messages.cannot_sync'));
        }

        $resources = $data['resource'] === 'all' ? RunSync::RESOURCES : [$data['resource']];

        RunSync::dispatch($record->id, $resources, $data['mode'] ?? 'manual', 'user', $user->id);

        return back()->with('success', __('shipstation::messages.sync_queued'));
    }

    /**
     * Push one order by its number, whatever the trigger setting says (it
     * must still be approved and open).
     */
    public function pushOrder(Request $request, int $connection): RedirectResponse
    {
        $user = $this->authorizeManage($request);
        $record = $this->connection($request, $connection);
        $data = $request->validate(['order_number' => ['required', 'string', 'max:64']]);

        $order = Core::orders((int) $user->organization_id)->where('order_number', trim($data['order_number']))->first();

        if ($order === null) {
            throw ValidationException::withMessages(['order_number' => __('shipstation::messages.order_not_found')]);
        }

        if (! $record->canSync()) {
            return back()->with('error', __('shipstation::messages.cannot_sync'));
        }

        PushOrder::dispatch($record->id, (int) $order->id, true, $user->id);

        return back()->with('success', __('shipstation::messages.push_queued', ['number' => $order->order_number]));
    }

    /**
     * Link a ShipStation store or ship-from warehouse to an Inventoros
     * warehouse ("default" makes a store the default one).
     */
    public function linkMapping(Request $request, int $mapping): RedirectResponse
    {
        $this->authorizeManage($request);
        $row = $this->mapping($request, $mapping);

        if (! in_array($row->entity, [Entities::STORE, Entities::WAREHOUSE], true)) {
            return back()->with('error', __('shipstation::messages.cannot_link'));
        }

        $data = $request->validate(['warehouse_id' => ['required', 'string', 'max:20']]);
        $warehouseId = null;

        if ($data['warehouse_id'] !== 'default' || $row->entity !== Entities::STORE) {
            $warehouse = Core::warehouses((int) $row->organization_id)->find((int) $data['warehouse_id']);

            if ($warehouse === null) {
                throw ValidationException::withMessages(['warehouse_id' => __('shipstation::messages.unknown_warehouse')]);
            }

            $warehouseId = (int) $warehouse->id;
        }

        try {
            app(Stores::class)->map($row, $warehouseId);
        } catch (MappingConflict $conflict) {
            throw ValidationException::withMessages(['warehouse_id' => __('shipstation::messages.mapping_taken')]);
        }

        return back()->with('success', __('shipstation::messages.mapping_linked'));
    }

    public function confirmMapping(Request $request, int $mapping): RedirectResponse
    {
        $this->authorizeManage($request);
        $row = $this->mapping($request, $mapping);

        if ($row->status !== Mapping::SUGGESTED || $row->internal_id === null) {
            return back()->with('error', __('shipstation::messages.nothing_to_confirm'));
        }

        app(MappingStore::class)->mark($row, Mapping::MAPPED);

        return back()->with('success', __('shipstation::messages.mapping_confirmed'));
    }

    public function resetMapping(Request $request, int $mapping): RedirectResponse
    {
        $this->authorizeManage($request);
        $row = $this->mapping($request, $mapping);

        if (! in_array($row->entity, [Entities::STORE, Entities::WAREHOUSE], true)) {
            return back()->with('error', __('shipstation::messages.cannot_reset'));
        }

        app(MappingStore::class)->unlink($row, Mapping::PENDING);

        return back()->with('success', __('shipstation::messages.mapping_reset'));
    }

    /**
     * Resync one record: push an order again (forced), or fetch the
     * shipments of a ShipStation order again.
     */
    public function resyncMapping(Request $request, int $mapping): RedirectResponse
    {
        $user = $this->authorizeManage($request);
        $row = $this->mapping($request, $mapping);
        $connection = Connection::query()->forOrganization((int) $row->organization_id)->findOrFail($row->connection_id);

        if (! $connection->canSync()) {
            return back()->with('error', __('shipstation::messages.cannot_sync'));
        }

        if ($row->entity === Entities::ORDER && $row->isMapped()) {
            PushOrder::dispatch($connection->id, (int) $row->internal_id, true, $user->id);

            return back()->with('success', __('shipstation::messages.resync_queued'));
        }

        if ($row->entity === Entities::ORDER && $row->meta('ss_order_id') !== null
            || $row->entity === Entities::SHIPMENT && $row->external_parent_id !== null) {
            $ssOrder = (string) ($row->entity === Entities::ORDER ? $row->meta('ss_order_id') : $row->external_parent_id);
            \Inventoros\Plugins\ShipStation\Jobs\ImportShipments::dispatch($connection->id, ['orderId' => $ssOrder], 'order '.$ssOrder);

            return back()->with('success', __('shipstation::messages.resync_queued'));
        }

        return back()->with('error', __('shipstation::messages.cannot_resync'));
    }

    public function retryDeadLetter(Request $request, int $deadLetter): RedirectResponse
    {
        $user = $this->authorizeManage($request);
        $letter = $this->deadLetter($request, $deadLetter);

        try {
            app(DeadLetterQueue::class)->retry($letter, $user->id);
        } catch (InvalidArgumentException $error) {
            return back()->with('error', $error->getMessage());
        }

        return back()->with('success', __('shipstation::messages.retry_queued'));
    }

    public function dismissDeadLetter(Request $request, int $deadLetter): RedirectResponse
    {
        $user = $this->authorizeManage($request);
        app(DeadLetterQueue::class)->dismiss($this->deadLetter($request, $deadLetter), $user->id);

        return back()->with('success', __('shipstation::messages.dismissed'));
    }

    /**
     * @return array<string, mixed>
     */
    private function validateConnection(Request $request, ?Connection $existing): array
    {
        $secret = $existing === null ? 'required' : 'nullable';

        return $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'api_key' => [$secret, 'string', 'max:255'],
            'api_secret' => [$secret, 'string', 'max:255'],
            'push_trigger' => ['required', Rule::in(SyncPolicy::TRIGGERS)],
            'push_cancellations' => ['required', 'boolean'],
            'push_shipped' => ['required', 'boolean'],
            'only_mapped_warehouses' => ['required', 'boolean'],
            'import_shipments' => ['required', 'boolean'],
            'notify_customer' => ['required', 'boolean'],
            'shipments_since' => ['nullable', 'date'],
            'order_key_prefix' => ['nullable', 'string', 'max:20', 'regex:/^[A-Za-z0-9_-]*$/'],
        ]);
    }

    private function authorizeManage(Request $request): User
    {
        $user = $request->user();

        abort_unless(Permissions::canManage($user), 403);

        return $user;
    }

    private function connection(Request $request, int $id): Connection
    {
        return Connection::query()->forOrganization((int) $request->user()->organization_id)->findOrFail($id);
    }

    private function mapping(Request $request, int $id): Mapping
    {
        return Mapping::query()->forOrganization((int) $request->user()->organization_id)->findOrFail($id);
    }

    private function deadLetter(Request $request, int $id): DeadLetter
    {
        return DeadLetter::query()->forOrganization((int) $request->user()->organization_id)->whereNull('resolved_at')->findOrFail($id);
    }
}
