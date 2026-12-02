# PaymentHood for WooCommerce

Accept payments in WooCommerce through **PaymentHood** — a multi-provider payment
gateway that lets you offer many providers from a single integration and switch
between them without touching code.

| Item | Value |
| --- | --- |
| Plugin | PaymentHood (`paymenthood`) |
| Version | 1.1.0 |
| WordPress | 6.0+ |
| WooCommerce | 8.0+ |
| PHP | 8.0+ |
| License | GNU General Public License v3.0 |

## Features

- **Multi-provider checkout** — offer customers several payment methods on a single hosted page.
- **Full refund support** — refunds are processed through the provider, or flagged for manual handling when a provider has no automatic refund. (Partial refunds are not supported.)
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

A PaymentHood **project** is one live app and one sandbox app. A store is connected to exactly one project: the one you choose on the PaymentHood console.

- **Connect** — only a store admin can start it, with the button on the settings page. There is nothing to copy or type: after you confirm on the console, the plugin saves the keys of the project's live and sandbox apps and registers the store's webhook address with both.
- **The settings page** shows the project the store is connected to: its name, its ID, and the IDs of its live and sandbox apps.
- **Connect to another project** replaces the connected project with the one you choose next.
- **Disconnect** removes the project and its keys from the store. PaymentHood then takes no payments in this store until you connect it again.

The store must be served over HTTPS to connect. A store on `localhost` is the one exception, for testing.

## Webhooks

The store takes a webhook only when it carries the store's webhook token and PaymentHood's signature (Standard Webhooks), made with the signing secret of the active app (sandbox or live), with a time at most 5 minutes from the store's clock. Any other webhook gets HTTP 401 and no order is read or changed; the WooCommerce log says why, without the secret, a header or the body. The order's state is then read from PaymentHood, not taken from the webhook.

The signing secrets are fetched at the connect. After a secret is rotated in the PaymentHood console, every webhook is refused until the store connects again: **Connect to another project**, and choose the same project. A store connected by an earlier version has no signing secret yet: until it connects again the same way, it checks the token alone and logs a warning with every webhook.

## Refunds

PaymentHood supports **full-order refunds only**. When a provider supports automatic
refunds the refund is processed through it; otherwise the order is marked refunded in
PaymentHood and a warning is shown in the WooCommerce admin so you can transfer the
amount to the customer manually.

## Releasing

A release raises the version everywhere at once: the header of `paymenthood.php` and `PAYMENTHOOD_VERSION` beside it, `readme.txt`'s Stable tag, a new entry at the top of `readme.txt`'s Changelog and of `changelog.txt`, and the table above. Every stylesheet, script and image the plugin serves carries that version (`?ver=`), so shops, their caches and their visitors' browsers take the new files with the release. `php tests/version-check.php` fails when any of them differ, or when a file is served without the version.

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
