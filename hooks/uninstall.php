<?php

/**
 * Runs when the plugin is deleted, whether or not it was active.
 *
 * Removes everything the plugin created and nothing else:
 *  - the SHIP_NOTIFY webhooks it subscribed in each connected ShipStation
 *    account (best effort, a short timeout per account: a webhook that
 *    cannot be removed now answers 404 from then on and can be deleted in
 *    ShipStation's settings),
 *  - its own tables (by rolling back exactly its own migrations),
 *  - its permission names from roles and permission sets.
 * Core records (orders, shipments, stock) are never touched.
 */

use App\Models\PermissionSet;
use App\Models\Role;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Inventoros\Plugins\ShipStation\Jobs\Disconnect;
use Inventoros\Plugins\ShipStation\Kit\Kit;
use Inventoros\Plugins\ShipStation\Kit\Models\Connection;
use Inventoros\Plugins\ShipStation\Support\Migrations;

require_once dirname(__DIR__).'/bootstrap.php';

if (Schema::hasTable(Kit::table('connections'))) {
    Connection::query()->orderBy('id')->each(static function (Connection $connection): void {
        try {
            Disconnect::unsubscribe($connection, 10);
        } catch (Throwable $error) {
            Log::warning('ShipStation plugin could not remove a webhook while uninstalling', [
                'connection_id' => $connection->id,
                'error' => $error->getMessage(),
            ]);
        }
    });
}

Migrations::reset();

$prefix = 'shipstation.';
$strip = static function ($model) use ($prefix): void {
    $permissions = $model->permissions ?? [];
    $kept = array_values(array_filter($permissions, fn ($name) => ! str_starts_with((string) $name, $prefix)));

    if (count($kept) !== count($permissions)) {
        $model->permissions = $kept;
        $model->save();
    }
};

Role::query()->whereNotNull('permissions')->each($strip);
PermissionSet::query()->whereNotNull('permissions')->each($strip);
