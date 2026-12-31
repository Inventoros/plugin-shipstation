# Changelog

All notable changes to this plugin are documented here. The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/) and the plugin uses [semantic versioning](https://semver.org/).

## [Unreleased]

### Fixed

- Labels created after midnight UTC on the same Pacific shipping day retain their actual creation time.

- Weights supplied as pound, gram or kilogram in product metadata now use the same conversion as shipment imports.

- Malformed Retry-After headers now use the configured delay instead of being interpreted as relative dates or scientific notation.

- UK addresses now use the GB country code when orders are sent to ShipStation.

- Shipment dimensions labelled cm, centimeter or centimetres now convert to inches.

## [1.0.1] - 2026-10-07

### Fixed

- Shipment imports now work when the connection's user belongs to the organization through a membership rather than as their home organization (Multi-Company, 3PL operator staff in client organizations): such members are accepted as the user the connection acts as, and the records they create belong to the connection's organization. Users who are not members of the organization are still refused.

## [1.0.0] - 2026-10-05

### Added

- Connect ShipStation accounts with an API key and secret (stored encrypted, tested in the background with `GET /stores`), with connection health, a circuit breaker and a resume button.
- Orders pushed to ShipStation with `POST /orders/createorder` when they are ready to ship (approved and in processing by default; or as soon as approved; or only by hand), idempotent by `orderKey` (the Inventoros order id, with an optional prefix). Edits push again, unchanged orders are not sent, cancelled or deleted orders are cancelled in ShipStation, and orders shipped from Inventoros are marked shipped there.
- Lines with SKU, quantity, price and weight (from variant weights or product metadata), the customer's ship-to address, and the store and ship-from warehouse mapped to the order's warehouse.
- ShipStation shipments recorded as Inventoros shipments through core `ShipmentService`, exactly once, from the `SHIP_NOTIFY` webhook and a ship-date poll every 15 minutes: carrier, service, tracking number and link, cost, weight, dimensions and ship date; partial shipments record their own lines; order status follows core's rules. Stock never moves.
- `SHIP_NOTIFY` subscribed on a successful test and removed on disconnect and uninstall; the inbox requires a per-connection token and only fetches ShipStation shipments URLs back from ShipStation.
- Store and ship-from warehouse mappings to Inventoros warehouses, with a default store and a suggested default warehouse.
- ShipStation rate limits honoured: 40 requests per minute paced locally, corrected from `X-Rate-Limit-*` headers, waits on a spent window or a 429 without using up retries.
- Retries with backoff, failed items with retry and dismiss, manual push by order number, resync per order and per shipment.
- Accounts, Mappings and Activity pages (sync history with per-run logs, errors and warnings, failed items), translated into the 14 languages Inventoros ships.
- `shipstation.view` and `shipstation.manage` permissions (falling back to View and Edit Settings on older cores).
- `shipstation.shipment_imported` and `shipstation.sync_failed` outbound webhook events and the read-only `shipstation_sync_status` MCP tool.
- `shipstation:sync` (every 15 minutes) and `shipstation:prune` (daily) commands.
- Integration kit 1.1.0 (connections, sync runs and logs, webhook inbox, mappings, cursors, outbox, dead letters) in `src/Kit`.
- Test suite of order pushes, shipment imports, rate limits, retries, webhook security, mappings, permissions, tenant isolation and lifecycle, run inside Inventoros on SQLite, PostgreSQL and MySQL against recorded ShipStation responses.

## [0.1.0] - 2026-10-05

### Added

- Scaffold from the Inventoros Official plugin template.
