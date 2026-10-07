# ShipStation for Inventoros

**Send orders to ShipStation and bring tracking back.** An Inventoros Official plugin (free, AGPL-3.0-or-later).

Connect your Inventoros order workflow with ShipStation. Push orders to ShipStation, then pull shipment information and tracking details back into Inventoros.

Use mappings to connect records across the two systems. Webhooks support the exchange of shipping updates as part of the integration.

![A connected ShipStation account with its sync health](docs/screenshots/overview.png)

## Contents

- [Features](#features)
- [Screenshots](#screenshots)
- [Install](#install)
- [Set up an account](#set-up-an-account)
- [Configuration](#configuration)
- [Permissions](#permissions)
- [Compatibility](#compatibility)
- [Develop and test](#develop-and-test)
- [FAQ](#faq)
- [License](#license)

## Features

- **Orders to ShipStation when they are ready to ship**: approved and in processing by default (or as soon as approved, or only by hand), with SKU, quantity, price and weight per line, the customer's ship-to address, and the store and ship-from warehouse mapped to the order's warehouse.
- **Idempotent by orderKey**: the Inventoros order id is the ShipStation `orderKey`, so a retry, a repeated hook or a manual push updates the same ShipStation order. Edits push again; cancelled or deleted orders are cancelled in ShipStation; an unchanged order is not sent.
- **Shipments and tracking back, exactly once**: `SHIP_NOTIFY` webhooks and a polling safety net record each ShipStation shipment once as an Inventoros shipment (carrier, service, tracking number and link, cost, weight, ship date) through core `ShipmentService`. Partial shipments record only their own lines; the order moves to processing or shipped by core's own rules. **Stock never moves**: it left inventory when the order was created.
- **Coexists with core shipping and EasyPost**: orders already shipping from Inventoros are not sent, orders shipped from Inventoros are marked shipped in ShipStation, and you can limit the plugin to warehouses mapped to ShipStation.
- **Stores and ship-from warehouses** mapped to Inventoros warehouses, with a default store.
- **Rate limits**: ShipStation's 40 requests per minute, paced locally and corrected from the `X-Rate-Limit-*` headers; a spent window or a 429 waits without using up a retry.
- **Retries and failures**: backoff on server errors, a circuit breaker, failed items you can retry or dismiss, manual resync per order and per shipment.
- **Health and history**: last sync, orders sent, shipments recorded, waiting work, error rate, every run with its log.
- `shipstation.shipment_imported` and `shipstation.sync_failed` webhook events, and a read-only `shipstation_sync_status` MCP tool.
- Built on the reusable [integration kit](src/Kit/README.md) shared by the Inventoros integration plugins.

## Screenshots

| | |
|-|-|
| ![Shipments recorded from ShipStation](docs/screenshots/shipments.png) | ![Orders sent to ShipStation](docs/screenshots/orders.png) |
| ![Stores mapped to warehouses](docs/screenshots/stores.png) | ![Sync history with a run's log](docs/screenshots/history.png) |
| ![Failed items with retry](docs/screenshots/failed.png) | ![Connecting an account](docs/screenshots/connect.png) |
| ![The account card on a phone](docs/screenshots/overview-mobile.png) | ![Shipments on a phone](docs/screenshots/shipments-mobile.png) |

## Install

From a release: download `shipstation-X.Y.Z.zip` from the [releases](../../releases), upload it in **Plugins**, then activate it. Or install it from **Plugins > Marketplace** once it is listed.

From source:

```bash
cd ui && npm ci && npm run build && cd ..
cp -r . /path/to/inventoros/plugins/shipstation     # the folder name is the slug
php artisan plugin:activate shipstation              # from the Inventoros root
```

Activation creates the plugin's `plg_shipstation_*` tables. Deactivation keeps them. Deleting the plugin removes its ShipStation webhooks, drops its tables and removes its permissions from roles; orders and shipments are core records and stay.

The plugin needs the Inventoros **queue worker** and **scheduler** running (`shipstation:sync` every 15 minutes, `shipstation:prune` daily). On cPanel the scheduler drains the queue too.

## Set up an account

In short: in ShipStation open **Settings > Account > API Settings** and generate an API key and secret, then paste both under **ShipStation > Connect a ShipStation account**. The test reads your stores and ship-from warehouses and subscribes the `SHIP_NOTIFY` webhook; map them to your Inventoros warehouses, and orders start flowing when they are ready to ship.

The step-by-step guide, with what each status means: **[docs/setup.md](docs/setup.md)**. How pushes, shipments, webhooks, rate limits and retries behave: **[docs/sync.md](docs/sync.md)**.

## Configuration

Per connection, on the account card's **Settings**:

| Setting | Default | Effect |
|---------|---------|--------|
| When an order goes to ShipStation | Approved and in processing | Or as soon as approved, or only when someone pushes it |
| Cancel the ShipStation order | On | Cancelled or deleted Inventoros orders are cancelled in ShipStation |
| Mark it shipped in ShipStation | On | Orders shipped from Inventoros (manual or EasyPost) are marked shipped there |
| Only orders from mapped warehouses | Off | Other warehouses stay with core shipping |
| Record ShipStation shipments | On | Shipments and tracking come back as Inventoros shipments |
| Also email the customer from Inventoros | Off | ShipStation usually notifies them already |
| Read shipments shipped on or after | The day you connect | Where polling starts |
| Order key prefix | Empty | Only for two Inventoros installs on one ShipStation account; fixed once orders are sent |

## Permissions

| Permission | Allows |
|------------|--------|
| `shipstation.view` (View ShipStation sync) | The ShipStation pages and the `shipstation_sync_status` MCP tool |
| `shipstation.manage` (Manage ShipStation sync) | Connecting accounts, settings, mappings, pushes, syncs, retrying and dismissing failed work |

Admins hold both. On Inventoros versions without plugin permissions they fall back to **View Settings** and **Edit Settings**. Every action is checked on the server and limited to the user's organization.

## Compatibility

- Inventoros 2.0.0 or newer with the plugin SDK of Inventoros#250, #251 and #254 (plugin permissions, shared UI components and translations, `order_*` domain hooks from every surface, `register_webhook_event`, `register_mcp_tool`, translated menu labels). Plugin permissions, webhook events and the MCP tool are feature-detected and skipped on cores without them.
- On cores with organization memberships (Inventoros#257) members from other organizations are included as the user a connection acts as; older cores use the home organization only.
- Uses core shipments (`ShipmentService`): imported shipments use core's manual carrier with the ShipStation carrier's name, so core's EasyPost setup is untouched.
- PHP 8.4+. ShipStation API v1 (`https://ssapi.shipstation.com`, Basic authentication).
- Tested against Inventoros `main` on SQLite, PostgreSQL and MySQL.
- Routes follow the plugin route namespace: names `plg.shipstation.*`, pages and actions under `/p/shipstation/`, the webhook inbox under `/webhooks/plugins/shipstation/{connection}/{token}`.
- Known limitations:
  - ShipStation v1 webhooks are not signed. The inbox is guarded by a per-connection token in the URL and never trusts the body: it only fetches the named ShipStation shipments URL with the connection's own credentials. See [docs/sync.md](docs/sync.md#webhooks).
  - ShipStation reports no delivery events through API v1, so recorded shipments stay **shipped**; mark them delivered in Inventoros if you track delivery.
  - A label voided in ShipStation after its shipment was recorded is flagged in the log, not reversed automatically.
  - Orders cancelled or put on hold inside ShipStation are not mirrored back to Inventoros.
  - Core has no stock reservations (SDK gap G4); none are needed here, since stock leaves when the order is created.

## Develop and test

The tests run inside a real Inventoros against a fake ShipStation account built from recorded API responses (`tests/Fixtures`); no test calls ShipStation.

```bash
git clone https://github.com/Inventoros/Inventoros.git && cd Inventoros
composer install && cp .env.example .env && php artisan key:generate
git clone git@github.com:Inventoros/plugin-shipstation.git plugins/shipstation
(cd plugins/shipstation/ui && npm ci && npm run build)
vendor/bin/phpunit -c plugins/shipstation/phpunit.xml          # SQLite
vendor/bin/phpunit -c plugins/shipstation/phpunit.pgsql.xml    # PostgreSQL (DB_* from the environment)
vendor/bin/phpunit -c plugins/shipstation/phpunit.mysql.xml    # MySQL
```

README screenshots: `SCREENSHOTS=1 npx playwright test -c plugins/shipstation/e2e/playwright.config.ts` against a served, seeded core (see the config file).

## FAQ

**Does Inventoros slow down when ShipStation is slow or down?** No. Requests only queue work; outages show up as retries and failed items, and the connection pauses itself after repeated failures.

**What if ShipStation sends the same shipment twice, or the poll finds it again?** It is recorded once. The ShipStation shipment id is claimed in a unique mapping inside the same transaction that creates the Inventoros shipment.

**Does recording a shipment change my stock?** No. Stock left inventory when the order was created; a shipment only records which units went in which box.

**Can I keep using EasyPost?** Yes. Orders that already have a shipment in Inventoros are not sent to ShipStation, and "only orders from mapped warehouses" keeps whole warehouses on core shipping.

**What happens to my data if I remove the plugin?** Its webhooks are removed from ShipStation and its own tables are dropped. Orders and shipments stay in Inventoros.

## License

AGPL-3.0-or-later. See [LICENSE](LICENSE).
