# How ShipStation sync works

What the plugin sends, what it records, and how it behaves when things go wrong.

## Contents

- [Orders to ShipStation](#orders-to-shipstation)
- [Shipments from ShipStation](#shipments-from-shipstation)
- [Webhooks](#webhooks)
- [Polling](#polling)
- [Rate limits](#rate-limits)
- [Retries and failures](#retries-and-failures)
- [Working next to core shipping and EasyPost](#working-next-to-core-shipping-and-easypost)
- [Data the plugin keeps](#data-the-plugin-keeps)

## Orders to ShipStation

Core fires `order_created`, `order_updated` and `order_deleted` after every change, from every surface (web, REST, GraphQL, MCP, imports). The plugin's listener only records the order in its outbox and queues a push a few seconds later (`push_delay_seconds`, 30 by default), so a burst of edits becomes one push and no request ever waits on ShipStation.

When the push runs it looks at the order **as it is then**:

| Order | What is sent |
|-------|--------------|
| Ready to ship under the trigger | `POST /orders/createorder` with `orderStatus: awaiting_shipment` |
| Unchanged since the last push | Nothing |
| Cancelled, or deleted, after it was sent | `createorder` with `orderStatus: cancelled`, once |
| Shipped or delivered in Inventoros (not through ShipStation) | `POST /orders/markasshipped` with its carrier and tracking number, once |
| Waiting for approval, rejected, or not ready | Nothing (the reason is logged for manual pushes) |
| Already shipped in ShipStation | Nothing more |

`createorder` is idempotent by `orderKey`, which is the Inventoros order id (with the optional prefix). A retry after a timeout, a repeated hook or a manual push updates the same ShipStation order; the plugin never creates a second one.

The body carries the order number, order date (in ShipStation's Pacific time), the customer's email, the ship-to address core would put on a label (customer shipping address, else billing, else the order's free-text address), amounts paid, tax and shipping, the order notes as internal notes, and one item per line:

| Item field | From |
|------------|------|
| `lineItemKey` | The Inventoros order line id (ShipStation returns it on shipments) |
| `sku`, `name`, `quantity`, `unitPrice` | The order line |
| `weight` (ounces) | The variant's weight and unit, else `weight` and `weight_unit` in the product's metadata; omitted when unknown |

`advancedOptions.storeId` and `warehouseId` come from the store and ship-from mappings. An incomplete ship-to address is still sent, with a warning in the log, so it can be completed in ShipStation.

## Shipments from ShipStation

Each ShipStation shipment of an order this connection pushed becomes one Inventoros shipment:

1. The shipment's `orderKey` leads to the Inventoros order. Shipments of other orders (another store's, or never pushed) are ignored.
2. Its lines come from `lineItemKey`, else from the SKU. Quantities are capped at what is left to ship; anything beyond is logged.
3. In one database transaction: a mapping row for the ShipStation `shipmentId` is inserted (its unique index is the claim), core `ShipmentService::create()` records the shipment with core's **manual** carrier and ShipStation's carrier name, service, tracking number, cost, weight and dimensions, `markShipped()` stamps ShipStation's ship date, and the mapping is linked.
4. Core moves the order: some units shipped, processing; every unit shipped, shipped. The Inventoros shipment email goes out only if "Also email the customer" is on.

Stock never changes. Return labels and voided labels are not recorded; a label voided after its shipment was recorded is flagged in the log for review. A shipment for an order cancelled in Inventoros, or with a line that is not on the order, goes to **Failed items** once (not again on every poll) and can be retried after the cause is fixed.

## Webhooks

On a successful connection test the plugin subscribes `SHIP_NOTIFY` (`POST /webhooks/subscribe`) to `/webhooks/plugins/shipstation/{connection}/{token}`, removing the subscriptions it made before so a retest never leaves two behind. Disconnecting and uninstalling remove it again.

ShipStation v1 webhooks are **not signed**; the body is only `{"resource_url": "...", "resource_type": "SHIP_NOTIFY"}`. The inbox therefore:

1. refuses any request without the connection's 40-character random token, compared in constant time (401, nothing stored);
2. accepts only `SHIP_NOTIFY` (other types are acknowledged and dropped), and only a resource URL on `https://ssapi.shipstation.com/shipments` with known filter parameters (400 otherwise). The URL is rebuilt from those parts, so the connection's credentials can never be sent to another host;
3. stores the delivery once per resource URL (a repeat is acknowledged and dropped) and answers 200 at once;
4. processes it in a job that claims the inbox entry exactly once, fetches the shipments **from ShipStation with the connection's credentials** and records them as above.

Nothing in the body is trusted beyond the URL: what gets recorded is what ShipStation itself returns, so a forged delivery can at most make Inventoros re-read real data from the connected account.

## Polling

`shipstation:sync` (every 15 minutes) queues `GET /shipments?shipDateStart=...&includeShipmentItems=true` from the stored ship-date cursor less one day (ship dates are days), pages through the results and advances the cursor after each page. Shipments already recorded are recognised and skipped, so the poll and the webhook can overlap freely. The first poll starts at "Read shipments shipped on or after". The same command re-queues inbox entries left unprocessed and order pushes waiting in the outbox.

## Rate limits

ShipStation allows 40 requests per minute per API key and reports the window on every response (`X-Rate-Limit-Limit`, `X-Rate-Limit-Remaining`, `X-Rate-Limit-Reset`). The plugin:

- paces requests at 40 per minute with the kit's per-connection budget, so a large sync never bursts past the limit;
- when `Remaining` reaches 0, remembers the window until `Reset` and sends nothing more until then;
- on a 429, waits `X-Rate-Limit-Reset` seconds (or `Retry-After`).

A wait re-queues the job with that delay and does not count as a failure or use up a retry.

## Retries and failures

| Failure | What happens |
|---------|--------------|
| Rate limited | Re-queued after the wait; up to 30 waits |
| Server error (5xx), timeout, network | Retried after 15 s, 1 min, 4 min and 15 min, then kept in Failed items |
| Key or secret refused (401/403) | The connection goes to Error at once and stops until a test passes |
| Validation error (400), not found (404) | That order or shipment goes to Failed items; the rest continue |
| Five failures in a row | The connection pauses 15 minutes (doubling up to 4 hours); work waits in the outbox and inbox |

A failed item keeps the job that failed; **Retry** runs it again from its first attempt. Each give-up fires the `shipstation.sync_failed` webhook event.

## Working next to core shipping and EasyPost

- An order that already has a shipment in Inventoros that did not come from ShipStation (a manual shipment, an EasyPost label) is **not** sent to ShipStation: it is being fulfilled there.
- An order that was sent and then ships from Inventoros is marked shipped in ShipStation, so nobody ships it twice.
- "Only send orders from warehouses mapped to a ShipStation warehouse" keeps whole warehouses on core shipping.

## Data the plugin keeps

All in its own `plg_shipstation_*` tables, scoped to the organization and the connection:

| Table | Holds |
|-------|-------|
| `connections` | Name, encrypted key, secret and webhook token, settings, health, webhook ids |
| `mappings` | Orders (orderKey to order), shipments (shipmentId to shipment), stores, ship-from warehouses |
| `outbox` | Orders waiting to be pushed |
| `webhook_inbox` | `SHIP_NOTIFY` deliveries and their processing state |
| `cursors` | The polling position |
| `sync_runs`, `sync_logs` | History (pruned after 30 days by `shipstation:prune`) |
| `dead_letters` | Failed items |

The plugin adds no columns to core tables and changes orders and shipments only through `ShipmentService` (and `OrderService` status transitions it triggers).
