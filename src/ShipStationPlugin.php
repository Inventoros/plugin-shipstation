<?php

declare(strict_types=1);

namespace Inventoros\Plugins\ShipStation;

use Illuminate\Console\Application as Artisan;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Route;
use Inventoros\Plugins\ShipStation\Console\PruneCommand;
use Inventoros\Plugins\ShipStation\Console\SyncCommand;
use Inventoros\Plugins\ShipStation\Http\Controllers\ActionsController;
use Inventoros\Plugins\ShipStation\Http\Controllers\PagesController;
use Inventoros\Plugins\ShipStation\Http\Controllers\WebhookController;
use Inventoros\Plugins\ShipStation\Jobs\RegisterWebhooks;
use Inventoros\Plugins\ShipStation\Jobs\RunSync;
use Inventoros\Plugins\ShipStation\Kit\Connections\ConnectionTester;
use Inventoros\Plugins\ShipStation\Kit\Kit;
use Inventoros\Plugins\ShipStation\Kit\Models\Connection;
use Inventoros\Plugins\ShipStation\Kit\Models\DeadLetter;
use Inventoros\Plugins\ShipStation\Mcp\SyncStatusTool;
use Inventoros\Plugins\ShipStation\ShipStation\ShipStationConnectionTester;
use Inventoros\Plugins\ShipStation\Support\Events;
use Inventoros\Plugins\ShipStation\Support\Listeners;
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
        $this->registerRoutes();
        $this->registerPages();
        $this->registerNavigation();
        $this->registerHooks();
        Events::register();
        $this->registerMcpTools();
        $this->registerCommands();
        $this->registerSchedule();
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
     * Writes under /p/shipstation/actions (web group: session, CSRF,
     * sign-in), and the webhook inbox under
     * /webhooks/plugins/shipstation/{connection}/{token}, outside the web
     * group: ShipStation has no session, and authenticates with the token.
     */
    private function registerRoutes(): void
    {
        Route::middleware(['web', 'auth', 'throttle:120,1'])
            ->prefix(self::URI.'/actions')
            ->name(self::ROUTE.'actions.')
            ->group(function (): void {
                Route::post('connections', [ActionsController::class, 'storeConnection'])->name('connections.store');
                Route::post('connections/{connection}', [ActionsController::class, 'updateConnection'])->whereNumber('connection')->name('connections.update');
                Route::post('connections/{connection}/test', [ActionsController::class, 'testConnection'])->whereNumber('connection')->name('connections.test');
                Route::post('connections/{connection}/resume', [ActionsController::class, 'resumeConnection'])->whereNumber('connection')->name('connections.resume');
                Route::post('connections/{connection}/sync', [ActionsController::class, 'sync'])->whereNumber('connection')->name('connections.sync');
                Route::post('connections/{connection}/push-order', [ActionsController::class, 'pushOrder'])->whereNumber('connection')->name('connections.push-order');
                Route::post('connections/{connection}/delete', [ActionsController::class, 'destroyConnection'])->whereNumber('connection')->name('connections.destroy');
                Route::post('mappings/{mapping}/link', [ActionsController::class, 'linkMapping'])->whereNumber('mapping')->name('mappings.link');
                Route::post('mappings/{mapping}/confirm', [ActionsController::class, 'confirmMapping'])->whereNumber('mapping')->name('mappings.confirm');
                Route::post('mappings/{mapping}/reset', [ActionsController::class, 'resetMapping'])->whereNumber('mapping')->name('mappings.reset');
                Route::post('mappings/{mapping}/resync', [ActionsController::class, 'resyncMapping'])->whereNumber('mapping')->name('mappings.resync');
                Route::post('failed/{deadLetter}/retry', [ActionsController::class, 'retryDeadLetter'])->whereNumber('deadLetter')->name('failed.retry');
                Route::post('failed/{deadLetter}/dismiss', [ActionsController::class, 'dismissDeadLetter'])->whereNumber('deadLetter')->name('failed.dismiss');
            });

        Route::middleware(['throttle:600,1'])
            ->post('webhooks/plugins/'.self::SLUG.'/{connection}/{token}', WebhookController::class)
            ->whereNumber('connection')
            ->where('token', '[A-Za-z0-9]{20,64}')
            ->name(self::ROUTE.'webhooks.receive');
    }

    private function registerPages(): void
    {
        register_page(self::ROUTE.'overview', 'Plugin::'.self::SLUG.'/Overview', [
            'uri' => self::URI,
            'title' => 'ShipStation',
            'permission' => Permissions::view(),
            'props' => fn ($request, $user) => PagesController::overview($request, $user),
        ]);

        register_page(self::ROUTE.'mappings', 'Plugin::'.self::SLUG.'/Mappings', [
            'uri' => self::URI.'/mappings',
            'title' => 'ShipStation mappings',
            'permission' => Permissions::view(),
            'props' => fn ($request, $user) => PagesController::mappings($request, $user),
        ]);

        register_page(self::ROUTE.'activity', 'Plugin::'.self::SLUG.'/Activity', [
            'uri' => self::URI.'/activity',
            'title' => 'ShipStation sync activity',
            'permission' => Permissions::view(),
            'props' => fn ($request, $user) => PagesController::activity($request, $user),
        ]);
    }

    private function registerNavigation(): void
    {
        register_menu_item([
            'label' => 'ShipStation',
            'label_key' => 'plugins.shipstation.menu.shipstation',
            'route' => self::ROUTE.'overview',
            'permission' => Permissions::view(),
            'position' => 275,
            'active_routes' => [self::ROUTE.'overview', self::ROUTE.'mappings', self::ROUTE.'activity'],
        ]);
    }

    /**
     * Core order hooks only queue work (Listeners); the kit's own hooks
     * chain follow-up work and outbound events.
     */
    private function registerHooks(): void
    {
        add_action('order_created', [Listeners::class, 'orderChanged']);
        add_action('order_updated', [Listeners::class, 'orderChanged']);
        add_action('order_deleted', [Listeners::class, 'orderChanged']);

        add_action(Kit::HOOK_PREFIX.'connection_verified', static function (Connection $connection, ?int $userId = null): void {
            RegisterWebhooks::dispatch($connection->id);
            RunSync::dispatch($connection->id, ['stores', 'orders'], 'initial', 'user', $userId);
        });

        add_action(Kit::HOOK_PREFIX.'sync_failed', static function (Connection $connection, DeadLetter $letter): void {
            Events::syncFailed($connection, $letter);
        });
    }

    private function registerMcpTools(): void
    {
        if (function_exists('register_mcp_tool')) {
            register_mcp_tool(self::SLUG, SyncStatusTool::class, (array) Permissions::view());
        }
    }

    private function registerCommands(): void
    {
        if (! app()->runningInConsole()) {
            return;
        }

        Artisan::starting(static function (Artisan $artisan): void {
            $artisan->resolveCommands(self::commands());
        });
    }

    /**
     * @return array<int, class-string>
     */
    public static function commands(): array
    {
        return [SyncCommand::class, PruneCommand::class];
    }

    /**
     * shipstation:sync every 15 minutes (shipment poll, waiting webhooks and
     * pushes); shipstation:prune daily.
     */
    private function registerSchedule(): void
    {
        $define = static function (Schedule $schedule): void {
            $schedule->command('shipstation:sync')->everyFifteenMinutes()->withoutOverlapping();
            $schedule->command('shipstation:prune')->dailyAt('04:35')->withoutOverlapping();
        };

        if (app()->resolved(Schedule::class)) {
            $define(app(Schedule::class));

            return;
        }

        app()->afterResolving(Schedule::class, $define);
    }
}
