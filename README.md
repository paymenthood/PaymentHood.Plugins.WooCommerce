# PaymentHood for WooCommerce

Accept payments in WooCommerce through **PaymentHood** — a multi-provider payment
gateway that lets you offer many providers from a single integration and switch
between them without touching code.

| Item | Value |
| --- | --- |
| Plugin | PaymentHood (`paymenthood`) |
| Version | 1.2.1 |
| WordPress | 6.0+ |
| WooCommerce | 8.0+ |
| PHP | 8.0+ |
| License | GNU General Public License v3.0 |

## Features

- **Multi-provider checkout** — offer customers several payment methods on a single hosted page.
- **Full refund support** — refunds are sent once through PaymentHood to the payment's provider, from the order page. (Partial refunds are not supported.)
- **HPOS compatible** — works with WooCommerce High-Performance Order Storage.
- **WooCommerce Blocks compatible** — supports the Cart & Checkout blocks.
- **Webhook-based order sync** — real-time order status updates.
- **Sandbox (test) mode** with a separate set of credentials.
- **Per-order fee breakdown** stored on each order (provider fee, app fee, net amount).

## Installation

1. Upload the plugin to `/wp-content/plugins/paymenthood`, or install it through the WordPress **Plugins** screen.
2. Activate it from the **Plugins** screen.
3. Go to **WooCommerce → Settings → Payments → PaymentHood** and press **Connect to PaymentHood**.
4. Your browser goes to the PaymentHood console. Sign in, choose the project this store should use (or create your first one) and confirm. You come back to the store's settings, which now show the project the store is connected to.
5. Keep sandbox mode on while you test. When you are ready, switch to live and enable PaymentHood at checkout.

📖 Full step-by-step guide with screenshots:
<https://www.paymenthood.com/integrations/woocommerce/>

## Connecting the store to a project

A PaymentHood **project** is one live app and one sandbox app. A store is connected to exactly one project: the one you choose on the PaymentHood console, and to one shop of each of its apps.

- **Connect** — only a store admin can start it, with the button on the settings page. There is nothing to copy or type: the console makes a one-minute code for keys of the merchant API version 2 (`/connect?...&apiVersion=2`), and the plugin trades it, with the secret behind its challenge, at `POST https://console-api.paymenthood.com/api/projects/{projectId}/connections` (`{"codeVerifier": "…", "apiVersion": 2}`). It saves each app's id, its shop's id, its shop's key (`ph_live_…`, `ph_sandbox_…`) and its shop's signing secret, then sets where each shop's events go: `PUT https://console-api.paymenthood.com/api/apps/{appId}/shops/{shopId}/event-subscription` with that shop's key, the store's webhook address and the Bearer token the store checks. Both subscriptions are tried, whatever the first one's answer, and a refused one is shown as a failed step of the connect. The webhook address is the store's own, as WordPress is configured with it (its home address, or `PAYMENTHOOD_PUBLIC_BASE_URL` / the `paymenthood_public_base_url` filter for a store reached through a tunnel), never a request's Host header.
- **Connected** means each app has its key, its shop, its webhook token and its signing secret, and its shop's events subscribed; a store missing any of them is not, and PaymentHood stays hidden at checkout. An app whose subscription was refused takes no new checkout until the store connects again, as its orders would not follow their payments; its events, its customers' returns and its refunds go on with its key all the same.
- **The settings page** shows the project the store is connected to: its name, its ID, and the IDs of its live and sandbox apps, and for each app whether its key works (`GET https://merchant-api.paymenthood.com/v2/apps/{appId}`) and whether it has a gateway yet, with a button to the console's gateways page.
- **Connect to another project** replaces the connected project with the one you choose next.
- **Disconnect** first ends both shops' events (`PUT …/event-subscription` with no address, each with its shop's key; a refusal is logged and the store is disconnected all the same), then removes the project and its keys from the store. PaymentHood then takes no payments in this store until you connect it again.
- **Reconnect to PaymentHood** — a store connected by version 1.1.0 or earlier holds keys the merchant API version 2 does not take. It counts as not connected: PaymentHood stays hidden at checkout, nothing is sent with the old keys, and the settings ask you to connect again.

The store must be served over HTTPS to connect. A store on `localhost` is the one exception, for testing.

## Payments

PaymentHood is offered at checkout only where a gateway of the active app takes the currency the customer pays in; on the pay page of an order already bound to a payment, a gateway of that payment's app, in the order's currency (`GET …/v2/apps/{appId}/payment-profiles?currency=…`, a list kept 10 minutes, a failed lookup 1 minute; a list with an entry that is no gateway is a failed lookup). The checkout shows the icons of those gateways alone, matched by provider type in the console's list of checkout methods. Its **Sandbox** badge follows the app of the order's payment on an order's pay page and pages, and the store's mode for a new order, in the classic checkout and the Blocks one alike.

An order has one payment, for good. The first try makes it with `POST https://merchant-api.paymenthood.com/v2/apps/{appId}/payments`: the order's ID as its `referenceId`, its total with two decimals (as PaymentHood takes every currency; a total of more decimals than whole cents is refused, never rounded), `captureMode` `automatic`, the customer (their account ID, or `guest-{orderId}` for a guest, names, email, and the billing phone when it is in international form) and the order-received page as `returnUrl`. Every page the customer is sent to is on the store's public address where one is set, as its webhook address is, WooCommerce's https pages of an http home included. The order is then bound to that payment, taken only where its `referenceId` is the order's ID: its app, its shop and its ID, saved together under the order's lock, and a binding to another payment is refused. Every later try goes on with the bound payment, read by its ID in its own app (`GET …/payments/{paymentId}`), whatever mode the store is in, and never makes another; it opens a session only while the order still awaits that payment (this plugin's, pending or on hold, and of the payment's amount and currency). A create answered `409 referenceConflict` reads the payment of the order's reference (`GET …/payments?referenceId={orderId}`) and takes it only where it is of the order's amount and currency. An order whose payment was captured or ended takes no new payment on its pay page or from the customer's account; in the checkout's own processing (classic or blocks), where WooCommerce completes an order that needs no payment as a free one, WooCommerce's answer stands, so the plugin's payment step reads the payment and acts on it: an ended payment cancels a pending order, and a failed order stays failed.

The customer goes to PaymentHood's checkout through a session of the bound payment, and only of it (`POST …/payments/{paymentId}/checkout-sessions`); the link is given only once the order, checked again under its lock, is still bound to that payment, of its amount and currency, and on hold (an order still pending goes on hold first), and the order then keeps it with its end and the payment it belongs to. The order's pages show that link on the same terms. A payment authorized, or captured and held for review, puts the order on hold and sends the customer to the order-received page, which says the payment was received and awaits confirmation. Where no gateway takes the order's currency, or the project is inactive (unpaid or closed), the customer is told to choose another payment method; where PaymentHood's answer was not heard (a timeout, a fault, a lookup or a session that failed), or the order was busy or could not be put on hold, they are told the payment page could not be opened and to try again, and the same order goes on with its payment. The WooCommerce log says why, with PaymentHood's code and trace id.

The order follows its own payment (of the app and shop it is bound to, under its reference) under its lock, where the payment is read again from PaymentHood and then the order past WordPress's and WooCommerce's caches (an order whose cache could not be emptied is retried), so an older read never wins: captured and ready to fulfil → processing, once (its transaction ID the payment's ID, with PaymentHood's fees and the gateway, and the capture kept on the order for its refund), and only where the captured amount covers the order's total in its currency (else the order waits for the merchant, on hold where it was pending, with a note; a payment with no captured amount, or an amount that does not read as money, changes nothing until a later event); an order WooCommerce does not leave in a paid status is retried, and as WooCommerce recorded its payment (its paid date), the retry leaves it in the status a hook or an extension gave it; an order the store has recorded a payment of (marked paid by hand, say, or put on hold by a person after it was paid) keeps its status whatever the payment captured, takes the transaction ID it lacks with a note, and its completion, with its mails, does not run again; failed, canceled or expired → cancelled, never for an order the store has recorded a payment of; created, pending or authorized → an order still pending goes on hold. The order is read again just before each status change and completion, and changed only where nobody changed it since it was read (its status, and whether the store recorded a payment of it, the same): where a person did (marked it paid, say, or cancelled it), it is left as they left it, and the event is answered 500 so it comes again. Each note and mail is sent once per payment and kind; a note WooCommerce could not add is retried, and a mail that could not be sent is logged. A cancelled, failed or refunded order never changes: money PaymentHood keeps for an order cancelled or failed here is told to the admin once per kind, in a note and a mail naming the amounts. A capture ready to fulfil is told to refund, or to restore the order and fulfil it; a part refunded, a dispute still open (with its reason, where the provider gives one) or a payment not ready to ship is named as such, to check in the console, never to fulfil.

Only a payment ready to fulfil pays an order, in whatever sequence its events come: the store acts on what it reads. For an order the store has recorded a payment of (a paid status, or the date it was paid, which WooCommerce keeps when a person puts the order on hold): refunded whole → refunded; a part refunded at the provider → a note; an open dispute → a note and a mail to the admin; a lost dispute → failed, and a mail saying so; held for review, with a refund on its way, refunded in another currency than its capture, or not ready to fulfil for another reason → no change. For an order the store has recorded no payment of (its first read showing several steps at once, say): refunded whole, or a lost dispute → the payment did not go through, so the order is cancelled, never passing through processing (no paid mails, and the stock its hold took comes back), with a note naming what was captured and refunded (a lost dispute also mails the admin that the order was cancelled and nothing is to be shipped); a part refunded, an open dispute (with a mail to the admin), a review hold, a refund on its way, a refund in another currency, or not ready to fulfil for another reason → the order waits for the merchant, with a note naming what was captured and refunded and the dispute's reason where the provider gives one. An order still pending goes on hold first, before its note is written, so WooCommerce's hold time for unpaid orders never cancels it; an order in another status keeps it. A review hold's note says the order is marked paid once the payment is released with **Unhold** in the console, unless something else still holds it back; a dispute won or closed, with the payment ready, marks it paid.

## Webhooks

PaymentHood posts an event (a CloudEvent, `payment.updated`) to the store's webhook address each time one of its payments changes. The store reads its body only once its Bearer token, compared as sent (trimmed alone), is one of the store's apps' webhook tokens, and no more than 64 KB of it (a larger one gets 413). It takes the event only when the token is that of the app the event names in its `source`, and PaymentHood's signature (Standard Webhooks) is made with the signing secret of that app's shop, with a time at most 5 minutes from the store's clock. Events of both apps are taken, whichever is active. Any other event gets HTTP 401 and no order is read or changed; the WooCommerce log says why, without the secret, a header or the body.

The payment is then read back from PaymentHood (`GET …/payments/{paymentId}`), and its order is the one whose ID is exactly its reference. The answers: 200 for a test event, a type this version does not act on, a payment applied, one that is not the order's own (another payment, app or shop) or one whose status this version does not know (both change nothing and are logged); 400 for an event with no type or no payment; 404 for a payment or an order the store does not have; 422 for a payment that can no longer be put on its order (as both are read again under the order's lock, the order is no longer this plugin's, or the payment names another order or is gone); 502 for an answer of PaymentHood's that is not the payment; 503 while PaymentHood cannot be read or the order is not bound to its payment yet; 500 where the order's lock (named after the site's database, table prefix and order) could not be had, PaymentHood or the order could not be read under it, or WooCommerce did not save the order's change or its note. PaymentHood sends every non-2xx event of a live app again for 10 days; after that the event shows as failed in PaymentHood's console, where **Send all now** sends all of the shop's failed events again, and its waiting ones at once. A sandbox app's event is sent again for 15 minutes.

The signing secrets are fetched at the connect. After a secret is rotated in the PaymentHood console, every event is refused until the store connects again: **Connect to another project**, and choose the same project.

## Refunds

PaymentHood supports **full refunds only**: of the whole capture the order was paid by, as the order keeps it from its completion. A partial amount, or one of more decimals than whole cents, is refused before anything is asked, compared to the cent (99.99 is never 100.00, nor 9.999 10.00). The payment is then read (`GET …/payments/{paymentId}`) to check it is the order's (its reference) and captured as kept; a refusal of that read (an inactive project, say) is said in its own words. An order paid before the capture was kept is compared with PaymentHood's capture. A refund is `POST …/payments/{paymentId}/refunds`, each try with a reference of its own (`order-{orderId}-refund-` and 8 random hex digits). PaymentHood refunds a payment once and whole, and refuses a try while another is on its way or done, so a refund that failed, or that a person rejected, leaves the order free for another try. An answer is taken only where it is a refund of the whole capture, in its currency, with a status that goes with it (201: succeeded or pending; 202: awaitingApproval; 200, the same refund sent again: any). A try whose outcome was not heard (no answer, a fault of PaymentHood's, or any other answer) leaves its reference and its reason to the next try, which sends the same request again: PaymentHood takes it as the same refund and never sends it to the provider twice. The order's note says what PaymentHood refunded, once per refund.

A refund needs the shop's **Refund payments** setting on the PaymentHood console's Shops page. A refund above the shop's daily limits waits for a person's approval there: nothing is refunded and WooCommerce records no refund until then, and once it is approved its event marks the order refunded (cancelled, where the store has recorded no payment of it). A payment refunded already is checked against its refunds (`GET …/payments/{paymentId}/refunds`): where a refund of exactly the whole capture went through (by an earlier try whose answer was lost, say), WooCommerce records it, with its ID in the order's note. A payment not captured, or whose refund is on its way, waits for approval or has an unknown outcome, is refused with a message saying so, as is a refund while the project is inactive (unpaid or closed). A provider that takes no refunds through PaymentHood is refused too: refund the customer at the provider, then use **Mark as refund** on the payment in the PaymentHood console; its event marks the order refunded (cancelled, where the store has recorded no payment of it). A refusal the plugin has no words for shows its HTTP status, PaymentHood's code and its trace id, never PaymentHood's own text.

## Releasing

A release raises the version everywhere at once: the header of `paymenthood.php` and `PAYMENTHOOD_VERSION` beside it, `readme.txt`'s Stable tag, a new entry at the top of `readme.txt`'s Changelog and Upgrade Notice and of `changelog.txt`, the `.pot`'s `Project-Id-Version`, and the table above. Every stylesheet, script and image the plugin serves carries that version (`?ver=`), so shops, their caches and their visitors' browsers take the new files with the release. `php tests/version-check.php` fails when any of them differ, or when a file is served without the version.

The other checks run the same way, with plain PHP and stand-ins for WordPress and WooCommerce (`tests/support/`): `connect-check.php`, `checkout-check.php`, `webhook-signature-check.php`, `refund-check.php` and `v1-token-check.php`.

The release is tagged `v<version>`, and its zip, `paymenthood-woocommerce.zip` (the tagged files under `paymenthood/`, without what `.distignore` names), goes on its GitHub release, which the website's download button follows. Shops update from WordPress.org, so the release goes to its SVN too; the website's `_data/integrations/woocommerce.yml` names the version.

## Support

- **Email:** support@paymenthood.com
- **Installation guide:** <https://www.paymenthood.com/integrations/woocommerce/installation/>
- **Developers:** <https://www.paymenthood.com/developer/>
- **WordPress support forum:** include "PaymentHood" in your topic

## License

GNU General Public License v3.0 — <https://www.gnu.org/licenses/gpl-3.0.html>

## About PaymentHood

[PaymentHood](https://www.paymenthood.com) is a payment orchestration platform that connects your store to 40+ payment providers through a single free, open-source plugin — with automatic routing, failover, webhook verification and server-side confirmation handled for you. Add or switch providers from a dashboard without touching code.

- 🔌 **One integration, 40+ providers** — PayPal, Stripe, Adyen, Paystack, Razorpay, Binance Pay and more
- 🆓 **Free & open-source** — no per-transaction fee from PaymentHood; you pay only your provider's processing fees
- 🔁 **Automatic routing & failover** between providers
- 🛡️ **Signed webhooks + server-side verification** built in

**Links:** [Website](https://www.paymenthood.com) · [WooCommerce integration](https://www.paymenthood.com/integrations/woocommerce/) · [Developers](https://www.paymenthood.com/developer/) · [All integrations](https://www.paymenthood.com/integrations/) · [Create a free account](https://www.paymenthood.com/pricing/)
