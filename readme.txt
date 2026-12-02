=== PaymentHood ===
Contributors: lukahood
Tags: payment, woocommerce, payment gateway, checkout, paymenthood
Requires at least: 6.0
Tested up to: 7.0
Requires PHP: 8.0
Stable tag: 1.1.0
License: GPLv3
License URI: https://www.gnu.org/licenses/gpl-3.0.html

Accept payments via PaymentHood — a flexible, multi-provider payment gateway for WooCommerce.

== Description ==

PaymentHood is a multi-provider payment gateway for WooCommerce that lets merchants accept payments through a wide range of payment providers from a single integration.

= Features =

* Multi-provider checkout — offer customers multiple payment methods in a single hosted page.
* Automatic and manual refund support — full refunds processed through the provider or flagged for manual handling.
* HPOS (High-Performance Order Storage) compatible.
* WooCommerce Blocks / Cart & Checkout blocks compatible.
* Webhook-based real-time order status synchronisation.
* Sandbox (test) mode with a separate set of credentials.
* Detailed fee breakdown stored per order (provider fee, app fee, net amount).

== Installation ==

1. Upload the plugin files to the `/wp-content/plugins/paymenthood` directory, or install the plugin through the WordPress Plugins screen.
2. Activate the plugin through the Plugins screen in WordPress.
3. Go to **WooCommerce > Settings > Payments > PaymentHood** and press **Connect to PaymentHood**.
4. Your browser goes to the PaymentHood console. Sign in, choose the project this store should use (or create your first one) and confirm. You come back to the store's settings, which now show the project the store is connected to. The plugin has saved the project's keys and registered the store's webhook address for you.
5. Keep sandbox mode on while you test. When you are ready, switch to live and enable PaymentHood at checkout.

The store must be served over HTTPS to connect. A store on localhost is the one exception, for testing.

For a complete, step-by-step setup guide with screenshots, see the official PaymentHood for WooCommerce integration guide:

https://www.paymenthood.com/integrations/woocommerce/

== Frequently Asked Questions ==

= Does PaymentHood support partial refunds? =

No. PaymentHood currently supports full-order refunds only. Attempting a partial refund will return an error with the full order amount required.

= What happens when a provider does not support automatic refunds? =

The order is marked as refunded inside PaymentHood, and a prominent warning is displayed in the WooCommerce admin. You must manually transfer the refund amount to the customer.

= How do I connect the store to PaymentHood? =

Open the PaymentHood settings and press **Connect to PaymentHood**. Only a store admin can do this. On the PaymentHood console, sign in, choose the project the store should use and confirm. There is nothing to copy or type. The settings page then shows the project the store is connected to: its name, its ID, and the IDs of its live and sandbox apps.

= How do I connect the store to another project, or disconnect it? =

Press **Connect to another project** in the PaymentHood settings and choose the project on the console. It replaces the project the store was connected to. Press **Disconnect** to remove the project and its keys from the store. PaymentHood then takes no payments in this store until you connect it again.

= How does the store know that a webhook comes from PaymentHood? =

A webhook must carry the store's webhook token and PaymentHood's signature, made with the signing secret of the active app, with a time at most 5 minutes from the store's clock. Any other is refused (HTTP 401) and changes no order. If you rotate an app's signing secret in the PaymentHood console, press **Connect to another project** and choose the same project, so the store fetches the new one. A store connected by an earlier version checks the token alone until you do the same.

= Is sandbox/test mode available? =

Yes. A PaymentHood project has a live app and a sandbox app, and connecting the store saves the keys of both. Keep "Use sandbox credentials for checkout" checked in the gateway settings to test without processing real payments.

= Is this plugin compatible with WooCommerce HPOS? =

Yes. The plugin declares full compatibility with WooCommerce High-Performance Order Storage (custom order tables).

== Third-Party Services ==

This plugin connects to the PaymentHood payment platform (https://www.paymenthood.com) to process payments, retrieve payment provider profiles, and handle refunds. The following data is transmitted to PaymentHood's servers:

* The store's address, the project you chose and one-time connection codes — sent when you connect the store to a PaymentHood project, to obtain the project's API credentials and to register the store's webhook address.
* Order amount, currency, and order ID — sent when a payment session is created.
* Refund amount and order ID — sent when a refund is requested.
* Provider icon images — fetched from PaymentHood's CDN and proxied through your server for display in the checkout and admin settings.

No customer personal data (names, addresses, card numbers) is transmitted by this plugin. Customers are redirected to PaymentHood's hosted checkout page, where card details are collected by the payment provider you selected, inside that provider's own certified environment. PaymentHood receives the provider-issued token and payment metadata only, never raw card credentials.

By using this plugin you agree to PaymentHood's Terms of Service and Privacy Policy:

* Terms of Service: https://www.paymenthood.com/legal/terms-of-use/
* Privacy Policy: https://www.paymenthood.com/legal/privacy-policy/

== Screenshots ==

1. PaymentHood payment settings page.
2. Multi-provider checkout hosted page.
3. Admin order detail with PaymentHood payment ID and refund notices.

== Changelog ==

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

= 1.1.0 =
Security fixes, and PaymentHood's new addresses: earlier versions can no longer reach PaymentHood. Connect the store again after updating.

= 1.0.0 =
Initial release.
