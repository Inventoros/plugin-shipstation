# Setting up ShipStation

How to connect a ShipStation account to Inventoros, map your stores and warehouses, and check that orders and shipments flow.

## Contents

1. [Before you start](#1-before-you-start)
2. [Get an API key and secret](#2-get-an-api-key-and-secret)
3. [Connect the account](#3-connect-the-account)
4. [Map stores and ship-from warehouses](#4-map-stores-and-ship-from-warehouses)
5. [Send the first orders](#5-send-the-first-orders)
6. [Check that shipments come back](#6-check-that-shipments-come-back)
7. [What the statuses mean](#7-what-the-statuses-mean)
8. [Disconnecting and removing](#8-disconnecting-and-removing)

## 1. Before you start

- Inventoros runs its **queue worker** and **scheduler** (cron on cPanel, the scheduler container in Docker). The plugin never calls ShipStation during a web request: tests, pushes, imports and polls are queued, and `shipstation:sync` runs every 15 minutes.
- For webhooks, Inventoros must be reachable at a **public https address** (`APP_URL`). On a local or private address the plugin skips the webhook and relies on the 15-minute poll; everything else works the same.
- You need the **Manage ShipStation sync** permission (admins have it).
- Your ShipStation plan includes API access, and you are the account owner or an administrator in ShipStation.

## 2. Get an API key and secret

1. In ShipStation, open **Settings**, then **Account**, then **API Settings**.
2. Choose **Generate API Keys** (or copy the existing pair). ShipStation shows an **API Key** and an **API Secret**.
3. Keep the page open; you paste both into Inventoros next.

The plugin uses ShipStation API v1 (`https://ssapi.shipstation.com`) with HTTP Basic authentication. The key and secret are stored encrypted with the application key, never logged and never sent to the browser. If you regenerate them in ShipStation, enter the new pair in the connection settings.

## 3. Connect the account

1. Open **ShipStation** in the Inventoros sidebar and choose **Connect a ShipStation account**.
2. Give it a name (for example "Main account"), paste the API key and secret, and review the settings (see the README's Configuration table). The defaults suit most teams: orders go once they are approved and in processing, cancellations follow, and shipments come back.
3. Choose **Save and test**.

In the background the plugin calls `GET /stores`. When it answers:

- the connection turns **Healthy**;
- your ShipStation stores and ship-from warehouses are read into **Mappings**;
- the `SHIP_NOTIFY` webhook is subscribed to `https://your-inventoros/webhooks/plugins/shipstation/{id}/{token}` (the address on the account card shows `TOKEN` in place of the secret token);
- open orders that are already ready to ship are queued for a push.

If the test fails, the card shows the reason (usually a mistyped key or secret) and the connection waits in **Error** until a test passes.

## 4. Map stores and ship-from warehouses

Open **Mappings**.

- **Ship-from warehouses**: link each ShipStation warehouse to the Inventoros warehouse it ships from. The ShipStation default warehouse is suggested for your Inventoros default warehouse; choose **Confirm** to accept it. Orders from a mapped warehouse are pushed with that ShipStation `warehouseId`, and shipments ShipStation sends from it are recorded against it.
- **Stores**: link a store to an Inventoros warehouse to file that warehouse's orders under it, and make one store the **Default store** for every other order. Without any store mapping ShipStation files pushed orders under its own manual-orders store.

Each Inventoros warehouse maps to one store and one ship-from warehouse; a second link is refused with a message. **Clear** removes a link.

## 5. Send the first orders

Orders are sent automatically when they become ready to ship under the trigger you chose:

| Trigger | An order is sent when |
|---------|-----------------------|
| Approved and in processing (default) | its approval is not pending and its status is processing |
| As soon as approved | its approval is not pending and its status is pending or processing |
| Only by hand | someone pushes it |

To send one now, type its number under **Push an order now** on the account card. That ignores the trigger, but never sends an order that is waiting for approval, cancelled or already shipped.

After a push, **Mappings > Orders** lists the order with its ShipStation order id and status, and **Activity** shows the run. Changes to the order (lines, address, notes) push again within a few seconds; cancelling or deleting it cancels it in ShipStation.

## 6. Check that shipments come back

Create a label for a pushed order in ShipStation. Within moments (webhook) or 15 minutes (poll):

- the Inventoros order gets a shipment with ShipStation's carrier, service, tracking number and link, cost, weight and ship date;
- **Mappings > Shipments** lists it;
- the order moves to **shipped** (or stays **processing** for a partial shipment until the rest ships).

Stock does not change: it left inventory when the order was created.

## 7. What the statuses mean

| Account state | Meaning |
|---------------|---------|
| Testing | Saved, the background test has not finished yet |
| Healthy | Syncing normally |
| Recent failures | The last calls failed; retries are running |
| Paused | Five failures in a row: syncing waits 15 minutes (doubling up to 4 hours) to avoid hammering ShipStation. **Resume syncing** retries now |
| Error | ShipStation refused the key and secret; fix them in Settings |
| Disconnecting | Its webhook is being removed before the connection is deleted |

| Mapping status | Meaning |
|----------------|---------|
| Mapped | Linked and used by sync |
| Suggested | Proposed by the plugin; not used until confirmed |
| Not mapped | Read from ShipStation, not linked yet |
| Skipped | A shipment that was not recorded (every unit was already in a shipment), with the reason |

**Failed items** (under Activity) are pushes or shipment imports that will not succeed by waiting: a validation error from ShipStation, a shipment for an order that was cancelled in Inventoros, an unknown line. Fix the cause, then **Retry**; or **Dismiss**.

## 8. Disconnecting and removing

- **Disconnect** stops syncing at once, removes the `SHIP_NOTIFY` webhook from ShipStation in the background and deletes the connection with its mappings and history. Orders and shipments in Inventoros stay.
- **Deactivating** the plugin keeps everything; ShipStation's webhook deliveries are refused while it is inactive, and the poll catches up when you activate it again.
- **Deleting** the plugin removes its webhooks from every connected account (best effort), drops its tables and removes its permissions. Orders and shipments stay.
