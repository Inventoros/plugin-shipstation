<?php

declare(strict_types=1);

namespace Inventoros\Plugins\ShipStation;

use Inventoros\Plugins\ShipStation\Kit\Connections\ConnectionTester;
use Inventoros\Plugins\ShipStation\ShipStation\ShipStationConnectionTester;
use Inventoros\Plugins\ShipStation\Support\Permissions;

/**
 * Everything the plugin registers with Inventoros, in one place.
 *
 * Called once per application by the closure Plugin.php returns. Nothing here
 * may query the database at registration time: this runs on every request,
 * and before the installer has created any tables.
 *
 * Names follow the plugin route namespace: route names plg.shipstation.*,
 * pages under /p/shipstation, writes under /p/shipstation/actions, inbound
 * webhooks under /webhooks/plugins/shipstation. Core never registers routes
 * there, so the plugin cannot collide with a core route on any version.
 */
final class ShipStationPlugin
{
    public const SLUG = 'shipstation';

    /** Route name prefix. */
    public const ROUTE = 'plg.shipstation.';

    /** URI prefix for pages and write routes. */
    public const URI = 'p/shipstation';

    /**
     * @param  array<string, mixed>  $manifest
     */
    public function __construct(
        private readonly string $slug,
        private readonly array $manifest,
        private readonly string $path,
    ) {}

    public function register(): void
    {
        $this->registerServices();
        $this->registerTranslations();
        $this->registerPermissions();
    }

    private function registerServices(): void
    {
        app()->bindIf(ConnectionTester::class, ShipStationConnectionTester::class);
    }

    /**
     * Server strings live in lang/{locale}/messages.php:
     * __('shipstation::messages.key').
     */
    private function registerTranslations(): void
    {
        app('translator')->addNamespace(self::SLUG, $this->path.'/lang');
    }

    private function registerPermissions(): void
    {
        if (! Permissions::canRegister()) {
            return;
        }

        foreach (Permissions::definitions() as $name => [$label, $description]) {
            register_permission($name, $label, $description, 'ShipStation');
        }
    }

    /**
     * @return array<int, class-string>
     */
    public static function commands(): array
    {
        return [];
    }
}
