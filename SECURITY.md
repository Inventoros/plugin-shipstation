# Security policy

## Supported versions

The latest 1.x release of the ShipStation plugin receives security fixes.

## Reporting a vulnerability

Please do not open a public issue. Email **security@inventoros.com** with a description, the steps to reproduce and the versions of the plugin and Inventoros you used. We acknowledge reports within three working days and tell you when a fix is released.

## What the plugin guards

- ShipStation API keys, secrets and webhook tokens are stored encrypted with the application key, hidden from serialization, scrubbed from every log and error message, and never sent to the browser. The account column holds a short fingerprint of the key, not the key.
- The API base URL is fixed (`https://ssapi.shipstation.com`); no user-entered address is ever requested.
- ShipStation webhooks are unsigned, so the inbox requires a random 40-character token per connection in the URL (compared in constant time), accepts only a `SHIP_NOTIFY` resource URL on ShipStation's own shipments endpoint, rebuilds that URL from an allow-list of parameters, and records only what it fetches back from ShipStation with the connection's credentials. Duplicate deliveries are dropped.
- Every page and action checks `shipstation.view` or `shipstation.manage` on the server, and every query is scoped to the user's organization; another organization's ids answer 404.
- Failed work can only be retried as one of this plugin's own jobs, for its own connection.
- Core records change only through core services (`ShipmentService`, which moves order status through `OrderService`), inside transactions. Stock is never changed.
