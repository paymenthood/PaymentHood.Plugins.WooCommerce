=== PaymentHood ===
Contributors: paymenthood
Tags: payment, woocommerce, payment gateway, checkout, paymenthood
Requires at least: 6.0
Tested up to: 7.0
Requires PHP: 8.0
Stable tag: 1.2.3
License: GPLv3
License URI: https://www.gnu.org/licenses/gpl-3.0.html

Accept payments via PaymentHood — a flexible, multi-provider payment gateway for WooCommerce.

== Description ==

PaymentHood is a multi-provider payment gateway for WooCommerce that lets merchants accept payments through a wide range of payment providers from a single integration.

= Features =

* Multi-provider checkout — offer customers multiple payment methods in a single hosted page.
* Full refunds from the order page, sent once through PaymentHood to the payment's provider.
* HPOS (High-Performance Order Storage) compatible.
* WooCommerce Blocks / Cart & Checkout blocks compatible.
* Webhook-based real-time order status synchronisation.
* Sandbox (test) mode with a separate set of credentials.
* Detailed fee breakdown stored per order (provider fee, app fee, net amount).

== Installation ==

1. Upload the plugin files to the `/wp-content/plugins/paymenthood` directory, or install the plugin through the WordPress Plugins screen.
2. Activate the plugin through the Plugins screen in WordPress.
3. Go to **WooCommerce > Settings > Payments > PaymentHood** and press **Connect to PaymentHood**.
4. Your browser goes to the PaymentHood console. Sign in, choose the project this store should use (or create your first one) and confirm. You come back to the store's settings, which now show the project the store is connected to. The plugin has saved the keys of the project's two shops and registered the store's webhook address with both for you.
5. Keep sandbox mode on while you test. When you are ready, switch to live and enable PaymentHood at checkout.

The store must be served over HTTPS to connect. A store on localhost is the one exception, for testing.

For a complete, step-by-step setup guide with screenshots, see the official PaymentHood for WooCommerce integration guide:

https://www.paymenthood.com/integrations/woocommerce/

== Frequently Asked Questions ==

= Does PaymentHood support partial refunds? =

No. PaymentHood refunds a payment's whole captured amount only. Attempting a partial refund, or an amount of more decimals than the order's currency has (two for USD, none for JPY), returns an error naming the amount to enter, and no refund is sent to PaymentHood.

= What does a refund need? =

The store's shop must have "Refund payments" turned on, on the Shops page of the PaymentHood console; without it, the refund is refused with a message saying so. PaymentHood refunds a payment once and whole: refunding the order again while its refund is on its way, or after it is done, is refused, never sent to the provider twice, and a refund that failed or that a person rejected can be tried again. A refund above the daily limits set for the shop waits for a person to approve it on the Shops page: until then nothing is refunded and WooCommerce records no refund, and once it is approved and the provider completes the refund, the order is marked refunded (or cancelled, if it was never marked paid).

= What happens when a provider does not support automatic refunds? =

The refund is refused with a message, and WooCommerce records no refund. Refund the customer at the provider, then use "Mark as refund" on the payment in the PaymentHood console: the order is marked refunded by itself (or cancelled, if it was never marked paid).

= How do I connect the store to PaymentHood? =

Open the PaymentHood settings and press **Connect to PaymentHood**. Only a store admin can do this. On the PaymentHood console, sign in, choose the project the store should use and confirm. There is nothing to copy or type. The settings page then shows the project the store is connected to: its name, its ID, and the IDs of its live and sandbox apps.

= How do I connect the store to another project, or disconnect it? =

Press **Connect to another project** in the PaymentHood settings and choose the project on the console. It replaces the project the store was connected to, and retires the keys of the connection it replaced. Press **Disconnect** to retire the store's keys at PaymentHood and remove the project and its keys from the store. Where PaymentHood does not confirm a key retired, the settings page says so: if it is still active, revoke it in the PaymentHood console, on its shop's page. PaymentHood then takes no payments in this store until you connect it again.

= How does the store know that a webhook comes from PaymentHood? =

PaymentHood posts an event to the store each time a payment changes. The store takes it only when it carries the webhook token of the app it names (live or sandbox) and PaymentHood's signature, made with the signing secret of that app's shop, with a time at most 5 minutes from the store's clock. Any other is refused (HTTP 401) and changes no order. The order's state is then read back from PaymentHood, not taken from the event, and events of both apps are taken whichever one is active. If you rotate a shop's signing secret in the PaymentHood console, press **Connect to another project** and choose the same project, so the store fetches the new one.

= I updated the plugin and PaymentHood disappeared from the checkout. Why? =

Version 1.2.0 calls PaymentHood's merchant API version 2, which does not take the keys an earlier version saved. The settings show **Reconnect to PaymentHood**: press it and choose the same project on the console. PaymentHood shows at checkout again once the store is connected. If the connect said PaymentHood could not save the store's webhook address for an app, that app takes no new checkout until you connect to the same project again.

= Is sandbox/test mode available? =

Yes. A PaymentHood project has a live app and a sandbox app, and connecting the store saves the keys of both. Keep "Use sandbox credentials for checkout" checked in the gateway settings to test without processing real payments.

= Is this plugin compatible with WooCommerce HPOS? =

Yes. The plugin declares full compatibility with WooCommerce High-Performance Order Storage (custom order tables).

== Third-Party Services ==

This plugin connects to the PaymentHood payment platform (https://www.paymenthood.com) to process payments, retrieve payment provider profiles, and handle refunds. The following data is transmitted to PaymentHood's servers:

* The store's address, the project you chose and one-time connection codes — sent when you connect the store to a PaymentHood project, to obtain the API keys of the project's shops and to register the store's webhook address with them.
* Order ID, amount and currency, a description naming the order and the store, the return address of the order-received page, and the customer's account ID ("guest-" and the order ID for a guest), first and last name, email address and telephone number (when the billing phone is written in international form) — sent when a payment is created, for PaymentHood's checkout page and the payment provider.
* Order ID and the refund's reason — sent when a refund is requested.
* Provider icon images — fetched from PaymentHood's CDN and proxied through your server for display in the checkout and admin settings.

No address and no card number is transmitted by this plugin. Customers are redirected to PaymentHood's hosted checkout page, where card details are collected by the payment provider you selected, inside that provider's own certified environment. PaymentHood receives the provider-issued token and payment metadata only, never raw card credentials.

By using this plugin you agree to PaymentHood's Terms of Service and Privacy Policy:

* Terms of Service: https://www.paymenthood.com/legal/terms-of-use/
* Privacy Policy: https://www.paymenthood.com/legal/privacy-policy/

== Screenshots ==

1. PaymentHood payment settings page.
2. Multi-provider checkout hosted page.
3. Admin order detail with PaymentHood payment ID and refund notices.

== Changelog ==

= 1.2.3 =
* An order in a currency whose amounts have other than two decimals, such as Japanese yen (JPY) or Kuwaiti dinar (KWD), pays: its amount is sent in the currency's own decimals (1500 yen, not 1500.00, which PaymentHood refuses), and refunds and the amounts PaymentHood answers go the same way. Two-decimal currencies, USD and EUR among them, are as before.

= 1.2.2 =
* Disconnect retires each of the store's two keys at PaymentHood, after ending its shop's events, so the keys the store forgets work nowhere. Where PaymentHood can't be reached, or does not confirm it, the store is disconnected all the same, and the settings page tells you to revoke the key in the PaymentHood console if it is still active, with a link to its shop's page; a shop's events not confirmed stopped are named apart. A connection another admin saved meanwhile is kept. A connect to another project, or to the same one again, retires the keys of the connection it replaced in the same way, once the new connection is saved: a connect that fails leaves the old one working.
* Connecting to a closed project now says the project is closed, as PaymentHood names the error, where it said only that the connection could not be completed.

= 1.2.1 =
* An order whose payment had ended unpaid, been refunded or been disputed could be completed without payment when the customer tried the checkout again. The checkout now reads the payment and acts on it: an ended payment cancels a pending order, and a failed one stays failed.
* A payment refunded in full, or whose dispute was lost, before its order was marked paid did not go through: the order is now cancelled, which puts its stock back (it used to be marked refunded or failed). It never passes through Processing, so no paid-order emails go out, and its note says what was captured and refunded. For a lost dispute, the email to you says the order was cancelled and nothing is to be shipped.
* A payment with a part refunded, an open dispute, a review hold or another hold before its order was marked paid now puts a pending order on hold for you, and the order's note says what was captured and refunded, and the dispute's reason where the provider gives one. The order is marked paid only once its payment is ready to ship, such as a review released or a dispute won.
* A paid order that a person put on hold is no longer completed again, with its emails, on a later update of its payment, nor cancelled when its payment expires, nor put back on hold when its payment captured less than its total. An order a person changes while an update of its payment is applied (marks it paid, say, or cancels it) is left as they left it, never cancelled or completed by that update: the update is applied again later.
* Money PaymentHood keeps for an order cancelled in the store is now told to you in a note naming the amounts and an email, each in its own words. Only a payment ready to ship suggests restoring the order and fulfilling it; a part refund or an open dispute, with its reason, is named, for you to check in the PaymentHood console. The email of a lost dispute on a paid order says the dispute was lost and the order is marked failed.

= 1.2.0 =
* The connect names the store's currency, so a new project's sandbox app gets a Test gateway in it and takes a sandbox payment at once. The settings cards call an app ready once a gateway takes the store's currency, say "No gateway takes USD" where none does, and say when an app is not connected.
* Calls PaymentHood's merchant API version 2. Connect the store again after updating: until then the settings show "Reconnect to PaymentHood" and PaymentHood stays hidden at checkout.
* The connect saves a key of each of the project's two shops and registers the store's webhook address, the site's own, as each shop's event subscription; an app whose subscription failed takes no new checkout until a connect again (its events, returns and refunds go on), and a disconnect ends both first.
* PaymentHood is offered at checkout only where one of its gateways takes the customer's currency (on an order's pay page, a gateway of the app the order's payment is in), and the checkout shows those gateways' icons alone. The Sandbox badge follows the app of the order's payment, and the store's mode for a new order, in the classic and Blocks checkouts alike.
* An order has one payment, for good: every try to pay it goes on with that payment, while the order still awaits it at the payment's amount, and the customer goes to PaymentHood's checkout through a link made for it. A total of more decimals than whole cents is refused, never rounded. A payment received and awaiting confirmation says so, and a page that could not be opened asks to try again. The customer comes back to the store's public address where one is set, as its events do.
* The order follows its payment once and in turn, both read again under the order's lock: paid only where the captured amount covers its total, an open or lost dispute told to the admin, a part refunded at the provider noted, each note and mail once per payment, an amount that does not read as money never taken for none, and an order of a paid status, custom ones included, never cancelled. A capture for an order cancelled here is told to the admin.
* Webhooks are PaymentHood's events, each taken with the webhook token and the signature of the app it names, whichever environment is active, and acted on only for the payment, app and shop its order is bound to. A payment status this version does not know is logged and answered OK.
* A refund is of the whole capture the order was paid by, kept on the order, made once per payment, each try with its own reference: a partial amount is refused before anything is asked, a try while another is on its way or done is refused, and one that failed or a person rejected can be tried again. A try whose answer was not heard, or is not a refund of the capture, leaves its reference and reason to the next, which sends the same refund again. One above the shop's daily limits waits for a person's approval in the PaymentHood console and is not recorded until then; one PaymentHood refuses says why, and a whole refund made already is recorded. Providers without refunds are no longer marked refunded automatically: refund at the provider, then use Mark as refund in the console.
* A customer is told to choose another payment method when no gateway takes the order's currency, or the store's project is inactive.
* The order page shows the payment's gateway, and the order's transaction ID is the payment's PaymentHood ID.
* A payment no longer carries the customer's address and the order's lines. The Cart and Checkout blocks no longer offer PaymentHood for a subscription, as the classic checkout never did.
* The console buttons of the settings and the order page open the console's pages, the order's payment among them.
* Every call to PaymentHood stops after 30 seconds and follows no redirect, and the log holds no key, token or answer.

= 1.1.0 =
* A webhook is taken only with PaymentHood's signature (Standard Webhooks), checked with the secret of the app it names.
* Only a user who may manage WooCommerce can connect the store to PaymentHood. The state of a connect is kept for that user for 15 minutes and used once.
* The store connects to a PaymentHood project, as PaymentHood now calls what it called a license, and the settings show which project it is connected to. Connect the store again after updating.
* Calls PaymentHood's new addresses: merchant-api.paymenthood.com for payments and console-api.paymenthood.com for connecting. Earlier versions can no longer reach PaymentHood.
* PaymentHood's hood mark replaces the mascot, and the checkout logo sits on a white plate, readable on dark themes.
* Every stylesheet, script and logo the plugin serves carries its version, so shops, their caches and their visitors' browsers take the new files with each update.
* The readme links the Terms of Use and the Privacy Policy at their new addresses.

= 1.0.0 =
* Initial release of the PaymentHood Payment Gateway for WooCommerce.
* Multi-provider hosted checkout page integration.
* Automatic and manual refund support with admin notices.
* Webhook-based real-time order status synchronisation.
* Sandbox (test) mode with separate credentials.
* HPOS (High-Performance Order Storage) compatibility.
* WooCommerce Blocks (Cart and Checkout) compatibility.
* Per-order fee breakdown (provider fee, app fee, net amount).

For the full version history, see changelog.txt.

== Upgrade Notice ==

= 1.2.3 =
Orders in yen and other currencies of other than two decimals now pay.

= 1.2.2 =
Disconnect, and a connect to another project, retire the store's old keys at PaymentHood, and tell you of a key they could not retire, to revoke in the console.

= 1.2.1 =
Fixes an order that could be completed without payment when its customer retried the checkout. An order whose payment was refunded, disputed or held before it was marked paid is now cancelled, or kept on hold until its payment is ready to ship.

= 1.2.0 =
PaymentHood's merchant API version 2: connect the store again after updating (Reconnect to PaymentHood in the settings). Until then PaymentHood stays hidden at checkout.

= 1.1.0 =
Security fixes, and PaymentHood's new addresses: earlier versions can no longer reach PaymentHood. Connect the store again after updating.

= 1.0.0 =
Initial release.
