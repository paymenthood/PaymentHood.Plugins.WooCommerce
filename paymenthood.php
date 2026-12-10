<?php
/**
 * Plugin Name:          PaymentHood
 * Plugin URI:           https://www.paymenthood.com/integrations/woocommerce/
 * Description:          Accept payments via PaymentHood — a flexible, multi-provider payment gateway for WooCommerce.
 * Version:              1.2.3
 * Author:               OmegaHood LLC
 * Author URI:           https://www.paymenthood.com/about/
 * Developer:            OmegaHood LLC
 * Developer URI:        https://www.paymenthood.com/about/
 * Text Domain:          paymenthood
 * Domain Path:          /languages
 *
 * Requires at least:    6.0
 * Requires PHP:         8.0
 * WC requires at least: 8.0
 * WC tested up to:      10.8.1
 *
 * License:              GNU General Public License v3.0
 * License URI:          https://www.gnu.org/licenses/gpl-3.0.html
 *
 * @package PaymentHood
 */

defined( 'ABSPATH' ) || exit;

// The plugin's version, as the header above says. Every stylesheet, script and image the plugin serves carries it
// (?ver=), so shops and their caches take the new files with the release that brings them. Raise it with the header,
// readme.txt's Stable tag and both changelogs: tests/version-check.php fails when they differ.
define('PAYMENTHOOD_VERSION', '1.2.3');
define('PAYMENTHOOD_PLUGIN_FILE', __FILE__);

// The address of one of the plugin's files with its version, for an image: WordPress adds the version only to the
// stylesheets and scripts it enqueues. add_query_arg() keeps a query that a plugins_url filter put in the address.
function paymenthood_asset_url($relative_path)
{
	return add_query_arg('ver', PAYMENTHOOD_VERSION, plugins_url($relative_path, PAYMENTHOOD_PLUGIN_FILE));
}

function paymenthood_bootstrap_debug_enabled()
{
	return defined('PAYMENTHOOD_DEBUG')
		? (bool) PAYMENTHOOD_DEBUG
		: (defined('WP_DEBUG') && WP_DEBUG);
}

function paymenthood_log_bootstrap($message, $level = 'info', $context = array())
{
	if (in_array($level, array('debug', 'info'), true) && !paymenthood_bootstrap_debug_enabled()) {
		return;
	}

	$context = array_merge(
		array('source' => 'paymenthood'),
		$context
	);

	if (function_exists('wc_get_logger')) {
		wc_get_logger()->log($level, $message, $context);
		return;
	}

	error_log( // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log,QITStandard.PHP.DebugCode.DebugFunctionFound -- Intentional production error logging, not debug code.
		sprintf(
			'[paymenthood][%s] %s %s',
			strtoupper($level),
			$message,
			empty($context) ? '' : wp_json_encode($context)
		)
	);
}

register_shutdown_function(function () {
	$error = error_get_last();

	if ($error === null) {
		return;
	}

	$fatal_types = array(E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR);

	if (!in_array($error['type'], $fatal_types, true)) {
		return;
	}

	paymenthood_log_bootstrap('Plugin shutdown after fatal error', 'error', array(
		'type' => $error['type'],
		'file' => $error['file'],
		'line' => $error['line'],
		'message' => $error['message'],
	));
});

paymenthood_log_bootstrap('Plugin file loaded');

// Enable WC block feature for plugin
add_action('before_woocommerce_init', function () {
	if (class_exists('\Automattic\WooCommerce\Utilities\FeaturesUtil')) {
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility(
			'cart_checkout_blocks',
			__FILE__,
			true
		);
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility(
			'custom_order_tables',
			__FILE__,
			true
		);
	}
});

// Add PaymentHood to WC payment gateways
add_filter('woocommerce_payment_gateways', 'paymenthood_add_gateway_class');
function paymenthood_add_gateway_class($gateways)
{
	$gateways[] = 'PaymentHood_Gateway';
	return $gateways;
}

// Add Blocks support for PaymentHood
add_action('woocommerce_blocks_loaded', function () {
	if (!class_exists('PaymentHood_Blocks')) {
		require_once plugin_dir_path(__FILE__) . 'includes/class-wc-paymenthood-gateway-blocks-support.php';
	}

	add_action('woocommerce_blocks_payment_method_type_registration', function ($registry) {
		if (
			class_exists('\\Automattic\\WooCommerce\\Blocks\\Payments\\PaymentMethodRegistry') &&
			class_exists('\\Automattic\\WooCommerce\\Blocks\\Payments\\Integrations\\AbstractPaymentMethodType')
		) {

			$registry->register(new PaymentHood_Blocks());
		}
	});
});

require_once plugin_dir_path(__FILE__) . 'includes/class-paymenthood-app-service.php';
require_once plugin_dir_path(__FILE__) . 'includes/class-paymenthood-currency-decimals.php';
require_once plugin_dir_path(__FILE__) . 'includes/class-paymenthood-payment-service.php';
require_once plugin_dir_path(__FILE__) . 'includes/class-paymenthood-webhook-signature.php';

// The settings page's Connect, Connect to another project and Disconnect buttons post to
// admin-post.php. WooCommerce loads the gateways itself before a wc-api endpoint runs, but
// admin-post.php does not, so these two actions ask WooCommerce for the gateway first.
// admin_post_* only runs for a signed-in user; the handlers check who it is and the nonce.
add_action('admin_post_paymenthood_connect', function () {
	paymenthood_get_gateway_for_admin_action()->connect_start_handler();
});
add_action('admin_post_paymenthood_disconnect', function () {
	paymenthood_get_gateway_for_admin_action()->disconnect_handler();
});
function paymenthood_get_gateway_for_admin_action()
{
	$gateways = function_exists('WC') ? WC()->payment_gateways()->payment_gateways() : array();
	$gateway = $gateways['paymenthood'] ?? null;

	if (!$gateway instanceof PaymentHood_Gateway) {
		wp_die(
			esc_html__( 'PaymentHood is not available. Check that WooCommerce is active.', 'paymenthood' ),
			esc_html__( 'PaymentHood Setup Error', 'paymenthood' ),
			array( 'response' => 400 )
		);
		exit;
	}

	return $gateway;
}

// Initialize PaymentHood plugin
add_action('plugins_loaded', 'paymenthood_init_gateway_class');
function paymenthood_init_gateway_class()
{
	paymenthood_log_bootstrap('plugins_loaded hook reached');

	if (!class_exists('WC_Payment_Gateway')) {
		paymenthood_log_bootstrap('WooCommerce payment gateway base class is not available yet', 'warning');
		return;
	}

	class PaymentHood_Gateway extends WC_Payment_Gateway
	{
		protected string $paymenthood_panel_url = "https://console.paymenthood.com";
		protected string $paymenthood_payment_app_api_url = "https://console-api.paymenthood.com";
		protected string $paymenthood_payment_api_url = "https://merchant-api.paymenthood.com";

		/**
		 * Largest provider icon the proxy will fetch or re-serve.
		 */
		protected const PROVIDER_ICON_MAX_BYTES = 512000;

		/**
		 * SVG elements the proxy will re-serve. Allowlist, not denylist: anything not
		 * named here is dropped, so a newly discovered scripting element fails closed.
		 *
		 * Deliberately absent: script, foreignObject, a, image, iframe, embed, object,
		 * and the animation elements (animate, set, handler...), all of which can
		 * execute JavaScript or pull in external content.
		 */
		protected const PROVIDER_ICON_SVG_ELEMENTS = array(
			'svg', 'g', 'defs', 'symbol', 'use', 'switch', 'title', 'desc', 'style',
			'path', 'rect', 'circle', 'ellipse', 'line', 'polyline', 'polygon',
			'text', 'tspan', 'textpath', 'marker',
			'lineargradient', 'radialgradient', 'stop', 'pattern', 'clippath', 'mask',
			'filter', 'fegaussianblur', 'feoffset', 'feblend', 'fecolormatrix',
			'fecomposite', 'feflood', 'femerge', 'femergenode', 'fedropshadow',
		);

		/**
		 * The one host a connect sends the admin's browser to: PaymentHood's console.
		 */
		protected const CONNECT_CONSOLE_HOST = 'console.paymenthood.com';

		/**
		 * How long a connect an admin started may wait for the console to send the
		 * browser back, in seconds.
		 */
		protected const CONNECT_PENDING_LIFETIME = 15 * MINUTE_IN_SECONDS;

		/**
		 * Every setting a connect writes and a disconnect removes. They are written
		 * together and removed together, so the store never holds something of one
		 * project beside something of another. Each app's token is its shop's key of
		 * PaymentHood's merchant API v2 (ph_sandbox_..., ph_live_...); its "subscribed"
		 * is written once its shop's events are set to come to the store.
		 */
		protected const CONNECTION_SETTING_KEYS = array(
			'project_id',
			'project_name',
			'sandbox_app_id',
			'sandbox_token',
			'sandbox_shop_id',
			'sandbox_webhook_signing_secret',
			'sandbox_webhook_token',
			'sandbox_subscribed',
			'live_app_id',
			'live_token',
			'live_shop_id',
			'live_webhook_signing_secret',
			'live_webhook_token',
			'live_subscribed',
		);

		/**
		 * A payment's id, wherever the plugin reads or keeps one (PaymentHood's are 16 of
		 * these characters).
		 */
		protected const PAYMENT_ID_PATTERN = '/^[A-Za-z0-9_-]{1,64}$/D';

		/**
		 * The largest event body read, in bytes: PaymentHood's events are a few hundred.
		 */
		protected const EVENT_BODY_LIMIT = 65536;

		// What putting a payment on its order came to (apply_payment_to_order()): the order
		// changed; nothing to change, on purpose; a payment that cannot be put on it; or a
		// change that may go through later (the order busy, or WooCommerce not saving it).
		protected const APPLIED = 'done';
		protected const UNCHANGED = 'noop';
		protected const INVALID = 'invalid';
		protected const RETRY = 'retry';

		// What adding a note once came to (add_order_note_once()): added now; told before;
		// or not added, to be tried again.
		protected const NOTE_ADDED = 'added';
		protected const NOTE_TOLD_BEFORE = 'told';
		protected const NOTE_FAILED = 'failed';

		/**
		 * The payment statuses a checkout session can be made for: the payer may still pay.
		 */
		protected const OPEN_PAYMENT_STATUSES = array('created', 'pending');

		/**
		 * The payment statuses after which an order takes no new payment: paid, or ended unpaid.
		 */
		protected const TERMINAL_PAYMENT_STATUSES = array('captured', 'failed', 'canceled', 'expired');

		protected bool $connect_forms_needed = false;
		protected PaymentHood_App_Service $app_service;
		protected PaymentHood_Payment_Service $payment_service;

		public function __construct()
		{
			$this->id = 'paymenthood';
			$this->has_fields = false; // In case you need a custom credit card form
			$this->method_title = __( 'PaymentHood', 'paymenthood' );
			$this->method_description = __( 'Pay with confidence. PaymentHood handles the rest.', 'paymenthood' );
			$this->icon = $this->get_logo_url();

			// Gateways can support subscriptions, refunds, saved payment methods
			$this->supports = array(
				'products',
				'refunds'
			);

			$this->init_form_fields();
			$this->init_settings(); // Load the settings

			$this->title = $this->get_option('title');
			$this->description = $this->get_option('description');
			$this->enabled = $this->get_option('enabled');

			$this->testmode = 'yes' === $this->get_option('testmode');
			$service_logger = function ($message, $level = 'info', $context = array()) {
				$this->log($message, $level, $context);
			};
			$this->app_service = new PaymentHood_App_Service($this->paymenthood_payment_app_api_url, $service_logger);
			$this->payment_service = new PaymentHood_Payment_Service($this->paymenthood_payment_api_url, $service_logger);

			// Hook for saving settings
			add_action('woocommerce_update_options_payment_gateways_' . $this->id, array($this, 'process_admin_options'));
			add_action('woocommerce_update_options_payment_gateways_' . $this->id, array($this, 'flush_checkout_methods_cache'), 20);
			add_action('admin_init', array($this, 'guard_paymenthood_enable_route'));
			add_action('admin_init', array($this, 'maybe_auto_enable_for_completed_setup'));
			add_action('admin_enqueue_scripts', array($this, 'enqueue_admin_assets'));
			add_action('wp_enqueue_scripts', array($this, 'enqueue_checkout_assets'));
			add_action('wp_ajax_paymenthood_provider_icon', array($this, 'handle_provider_icon_proxy'));
			add_action('wp_ajax_nopriv_paymenthood_provider_icon', array($this, 'handle_provider_icon_proxy'));

			// The forms the settings page's Connect and Disconnect buttons post
			add_action('admin_footer', array($this, 'render_connect_forms'));

			// Hooks for handling webhooks
			add_action('woocommerce_api_paymenthood_setup', array($this, 'setup_handler'));
			add_action('woocommerce_api_payment_webhook', array($this, 'payment_webhook_handler'));

			// Admin notice on successful setup
			add_action('admin_notices', array($this, 'render_admin_notices'));

			// Show PaymentHood payment ID in the admin order edit panel
			add_action('woocommerce_admin_order_data_after_order_details', array($this, 'render_admin_order_payment_id'));

			// Handles payment state and order status on order received (thank you) page
			add_action('woocommerce_thankyou', array($this, 'thankyou_page_handler'));
			add_action('woocommerce_order_details_after_order_table', array($this, 'render_paymenthood_order_payment_box'));
			add_filter('woocommerce_available_payment_gateways', array($this, 'restrict_order_pay_gateways_to_paymenthood'), 20);
			add_filter('woocommerce_order_needs_payment', array($this, 'prevent_terminal_paymenthood_order_payment'), 20, 3);

			// The sandbox badge on the checkout's title and on a customer's order: an order's
			// by the app of its payment, a new order's by the store's mode
			add_filter('woocommerce_gateway_title', array($this, 'add_sandbox_badge_to_title'), 10, 2);
			add_filter('woocommerce_order_get_payment_method_title', array($this, 'add_sandbox_badge_to_order_payment_title'), 10, 2);
		}

		protected function get_active_environment_label(): string
		{
			return $this->testmode ? 'sandbox' : 'live';
		}

		// public: WordPress calls it as the hook of a save of the gateway's settings, from outside the class
		public function flush_checkout_methods_cache(string $sandbox_app_id = '', string $live_app_id = ''): void
		{
			$settings = get_option('woocommerce_' . $this->id . '_settings', array());

			$ids_to_flush = array_filter(array_unique(array(
				$sandbox_app_id,
				$live_app_id,
				$settings['sandbox_app_id'] ?? '',
				$settings['live_app_id'] ?? '',
			)));

			foreach ($ids_to_flush as $app_id) {
				delete_transient('paymenthood_profile_checkout_methods_' . md5($app_id));
			}

			$this->log('Checkout methods cache flushed', 'info', array('app_ids' => array_values($ids_to_flush)));
		}

		protected function get_missing_active_environment_settings(): array
		{
			$settings = get_option('woocommerce_' . $this->id . '_settings', array());
			$settings = is_array($settings) ? $settings : array();
			$environment = $this->get_active_environment_label();
			$missing = array();

			foreach (array('app_id', 'shop_id', 'webhook_token', 'webhook_signing_secret') as $part) {
				if (empty($settings[$environment . '_' . $part])) {
					$missing[] = $part;
				}
			}

			if (!PaymentHood_Payment_Service::is_v2_key($settings[$environment . '_token'] ?? '')) {
				$missing[] = 'v2_key';
			}

			if (($settings[$environment . '_subscribed'] ?? '') !== 'yes') {
				$missing[] = 'event_subscription';
			}

			return $missing;
		}

		/**
		 * The connected apps by environment, each with what calls it and checks its
		 * events: its id, its shop's key and id, its webhook token and signing secret, and
		 * whether its events are subscribed. An app lacking any of the others is not
		 * connected: an app whose stored key is not a merchant API v2 key (an earlier
		 * version stored v1 tokens) among them, and nothing is sent with that key. A
		 * connected app takes its events, its payers' returns and its refunds whatever
		 * its subscription: only a new checkout waits for it.
		 *
		 * @return array<string, array{environment: string, app_id: string, key: string, shop_id: string, webhook_token: string, webhook_signing_secret: string, subscribed: bool}>
		 */
		protected function get_connected_apps(): array
		{
			$settings = get_option('woocommerce_' . $this->id . '_settings', array());
			$settings = is_array($settings) ? $settings : array();
			$apps = array();

			foreach (array('sandbox', 'live') as $environment) {
				$app = array(
					'environment' => $environment,
					'app_id' => (string) ($settings[$environment . '_app_id'] ?? ''),
					'key' => (string) ($settings[$environment . '_token'] ?? ''),
					'shop_id' => (string) ($settings[$environment . '_shop_id'] ?? ''),
					'webhook_token' => (string) ($settings[$environment . '_webhook_token'] ?? ''),
					'webhook_signing_secret' => (string) ($settings[$environment . '_webhook_signing_secret'] ?? ''),
					'subscribed' => ($settings[$environment . '_subscribed'] ?? '') === 'yes',
				);

				if (
					$app['app_id'] !== '' && $app['shop_id'] !== '' && $app['webhook_token'] !== ''
					&& $app['webhook_signing_secret'] !== '' && PaymentHood_Payment_Service::is_v2_key($app['key'])
				) {
					$apps[$environment] = $app;
				}
			}

			return $apps;
		}

		/**
		 * The app of the active environment, which new payments are made in: null while it
		 * is not connected, or its events are not subscribed (its subscription failed at
		 * the connect, which connecting again tries again), as its orders would not follow
		 * their payments.
		 */
		protected function get_active_app(): ?array
		{
			$app = $this->get_connected_apps()[$this->get_active_environment_label()] ?? null;

			return $app !== null && $app['subscribed'] ? $app : null;
		}

		/**
		 * The payment the order is bound to, by its app, its shop and its id, as they were
		 * saved together when the payment was made: empty strings where it has none yet.
		 * An order is bound to one payment, for good.
		 *
		 * @return array{app_id: string, shop_id: string, payment_id: string}
		 */
		protected function get_order_binding(WC_Order $order): array
		{
			$payment_id = (string) $order->get_meta('_payment_service_payment_id');

			return array(
				'app_id' => (string) $order->get_meta('_paymenthood_app_id'),
				'shop_id' => (string) $order->get_meta('_paymenthood_shop_id'),
				'payment_id' => $this->is_payment_id($payment_id) ? $payment_id : '',
			);
		}

		/**
		 * Whether the order is bound to this payment of this app and shop.
		 */
		protected function is_bound_to(WC_Order $order, array $app, string $payment_id): bool
		{
			return $this->get_order_binding($order) === array(
				'app_id' => $app['app_id'],
				'shop_id' => $app['shop_id'],
				'payment_id' => $payment_id,
			);
		}

		/**
		 * The connected app of the order's payment: the app and shop it is bound to, so a
		 * switch between sandbox and live strands no order. Null for an order bound to
		 * none, or to an app or a shop the store holds no key of (any more).
		 */
		protected function get_order_app(WC_Order $order): ?array
		{
			$binding = $this->get_order_binding($order);

			if ($binding['payment_id'] === '') {
				return null;
			}

			foreach ($this->get_connected_apps() as $app) {
				if ($app['app_id'] === $binding['app_id'] && $app['shop_id'] === $binding['shop_id']) {
					return $app;
				}
			}

			return null;
		}

		/**
		 * Binds the order to its payment: its app, its shop and its id, saved together, once,
		 * under the order's lock, with the note that the payment was made. An order bound to
		 * another payment keeps that one, and this binding is refused.
		 *
		 * @return string 'bound', 'conflict' (the order is another payment's), or 'busy' (its
		 *                lock, or a fresh read of it, could not be had).
		 */
		protected function bind_payment(int $order_id, array $app, string $payment_id): string
		{
			[$locked, $result] = $this->with_order_lock($order_id, function () use ($order_id, $app, $payment_id): string {
				$order = $this->read_order_fresh($order_id);

				if ($order === null) {
					return 'busy';
				}

				if (!$this->is_paymenthood_order($order)) {
					return 'conflict';
				}

				if ($this->get_order_binding($order)['payment_id'] !== '') {
					return $this->is_bound_to($order, $app, $payment_id) ? 'bound' : 'conflict';
				}

				$order->update_meta_data('_paymenthood_app_id', $app['app_id']);
				$order->update_meta_data('_paymenthood_shop_id', $app['shop_id']);
				$order->update_meta_data('_payment_service_payment_id', $payment_id);
				$order->save();
				$order->add_order_note(
					sprintf(
						/* translators: %s: PaymentHood payment ID. */
						__( 'PaymentHood payment initiated. Payment ID: %s', 'paymenthood' ),
						$payment_id
					),
					0,
					true
				);

				return 'bound';
			});

			if (!$locked) {
				return 'busy';
			}

			if ($result === 'conflict') {
				$this->log('Payment not bound: the order is bound to another payment', 'error', array(
					'order_id' => $order_id,
					'payment_id' => $payment_id,
				));
			}

			return $result;
		}

		/**
		 * The order as the database holds it now, past WordPress's and WooCommerce's caches:
		 * another request may have changed it since this one read it. Null where the
		 * order's cache could not be emptied: a read that may be older is never taken as
		 * fresh, and the caller tries again.
		 *
		 * @return WC_Order|false|null
		 */
		protected function read_order_fresh(int $order_id)
		{
			if (function_exists('clean_post_cache')) {
				clean_post_cache($order_id);
			}

			// The order cache of WooCommerce's own order tables (HPOS)
			if (function_exists('wc_get_container') && class_exists('\Automattic\WooCommerce\Caches\OrderCache')) {
				try {
					$cache = wc_get_container()->get(\Automattic\WooCommerce\Caches\OrderCache::class);

					if (is_object($cache) && method_exists($cache, 'remove')) {
						$cache->remove($order_id);
					}
				} catch (\Throwable $e) {
					$this->log('The order\'s cache could not be emptied: the order is read again later', 'warning', array(
						'order_id' => $order_id,
					));

					return null;
				}
			}

			return wc_get_order($order_id);
		}

		/**
		 * Runs $write while this request holds the order's lock: MySQL's named lock, which a
		 * request that dies gives up with its connection. So two requests (an event and the
		 * payer's return, say) never change one order at once, and each reads the order
		 * again under it before it writes.
		 *
		 * @return array{0: bool, 1: mixed} Whether the lock was had within 10 seconds, and
		 *                                  what $write answered.
		 */
		protected function with_order_lock(int $order_id, callable $write): array
		{
			global $wpdb;

			// A named lock is the database server's: the database's name and the site's table
			// prefix keep it this site's
			$name = 'paymenthood_order_' . md5((string) $wpdb->dbname . '|' . $wpdb->prefix . $order_id);
			$locked = $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, %d)', $name, 10)); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A lock, not data.

			if ((string) $locked !== '1') {
				$error = (string) $wpdb->last_error;

				// A database that has no named locks at all (SQLite, say): the writes go on
				// unlocked, rather than the store taking no payment. Any other failure of the
				// lock (an error of the server's, a wait that ran out) is one to try again.
				if ($locked === null && preg_match('/GET_LOCK.*(does not exist|no such function)|no such function:\s*GET_LOCK/i', $error) === 1) {
					$this->log('The database takes no named lock: an order\'s change runs without one', 'warning', array(
						'order_id' => $order_id,
					));

					return array(true, $write());
				}

				$this->log('The order\'s lock could not be had: another request holds it, or the database refused it', 'warning', array(
					'order_id' => $order_id,
					'database_error' => substr($error, 0, 200),
				));

				return array(false, null);
			}

			try {
				return array(true, $write());
			} finally {
				$wpdb->query($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $name)); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A lock, not data.
			}
		}

		/**
		 * Puts an order that is still pending on hold, under its lock: its payer has paid it
		 * and awaits its confirmation.
		 *
		 * @return bool Whether the order is past pending: false where the lock timed out or
		 *              WooCommerce did not save the status.
		 */
		protected function hold_pending_order(int $order_id): bool
		{
			[$locked, $held] = $this->with_order_lock($order_id, function () use ($order_id): bool {
				$order = $this->read_order_fresh($order_id);

				if ($order === null) {
					return false;
				}

				if ($order instanceof WC_Order && $order->get_status() === 'pending') {
					return (bool) $order->update_status('on-hold', __( 'Pending payment in PaymentHood.', 'paymenthood' ));
				}

				return true;
			});

			return $locked && $held;
		}

		/**
		 * One rule for a payment's id, wherever one is read, kept or sent.
		 *
		 * @param mixed $value
		 */
		protected function is_payment_id($value): bool
		{
			return is_string($value) && preg_match(self::PAYMENT_ID_PATTERN, $value) === 1;
		}

		/**
		 * Whether PaymentHood's answer is a payment the plugin can act on: the one asked for
		 * (where one was), with a status and a reference.
		 *
		 * @param mixed $payment
		 */
		protected function is_usable_payment($payment, string $payment_id = ''): bool
		{
			return is_array($payment)
				&& $this->is_payment_id($payment['paymentId'] ?? null)
				&& ($payment_id === '' || $payment['paymentId'] === $payment_id)
				&& is_string($payment['status'] ?? null) && $payment['status'] !== ''
				&& is_string($payment['referenceId'] ?? null);
		}

		/**
		 * Whether a payment is of the order's amount and currency, to the currency's minor unit.
		 */
		protected function is_payment_of_order(array $payment, WC_Order $order): bool
		{
			$order_units = $this->get_order_total_units($order);

			return $order_units !== null
				&& ($payment['amount']['currency'] ?? null) === (string) $order->get_currency()
				&& $this->get_money_units($payment['amount'] ?? null) === $order_units;
		}

		/**
		 * Whether an order status is a paid one, custom paid statuses included.
		 */
		protected function is_paid_status(string $status): bool
		{
			return in_array($status, wc_get_is_paid_statuses(), true);
		}

		/**
		 * Whether the store recorded a payment of the order: a paid status (custom ones too),
		 * or the date it was paid, which WooCommerce keeps when a person puts a paid order
		 * on hold.
		 */
		protected function has_recorded_payment(WC_Order $order): bool
		{
			return $this->is_paid_status($order->get_status()) || $order->get_date_paid() !== null;
		}

		/**
		 * An amount in its currency's minor units (¥1234 is 1234, $25.50 is 2550), as
		 * PaymentHood takes money: a decimal string of the currency's ISO 4217 decimals at
		 * most. Read as it was given, never rounded first, so 9.999 of USD or 1234.5 of JPY
		 * is no amount, never 10.00 or 1235. Null for anything else: a fraction the
		 * currency does not have, a sign, an exponent, no number, or more minor units than
		 * this PHP's int holds (on 32-bit PHP).
		 *
		 * @param mixed $amount A decimal string, as WooCommerce keeps amounts, or a number.
		 */
		protected function parse_units($amount, string $currency): ?int
		{
			return PaymentHood_Currency_Decimals::to_minor_units($amount, $currency, $this->get_max_units());
		}

		/**
		 * The order's total in its currency's minor units; null where it is no amount of them
		 * (a fraction of a yen, say).
		 */
		protected function get_order_total_units(WC_Order $order): ?int
		{
			return $this->parse_units($order->get_total(), (string) $order->get_currency());
		}

		/**
		 * The most minor units an amount may have: as many as this PHP's int holds.
		 */
		protected function get_max_units(): int
		{
			return PHP_INT_MAX;
		}

		/**
		 * Whether a money object reads as money: a currency and a value of its minor units.
		 *
		 * @param mixed $money
		 */
		protected function is_money($money): bool
		{
			return $this->get_money_units($money) !== null;
		}

		/**
		 * A money object's value in its currency's minor units; null where it has none that
		 * reads as money (no currency, or a value of more decimals than its currency has).
		 *
		 * @param mixed $money
		 */
		protected function get_money_units($money): ?int
		{
			$value = is_array($money) ? ($money['value'] ?? null) : null;
			$currency = is_array($money) ? ($money['currency'] ?? null) : null;

			return is_string($value) && is_string($currency) && preg_match('/^[A-Z]{3}$/D', $currency) === 1 ? $this->parse_units($value, $currency) : null;
		}

		/**
		 * Minor units as the merchant API v2 writes money: a decimal string of the
		 * currency's decimals ("1234" of JPY, "25.50" of USD).
		 */
		protected function format_units(int $units, string $currency): string
		{
			return PaymentHood_Currency_Decimals::format($units, $currency);
		}

		/**
		 * Adds a note to the order once for each thing it tells of a payment: an event comes
		 * at least once, and now and then more often. The things told are remembered per
		 * payment, all of them, and only once the note is in, merged into the list as a
		 * fresh read of the order has it, so another request's is kept.
		 *
		 * @return string NOTE_ADDED, NOTE_TOLD_BEFORE, or NOTE_FAILED (the note was not
		 *                added, or the order could not be read fresh: tried again later).
		 */
		protected function add_order_note_once(WC_Order $order, string $payment_id, string $what, string $note): string
		{
			$key = $payment_id . ':' . $what;
			$told = $this->get_notes_told((int) $order->get_id());

			if ($told === null) {
				return self::NOTE_FAILED;
			}

			if (in_array($key, $told, true)) {
				return self::NOTE_TOLD_BEFORE;
			}

			if (!$order->add_order_note($note)) {
				$this->log('The order\'s note could not be added', 'error', array(
					'order_id' => $order->get_id(),
					'note' => $what,
				));

				return self::NOTE_FAILED;
			}

			// Remembered on the list as it is now, which another request may have added to
			$told = $this->get_notes_told((int) $order->get_id()) ?? $told;
			$told[] = $key;
			$order->update_meta_data('_paymenthood_noted', array_values(array_unique($told)));
			$order->save_meta_data();

			return self::NOTE_ADDED;
		}

		/**
		 * The things told of the order's payments in its notes, as a fresh read of the order
		 * has them; null where it could not be read fresh.
		 *
		 * @return string[]|null
		 */
		protected function get_notes_told(int $order_id): ?array
		{
			$order = $this->read_order_fresh($order_id);

			if (!$order instanceof WC_Order) {
				return null;
			}

			$told = $order->get_meta('_paymenthood_noted');

			return is_array($told) ? array_values(array_filter($told, 'is_string')) : array();
		}

		/**
		 * What a note added once makes of the order's change: the note added, done; told
		 * before, nothing to do; not added, tried again.
		 */
		protected function get_note_outcome(string $noted): string
		{
			switch ($noted) {
				case self::NOTE_ADDED:
					return self::APPLIED;

				case self::NOTE_TOLD_BEFORE:
					return self::UNCHANGED;

				default:
					return self::RETRY;
			}
		}

		/**
		 * Whether the store holds a connection an earlier version made: a v1 token,
		 * which PaymentHood's merchant API v2 does not take. The store counts as not
		 * connected, and the settings ask the admin to connect again.
		 */
		protected function has_v1_connection(): bool
		{
			$settings = get_option('woocommerce_' . $this->id . '_settings', array());

			foreach (array('sandbox', 'live') as $environment) {
				$token = is_array($settings) ? (string) ($settings[$environment . '_token'] ?? '') : '';

				if ($token !== '' && !PaymentHood_Payment_Service::is_v2_key($token)) {
					return true;
				}
			}

			return false;
		}

		public function render_admin_notices()
		{
			if (!$this->is_paymenthood_settings_page()) {
				return;
			}

			if ($this->is_local_callback_base_url()) {
				$webhook_url = $this->build_public_wc_api_url('payment_webhook');
				?>
				<div class="notice paymenthood-warning-notice">
					<div class="paymenthood-warning-notice__header">
						<span class="paymenthood-warning-notice__icon" aria-hidden="true">&#9888;</span>
						<span class="paymenthood-warning-notice__eyebrow"><?php esc_html_e( 'Action required — Webhook unreachable on localhost', 'paymenthood' ); ?></span>
					</div>
					<div class="paymenthood-warning-notice__body-wrap">
						<p class="paymenthood-warning-notice__title"><?php esc_html_e( 'PaymentHood cannot receive live payment webhooks.', 'paymenthood' ); ?></p>
						<p class="paymenthood-warning-notice__body">
							<?php
							echo wp_kses(
								__( 'Your store is currently using a <strong>localhost callback URL</strong>. PaymentHood cannot reach localhost from outside your machine, so its events address cannot be registered and the checkout does not offer PaymentHood. Use a public domain or a tunnel such as Cloudflare Tunnel or ngrok.', 'paymenthood' ),
								array( 'strong' => array() )
							);
							?>
							<a href="https://www.paymenthood.com/docs/test-your-checkout/#local-store" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Learn how to set up a Cloudflare Tunnel →', 'paymenthood' ); ?></a>
						</p>
						<p class="paymenthood-warning-notice__meta">
							<span class="paymenthood-warning-notice__meta-label"><?php esc_html_e( 'Current webhook URL', 'paymenthood' ); ?></span>
							<a class="paymenthood-warning-notice__link" href="<?php echo esc_url($webhook_url); ?>" target="_blank" rel="noopener noreferrer"><?php echo esc_html($webhook_url); ?></a>
						</p>
					</div>
				</div>
				<?php
			}

			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only URL param set by the plugin itself after a connect or a disconnect; it only picks which notice to show, and each notice is shown only when the stored settings agree with it.
			$setup_result = isset($_GET['paymenthood_setup']) ? sanitize_key(wp_unslash($_GET['paymenthood_setup'])) : '';

			if (in_array($setup_result, array('success', 'replaced'), true) && !$this->needs_setup()) {
				$connected_project = $this->get_connected_project(get_option('woocommerce_' . $this->id . '_settings', array()));
				$project_label = $connected_project['label'];
				$project_replaced = $setup_result === 'replaced';

				include plugin_dir_path(__FILE__) . 'templates/admin-notice-success.php';
			} elseif ($setup_result === 'disconnected' && $this->needs_setup()) {
				?>
				<div class="notice notice-success is-dismissible">
					<p><strong>PaymentHood:</strong> <?php esc_html_e( 'This store is disconnected. It takes no PaymentHood payments until it is connected again.', 'paymenthood' ); ?></p>
				</div>
				<?php
			} elseif ($setup_result === 'cancelled') {
				?>
				<div class="notice notice-info is-dismissible">
					<p><strong>PaymentHood:</strong> <?php esc_html_e( 'Connecting was cancelled. Nothing was changed.', 'paymenthood' ); ?></p>
				</div>
				<?php
			} elseif ($setup_result === 'superseded') {
				?>
				<div class="notice notice-info is-dismissible">
					<p><strong>PaymentHood:</strong> <?php esc_html_e( 'The store was connected again while it was being disconnected, so that newer connection was kept.', 'paymenthood' ); ?></p>
				</div>
				<?php
			}

			// What this admin's last disconnect or connect could not confirm, once
			foreach ($this->take_kept_keys(get_current_user_id()) as $kept_key) {
				$app_id = (string) ($kept_key['app_id'] ?? '');
				$shop_id = (string) ($kept_key['shop_id'] ?? '');
				$label = !empty($kept_key['live']) ? __( 'Live', 'paymenthood' ) : __( 'Sandbox', 'paymenthood' );

				// The shop's page where both ids are known; else the console's apps, never a page of none
				$shop_url = $app_id !== '' && $shop_id !== ''
					? rtrim($this->paymenthood_panel_url, '/') . '/apps/' . rawurlencode($app_id) . '/shops/' . rawurlencode($shop_id)
					: rtrim($this->paymenthood_panel_url, '/') . '/apps';
				if (($kept_key['kind'] ?? 'key') === 'events') {
					/* translators: 1: the app's environment label (Live or Sandbox); 2: the address of the app's shop's page in the PaymentHood console. */
					$words = __( 'PaymentHood could not confirm that the store’s events of the %1$s app were stopped, so it may still send them; stop them in the PaymentHood console, <a href="%2$s" target="_blank" rel="noopener noreferrer">on its shop’s page</a>.', 'paymenthood' );
				} else {
					/* translators: 1: the app's environment label (Live or Sandbox); 2: the address of the app's shop's page in the PaymentHood console. */
					$words = __( 'PaymentHood could not confirm that the store’s key of the %1$s app was retired; if it is still active, revoke it in the PaymentHood console, <a href="%2$s" target="_blank" rel="noopener noreferrer">on its shop’s page</a>.', 'paymenthood' );
				}
				?>
				<div class="notice notice-warning">
					<p><strong>PaymentHood:</strong>
						<?php
						echo wp_kses(
							sprintf($words, esc_html($label), esc_url($shop_url)),
							array( 'a' => array( 'href' => array(), 'target' => array(), 'rel' => array() ) )
						);
						?>
					</p>
				</div>
				<?php
			}
		}

		public function is_available()
		{
			if (!parent::is_available()) {
				return false;
			}

			$context = $this->get_checkout_context();

			if ($context === null) {
				return false;
			}

			$profiles = $this->get_currency_profiles($context['app'], $context['currency']);

			return is_array($profiles) && $profiles !== array();
		}

		/**
		 * The app a checkout pays through, and its currency. On its pay page, an order bound
		 * to a payment is paid in that payment's app, whatever mode the store is in; any
		 * other checkout makes its payment in the active app, in the store's currency. Null
		 * where that app is not connected.
		 *
		 * @return array{app: array, currency: string}|null
		 */
		protected function get_checkout_context(): ?array
		{
			$order = $this->get_order_pay_page_order();

			if ($order instanceof WC_Order && $this->get_order_binding($order)['payment_id'] !== '') {
				$app = $this->get_order_app($order);

				if ($app === null) {
					$this->log('PaymentHood is unavailable for the order: the app of its payment is not connected', 'warning', array(
						'order_id' => $order->get_id(),
					));

					return null;
				}
			} else {
				$missing = $this->get_missing_active_environment_settings();

				if (!empty($missing)) {
					$this->log('PaymentHood is unavailable because checkout configuration is incomplete', 'warning', array(
						'environment' => $this->get_active_environment_label(),
						'missing' => $missing,
					));

					return null;
				}

				$app = $this->get_active_app();
			}

			if ($order instanceof WC_Order) {
				$currency = (string) $order->get_currency();
			} else {
				$currency = function_exists('get_woocommerce_currency') ? (string) get_woocommerce_currency() : '';
			}

			return $app === null ? null : array('app' => $app, 'currency' => $currency);
		}

		/**
		 * The app's gateways that take the currency, as the merchant API v2 lists them: each
		 * one's provider type and method type. A list is kept 10 minutes; a lookup that
		 * failed (no answer, a refusal, 429 among them, or an answer that is no list of
		 * gateways) is kept one minute, and counts as none. A list is kept per key, so a new key
		 * never reads the one before it's. The settings page reads it afresh ($fresh), and logs nothing.
		 *
		 * @return array<int, array{providerType: string, paymentMethodType: string}>|null Null for a failed lookup.
		 */
		protected function get_currency_profiles(array $app, string $currency, bool $fresh = false): ?array
		{
			if (preg_match('/^[A-Z]{3}$/D', $currency) !== 1) {
				return null;
			}

			$cache_key = 'paymenthood_currency_profiles_' . md5($app['app_id'] . '|' . $app['shop_id'] . '|' . $currency . '|'
				. hash('sha256', (string) $app['key']));
			$cached = $fresh ? false : get_transient($cache_key);

			if (is_array($cached) && array_key_exists('profiles', $cached)) {
				return is_array($cached['profiles']) ? $cached['profiles'] : null;
			}

			$answer = $this->payment_service->list_payment_profiles($app['app_id'], $app['key'], $currency);
			$profiles = null;

			if (is_array($answer) && ($answer === array() || array_keys($answer) === range(0, count($answer) - 1))) {
				$profiles = array();

				foreach ($answer as $profile) {
					// A gateway that does not read as one makes the list unreadable, never shorter
					if (
						!is_array($profile) || !is_string($profile['providerType'] ?? null) || trim($profile['providerType']) === ''
						|| !in_array(gettype($profile['paymentMethodType'] ?? null), array('string', 'NULL'), true)
					) {
						$profiles = null;
						break;
					}

					$profiles[] = array(
						'providerType' => $profile['providerType'],
						'paymentMethodType' => (string) ($profile['paymentMethodType'] ?? ''),
					);
				}
			}

			// The settings page's failed read keeps the checkout's list: a 429 there must not hide a working checkout
			if (!$fresh || $profiles !== null) {
				set_transient($cache_key, array('profiles' => $profiles), $profiles === null ? MINUTE_IN_SECONDS : 10 * MINUTE_IN_SECONDS);
			}

			if ($fresh) {
				return $profiles;
			}

			if ($profiles === null) {
				$this->log('PaymentHood is not offered: the app\'s gateways for the currency could not be read', 'warning', array(
					'environment' => $app['environment'],
					'currency' => $currency,
				));
			} elseif ($profiles === array()) {
				$this->log('PaymentHood is not offered: no gateway of the app takes the currency', 'info', array(
					'environment' => $app['environment'],
					'currency' => $currency,
				));
			}

			return $profiles;
		}

		public function needs_setup()
		{
			// Both apps with a merchant API v2 key and their events subscribed: a v1 token
			// counts as none, and a subscription that failed asks for a connect again
			return count(array_filter($this->get_connected_apps(), static function (array $app): bool {
				return $app['subscribed'];
			})) !== 2;
		}

		/**
		 * Signals to WooCommerce's Payments UI that the account is connected.
		 * WooCommerce uses this to decide whether to show an Enable toggle (not connected)
		 * or a Manage button (connected). When setup is complete, the account is connected.
		 */
		public function is_account_connected(): bool
		{
			return !$this->needs_setup();
		}

		/**
		 * Auto-enables the gateway the first time setup is complete so the WooCommerce
		 * Payments list shows Manage instead of Enable.
		 * Runs once and sets a flag so merchant manual changes are respected after that.
		 */
		public function maybe_auto_enable_for_completed_setup()
		{
			if ($this->needs_setup()) {
				return;
			}

			if (get_option('paymenthood_setup_auto_enabled', false)) {
				return;
			}

			$option_key = 'woocommerce_' . $this->id . '_settings';
			$settings = get_option($option_key, array());

			if (!is_array($settings)) {
				$settings = array();
			}

			update_option('paymenthood_setup_auto_enabled', '1');

			$this->log('Setup completion recorded (gateway not auto-enabled)', 'info');
		}

		// Plugin options
		public function init_form_fields()
		{
			// Nothing of a connect is made here: this runs on every request. A connect
			// starts in connect_start_handler(), when the admin presses the button.
			$saved_settings = get_option('woocommerce_' . $this->id . '_settings', array());
			$sandbox_app_id = $saved_settings['sandbox_app_id'] ?? '';
			$live_app_id = $saved_settings['live_app_id'] ?? '';
			$connected_project = $this->get_connected_project($saved_settings);
			$setup_completed = !$this->needs_setup();

			$this->form_fields = array(
				'general_section' => array(
					'title' => __( 'Checkout display', 'paymenthood' ),
					'type' => 'title',
				),
				'enabled' => array(
					'title' => __( 'Availability', 'paymenthood' ),
					'type' => 'checkbox',
					'label' => __( 'Enable PaymentHood at checkout', 'paymenthood' ),
					'default' => 'no'
				),
				'title' => array(
					'title' => __( 'Checkout title', 'paymenthood' ),
					'type' => 'text',
					'description' => __( 'Shown to customers in the list of payment methods during checkout.', 'paymenthood' ),
					'default' => __( 'PaymentHood', 'paymenthood' ),
					'desc_tip' => true,
				),
				'description' => array(
					'title' => __( 'Checkout description', 'paymenthood' ),
					'type' => 'textarea',
					'description' => __( 'Short helper text shown under the payment method title at checkout.', 'paymenthood' ),
					'default' => __( 'Simply pay via our payment gateway.', 'paymenthood' ),
					'css' => 'min-height: 90px;',
				),
				'setup_status' => array(
					'title' => __( 'Account connection', 'paymenthood' ),
					'type' => 'paymenthood_setup_status',
					'setup_completed' => $setup_completed,
					'needs_reconnect' => !$setup_completed && $this->has_v1_connection(),
					'project_id' => $connected_project['id'],
					'project_label' => $connected_project['label'],
					'sandbox_app_id' => $sandbox_app_id,
					'live_app_id' => $live_app_id,
				),
				'supported_gateways' => array(
					'title' => __( 'Supported gateways', 'paymenthood' ),
					'type' => 'paymenthood_supported_gateways',
				),
			);

			if ($setup_completed) {
				$this->form_fields['app_setup'] = array(
					'title' => __( 'Gateway setup', 'paymenthood' ),
					'type' => 'paymenthood_app_setup',
				);

				$this->form_fields['testmode'] = array(
					'title' => __( 'Active environment', 'paymenthood' ),
					'type' => 'checkbox',
					'label' => __( 'Use sandbox credentials for checkout', 'paymenthood' ),
					'default' => 'yes',
					'description' => __( 'Keep this enabled while testing. When you are ready to run production payments, uncheck it to use your live configuration.', 'paymenthood' ),
				);
			}
		}

		public function generate_paymenthood_setup_status_html($key, $data)
		{
			$field_key = $this->get_field_key($key);
			$logo_url = $this->get_white_logo_url();
			$defaults = array(
				'title' => '',
				'setup_completed' => false,
				'needs_reconnect' => false,
				'project_id' => '',
				'project_label' => '',
				'sandbox_app_id' => '',
				'live_app_id' => '',
			);
			$data = wp_parse_args($data, $defaults);
			$project_label = (string) $data['project_label'];
			$project_id = (string) $data['project_id'];
			$needs_reconnect = !$data['setup_completed'] && $data['needs_reconnect'];

			// This row sits inside WooCommerce's own settings form, and a form cannot hold
			// another. So the buttons below post the forms render_connect_forms() prints
			// in the page's footer, each with its own nonce.
			$this->connect_forms_needed = true;

			ob_start();
			?>
			<tr valign="top">
				<th scope="row" class="titledesc">
					<label for="<?php echo esc_attr($field_key); ?>"><?php echo esc_html($data['title']); ?></label>
				</th>
				<td class="forminp">
					<div class="paymenthood-settings-card">
						<div class="paymenthood-settings-card__compact">
							<div class="paymenthood-brand-lockup">
								<?php if ($logo_url) : ?>
									<img class="paymenthood-brand-lockup__logo" src="<?php echo esc_url($logo_url); ?>" alt="<?php esc_attr_e( 'PaymentHood logo', 'paymenthood' ); ?>">
								<?php else : ?>
									<div class="paymenthood-brand-lockup__mark" aria-hidden="true">PH</div>
								<?php endif; ?>
							</div>
							<div class="paymenthood-settings-card__compact-content">
								<h2 class="paymenthood-settings-card__compact-title">
									<?php
									if ($needs_reconnect) {
										esc_html_e( 'Reconnect to PaymentHood', 'paymenthood' );
									} elseif (!$data['setup_completed']) {
										esc_html_e( 'PaymentHood checkout is currently hidden', 'paymenthood' );
									} elseif ($project_label !== '') {
										printf(
											/* translators: %s: name of the PaymentHood project, wrapped in <strong> tags. */
											esc_html__( 'Connected to project %s', 'paymenthood' ),
											'<strong>' . esc_html($project_label) . '</strong>'
										);
									} else {
										esc_html_e( 'Connected to PaymentHood', 'paymenthood' );
									}
									?>
								</h2>
							</div>
						</div>
						<?php if ($data['setup_completed']) : ?>
							<dl class="paymenthood-settings-card__details">
								<?php if ($project_id !== '') : ?>
									<dt><?php esc_html_e( 'Project ID', 'paymenthood' ); ?></dt>
									<dd><code><?php echo esc_html($project_id); ?></code></dd>
								<?php endif; ?>
								<dt><?php esc_html_e( 'Live app ID', 'paymenthood' ); ?></dt>
								<dd><code><?php echo esc_html($data['live_app_id']); ?></code></dd>
								<dt><?php esc_html_e( 'Sandbox app ID', 'paymenthood' ); ?></dt>
								<dd><code><?php echo esc_html($data['sandbox_app_id']); ?></code></dd>
							</dl>
							<div class="paymenthood-settings-card__actions paymenthood-settings-card__actions--below-banner">
								<button type="submit" form="paymenthood-connect-form" class="button button-secondary paymenthood-settings-card__button"><?php esc_html_e( 'Connect to another project', 'paymenthood' ); ?></button>
								<button type="submit" form="paymenthood-disconnect-form" class="button button-secondary paymenthood-settings-card__button" onclick="return confirm('<?php echo esc_js( __( 'Disconnect this store from PaymentHood? It will take no PaymentHood payments until it is connected again.', 'paymenthood' ) ); ?>');"><?php esc_html_e( 'Disconnect', 'paymenthood' ); ?></button>
							</div>
						<?php elseif ($needs_reconnect) : ?>
							<p class="paymenthood-settings-card__notice"><?php esc_html_e( 'This store was connected by an earlier version of the plugin, whose keys PaymentHood no longer takes. PaymentHood stays hidden at checkout until you connect the store again.', 'paymenthood' ); ?></p>
							<div class="paymenthood-settings-card__actions paymenthood-settings-card__actions--below-banner">
								<button type="submit" form="paymenthood-connect-form" class="button button-primary paymenthood-settings-card__button"><?php esc_html_e( 'Reconnect to PaymentHood', 'paymenthood' ); ?></button>
							</div>
						<?php else : ?>
							<div class="paymenthood-settings-card__actions paymenthood-settings-card__actions--below-banner">
								<button type="submit" form="paymenthood-connect-form" class="button button-primary paymenthood-settings-card__button"><?php esc_html_e( 'Connect to PaymentHood', 'paymenthood' ); ?></button>
							</div>
						<?php endif; ?>
					</div>
				</td>
			</tr>
			<?php

			return ob_get_clean();
		}

		/**
		 * The forms behind the settings page's Connect and Disconnect buttons.
		 *
		 * They are posted to admin-post.php, each with its own nonce in the body, so
		 * neither action can be run by a link or by another site. Printed only on a
		 * page that showed the buttons.
		 */
		public function render_connect_forms()
		{
			if (!$this->connect_forms_needed) {
				return;
			}
			?>
			<form id="paymenthood-connect-form" method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
				<input type="hidden" name="action" value="paymenthood_connect">
				<?php wp_nonce_field('paymenthood_connect', 'paymenthood_connect_nonce', false); ?>
			</form>
			<form id="paymenthood-disconnect-form" method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
				<input type="hidden" name="action" value="paymenthood_disconnect">
				<?php wp_nonce_field('paymenthood_disconnect', 'paymenthood_disconnect_nonce', false); ?>
			</form>
			<?php
		}

		/**
		 * The project this store is connected to, as far as it is known.
		 *
		 * A project id counts only when it was stored together with the project's
		 * name, which a connect does in one write once PaymentHood has accepted it. An
		 * id without a name comes from the connect before this one, which wrote
		 * project_id before PaymentHood had accepted anything, so it proves nothing.
		 *
		 * @param mixed $settings The gateway's saved settings.
		 * @return array{id: string, name: string, label: string} The label is the name, or the id where the project has no name.
		 */
		protected function get_connected_project($settings): array
		{
			$project = array(
				'id' => '',
				'name' => '',
				'label' => '',
			);

			if (!is_array($settings) || !isset($settings['project_name'], $settings['project_id'])) {
				return $project;
			}

			$project['id'] = (string) $settings['project_id'];
			$project['name'] = (string) $settings['project_name'];
			$project['label'] = $project['name'] !== '' ? $project['name'] : $project['id'];

			return $project;
		}

		public function validate_paymenthood_setup_status_field($key, $value)
		{
			return '';
		}

		public function validate_paymenthood_supported_gateways_field($key, $value)
		{
			return '';
		}

		public function validate_paymenthood_gateway_actions_field($key, $value)
		{
			return '';
		}

		public function validate_paymenthood_app_setup_field($key, $value)
		{
			return '';
		}

		public function generate_paymenthood_app_setup_html($key, $data)
		{
			$field_key = $this->get_field_key($key);
			$defaults = array(
				'title' => '',
			);
			$data = wp_parse_args($data, $defaults);
			$apps = $this->get_connected_apps();
			$environments = array(
				'sandbox' => array(
					'label' => __( 'Sandbox', 'paymenthood' ),
					'css_mod' => 'sandbox',
				),
				'live' => array(
					'label' => __( 'Live', 'paymenthood' ),
					'css_mod' => 'live',
				),
			);

			// Each app as its own key reads it (merchant API v2), which tells the key still
			// works. Its setup is complete once a gateway of it takes the store's currency, as
			// the checkout asks (the merchant API's list): a new project's sandbox app has the
			// Test Provider, which takes test payments. (The app's isSetupCompleted is the
			// console's onboarding, a first payment captured too.)
			$currency = strtoupper((string) get_woocommerce_currency());

			foreach ($environments as $environment => $env) {
				$app = $apps[$environment] ?? null;
				$details = $app !== null ? $this->payment_service->get_app($app['app_id'], $app['key']) : array();
				$read = $app !== null && is_array($details) && $details !== array();
				// The list the checkout asks, checked as it checks it (null where it could not be read); a
				// currency PaymentHood has no code for (a custom one, as USDT) no gateway takes, unasked
				$profiles = !$read ? null
					: (preg_match('/^[A-Z]{3}$/D', $currency) === 1 ? $this->get_currency_profiles($app, $currency, true) : array());
				$environments[$environment]['app_id'] = $app !== null ? $app['app_id'] : '';
				$environments[$environment]['connected'] = $app !== null;
				$environments[$environment]['details'] = is_array($details) ? $details : array();
				$environments[$environment]['has_gateway'] = is_array($profiles) && $profiles !== array();
				// Read, and none takes the store's currency: the card names it, as the Joomla plugins'
				// cards do; a list that could not be read leaves "Setup incomplete"
				$environments[$environment]['no_gateway_for'] = $profiles === array() ? $currency : '';
			}

			ob_start();
			?>
			<tr valign="top">
				<th scope="row" class="titledesc">
					<label for="<?php echo esc_attr($field_key); ?>"><?php echo esc_html($data['title']); ?></label>
				</th>
				<td class="forminp">
					<div class="paymenthood-env-cards">
						<?php foreach ($environments as $env_key => $env) : ?>
							<?php
							$details = $env['details'];
							$has_details = !empty($details);
							$is_setup_completed = $has_details && $env['has_gateway'];
							$status_mod = $is_setup_completed ? 'complete' : 'pending';
							// The console's gateways page, where a first gateway is added too
							$action_url = rtrim($this->paymenthood_panel_url, '/') . '/apps/' . rawurlencode($env['app_id']) . '/gateways';

							if ($is_setup_completed) {
								/* translators: %s: environment label (Sandbox or Live). */
								$action_label = sprintf( __( 'Manage gateways in %s', 'paymenthood' ), $env['label'] );
								$action_class = 'button button-secondary';
								$status_text = __( 'Setup complete', 'paymenthood' );
							} else {
								/* translators: %s: environment label (Sandbox or Live). */
								$action_label = sprintf( __( 'Complete setup in %s', 'paymenthood' ), $env['label'] );
								$action_class = 'button button-primary';
								$status_text = preg_match('/^[A-Z0-9]{2,10}$/D', (string) ($env['no_gateway_for'] ?? '')) === 1
									/* translators: %s: the store's currency, as EUR. */
									? sprintf( __( 'No gateway takes %s', 'paymenthood' ), $env['no_gateway_for'] )
									: __( 'Setup incomplete', 'paymenthood' );
							}
							?>
							<div class="paymenthood-env-card paymenthood-env-card--<?php echo esc_attr($env['css_mod']); ?> paymenthood-env-card--<?php echo esc_attr($status_mod); ?>">
								<div class="paymenthood-env-card__header">
									<span class="paymenthood-env-card__badge"><?php echo esc_html($env['label']); ?></span>
									<span class="paymenthood-env-card__status-dot" aria-hidden="true"></span>
								</div>
								<?php if ($has_details) : ?>
								<div class="paymenthood-env-card__body">
									<div class="paymenthood-env-card__status-text">
										<?php if ($is_setup_completed) : ?>
											<svg class="paymenthood-env-card__status-icon" width="12" height="12" viewBox="0 0 12 12" fill="none" xmlns="http://www.w3.org/2000/svg" aria-hidden="true"><circle cx="6" cy="6" r="6" fill="#22c55e"/><path d="M3.5 6l2 2 3-3" stroke="#fff" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/></svg>
										<?php else : ?>
											<svg class="paymenthood-env-card__status-icon" width="12" height="12" viewBox="0 0 12 12" fill="none" xmlns="http://www.w3.org/2000/svg" aria-hidden="true"><circle cx="6" cy="6" r="6" fill="#f59e0b"/><path d="M6 3.5v3M6 8.5h.01" stroke="#fff" stroke-width="1.5" stroke-linecap="round"/></svg>
										<?php endif; ?>
										<?php echo esc_html($status_text); ?>
									</div>
								</div>
								<div class="paymenthood-env-card__footer">
									<a class="<?php echo esc_attr($action_class); ?> paymenthood-env-card__action" href="<?php echo esc_url($action_url); ?>" target="_blank" rel="noopener noreferrer"><?php echo wp_kses($action_label, array()); ?></a>
								</div>
								<?php elseif (!$env['connected']) : ?>
								<div class="paymenthood-env-card__body paymenthood-env-card__error">
									<?php esc_html_e( 'Not connected. Connect the store again.', 'paymenthood' ); ?>
								</div>
								<?php else : ?>
								<div class="paymenthood-env-card__body paymenthood-env-card__error">
									<?php esc_html_e( 'Unable to load app details. Please check your connection.', 'paymenthood' ); ?>
								</div>
								<?php endif; ?>
							</div>
						<?php endforeach; ?>
					</div>
				</td>
			</tr>
			<?php

			return ob_get_clean();
		}

		public function generate_paymenthood_supported_gateways_html($key, $data)
		{
			$field_key = $this->get_field_key($key);
			$defaults = array(
				'title' => '',
			);
			$data = wp_parse_args($data, $defaults);
			$supported_methods = $this->get_admin_all_providers_for_display();

			ob_start();
			?>
			<tr valign="top">
				<th scope="row" class="titledesc">
					<label for="<?php echo esc_attr($field_key); ?>"><?php echo esc_html($data['title']); ?></label>
				</th>
				<td class="forminp">
					<div class="paymenthood-supported-gateways-row">
						<?php if (!empty($supported_methods)) : ?>
							<?php $this->render_supported_provider_chips($supported_methods, 'paymenthood-provider-strip--grid'); ?>
						<?php else : ?>
							<p class="paymenthood-supported-gateways-row__empty"><?php esc_html_e( 'No provider icons are available from PaymentHood yet.', 'paymenthood' ); ?></p>
						<?php endif; ?>
					</div>
				</td>
			</tr>
			<?php

			return ob_get_clean();
		}

		public function generate_paymenthood_gateway_actions_html($key, $data)
		{
			$field_key = $this->get_field_key($key);
			$defaults = array(
				'title' => '',
				'manage_sandbox_url' => '',
				'manage_live_url' => '',
			);
			$data = wp_parse_args($data, $defaults);

			ob_start();
			?>
			<tr valign="top">
				<th scope="row" class="titledesc">
					<label for="<?php echo esc_attr($field_key); ?>"><?php echo esc_html($data['title']); ?></label>
				</th>
				<td class="forminp">
					<div class="paymenthood-settings-actions">
						<a class="button button-secondary paymenthood-settings-actions__button" href="<?php echo esc_url($data['manage_sandbox_url']); ?>" target="_blank" rel="noopener noreferrer" title="<?php esc_attr_e( 'Manage Sandbox Gateways in PaymentHood Console', 'paymenthood' ); ?>"><?php esc_html_e( 'Manage Sandbox Gateways', 'paymenthood' ); ?></a>
						<a class="button button-secondary paymenthood-settings-actions__button" href="<?php echo esc_url($data['manage_live_url']); ?>" target="_blank" rel="noopener noreferrer" title="<?php esc_attr_e( 'Manage Live Gateways in PaymentHood Console', 'paymenthood' ); ?>"><?php esc_html_e( 'Manage Live Gateways', 'paymenthood' ); ?></a>
					</div>
				</td>
			</tr>
			<?php

			return ob_get_clean();
		}

		// the logo drawn for a dark ground: white, with the green "Hood!"
		protected function get_white_logo_url()
		{
			return paymenthood_asset_url('assets/images/paymenthood-white.webp');
		}

		// the logo drawn for a white ground
		protected function get_logo_url()
		{
			return paymenthood_asset_url('assets/images/paymenthood-blue.png');
		}

		protected function get_provider_icon_proxy_url(string $icon_url): string
		{
			if ($icon_url === '' || !$this->is_allowed_provider_icon_url($icon_url)) {
				return $icon_url;
			}

			$payload = rtrim(strtr(base64_encode($icon_url), '+/', '-_'), '=');

			return add_query_arg(
				array(
					'action' => 'paymenthood_provider_icon',
					'url' => $payload,
				),
				admin_url('admin-ajax.php')
			);
		}

		protected function get_provider_icon_data_uri(string $icon_url): string
		{
			if ($icon_url === '' || !$this->is_allowed_provider_icon_url($icon_url)) {
				return '';
			}

			$icon = $this->fetch_provider_icon($icon_url);

			if ($icon === null) {
				return '';
			}

			return 'data:' . $icon['content_type'] . ';base64,' . base64_encode($icon['body']);
		}

		/**
		 * Fetch, validate and cache a provider icon.
		 *
		 * Callers must have run the URL through is_allowed_provider_icon_url() first.
		 *
		 * @return array{content_type: string, body: string}|null Null when the response
		 *                                                        is not a usable image.
		 */
		protected function fetch_provider_icon(string $icon_url)
		{
			// Cache key is versioned so that anything cached by an earlier, weaker
			// version of this code is abandoned rather than re-served.
			$cache_key = 'paymenthood_icon_proxy_v2_' . md5($icon_url);
			$cached = get_transient($cache_key);

			if (is_array($cached) && !empty($cached['content_type']) && isset($cached['body'])) {
				return array(
					'content_type' => (string) $cached['content_type'],
					'body' => (string) base64_decode($cached['body']),
				);
			}

			$response = wp_remote_get(
				$icon_url,
				array(
					'timeout' => PaymentHood_Payment_Service::TIMEOUT_SECONDS,
					// The host allowlist is only applied to the URL above. Following a
					// redirect would hand that check away to whoever answers the request,
					// and would also make this a route into the merchant's private network.
					'redirection' => 0,
					'reject_unsafe_urls' => true,
					'limit_response_size' => self::PROVIDER_ICON_MAX_BYTES,
				)
			);

			$status_code = wp_remote_retrieve_response_code($response);
			$body = wp_remote_retrieve_body($response);

			if (is_wp_error($response) || $status_code !== 200 || $body === '') {
				$this->log('Provider icon request failed', 'warning', array(
					'icon_url' => $icon_url,
					'status_code' => $status_code,
					'error' => is_wp_error($response) ? $response->get_error_message() : '',
				));

				return null;
			}

			if (strlen($body) > self::PROVIDER_ICON_MAX_BYTES) {
				$this->log('Provider icon exceeded the size limit', 'warning', array(
					'icon_url' => $icon_url,
					'bytes' => strlen($body),
				));

				return null;
			}

			// The type is decided by the bytes. The upstream Content-Type header and the
			// URL extension are both controlled by whoever serves the file, so neither
			// gets a say in what this plugin tells the merchant's visitors it is.
			$content_type = $this->sniff_provider_icon_content_type($body);

			if ($content_type === '') {
				$this->log('Provider icon is not a recognised image format', 'warning', array(
					'icon_url' => $icon_url,
				));

				return null;
			}

			if ($content_type === 'image/svg+xml') {
				$sanitized = $this->sanitize_provider_icon_svg($body);

				if ($sanitized === null) {
					$this->log('Provider icon SVG failed sanitisation', 'warning', array(
						'icon_url' => $icon_url,
					));

					return null;
				}

				$body = $sanitized;
			}

			set_transient(
				$cache_key,
				array(
					'content_type' => $content_type,
					'body' => base64_encode($body),
				),
				6 * HOUR_IN_SECONDS
			);

			return array(
				'content_type' => $content_type,
				'body' => $body,
			);
		}

		/**
		 * Hosts permitted to serve provider icons through the proxy.
		 *
		 * Exact matches only. A suffix pattern such as `*.blob.core.windows.net` is not
		 * a boundary: anyone can register an Azure Storage account, and this proxy
		 * re-serves what it fetches from the *merchant's* origin, which would hand a
		 * stranger the merchant's cookies and checkout DOM.
		 *
		 * @return string[] Lowercase hostnames.
		 */
		protected function get_allowed_provider_icon_hosts(): array
		{
			$hosts = array(
				// The one storage account PaymentHood serves provider icons from.
				'phpaymentstorageaccount.blob.core.windows.net',
			);

			/**
			 * Filters the hosts allowed to serve provider icons.
			 *
			 * @param string[] $hosts Lowercase hostnames, compared by exact match.
			 */
			$hosts = apply_filters('paymenthood_allowed_provider_icon_hosts', $hosts);
			$normalized = array();

			foreach ((array) $hosts as $host) {
				$host = strtolower(trim((string) $host));

				if ($host !== '') {
					$normalized[] = $host;
				}
			}

			return $normalized;
		}

		protected function is_allowed_provider_icon_url(string $icon_url): bool
		{
			$parts = wp_parse_url($icon_url);

			if (!is_array($parts)) {
				return false;
			}

			$scheme = isset($parts['scheme']) ? strtolower((string) $parts['scheme']) : '';
			$host = isset($parts['host']) ? strtolower((string) $parts['host']) : '';

			if ($scheme !== 'https' || $host === '') {
				return false;
			}

			// Embedded credentials and off-port requests are not things a CDN fetch does.
			if (isset($parts['user']) || isset($parts['pass'])) {
				return false;
			}

			if (isset($parts['port']) && (int) $parts['port'] !== 443) {
				return false;
			}

			return in_array($host, $this->get_allowed_provider_icon_hosts(), true);
		}

		/**
		 * Determine the content type from the response bytes alone.
		 *
		 * @return string Empty string when the bytes are not a supported image.
		 */
		protected function sniff_provider_icon_content_type(string $body): string
		{
			if (strncmp($body, "\x89PNG\r\n\x1a\n", 8) === 0) {
				return 'image/png';
			}

			if (strncmp($body, "\xff\xd8\xff", 3) === 0) {
				return 'image/jpeg';
			}

			if (strncmp($body, 'GIF87a', 6) === 0 || strncmp($body, 'GIF89a', 6) === 0) {
				return 'image/gif';
			}

			if (strncmp($body, 'RIFF', 4) === 0 && substr($body, 8, 4) === 'WEBP') {
				return 'image/webp';
			}

			// An SVG may open with a BOM, an XML prolog, a doctype or comments before
			// the root element.
			$prolog = '(?:<\?xml[^>]*\?>|<!DOCTYPE[^>\[]*>|<!--.*?-->|\s)*';

			if (preg_match('/^(?:\xEF\xBB\xBF)?' . $prolog . '<svg[\s>]/is', substr($body, 0, 2048))) {
				return 'image/svg+xml';
			}

			return '';
		}

		/**
		 * Strip everything scriptable out of an SVG.
		 *
		 * Elements are filtered against an allowlist; attributes are filtered for the
		 * known script carriers. Returns null when the document cannot be parsed or is
		 * not rooted at <svg>, so an unparseable file is never served.
		 *
		 * @return string|null
		 */
		protected function sanitize_provider_icon_svg(string $svg)
		{
			if (!class_exists('DOMDocument')) {
				return null;
			}

			// An internal DTD subset is the XXE vector, and no logo needs one.
			if (stripos($svg, '<!ENTITY') !== false) {
				return null;
			}

			$previous_errors = libxml_use_internal_errors(true);
			$document = new DOMDocument();
			// No LIBXML_NOENT: entities must not be expanded. LIBXML_NONET blocks
			// external fetches during parsing.
			$loaded = $document->loadXML($svg, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
			libxml_clear_errors();
			libxml_use_internal_errors($previous_errors);

			if (!$loaded || !($document->documentElement instanceof DOMElement)) {
				return null;
			}

			if (strtolower($document->documentElement->localName) !== 'svg') {
				return null;
			}

			$this->sanitize_provider_icon_svg_element($document->documentElement);

			// Serialising the root element alone drops any doctype or stray prolog.
			$sanitized = $document->saveXML($document->documentElement);

			return is_string($sanitized) && $sanitized !== '' ? $sanitized : null;
		}

		protected function sanitize_provider_icon_svg_element(DOMElement $element)
		{
			foreach (iterator_to_array($element->childNodes) as $child) {
				if ($child instanceof DOMElement) {
					if (!in_array(strtolower($child->localName), self::PROVIDER_ICON_SVG_ELEMENTS, true)) {
						$element->removeChild($child);
						continue;
					}

					$this->sanitize_provider_icon_svg_element($child);
					continue;
				}

				if ($child instanceof DOMProcessingInstruction) {
					$element->removeChild($child);
				}
			}

			// <style> can pull in external resources through @import or url().
			if (strtolower($element->localName) === 'style'
				&& preg_match('/@import|url\s*\(|expression\s*\(/i', $element->textContent)) {
				$element->textContent = '';
			}

			foreach (iterator_to_array($element->attributes) as $attribute) {
				if (!$this->is_allowed_provider_icon_svg_attribute($attribute)) {
					if ($attribute->namespaceURI !== null) {
						$element->removeAttributeNS($attribute->namespaceURI, $attribute->localName);
						continue;
					}

					$element->removeAttribute($attribute->name);
				}
			}
		}

		protected function is_allowed_provider_icon_svg_attribute(DOMAttr $attribute): bool
		{
			$name = strtolower($attribute->localName);
			$value = (string) $attribute->value;

			// Every event handler attribute.
			if (strpos($name, 'on') === 0) {
				return false;
			}

			// References may only point inside the same document (gradients, clip paths).
			if ($name === 'href' || $name === 'xlink:href') {
				return strncmp(ltrim($value), '#', 1) === 0;
			}

			// Entity- and whitespace-obfuscated scheme tricks, e.g. "java\nscript:".
			$collapsed = strtolower(preg_replace('/[\s\x00-\x20]+/', '', $value));

			if (strpos($collapsed, 'javascript:') !== false
				|| strpos($collapsed, 'vbscript:') !== false
				|| strpos($collapsed, 'data:text/html') !== false) {
				return false;
			}

			if ($name === 'style' && preg_match('/@import|url\s*\(|expression\s*\(|-moz-binding/i', $value)) {
				return false;
			}

			return true;
		}

		public function handle_provider_icon_proxy()
		{
			$encoded_url = isset($_GET['url']) ? sanitize_text_field(wp_unslash($_GET['url'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Public AJAX icon proxy; reads a URL param to fetch a provider image, no data is saved.
			$padding = strlen($encoded_url) % 4;

			if ($padding > 0) {
				$encoded_url .= str_repeat('=', 4 - $padding);
			}

			$icon_url = base64_decode(strtr($encoded_url, '-_', '+/'), true);

			if (!is_string($icon_url) || $icon_url === '' || !$this->is_allowed_provider_icon_url($icon_url)) {
				status_header(400);
				exit;
			}

			$icon = $this->fetch_provider_icon($icon_url);

			if ($icon === null) {
				status_header(404);
				exit;
			}

			status_header(200);
			header('Content-Type: ' . $icon['content_type']);
			header('Content-Length: ' . strlen($icon['body']));
			// Last line of defence. This response is served from the merchant's own
			// origin, so if anything scriptable ever survived the checks above, `sandbox`
			// still drops the document into an opaque origin with scripting disabled: no
			// access to the shop's cookies, session or checkout DOM.
			header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; sandbox");
			header('X-Content-Type-Options: nosniff');
			header('Content-Disposition: inline');
			header('Cross-Origin-Resource-Policy: same-site');
			header('Referrer-Policy: no-referrer');
			header('Cache-Control: public, max-age=21600');
			echo $icon['body']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Binary image data validated by fetch_provider_icon(); HTML escaping would corrupt it.
			exit;
		}

		/**
		 * Whether the checkout pays in sandbox: on an order's pay page, as that order's
		 * payment does; a new order, as the store's mode makes it. The classic checkout and
		 * the Blocks one both ask this.
		 */
		public function is_sandbox_checkout(): bool
		{
			$order = $this->get_order_pay_page_order();

			return $order instanceof WC_Order ? $this->is_sandbox_order($order) : $this->testmode;
		}

		/**
		 * Whether an order is paid in sandbox: by the app its payment is bound to, or, for
		 * an order with no payment yet, by the store's mode, which its payment will take.
		 */
		public function is_sandbox_order(WC_Order $order): bool
		{
			$binding = $this->get_order_binding($order);

			if ($binding['payment_id'] === '') {
				return $this->testmode;
			}

			$settings = get_option('woocommerce_' . $this->id . '_settings', array());

			return is_array($settings) && $binding['app_id'] === (string) ($settings['sandbox_app_id'] ?? '');
		}

		public function add_sandbox_badge_to_title($title, $gateway_id)
		{
			if ($gateway_id !== $this->id || !$this->is_sandbox_checkout()) {
				return $title;
			}

			// Do not inject HTML during AJAX/REST requests (e.g. checkout order creation)
			// to prevent the raw <span> being persisted in the order's payment_method_title.
			if (is_admin() || wp_doing_ajax() || (defined('REST_REQUEST') && REST_REQUEST)) {
				return $title;
			}

			return esc_html($title) . ' <span class="paymenthood-sandbox-badge paymenthood-sandbox-badge--inline">' . esc_html__( 'Sandbox', 'paymenthood' ) . '</span>';
		}

		public function add_sandbox_badge_to_order_payment_title($title, $order)
		{
			if (!$order instanceof WC_Order || $order->get_payment_method() !== $this->id) {
				return $title;
			}

			// Strip any HTML that may have been previously stored in the order record
			// (caused by the gateway title filter firing during order creation).
			$clean_title = wp_strip_all_tags($title);

			if (is_admin() || !$this->is_sandbox_order($order)) {
				return $clean_title;
			}

			return esc_html($clean_title) . ' <span class="paymenthood-sandbox-badge paymenthood-sandbox-badge--inline">' . esc_html__( 'Sandbox', 'paymenthood' ) . '</span>';
		}

		public function payment_fields()
		{
			$supported_methods = $this->get_supported_checkout_methods_for_display();
			?>
			<div class="paymenthood-checkout-card paymenthood-checkout-card--classic">
				<?php if (!empty($supported_methods)) : ?>
					<?php $this->render_supported_provider_chips($supported_methods); ?>
				<?php endif; ?>
			</div>
			<?php
		}

		protected function render_supported_provider_chips(array $supported_methods, string $strip_class = ''): void
		{
			if (empty($supported_methods)) {
				return;
			}
			$strip_classes = trim('paymenthood-provider-strip ' . $strip_class);
			?>
			<div class="<?php echo esc_attr($strip_classes); ?>" aria-label="<?php esc_attr_e( 'Supported payment providers', 'paymenthood' ); ?>">
				<?php foreach ($supported_methods as $method) : ?>
					<?php if (($method['type'] ?? '') === 'credit_card') : ?>
						<div class="paymenthood-provider-chip paymenthood-provider-chip--card" title="<?php esc_attr_e( 'Credit card', 'paymenthood' ); ?>">
							<span class="paymenthood-provider-chip__card-icon" aria-hidden="true"></span>
							<span class="paymenthood-provider-chip__label"><?php esc_html_e( 'Credit card', 'paymenthood' ); ?></span>
						</div>
					<?php else : ?>
						<?php
						$label = (string) ($method['label'] ?? '');
						$icon_url = !empty($method['icon_light']) ? (string) $method['icon_light'] : (string) ($method['icon_dark'] ?? '');
						if ($label === '' && $icon_url === '') {
							continue;
						}
						?>
						<div class="paymenthood-provider-chip<?php echo $icon_url !== '' ? ' paymenthood-provider-chip--loading' : ''; ?>" title="<?php echo esc_attr($label); ?>">
							<?php if ($icon_url !== '') : ?>
								<img class="paymenthood-provider-chip__logo"
									data-src="<?php echo esc_url($icon_url); ?>"
									alt="<?php echo esc_attr($label); ?>"
									width="84" height="26">
							<?php endif; ?>
							<span class="paymenthood-provider-chip__label" <?php if ($icon_url !== '') : ?>style="display:none"<?php endif; ?>><?php echo esc_html($label); ?></span>
						</div>
					<?php endif; ?>
				<?php endforeach; ?>
			</div>
			<?php
		}

		/**
		 * The gateways the checkout shows: those of the merchant API v2's list for the
		 * checkout's app and currency, matched by provider type, with the icons the console's
		 * list gives them. The card chip shows where a card gateway takes the currency.
		 */
		public function get_supported_checkout_methods_for_display()
		{
			$context = $this->get_checkout_context();
			$profiles = $context !== null ? $this->get_currency_profiles($context['app'], $context['currency']) : null;

			if (!is_array($profiles) || $profiles === array()) {
				return array();
			}

			$provider_types = array_map('strtolower', array_column($profiles, 'providerType'));
			$has_card = in_array('creditcard', array_map('strtolower', array_column($profiles, 'paymentMethodType')), true);
			$methods = array();

			foreach ($this->app_service->get_payment_profiles_checkout_methods($context['app']['app_id']) as $method) {
				if (($method['type'] ?? '') === 'credit_card') {
					if ($has_card) {
						$methods[] = $method;
					}

					continue;
				}

				if (!in_array(strtolower((string) ($method['label'] ?? '')), $provider_types, true)) {
					continue;
				}

				if (!empty($method['icon_light'])) {
					$method['icon_light'] = $this->get_provider_icon_proxy_url($method['icon_light']);
				}
				if (!empty($method['icon_dark'])) {
					$method['icon_dark'] = $this->get_provider_icon_proxy_url($method['icon_dark']);
				}

				$methods[] = $method;
			}

			return $methods;
		}

		protected function get_admin_all_providers_for_display(): array
		{
			$providers = $this->app_service->get_all_providers(false);
			$display_methods = array();
			$shown_logos = array();

			foreach ($providers as $provider) {
				$title = isset($provider['title']) ? (string) $provider['title'] : '';
				$icon_light = isset($provider['icon_light']) ? (string) $provider['icon_light'] : '';
				$icon_dark = isset($provider['icon_dark']) ? (string) $provider['icon_dark'] : '';

				if ($title === '' || ($icon_light === '' && $icon_dark === '')) {
					continue;
				}

				// One logo per brand: a type whose logo another type showed is left out (Tap's two types share one).
				$logo = $icon_light !== '' ? $icon_light : $icon_dark;
				if (isset($shown_logos[$logo])) {
					continue;
				}
				$shown_logos[$logo] = true;

				if ($icon_light !== '') {
					$icon_light = $this->get_provider_icon_proxy_url($icon_light);
				}

				if ($icon_dark !== '') {
					$icon_dark = $this->get_provider_icon_proxy_url($icon_dark);
				}

				$display_methods[] = array(
					'type' => 'provider_hosted_page',
					'label' => $title,
					'icon_light' => $icon_light,
					'icon_dark' => $icon_dark,
				);
			}

			return $display_methods;
		}

		protected function get_admin_provider_methods_for_display(bool $force_provider_refresh = false): array
		{
			$methods = $this->get_supported_checkout_methods_for_display();

			if (!empty($methods)) {
				return $methods;
			}

			return $this->get_admin_all_providers_for_display();
		}

		/**
		 * Returns available PaymentHood providers for display in the WooCommerce Payments list.
		 * WooCommerce's PaymentGateway provider reads this method and renders the icons.
		 * The React component shows the first ~5 icons and collapses the rest into a "+N" badge.
		 *
		 * @param string $country_code Optional ISO 3166-1 alpha-2 country code (unused, included for interface compatibility).
		 * @return array
		 */
		public function get_recommended_payment_methods(string $country_code = ''): array
		{
			// Must return empty array. WooCommerce's React Payments list uses a non-empty
			// recommended_payment_methods array as a signal to show the "WooPayments update
			// required" modal when the account is not connected — a WooPayments-exclusive
			// flow that must not apply to third-party gateways like PaymentHood.
			// Provider icons are injected independently via enqueue_payments_list_provider_logos().
			return array();
		}

		public function enqueue_admin_assets()
		{
			if (
				!$this->is_paymenthood_settings_page() &&
				!$this->is_paymenthood_payments_list_page() &&
				!$this->is_order_edit_page()
			) {
				return;
			}

			wp_enqueue_style(
				'paymenthood-admin-settings',
				plugins_url('assets/css/paymenthood-admin.css', __FILE__),
				array(),
				PAYMENTHOOD_VERSION
			);

			if ($this->is_paymenthood_settings_page()) {
				wp_register_script( 'paymenthood-admin-settings', false, array(), PAYMENTHOOD_VERSION, true );
				wp_enqueue_script( 'paymenthood-admin-settings' );
				wp_add_inline_script(
					'paymenthood-admin-settings',
					'(function () {
	var imgs = document.querySelectorAll(\'.paymenthood-provider-chip--loading img[data-src]\');
	imgs.forEach(function (img) {
		img.onload = function () {
			this.parentNode.classList.remove(\'paymenthood-provider-chip--loading\');
		};
		img.onerror = function () {
			this.parentNode.classList.remove(\'paymenthood-provider-chip--loading\');
			this.style.display = \'none\';
			var lb = this.parentNode.querySelector(\'.paymenthood-provider-chip__label\');
			if (lb) lb.style.display = \'\';
		};
		img.src = img.dataset.src;
	});
})()'
				);
			}

			if ($this->is_paymenthood_payments_list_page()) {
				$this->enqueue_payments_list_provider_logos();
			}
		}

		protected function enqueue_payments_list_provider_logos()
		{
			$methods = $this->get_admin_provider_methods_for_display();

			$js_providers = array();
			$seen = array();

			foreach ($methods as $method) {
				$title = isset($method['label']) ? (string) $method['label'] : '';
				$icon = !empty($method['icon_light']) ? $method['icon_light'] : ($method['icon_dark'] ?? '');
				$icon = $this->get_provider_icon_proxy_url($icon);

				if ($title === '' || $icon === '' || isset($seen[$title])) {
					continue;
				}

				$seen[$title] = true;
				$js_providers[] = array(
					'title' => $title,
					'icon'  => $icon,
				);
			}

			$this->log('Payments list provider strip', 'info', array(
				'methods_count'   => count($methods),
				'providers_count' => count($js_providers),
			));

			$providers_json = wp_json_encode($js_providers, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_QUOT);
			$max_visible = 5;
			$is_testmode = $this->testmode ? 'true' : 'false';

			$script = sprintf(
				"(function () {\n" .
				"\tvar providers = %s;\n" .
				"\tvar MAX_VISIBLE = %d;\n" .
				"\tvar isTestMode = %s;\n" .
				"\n" .
				"\tfunction buildStrip() {\n" .
				"\t\tvar wrap = document.createElement('div');\n" .
				"\t\twrap.className = 'paymenthood-provider-strip-admin';\n" .
				"\n" .
				"\t\tvar envBadge = document.createElement('span');\n" .
				"\t\tenvBadge.className = isTestMode\n" .
				"\t\t\t? 'paymenthood-env-badge paymenthood-env-badge--sandbox'\n" .
				"\t\t\t: 'paymenthood-env-badge paymenthood-env-badge--live';\n" .
				"\t\tenvBadge.textContent = isTestMode ? 'Test Mode' : 'Live';\n" .
				"\t\twrap.appendChild(envBadge);\n" .
				"\n" .
				"\t\tvar visible = providers.slice(0, MAX_VISIBLE);\n" .
				"\t\tvar overflow = providers.length - MAX_VISIBLE;\n" .
				"\n" .
				"\t\tvisible.forEach(function (p) {\n" .
				"\t\t\tvar img = document.createElement('img');\n" .
				"\t\t\timg.src = p.icon;\n" .
				"\t\t\timg.alt = p.title;\n" .
				"\t\t\timg.title = p.title;\n" .
				"\t\t\timg.className = 'paymenthood-provider-strip-admin__icon';\n" .
				"\t\t\twrap.appendChild(img);\n" .
				"\t\t});\n" .
				"\n" .
				"\t\tif (overflow > 0) {\n" .
				"\t\t\tvar badge = document.createElement('span');\n" .
				"\t\t\tbadge.className = 'paymenthood-provider-strip-admin__overflow';\n" .
				"\t\t\tbadge.textContent = '+' + overflow;\n" .
				"\t\t\twrap.appendChild(badge);\n" .
				"\t\t}\n" .
				"\n" .
				"\t\treturn wrap;\n" .
				"\t}\n" .
				"\n" .
				"\tfunction findPaymenthoodRow() {\n" .
				"\t\tvar row = document.getElementById('paymenthood');\n" .
				"\t\tif (row) { return row; }\n" .
				"\t\tvar settingsLink = document.querySelector('a[href*=\"page=wc-settings\"][href*=\"section=paymenthood\"]');\n" .
				"\t\tif (settingsLink) {\n" .
				"\t\t\treturn settingsLink.closest('.woocommerce-item__payment-gateway, .woocommerce-list__item');\n" .
				"\t\t}\n" .
				"\t\treturn null;\n" .
				"\t}\n" .
				"\n" .
				"\tfunction attachStrip() {\n" .
				"\t\tvar row = findPaymenthoodRow();\n" .
				"\t\tif (!row) { return; }\n" .
				"\t\tif (row.querySelector(':scope > .woocommerce-list__item-inner .paymenthood-provider-strip-admin')) { return; }\n" .
				"\t\tvar desc = row.querySelector('.woocommerce-list__item-content');\n" .
				"\t\tif (!desc || !desc.parentNode) { return; }\n" .
				"\t\tdesc.parentNode.insertBefore(buildStrip(), desc.nextSibling);\n" .
				"\t}\n" .
				"\n" .
				"\tattachStrip();\n" .
				"\tvar observer = new MutationObserver(attachStrip);\n" .
				"\tobserver.observe(document.body, { childList: true, subtree: true });\n" .
				"})();",
				$providers_json,
				$max_visible,
				$is_testmode
			);

			wp_enqueue_script('jquery');
			wp_add_inline_script('jquery', $script, 'after');
		}

		public function enqueue_checkout_assets()
		{
			if (!function_exists('is_checkout')) {
				return;
			}

			$is_checkout = is_checkout();
			$is_checkout_pay = function_exists('is_checkout_pay_page') && is_checkout_pay_page();
			$is_view_order = function_exists('is_wc_endpoint_url') && is_wc_endpoint_url('view-order');

			if (!$is_checkout && !$is_checkout_pay && !$is_view_order) {
				return;
			}

			wp_enqueue_style(
				'paymenthood-checkout',
				plugins_url('assets/css/paymenthood-checkout.css', __FILE__),
				array(),
				PAYMENTHOOD_VERSION
			);
		}

		protected function is_paymenthood_settings_page()
		{
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only page-detection helper; only checks URL params to determine which admin screen is active, no data is processed.
			$page    = isset($_GET['page'])    ? sanitize_text_field(wp_unslash($_GET['page']))    : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$tab     = isset($_GET['tab'])     ? sanitize_text_field(wp_unslash($_GET['tab']))     : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$section = isset($_GET['section']) ? sanitize_text_field(wp_unslash($_GET['section'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended

			return $page === 'wc-settings'
				&& in_array($tab, array('checkout', 'payment-gateways'), true)
				&& $section === $this->id;
		}

		protected function is_paymenthood_payments_list_page()
		{
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only page-detection helper; only checks URL params to determine which admin screen is active, no data is processed.
			$page    = isset($_GET['page'])    ? sanitize_text_field(wp_unslash($_GET['page']))    : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$tab     = isset($_GET['tab'])     ? sanitize_text_field(wp_unslash($_GET['tab']))     : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$section = isset($_GET['section']) ? sanitize_text_field(wp_unslash($_GET['section'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended

			return $page === 'wc-settings'
				&& in_array($tab, array('checkout', 'payment-gateways'), true)
				&& $section === '';
		}

		protected function is_paymenthood_enable_route()
		{
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only page-detection helper; only checks URL params to determine which admin screen is active, no data is processed.
			$page    = isset($_GET['page'])    ? sanitize_text_field(wp_unslash($_GET['page']))    : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$tab     = isset($_GET['tab'])     ? sanitize_text_field(wp_unslash($_GET['tab']))     : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$section = isset($_GET['section']) ? sanitize_text_field(wp_unslash($_GET['section'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended

			return $page === 'wc-settings'
				&& in_array($tab, array('checkout', 'payment-gateways'), true)
				&& $section === $this->id
				&& isset($_GET['toggle_enabled']); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		}

		protected function is_order_edit_page(): bool
		{
			$screen = function_exists('get_current_screen') ? get_current_screen() : null;
			if (!$screen) {
				return false;
			}
			// HPOS order edit: ?page=wc-orders&action=edit&id=N
			if ($screen->id === 'woocommerce_page_wc-orders') {
				$action = isset($_GET['action']) ? sanitize_key($_GET['action']) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only page detection for asset enqueuing.
				return $action === 'edit';
			}
			// Classic post-based order edit
			return $screen->id === 'shop_order';
		}

		/**
		 * The store's address as the site configures it: WordPress's home, or the address a
		 * site sets for PaymentHood to reach it at (a tunnel to a store on localhost, say).
		 * Never a request's own Host or X-Forwarded-Host, which are whatever their sender
		 * wrote: this is where PaymentHood sends the store's events, with their token.
		 */
		protected function get_public_base_url(): string
		{
			$override = defined('PAYMENTHOOD_PUBLIC_BASE_URL') ? (string) PAYMENTHOOD_PUBLIC_BASE_URL : '';

			$override = trim((string) apply_filters('paymenthood_public_base_url', $override));

			if ($override !== '') {
				return untrailingslashit($override);
			}

			return untrailingslashit(home_url('/'));
		}

		protected function build_public_wc_api_url(string $endpoint): string
		{
			return add_query_arg(
				array(
					'wc-api' => $endpoint,
				),
				trailingslashit($this->get_public_base_url())
			);
		}

		protected function maybe_log_local_callback_url(string $url, string $context): void
		{
			$host = strtolower((string) wp_parse_url($url, PHP_URL_HOST));

			if ($host === '' || $host === 'localhost' || $host === '127.0.0.1' || $host === '::1') {
				$this->log('PaymentHood callback URL is not publicly reachable', 'warning', array(
					'context' => $context,
					'url' => $url,
				));
			}
		}

		protected function is_paymenthood_order($order): bool
		{
			return $order instanceof WC_Order && $order->get_payment_method() === $this->id;
		}

		protected function get_order_pay_page_order()
		{
			if (!function_exists('is_checkout_pay_page') || !is_checkout_pay_page()) {
				return null;
			}

			$order_id = function_exists('get_query_var') ? absint(get_query_var('order-pay')) : 0;

			if ($order_id <= 0) {
				return null;
			}

			return wc_get_order($order_id);
		}

		public function restrict_order_pay_gateways_to_paymenthood($gateways)
		{
			$order = $this->get_order_pay_page_order();

			if (!$this->is_paymenthood_order($order)) {
				return $gateways;
			}

			return isset($gateways[$this->id]) ? array($this->id => $gateways[$this->id]) : array();
		}

		public function prevent_terminal_paymenthood_order_payment($needs_payment, $order, $valid_order_statuses)
		{
			if (!$needs_payment || !$this->is_paymenthood_order($order)) {
				return $needs_payment;
			}

			// The checkout's own processing (classic or Store API) completes an order that needs
			// no payment as a free one (payment_complete()): there WooCommerce's answer stands,
			// and process_payment() reads the order's payment and acts on what it reads
			if (did_action('woocommerce_checkout_order_processed') > 0 || did_action('woocommerce_store_api_checkout_order_processed') > 0) {
				return $needs_payment;
			}

			$payment_details = $this->get_paymenthood_payment_details_for_order($order);

			if (is_wp_error($payment_details) || empty($payment_details)) {
				return $needs_payment;
			}

			$payment_status = (string) ($payment_details['status'] ?? '');

			if (!$this->is_terminal_paymenthood_payment_state($payment_status)) {
				return $needs_payment;
			}

			$this->log('PaymentHood order payment blocked because payment state is terminal', 'info', array(
				'order_id' => $order->get_id(),
				'payment_status' => $payment_status,
			));

			return false;
		}

		/**
		 * The order's own payment, the one it is bound to, read from its app, under the
		 * order's reference.
		 *
		 * @return array|WP_Error The payment, or an empty array where there is none to read
		 *                        (no binding, an app the store is not connected to, or an
		 *                        answer that is not that payment of this order).
		 */
		protected function get_paymenthood_payment_details_for_order($order)
		{
			if (!$this->is_paymenthood_order($order)) {
				return array();
			}

			$app = $this->get_order_app($order);

			if ($app === null) {
				return array();
			}

			$payment_id = $this->get_order_binding($order)['payment_id'];
			$payment = $this->payment_service->get_payment($app['app_id'], $app['key'], $payment_id);

			if (is_wp_error($payment)) {
				return $payment;
			}

			return $this->is_usable_payment($payment, $payment_id) && $payment['referenceId'] === (string) $order->get_id() ? $payment : array();
		}

		/**
		 * Whether the payer has paid and the payment awaits its confirmation: authorized,
		 * as a provider that holds it for its own review has it, or captured and held for
		 * PaymentHood's review.
		 */
		protected function is_awaiting_confirmation(array $payment): bool
		{
			return ($payment['status'] ?? '') === 'authorized'
				|| (($payment['status'] ?? '') === 'captured' && ($payment['review']['status'] ?? '') === 'held');
		}

		protected function is_terminal_paymenthood_payment_state(string $payment_status): bool
		{
			return in_array($payment_status, self::TERMINAL_PAYMENT_STATUSES, true);
		}

		protected function is_processing_paymenthood_payment_state(string $payment_status): bool
		{
			return in_array($payment_status, self::OPEN_PAYMENT_STATUSES, true);
		}

		public function render_paymenthood_order_payment_box($order): void
		{
			if (!$this->is_paymenthood_order($order)) {
				return;
			}

			$is_view_order    = function_exists('is_wc_endpoint_url') && is_wc_endpoint_url('view-order');
			$is_order_received = function_exists('is_wc_endpoint_url') && is_wc_endpoint_url('order-received');

			if (!$is_view_order && !$is_order_received) {
				return;
			}

			$payment_details = $this->get_paymenthood_payment_details_for_order($order);

			if (is_wp_error($payment_details) || empty($payment_details)) {
				return;
			}

			$app = $this->get_order_app($order);
			$redirect_url = '';

			// A link to pay only while the order still awaits this payment, of its amount and currency
			if (
				$app !== null && $this->is_processing_paymenthood_payment_state($payment_details['status'])
				&& in_array($order->get_status(), array('pending', 'on-hold'), true) && $this->is_payment_of_order($payment_details, $order)
			) {
				$redirect_url = $this->get_checkout_url($order, $app, $payment_details);
			}

			// Paid, and PaymentHood or its provider confirms it: the payer is told so, with no
			// way to pay again
			$is_awaiting = $this->is_awaiting_confirmation($payment_details);

			if ($redirect_url === '' && !$is_awaiting) {
				return;
			}
			?>
			<section class="ph-pending-card" aria-label="<?php echo esc_attr($is_awaiting ? __( 'Your PaymentHood payment awaits confirmation', 'paymenthood' ) : __( 'Complete your PaymentHood payment', 'paymenthood' )); ?>">
				<div class="ph-pending-card__header">
					<div class="ph-pending-card__brand">
						<span class="ph-pending-card__brand-dot" aria-hidden="true"></span>
						<span class="ph-pending-card__brand-name">PaymentHood</span>
					</div>
					<span class="ph-pending-card__badge">
						<span class="ph-pending-card__badge-dot" aria-hidden="true"></span>
						<?php $is_awaiting ? esc_html_e( 'Awaiting confirmation', 'paymenthood' ) : esc_html_e( 'Awaiting payment', 'paymenthood' ); ?>
					</span>
				</div>
				<div class="ph-pending-card__body">
					<div class="ph-pending-card__icon" aria-hidden="true">
						<svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/></svg>
					</div>
					<div class="ph-pending-card__copy">
						<?php if ($is_awaiting) : ?>
							<h2 class="ph-pending-card__title"><?php esc_html_e( 'Payment received, awaiting confirmation', 'paymenthood' ); ?></h2>
							<p class="ph-pending-card__desc"><?php esc_html_e( 'PaymentHood has your payment and is confirming it. Your order goes ahead once it is confirmed: there is nothing more to pay.', 'paymenthood' ); ?></p>
						<?php else : ?>
							<h2 class="ph-pending-card__title"><?php esc_html_e( 'Your payment is pending', 'paymenthood' ); ?></h2>
							<p class="ph-pending-card__desc"><?php esc_html_e( 'Your order is reserved and waiting for payment confirmation. Return to PaymentHood to securely complete this payment.', 'paymenthood' ); ?></p>
						<?php endif; ?>
					</div>
				</div>
				<?php if ($redirect_url !== '') : ?>
					<div class="ph-pending-card__footer">
						<a class="ph-pending-card__cta" href="<?php echo esc_url($redirect_url); ?>">
							<svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="11" width="18" height="11" rx="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/></svg>
							<?php esc_html_e( 'Continue to secure payment', 'paymenthood' ); ?>
							<svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><line x1="5" y1="12" x2="19" y2="12"/><polyline points="12 5 19 12 12 19"/></svg>
						</a>
					</div>
				<?php endif; ?>
			</section>
			<?php
		}

		public function render_admin_order_payment_id($order): void
		{
			if (!$this->is_paymenthood_order($order)) {
				return;
			}

			$payment_id = (string) $order->get_meta('_payment_service_payment_id');

			if ($payment_id === '') {
				return;
			}

			// The console opens a payment by the merchant API v2's id, in the app the order's
			// payment was made in.
			$app_id      = (string) $order->get_meta('_paymenthood_app_id');
			$detail_url  = $app_id !== ''
				? rtrim($this->paymenthood_panel_url, '/') . '/apps/' . rawurlencode($app_id) . '/payments/' . rawurlencode($payment_id)
				: '';
			$gateway     = (string) $order->get_meta('_paymenthood_provider_name');
			$logo_url    = $this->get_white_logo_url();
			?>
			<div class="paymenthood-order-card">
				<div class="paymenthood-order-card__header">
					<img class="paymenthood-order-card__logo"
						src="<?php echo esc_url($logo_url); ?>"
						alt="PaymentHood"
						width="66" height="22">
					<span class="paymenthood-order-card__badge">
						<span class="paymenthood-order-card__badge-dot" aria-hidden="true"></span>
						<?php esc_html_e( 'Payment Gateway', 'paymenthood' ); ?>
					</span>
				</div>
				<div class="paymenthood-order-card__body">
					<span class="paymenthood-order-card__label"><?php esc_html_e( 'Payment ID', 'paymenthood' ); ?></span>
					<div class="paymenthood-order-card__id-row">
						<span class="paymenthood-order-card__id"><?php echo esc_html($payment_id); ?></span>
					</div>
					<?php if ($gateway !== '') : ?>
						<span class="paymenthood-order-card__label"><?php esc_html_e( 'Gateway', 'paymenthood' ); ?></span>
						<div class="paymenthood-order-card__id-row">
							<span class="paymenthood-order-card__id"><?php echo esc_html($gateway); ?></span>
						</div>
					<?php endif; ?>
					<?php if ($detail_url !== '') : ?>
						<a href="<?php echo esc_url($detail_url); ?>"
						   class="paymenthood-order-card__cta"
						   target="_blank"
						   rel="noopener noreferrer">
							<svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M18 13v6a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h6"/><polyline points="15 3 21 3 21 9"/><line x1="10" y1="14" x2="21" y2="3"/></svg>
							<?php esc_html_e( 'View in PaymentHood Console', 'paymenthood' ); ?>
						</a>
					<?php endif; ?>
				</div>
			</div>
			<?php
		}

		protected function is_local_callback_base_url(): bool
		{
			$host = strtolower((string) wp_parse_url($this->get_public_base_url(), PHP_URL_HOST));

			return $host === '' || in_array($host, array('localhost', '127.0.0.1', '::1'), true);
		}

		public function guard_paymenthood_enable_route()
		{
			if (!$this->is_paymenthood_enable_route()) {
				return;
			}

			$this->log('Blocked PaymentHood enable toggle route from WooCommerce payments list', 'warning', array(
				'page' => 'wc-settings',
				'tab' => isset($_GET['tab']) ? sanitize_text_field(wp_unslash($_GET['tab'])) : '', // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only logging of the current tab param; no data is saved.
			));

			$redirect_url = remove_query_arg('toggle_enabled');

			if (!empty($redirect_url) && wp_safe_redirect($redirect_url)) {
				exit;
			}
		}

		/**
		 * The settings page's own address, with nothing of a connect in it.
		 */
		protected function get_settings_page_url(): string
		{
			return admin_url('admin.php?page=wc-settings&tab=checkout&section=' . $this->id);
		}

		/**
		 * Where the console sends the admin's browser back to: the wc-api endpoint of
		 * setup_handler(), on the address WordPress itself is configured with.
		 *
		 * It is never built from the request. A Host or X-Forwarded-Host header is
		 * whatever its sender wrote, and this is the address the connection code is
		 * delivered to.
		 */
		protected function build_connect_return_url(string $state): string
		{
			return add_query_arg(
				array(
					'wc-api' => 'paymenthood_setup',
					'paymenthood_state' => $state,
				),
				home_url('/')
			);
		}

		/**
		 * The console sends a connection code back only over https, or to a store on
		 * the admin's own machine.
		 */
		protected function is_allowed_connect_return_url(string $url): bool
		{
			$scheme = strtolower((string) wp_parse_url($url, PHP_URL_SCHEME));
			$host = strtolower((string) wp_parse_url($url, PHP_URL_HOST));

			if ($host === '') {
				return false;
			}

			if ($scheme === 'https') {
				return true;
			}

			return $scheme === 'http' && in_array($host, array('localhost', '127.0.0.1'), true);
		}

		protected function get_pending_connect_key(int $user_id): string
		{
			return 'paymenthood_pending_connect_' . $user_id;
		}

		/**
		 * Retires at PaymentHood the connection a disconnect forgets, or a connect replaced
		 * ($replacing, the new connection, stored): for each v2 key the settings hold, in
		 * either slot, its shop's events end first with that key, so none goes on to an
		 * address that would refuse it, unless the new connection keeps that shop and sets
		 * its subscription again (ending it would drop the events in between); then the key
		 * retires itself, unless it is the key the new connection keeps. Every key's form is
		 * read before any call. Best effort: the disconnect or the connect goes on.
		 *
		 * @return array<int, array{kind: string, live: bool, app_id: string, shop_id: string}> What is not
		 *         confirmed: a shop's events not ended ('events'), a key not retired ('key').
		 */
		protected function retire_connection_keys(array $settings, array $replacing = array()): array
		{
			$retiring = array();

			foreach (array('sandbox', 'live') as $environment) {
				$key = (string) ($settings[$environment . '_token'] ?? '');

				if (PaymentHood_Payment_Service::is_v2_key($key) && $key !== ($replacing[$environment . '_token'] ?? null)) {
					$retiring[$environment] = $key;
				}
			}

			$unconfirmed = array();

			foreach ($retiring as $environment => $key) {
				$app_id = (string) ($settings[$environment . '_app_id'] ?? '');
				$shop_id = (string) ($settings[$environment . '_shop_id'] ?? '');

				// A key's mode is its own, whatever slot it sits in
				$of_key = array(
					'live' => str_starts_with($key, 'ph_live_'),
					'app_id' => $app_id,
					'shop_id' => $shop_id,
				);
				$is_kept_shop = $app_id !== '' && $app_id === ($replacing[$environment . '_app_id'] ?? null)
					&& $shop_id === ($replacing[$environment . '_shop_id'] ?? null);

				if (!$is_kept_shop) {
					if ($app_id === '' || $shop_id === '') {
						$this->log('Shop events not ended at PaymentHood', 'warning', array(
							'app_id' => $app_id,
							'reason' => $app_id === '' ? 'no_app_id' : 'no_shop_id',
						));
						$unconfirmed[] = array('kind' => 'events') + $of_key;
					} elseif ($this->app_service->end_event_subscription($app_id, $shop_id, $key) !== true) {
						$unconfirmed[] = array('kind' => 'events') + $of_key;
					}
				}

				if ($this->app_service->retire_key($app_id, $key) !== true) {
					$unconfirmed[] = array('kind' => 'key') + $of_key;
				}
			}

			return $unconfirmed;
		}

		/**
		 * Keeps what an admin's disconnect or connect could not confirm for the settings page
		 * they come back to, for them alone, beside what was kept before: a later request
		 * that finds nothing to retire never erases a warning still to be shown.
		 */
		protected function keep_unretired_keys(int $user_id, array $kept_keys): void
		{
			if ($kept_keys === array()) {
				return;
			}

			$key = $this->get_kept_keys_key($user_id);
			$kept = get_transient($key);
			$merged = array();

			foreach (array_merge(is_array($kept) ? $kept : array(), $kept_keys) as $entry) {
				if (is_array($entry)) {
					$merged[md5((string) wp_json_encode($entry))] = $entry;
				}
			}

			set_transient($key, array_values($merged), 15 * MINUTE_IN_SECONDS);
		}

		/**
		 * Where a disconnect or a connect keeps, for the admin who made it, the keys
		 * PaymentHood could not retire: their apps and shops, never a key.
		 */
		protected function get_kept_keys_key(int $user_id): string
		{
			return 'paymenthood_kept_keys_' . $user_id;
		}

		/**
		 * What the admin's last disconnects and connects could not confirm, each told once.
		 *
		 * @return array<int, array{kind: string, live: bool, app_id: string, shop_id: string}>
		 */
		protected function take_kept_keys(int $user_id): array
		{
			$key = $this->get_kept_keys_key($user_id);
			$kept_keys = get_transient($key);
			delete_transient($key);

			return is_array($kept_keys) ? array_values(array_filter($kept_keys, 'is_array')) : array();
		}

		/**
		 * Keeps the connect an admin just started: its state, its code verifier, who
		 * started it and when.
		 *
		 * It is a transient named after the user, with an expiry, so it lives on the
		 * server alone: in the object cache where the site has one, else as an option
		 * WordPress does not load with every page. One at a time: a new start replaces
		 * an older one.
		 */
		protected function save_pending_connect(int $user_id, string $state, string $code_verifier): bool
		{
			$key = $this->get_pending_connect_key($user_id);

			delete_transient($key);

			return set_transient(
				$key,
				array(
					'state' => $state,
					'code_verifier' => $code_verifier,
					'user_id' => $user_id,
					'created_at' => time(),
				),
				self::CONNECT_PENDING_LIFETIME
			);
		}

		/**
		 * The connect this admin started, while it is whole and no older than 15
		 * minutes. Anything else is removed and counts as none.
		 *
		 * @return array{state: string, code_verifier: string}|null
		 */
		protected function get_pending_connect(int $user_id): ?array
		{
			$pending = get_transient($this->get_pending_connect_key($user_id));

			if ($pending === false) {
				return null;
			}

			// Something that is not a pending connect fails every check below.
			if (!is_array($pending)) {
				$pending = array();
			}

			$state = $pending['state'] ?? '';
			$code_verifier = $pending['code_verifier'] ?? '';
			$created_at = $pending['created_at'] ?? null;
			$age = is_int($created_at) ? time() - $created_at : -1;

			if (
				!is_string($state) || !preg_match('/^[0-9a-f]{64}$/D', $state)
				|| !is_string($code_verifier) || !preg_match('/^[A-Za-z0-9_-]{43}$/D', $code_verifier)
				|| ($pending['user_id'] ?? null) !== $user_id
				|| $age < 0
				|| $age > self::CONNECT_PENDING_LIFETIME
			) {
				$this->delete_pending_connect($user_id);

				return null;
			}

			return array(
				'state' => $state,
				'code_verifier' => $code_verifier,
			);
		}

		/**
		 * @return bool True only for the request that removed it.
		 */
		protected function delete_pending_connect(int $user_id): bool
		{
			return (bool) delete_transient($this->get_pending_connect_key($user_id));
		}

		/**
		 * A value of the callback's address, as it came. Each caller checks it against
		 * a strict pattern before using it, which says more than sanitising it would.
		 */
		protected function get_connect_query_value(string $key): string
		{
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- The callback is tied to the admin's pending connect by its state, not by a nonce; the value is matched against a strict pattern by every caller.
			$value = isset($_GET[$key]) ? wp_unslash($_GET[$key]) : '';

			return is_string($value) ? $value : '';
		}

		/**
		 * Lets only a signed-in admin's own form through: the user may manage
		 * WooCommerce, the request is a POST, and its body carries the nonce
		 * render_connect_forms() printed for this user and this action.
		 */
		protected function verify_connect_admin_action(string $action, string $nonce_field): void
		{
			if (!is_user_logged_in() || !current_user_can('manage_woocommerce')) {
				wp_die(
					esc_html__( 'You do not have permission to perform this action.', 'paymenthood' ),
					esc_html__( 'Forbidden', 'paymenthood' ),
					array( 'response' => 403 )
				);
				exit;
			}

			$request_method = isset($_SERVER['REQUEST_METHOD']) ? strtoupper(sanitize_text_field(wp_unslash($_SERVER['REQUEST_METHOD']))) : '';
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- This reads the nonce itself, which is verified right below.
			$nonce = isset($_POST[$nonce_field]) ? sanitize_text_field(wp_unslash($_POST[$nonce_field])) : '';

			if ($request_method !== 'POST' || !wp_verify_nonce($nonce, $action)) {
				$this->paymenthood_render_admin_error_page(
					'request_not_verified',
					__( 'This request did not come from the PaymentHood settings page, or the page was open for too long. Open the settings page and try again.', 'paymenthood' ),
					403
				);
				exit;
			}
		}

		/**
		 * Starts a connect. Runs only when an admin presses Connect, or Connect to
		 * another project, on the settings page.
		 *
		 * It makes the state and the code verifier, keeps them on the server for this
		 * admin for 15 minutes, and sends the browser to PaymentHood's console with
		 * the verifier's hash. The console sends the browser back to setup_handler().
		 */
		public function connect_start_handler()
		{
			$this->verify_connect_admin_action('paymenthood_connect', 'paymenthood_connect_nonce');

			$user_id = get_current_user_id();

			try {
				$state = bin2hex(random_bytes(32));
				$code_verifier = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
			} catch (\Throwable $e) {
				$this->log('Connect not started: the server has no secure random source', 'error', array(
					'user_id' => $user_id,
				));

				$this->paymenthood_render_admin_error_page(
					'connect_no_random_source',
					__( 'The server could not make a secure random value, so the connection was not started.', 'paymenthood' )
				);
				exit;
			}

			$code_challenge = rtrim(strtr(base64_encode(hash('sha256', $code_verifier, true)), '+/', '-_'), '=');
			$return_url = $this->build_connect_return_url($state);

			if (!$this->is_allowed_connect_return_url($return_url)) {
				$this->log('Connect not started: the store address is not https', 'warning', array(
					'user_id' => $user_id,
				));

				$this->paymenthood_render_admin_error_page(
					'connect_requires_https',
					__( 'PaymentHood connects only to a store that is served over https, or that runs on localhost. This store’s address in Settings → General does not start with https://.', 'paymenthood' )
				);
				exit;
			}

			// apiVersion=2: the console makes a code for keys of the merchant API v2, the
			// one this version calls; the exchange asks for the same.
			$connect_url = rtrim($this->paymenthood_panel_url, '/')
				. '/connect?returnUrl=' . rawurlencode($return_url)
				. '&codeChallenge=' . rawurlencode($code_challenge)
				. '&apiVersion=2';

			// The store's currency: where no gateway of the project's sandbox app takes it, the connect
			// adds the Test provider in it, so a test order works at once in any currency, as in USD.
			// A read that fails (a filter that throws) sends none: the connect goes on.
			try {
				$currency = function_exists('get_woocommerce_currency') ? strtoupper((string) get_woocommerce_currency()) : '';
			} catch (\Throwable $e) {
				$currency = '';
			}
			if (preg_match('/^[A-Z]{3}$/D', $currency) === 1) {
				$connect_url .= '&currency=' . $currency;
			}

			// The browser goes to PaymentHood's console and nowhere else.
			if (
				strtolower((string) wp_parse_url($connect_url, PHP_URL_SCHEME)) !== 'https'
				|| strtolower((string) wp_parse_url($connect_url, PHP_URL_HOST)) !== self::CONNECT_CONSOLE_HOST
			) {
				$this->log('Connect not started: the console address is not the one expected', 'error');

				$this->paymenthood_render_admin_error_page(
					'connect_wrong_console',
					__( 'The connection was not started, because the address of PaymentHood’s console is not the one this plugin expects.', 'paymenthood' )
				);
				exit;
			}

			if (!$this->save_pending_connect($user_id, $state, $code_verifier)) {
				$this->log('Connect not started: the pending connect could not be saved', 'error', array(
					'user_id' => $user_id,
				));

				$this->paymenthood_render_admin_error_page(
					'connect_not_saved',
					__( 'The store could not save the connection request, so the connection was not started. Please try again.', 'paymenthood' )
				);
				exit;
			}

			$this->log('Connect started', 'info', array(
				'user_id' => $user_id,
			));

			// phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- The console's fixed host, checked above. wp_safe_redirect() only allows this site's own hosts.
			if (wp_redirect($connect_url)) {
				exit;
			}

			// WordPress did not send the redirect (a filter can refuse one), so the admin
			// is not on the way to the console and nothing is left waiting for a return.
			$this->delete_pending_connect($user_id);
			$this->log('Connect not started: WordPress did not send the redirect to the console', 'error', array(
				'user_id' => $user_id,
			));

			$this->paymenthood_render_admin_error_page(
				'connect_redirect_refused',
				__( 'WordPress did not send the browser to PaymentHood’s console, so the connection was not started.', 'paymenthood' )
			);
			exit;
		}

		/**
		 * The callback of a connect: PaymentHood's console sends the admin's browser
		 * here with the project the admin chose and a connection code.
		 *
		 * This address is on the store's front end, where anyone can ask for it. So
		 * nothing below the first check runs for anyone but a signed-in admin, and
		 * nothing is stored unless that admin started this very connect and
		 * PaymentHood accepts the code for it.
		 */
		public function setup_handler()
		{
			// 1. A signed-in admin who may manage WooCommerce.
			if (!is_user_logged_in() || !current_user_can('manage_woocommerce')) {
				wp_die(
					esc_html__( 'You do not have permission to perform this action.', 'paymenthood' ),
					esc_html__( 'Forbidden', 'paymenthood' ),
					array( 'response' => 403 )
				);
				exit;
			}

			$user_id = get_current_user_id();

			// 2. The connect this admin started, no older than 15 minutes.
			$pending = $this->get_pending_connect($user_id);

			if ($pending === null) {
				$this->log('Connect callback refused', 'warning', array(
					'reason' => 'no_pending_connect',
					'user_id' => $user_id,
				));

				$this->paymenthood_render_admin_error_page(
					'connect_not_started',
					__( 'No connection is waiting for your user, or more than 15 minutes passed since you started it. Start again from the PaymentHood settings.', 'paymenthood' )
				);
				exit;
			}

			// 3. The state this store made for that connect.
			$state = $this->get_connect_query_value('paymenthood_state');

			if (!preg_match('/^[0-9a-f]{64}$/D', $state) || !hash_equals($pending['state'], $state)) {
				$this->log('Connect callback refused', 'warning', array(
					'reason' => 'state_mismatch',
					'user_id' => $user_id,
				));

				$this->paymenthood_render_admin_error_page(
					'connect_state_mismatch',
					__( 'This link does not belong to the connection you started. Start again from the PaymentHood settings.', 'paymenthood' )
				);
				exit;
			}

			// The pending connect is used up here: before PaymentHood is called, and
			// whatever happens next. A callback works once. Only the request that removed
			// it goes on, so the same callback arriving twice at once cannot pass twice.
			$code_verifier = $pending['code_verifier'];

			if (!$this->delete_pending_connect($user_id)) {
				$this->log('Connect callback refused', 'warning', array(
					'reason' => 'pending_connect_already_used',
					'user_id' => $user_id,
				));

				$this->paymenthood_render_admin_error_page(
					'connect_already_used',
					__( 'This connection request was already used. Start again from the PaymentHood settings.', 'paymenthood' )
				);
				exit;
			}

			// The admin pressed Cancel on the console: it sends no project and no code.
			if ($this->get_connect_query_value('error') === 'access_denied') {
				$this->log('Connect cancelled on the console', 'info', array(
					'user_id' => $user_id,
				));

				wp_safe_redirect(add_query_arg(array('paymenthood_setup' => 'cancelled'), $this->get_settings_page_url()));
				exit;
			}

			// 4. A project id and a connection code. The code goes into a request header,
			// so it may only hold what a bearer token holds.
			$project_id = $this->get_connect_query_value('projectId');
			$authorization_code = $this->get_connect_query_value('authorizationCode');

			if (
				!preg_match('/^[0-9a-fA-F]{8}-([0-9a-fA-F]{4}-){3}[0-9a-fA-F]{12}$/D', $project_id)
				|| !preg_match('/^[A-Za-z0-9\-._~+\/]+=*$/D', $authorization_code)
			) {
				$this->log('Connect callback refused', 'warning', array(
					'reason' => 'no_project_or_code',
					'user_id' => $user_id,
				));

				$this->paymenthood_render_admin_error_page(
					'connect_incomplete',
					__( 'PaymentHood sent the browser back without a project and a connection code. Start again from the PaymentHood settings.', 'paymenthood' )
				);
				exit;
			}

			$this->log('Connect callback accepted. ProjectId: ' . $project_id, 'info');

			$connection = $this->app_service->connect_project($project_id, $authorization_code, $code_verifier);

			if (is_wp_error($connection)) {
				$this->paymenthood_render_admin_error_page(
					$connection->get_error_code(),
					$connection->get_error_message()
				);
				exit;
			}

			$option_key = 'woocommerce_' . $this->id . '_settings';
			$settings = get_option($option_key, array());

			if (!is_array($settings)) {
				$settings = array();
			}

			// Whether these are the apps the store was already connected to. A project is
			// its two apps, so other apps mean another project.
			$previous_sandbox_app_id = (string) ($settings['sandbox_app_id'] ?? '');
			$previous_live_app_id = (string) ($settings['live_app_id'] ?? '');
			$same_apps = $previous_sandbox_app_id === $connection['sandbox_app_id']
				&& $previous_live_app_id === $connection['live_app_id'];
			$replaced_previous = !$same_apps && ($previous_sandbox_app_id !== '' || $previous_live_app_id !== '');

			try {
				$connection = array_merge($connection, $this->get_webhook_tokens($settings, $same_apps));
			} catch (\Throwable $e) {
				$this->log('Connect not stored: the server has no secure random source', 'error', array(
					'user_id' => $user_id,
				));

				$this->paymenthood_render_admin_error_page(
					'connect_no_random_source',
					__( 'The server could not make a secure random value, so nothing was saved. Please try again.', 'paymenthood' )
				);
				exit;
			}

			// The connection this one replaces, as it is stored now, with no call before the
			// store: it is retired once the new one is stored, so a connect that fails before
			// that leaves it working
			$replaced = $settings;

			// The project, both apps with their keys, shops and signing secrets, and the
			// webhook tokens go in together, in one write, in place of everything of the
			// connection before. Nothing was written before this line.
			$settings = array_merge(
				array_diff_key($settings, array_flip(self::CONNECTION_SETTING_KEYS)),
				$connection
			);
			update_option($option_key, $settings);

			if (!$this->is_connection_stored($option_key, $connection)) {
				$this->log('Connect not stored: the settings could not be saved', 'error', array(
					'user_id' => $user_id,
					'project_id' => $connection['project_id'],
				));

				$this->paymenthood_render_admin_error_page(
					'connect_not_saved',
					__( 'The store could not save the connection. Please try again.', 'paymenthood' )
				);
				exit;
			}

			update_option('paymenthood_setup_auto_enabled', '1');

			$this->log('Store connected to a project', 'notice', array(
				'user_id' => $user_id,
				'project_id' => $connection['project_id'],
				'sandbox_app_id' => $connection['sandbox_app_id'],
				'live_app_id' => $connection['live_app_id'],
				'replaced_previous' => $replaced_previous,
			));
			$this->flush_checkout_methods_cache($previous_sandbox_app_id, $previous_live_app_id);

			// Then the connection it replaced is retired at PaymentHood, before the new shops are
			// subscribed: its shops' events end and its keys retire themselves, whatever comes of
			// it, as the new connection goes on.
			$this->keep_unretired_keys($user_id, $this->retire_connection_keys($replaced, $connection));

			// Each app's shop posts its events to the store's webhook address, with that
			// app's webhook token as their Bearer token.
			$webhook_url = $this->build_public_wc_api_url('payment_webhook');
			$this->maybe_log_local_callback_url($webhook_url, 'setup_webhook');

			// Both are tried, whatever the first one's answer: one app's events then still come
			$unsubscribed = array();
			$subscribed = array();

			foreach (array('sandbox', 'live') as $environment) {
				$webhook_result = $this->app_service->set_event_subscription(
					$connection[$environment . '_app_id'],
					$connection[$environment . '_shop_id'],
					$connection[$environment . '_token'],
					$webhook_url,
					$connection[$environment . '_webhook_token']
				);

				if (is_wp_error($webhook_result)) {
					$unsubscribed[] = $environment === 'live' ? __( 'Live', 'paymenthood' ) : __( 'Sandbox', 'paymenthood' );
				} else {
					$subscribed[$environment . '_subscribed'] = 'yes';
				}
			}

			// An app takes new payments once its events come: one whose subscription failed
			// waits for a connect again. A write that did not go through is said, never taken
			// for a connect done.
			if ($subscribed !== array()) {
				$stored = get_option($option_key, array());
				update_option($option_key, array_merge(is_array($stored) ? $stored : array(), $subscribed));

				if (!$this->is_connection_stored($option_key, $subscribed)) {
					$this->log('Connect not completed: the apps\' subscriptions could not be saved', 'error', array(
						'user_id' => $user_id,
						'project_id' => $connection['project_id'],
					));

					$this->paymenthood_render_admin_error_page(
						'connect_not_saved',
						__( 'The store could not save the connection. Please try again.', 'paymenthood' )
					);
					exit;
				}
			}

			if ($unsubscribed !== array()) {
				$this->paymenthood_render_admin_error_page(
					'connect_webhook_not_registered',
					sprintf(
						/* translators: %s: the apps' environment labels (Sandbox, Live, or both). */
						__( 'The store is connected to the project, but PaymentHood could not save the store’s webhook address for these apps: %s. The store takes no new checkout through them, as their orders would not update by themselves. Connect to the same project again to retry.', 'paymenthood' ),
						implode(', ', $unsubscribed)
					)
				);
				exit;
			}

			$redirect_url = add_query_arg(
				array(
					'paymenthood_setup' => $replaced_previous ? 'replaced' : 'success',
				),
				$this->get_settings_page_url()
			);

			wp_safe_redirect($redirect_url);

			$this->log('Setup completed successfully', 'info');

			exit;
		}

		/**
		 * Disconnects the store: retires each app's key at PaymentHood, then removes the
		 * project, both apps' ids, keys and shops, their webhook signing secrets and the
		 * webhook tokens made for them. The store then takes no PaymentHood payments until
		 * it is connected again. A key PaymentHood could not retire is forgotten all the
		 * same, and the admin is told to revoke it in the console.
		 */
		public function disconnect_handler()
		{
			$this->verify_connect_admin_action('paymenthood_disconnect', 'paymenthood_disconnect_nonce');

			$user_id = get_current_user_id();
			$option_key = 'woocommerce_' . $this->id . '_settings';
			$settings = get_option($option_key, array());

			if (!is_array($settings)) {
				$settings = array();
			}

			$connection_keys = array_flip(self::CONNECTION_SETTING_KEYS);
			$project = $this->get_connected_project($settings);
			$sandbox_app_id = (string) ($settings['sandbox_app_id'] ?? '');
			$live_app_id = (string) ($settings['live_app_id'] ?? '');

			// The connection read above, once, is retired at PaymentHood first, while the store
			// still holds its keys. Best effort: the store is disconnected all the same.
			$kept_keys = $this->retire_connection_keys($settings);
			$this->keep_unretired_keys($user_id, $kept_keys);

			// Another admin's connect may have stored a newer connection while the calls were on
			// their way: it is kept, never cleared for the one this disconnect read
			$current = $this->read_settings_now($option_key);

			if (!$this->is_same_connection($settings, $current)) {
				$this->log('Disconnect left a newer connection in place', 'notice', array(
					'user_id' => $user_id,
					'project_id' => $project['id'],
				));

				wp_safe_redirect(add_query_arg(array('paymenthood_setup' => 'superseded'), $this->get_settings_page_url()));
				exit;
			}

			$remaining_settings = array_diff_key($current, $connection_keys);

			if ($remaining_settings !== $current) {
				update_option($option_key, $remaining_settings);

				$stored = get_option($option_key, array());

				if (!is_array($stored) || array_intersect_key($stored, $connection_keys) !== array()) {
					$this->log('Disconnect failed: the settings could not be saved', 'error', array(
						'user_id' => $user_id,
					));

					$this->paymenthood_render_admin_error_page(
						'disconnect_not_saved',
						__( 'The store could not remove the connection. Please try again.', 'paymenthood' )
					);
					exit;
				}
			}

			$this->log('Store disconnected from its project', 'notice', array(
				'user_id' => $user_id,
				'project_id' => $project['id'],
				'sandbox_app_id' => $sandbox_app_id,
				'live_app_id' => $live_app_id,
			));
			$this->flush_checkout_methods_cache($sandbox_app_id, $live_app_id);

			wp_safe_redirect(add_query_arg(array('paymenthood_setup' => 'disconnected'), $this->get_settings_page_url()));
			exit;
		}

		/**
		 * The settings as stored now, past this request's copy of them, which another
		 * request's write does not change.
		 */
		protected function read_settings_now(string $option_key): array
		{
			wp_cache_delete('alloptions', 'options');
			wp_cache_delete($option_key, 'options');
			$settings = get_option($option_key, array());

			return is_array($settings) ? $settings : array();
		}

		/**
		 * Whether two readings of the settings hold the same connection: its apps and keys.
		 */
		protected function is_same_connection(array $read, array $current): bool
		{
			foreach (array('sandbox_app_id', 'sandbox_token', 'live_app_id', 'live_token') as $key) {
				if ((string) ($read[$key] ?? '') !== (string) ($current[$key] ?? '')) {
					return false;
				}
			}

			return true;
		}

		/**
		 * Whether everything a connect stores is in the saved settings, as it was given.
		 */
		protected function is_connection_stored(string $option_key, array $connection): bool
		{
			$stored = get_option($option_key, array());

			if (!is_array($stored)) {
				return false;
			}

			foreach ($connection as $key => $value) {
				if (!isset($stored[$key]) || $stored[$key] !== $value) {
					return false;
				}
			}

			return true;
		}

		/**
		 * Starts the order's payment and sends the payer to PaymentHood's checkout.
		 *
		 * An order has one payment, for good: the first try makes it, with the order's id as
		 * its reference, and binds the order to it (its app, its shop and its id, saved
		 * together). Every later try goes on with that payment, in its own app, whatever
		 * mode the store is in, and never makes another.
		 */
		function process_payment($order_id)
		{
			$order = wc_get_order($order_id);

			if (!$order instanceof WC_Order) {
				return $this->get_checkout_failure('');
			}

			$order_id = (int) $order->get_id();

			// PaymentHood takes an amount of its currency's decimals (none for JPY): a total of
			// more, a fraction of a yen from tax, say, is refused, never rounded
			if ($this->get_order_total_units($order) === null) {
				$this->log('Payment not started: the order\'s total has more decimals than its currency takes', 'error', array(
					'order_id' => $order_id,
					'total' => (string) $order->get_total(),
					'currency' => (string) $order->get_currency(),
				));

				return $this->get_checkout_failure('');
			}

			$payment_id = $this->get_order_binding($order)['payment_id'];

			if ($payment_id !== '') {
				$app = $this->get_order_app($order);

				if ($app === null) {
					$this->log('Payment not continued: the order\'s payment is of an app or a shop the store holds no key of', 'error', array(
						'order_id' => $order_id,
						'payment_id' => $payment_id,
					));

					return $this->get_checkout_failure('');
				}

				$payment = $this->payment_service->get_payment($app['app_id'], $app['key'], $payment_id);

				if (!$this->is_usable_payment($payment, $payment_id)) {
					return $this->get_checkout_failure($this->get_failure_kind($payment));
				}

				if ($payment['referenceId'] !== (string) $order_id) {
					$this->log('Payment not continued: the order\'s payment names another order', 'error', array('order_id' => $order_id));

					return $this->get_checkout_failure('');
				}

				return $this->continue_payment($order_id, $app, $payment);
			}

			$app = $this->get_active_app();

			if ($app === null) {
				return $this->get_checkout_failure('');
			}

			$this->log('Starting payment process. order_id: ' . $order_id, 'info');

			$created = $this->payment_service->create_payment($app['app_id'], $app['key'], $this->build_payment_request($order));

			// The order's reference names a payment made with other input (the order changed
			// since, say). It is the order's payment only where it is of the order's amount
			// and currency.
			if (is_wp_error($created) && $this->get_problem($created)['code'] === 'referenceConflict') {
				$created = $this->find_order_payment($order, $app);
			}

			$payment = is_wp_error($created) ? $created : $created['payment'];

			if (!$this->is_usable_payment($payment)) {
				$code = is_wp_error($payment) ? $this->get_problem($payment)['code'] : '';
				// What the store's admin can do about it, where PaymentHood said why
				$hints = array(
					'appInactive' => 'The app is inactive: its project is unpaid or closed. Renew the project in the PaymentHood console.',
					'invalidPaymentProfile' => 'No gateway of the app takes the order\'s currency: add one in the PaymentHood console.',
				);

				$this->log('Payment not started' . (isset($hints[$code]) ? '. ' . $hints[$code] : ''), 'error', array(
					'order_id' => $order_id,
					'problem' => is_wp_error($payment) ? $this->get_problem($payment) : 'no payment in the answer',
				));

				return $this->get_checkout_failure($this->get_failure_kind($payment));
			}

			// A payment is the order's only under the order's reference
			if ($payment['referenceId'] !== (string) $order_id) {
				$this->log('Payment not started: PaymentHood answered with a payment of another reference', 'error', array('order_id' => $order_id));

				return $this->get_checkout_failure('');
			}

			$binding = $this->bind_payment($order_id, $app, $payment['paymentId']);

			if ($binding !== 'bound') {
				return $this->get_checkout_failure($binding === 'busy' ? 'uncertain' : '');
			}

			return $this->continue_payment($order_id, $app, $payment);
		}

		/**
		 * The payment the order's reference names, where it is the order's: of its amount and
		 * its currency.
		 *
		 * @return array{status: int, payment: array}|WP_Error
		 */
		protected function find_order_payment(WC_Order $order, array $app)
		{
			$reference_id = (string) $order->get_id();
			$found = $this->payment_service->find_payment_by_reference($app['app_id'], $app['key'], $reference_id);

			if (is_wp_error($found)) {
				return $found;
			}

			if (!$this->is_usable_payment($found) || $found['referenceId'] !== $reference_id || !$this->is_payment_of_order($found, $order)) {
				$this->log('Payment not started: the order\'s reference names a payment of another amount or currency', 'error', array(
					'order_id' => $order->get_id(),
				));

				return new WP_Error('paymenthood_reference_taken', '', array('status' => 409, 'code' => 'referenceConflict', 'trace_id' => ''));
			}

			return array('status' => 200, 'payment' => $found);
		}

		/**
		 * Sends the payer on with the order's own payment: to a new checkout session of it
		 * while it is open and the order still awaits it; to the order-received page once it
		 * is paid, or received and awaiting its confirmation; or, where it ended, back with a
		 * notice.
		 */
		protected function continue_payment(int $order_id, array $app, array $payment): array
		{
			if ($this->is_processing_paymenthood_payment_state($payment['status'])) {
				$order = $this->read_order_fresh($order_id);

				if ($order === null) {
					return $this->get_checkout_failure('uncertain');
				}

				// Paid meanwhile (an event, or by hand): the order's own page says so
				if ($order instanceof WC_Order && $order->is_paid()) {
					return array(
						'result'   => 'success',
						'redirect' => $this->get_payment_return_url($order),
					);
				}

				// A link to pay goes only to an order of this plugin that still awaits this
				// payment, of the order's amount and currency
				if (
					!$this->is_paymenthood_order($order)
					|| !in_array($order->get_status(), array('pending', 'on-hold'), true)
					|| !$this->is_payment_of_order($payment, $order)
				) {
					$this->log('Checkout session not started: the order no longer awaits this payment', 'warning', array(
						'order_id' => $order_id,
						'order_status' => $order instanceof WC_Order ? $order->get_status() : '',
					));

					return $this->is_paymenthood_order($order) && in_array($order->get_status(), array('cancelled', 'refunded', 'failed'), true)
						? $this->get_ended_payment_failure($order)
						: $this->get_checkout_failure('');
				}

				$session = $this->start_checkout_session($order_id, $app, $payment);

				if (is_wp_error($session)) {
					return $this->get_checkout_failure($this->get_failure_kind($session));
				}

				return array(
					'result'   => 'success',
					'redirect' => $session,
				);
			}

			if ($this->is_awaiting_confirmation($payment)) {
				// Paid, and confirmed by PaymentHood or its provider later: the order waits on
				// hold, and the order-received page says so. An order the store could not put
				// on hold is tried again.
				$order = $this->hold_pending_order($order_id) ? wc_get_order($order_id) : null;

				if (!$order instanceof WC_Order) {
					$this->log('The order could not be put on hold: it stays pending', 'warning', array('order_id' => $order_id));

					return $this->get_checkout_failure('uncertain');
				}

				return array(
					'result'   => 'success',
					'redirect' => $this->get_payment_return_url($order),
				);
			}

			// Paid or ended: no new session. The order takes the payment's state.
			$outcome = $this->apply_payment_to_order($order_id, $app, $payment['paymentId']);
			$order = $this->read_order_fresh($order_id);

			if ($order instanceof WC_Order && $order->is_paid()) {
				return array(
					'result'   => 'success',
					'redirect' => $this->get_payment_return_url($order),
				);
			}

			return $outcome === self::RETRY || $order === null
				? $this->get_checkout_failure('uncertain')
				: $this->get_ended_payment_failure($order);
		}

		/**
		 * The checkout's answer for an order whose payment ended, or that ended itself.
		 *
		 * @param WC_Order|false $order
		 */
		protected function get_ended_payment_failure($order): array
		{
			wc_add_notice(
				__( 'This order’s PaymentHood payment cannot be continued. Check the order’s status, or contact the store for assistance.', 'paymenthood' ),
				'error'
			);

			return array(
				'result'   => 'failure',
				'redirect' => $order instanceof WC_Order ? $this->get_public_url($order->get_view_order_url()) : '',
			);
		}

		/**
		 * What the payer is told where the payment could not go on: 'uncertain' where
		 * PaymentHood's answer was not heard or could not be read, or the order was busy, so a
		 * try again goes on with the same order and payment; else the refusal's code.
		 *
		 * @param mixed $result A WP_Error, or an answer that is not the payment asked for.
		 */
		protected function get_failure_kind($result): string
		{
			if (!is_wp_error($result) || $result->get_error_code() === 'paymenthood_unusable_answer') {
				return 'uncertain';
			}

			$problem = $this->get_problem($result);

			return $problem['status'] === 0 || $problem['status'] >= 500 ? 'uncertain' : $problem['code'];
		}

		/**
		 * The checkout's answer where the payment could not go on: one notice in the plugin's
		 * own words (its log line says more).
		 *
		 * @param string $kind 'uncertain', a refusal's code, or '' for any other refusal.
		 */
		protected function get_checkout_failure(string $kind): array
		{
			switch ($kind) {
				case 'invalidPaymentProfile':
					// No gateway of the app takes the order's currency
					$message = __( 'PaymentHood cannot take payments in this order’s currency. Please choose another payment method.', 'paymenthood' );
					break;

				case 'appInactive':
					// The app's project is unpaid or closed, and takes no payment
					$message = __( 'PaymentHood payments are not available in this store right now. Please choose another payment method.', 'paymenthood' );
					break;

				case 'uncertain':
					// PaymentHood's answer was not heard, or the order was busy: the same order
					// tries again, and goes on with the payment it may have made
					$message = __( 'The PaymentHood payment page could not be opened just now. Please try again: your order is kept.', 'paymenthood' );
					break;

				default:
					$message = __( 'There was a problem starting your PaymentHood payment. Please try again or contact the store for assistance.', 'paymenthood' );
			}

			wc_add_notice($message, 'error');

			return array(
				'result'   => 'failure',
				'messages' => $message,
			);
		}

		/**
		 * The order's payment as PaymentHood's merchant API v2 takes it. Every field is one
		 * the API knows: it refuses an unknown one (400). The order's total is an amount of
		 * its currency's decimals (process_payment() checked it), sent with exactly them.
		 */
		protected function build_payment_request(WC_Order $order): array
		{
			$order_id = (string) $order->get_id();
			$customer_id = (int) $order->get_customer_id();
			// A guest has no account: the order's own id stands for them, the same on every try
			$customer = array(
				'customerId' => $customer_id > 0 ? (string) $customer_id : 'guest-' . $order_id,
			);
			$contact = array(
				'givenName' => (string) $order->get_billing_first_name(),
				'familyName' => (string) $order->get_billing_last_name(),
				'email' => (string) $order->get_billing_email(),
				'telephone' => $this->get_e164_telephone((string) $order->get_billing_phone()),
			);

			foreach ($contact as $field => $value) {
				if ($value !== '') {
					$customer[$field] = $value;
				}
			}

			return array(
				'referenceId' => $order_id,
				'amount' => array(
					'value' => $this->format_units((int) $this->get_order_total_units($order), (string) $order->get_currency()),
					'currency' => (string) $order->get_currency(),
				),
				'captureMode' => 'automatic',
				'customer' => $customer,
				'order' => array(
					'id' => $order_id,
					'description' => sprintf('Order #%s from %s', $order_id, wp_specialchars_decode(get_bloginfo('name'), ENT_QUOTES)),
				),
				'returnUrl' => $this->get_payment_return_url($order),
			);
		}

		/**
		 * Where the payer goes back to: the order-received page, with the order's key, at the
		 * store's public address.
		 */
		protected function get_payment_return_url(WC_Order $order): string
		{
			return $this->get_public_url($this->get_return_url($order));
		}

		/**
		 * An address of the store's own (under WordPress's home, over http or https, as
		 * WooCommerce forces its checkout's pages to https) at the store's public address
		 * where the site sets one (a tunnel to a store on localhost, say), as the payer and
		 * PaymentHood reach it. Any other address as it is.
		 */
		protected function get_public_url(string $url): string
		{
			$base = $this->get_public_base_url();
			$home = (string) preg_replace('#^https?://#i', '', untrailingslashit(home_url('/')));
			$path = (string) preg_replace('#^https?://#i', '', $url);

			if ($base === untrailingslashit(home_url('/')) || $path === $url) {
				return $url;
			}

			if ($path === $home || (strpos($path, $home) === 0 && in_array(substr($path, strlen($home), 1), array('/', '?', '#'), true))) {
				return $base . substr($path, strlen($home));
			}

			return $url;
		}

		/**
		 * The billing phone in E.164 (+ and up to 15 digits) once its spaces, dots, dashes
		 * and brackets are dropped, or '' for any other: PaymentHood takes no other form,
		 * and a local number's country code is not the plugin's to guess.
		 */
		protected function get_e164_telephone(string $phone): string
		{
			$phone = (string) preg_replace('/[\s().-]+/', '', $phone);

			return preg_match('/^\+[1-9][0-9]{1,14}$/D', $phone) === 1 ? $phone : '';
		}

		/**
		 * A new checkout session of the order's payment, and only of the payment the order is
		 * bound to: its link, saved on the order with its end and the payment it belongs to.
		 * The link is given only where the final check, under the order's lock, finds the
		 * order still bound to this payment and still awaiting it, of the payment's amount
		 * and currency; there an order still pending goes on hold, before the link is
		 * saved. The link is the payer's secret: it is never logged.
		 *
		 * @param array $payment The order's payment, as PaymentHood answered it.
		 * @return string|WP_Error The link, or why there is none.
		 */
		protected function start_checkout_session(int $order_id, array $app, array $payment)
		{
			$payment_id = $payment['paymentId'];
			$order = $this->read_order_fresh($order_id);

			if ($order === null) {
				return new WP_Error('paymenthood_order_busy', '', array('status' => 0, 'code' => '', 'trace_id' => ''));
			}

			if (!$order instanceof WC_Order || !$this->is_bound_to($order, $app, $payment_id)) {
				$this->log('Checkout session refused: the payment is not the order\'s', 'error', array(
					'order_id' => $order_id,
					'payment_id' => $payment_id,
				));

				return new WP_Error('paymenthood_not_bound', '', array('status' => 409, 'code' => '', 'trace_id' => ''));
			}

			$session = $this->payment_service->create_checkout_session($app['app_id'], $app['key'], $payment_id);

			if (is_wp_error($session)) {
				$this->log('Checkout session not started', 'error', array(
					'order_id' => $order_id,
					'payment_id' => $payment_id,
					'problem' => $this->get_problem($session),
				));

				return $session;
			}

			$url = is_string($session['url'] ?? null) ? $session['url'] : '';

			// The payer's browser goes to PaymentHood's checkout over https, and for this payment alone
			if (strtolower((string) wp_parse_url($url, PHP_URL_SCHEME)) !== 'https' || ($session['paymentId'] ?? $payment_id) !== $payment_id) {
				$this->log('Checkout session not usable: no https address of this payment in the answer', 'error', array(
					'order_id' => $order_id,
					'payment_id' => $payment_id,
				));

				return new WP_Error('paymenthood_unusable_answer', '', array('status' => 201, 'code' => '', 'trace_id' => ''));
			}

			$expire_time = strtotime(is_string($session['expireTime'] ?? null) ? $session['expireTime'] : '');

			[$locked, $result] = $this->with_order_lock($order_id, function () use ($order_id, $app, $payment, $payment_id, $url, $expire_time): string {
				$order = $this->read_order_fresh($order_id);

				if ($order === null) {
					return 'failed';
				}

				if (
					!$this->is_paymenthood_order($order) || !$this->is_bound_to($order, $app, $payment_id)
					|| !in_array($order->get_status(), array('pending', 'on-hold'), true)
					|| !$this->is_payment_of_order($payment, $order)
				) {
					return 'refused';
				}

				// A link to pay: the order waits on hold for its payment, if it is still
				// pending, and the link is kept only once it does
				if ($order->get_status() === 'pending' && !$order->update_status('on-hold', __( 'Pending payment in PaymentHood.', 'paymenthood' ))) {
					return 'failed';
				}

				$order->update_meta_data('_payment_service_redirect_url', $url);
				$order->update_meta_data('_payment_service_redirect_expires', $expire_time !== false ? $expire_time : 0);
				$order->update_meta_data('_payment_service_redirect_payment_id', $payment_id);
				$order->save();

				return 'given';
			});

			if (!$locked || $result === 'failed') {
				$this->log('Checkout session not given: the order was busy, or did not go on hold', 'warning', array('order_id' => $order_id));

				return new WP_Error('paymenthood_order_busy', '', array('status' => 0, 'code' => '', 'trace_id' => ''));
			}

			if ($result === 'refused') {
				$this->log('Checkout session not given: the order is no longer bound to this payment, or no longer awaits it', 'warning', array(
					'order_id' => $order_id,
					'payment_id' => $payment_id,
				));

				return new WP_Error('paymenthood_not_bound', '', array('status' => 409, 'code' => '', 'trace_id' => ''));
			}

			return $url;
		}

		/**
		 * The payer's link to the order's open payment: the one the order keeps for that
		 * payment while it lasts five minutes more, else a new one.
		 *
		 * @param array $payment The order's payment, as PaymentHood answered it.
		 */
		protected function get_checkout_url(WC_Order $order, array $app, array $payment): string
		{
			$payment_id = $payment['paymentId'];

			if (!$this->is_payment_id($payment_id)) {
				return '';
			}

			$url = (string) $order->get_meta('_payment_service_redirect_url');
			$expires = (int) $order->get_meta('_payment_service_redirect_expires');

			if (
				$url !== ''
				&& $expires > time() + 5 * MINUTE_IN_SECONDS
				&& (string) $order->get_meta('_payment_service_redirect_payment_id') === $payment_id
			) {
				return $url;
			}

			$session = $this->start_checkout_session((int) $order->get_id(), $app, $payment);

			return is_string($session) ? $session : '';
		}

		/**
		 * A refusal's HTTP status, code and trace id, as the merchant API v2 client keeps them
		 * with its error: status 0 where PaymentHood could not be reached.
		 *
		 * @return array{status: int, code: string, trace_id: string}
		 */
		protected function get_problem(WP_Error $error): array
		{
			$data = $error->get_error_data();
			$data = is_array($data) ? $data : array();

			return array(
				'status' => (int) ($data['status'] ?? 0),
				'code' => (string) ($data['code'] ?? ''),
				'trace_id' => (string) ($data['trace_id'] ?? ''),
			);
		}

		/**
		 * Reads the Authorization header in a server-portable way.
		 *
		 * getallheaders() is only guaranteed on Apache; on nginx/FPM it may be
		 * undefined (fatal). Prefer the $_SERVER superglobal and fall back gracefully.
		 */
		protected function get_request_authorization_header(): string
		{
			// A token is compared as it was sent, trimmed alone: sanitizing would change what is compared
			if (isset($_SERVER['HTTP_AUTHORIZATION'])) {
				return trim((string) wp_unslash($_SERVER['HTTP_AUTHORIZATION'])); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Compared with hash_equals(), never output or stored.
			}

			if (isset($_SERVER['REDIRECT_HTTP_AUTHORIZATION'])) {
				return trim((string) wp_unslash($_SERVER['REDIRECT_HTTP_AUTHORIZATION'])); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Compared with hash_equals(), never output or stored.
			}

			if (function_exists('getallheaders')) {
				$headers = getallheaders();

				if (is_array($headers)) {
					foreach ($headers as $key => $value) {
						if (strtolower((string) $key) === 'authorization') {
							return trim((string) $value);
						}
					}
				}
			}

			return '';
		}

		/**
		 * Checks the signature PaymentHood puts on every event (Standard Webhooks) with
		 * the signing secret of the shop of the app the event names. A refusal is logged
		 * once, with its reason, and for an event outside the time window the clock
		 * difference; never with the secret, a header or the body.
		 */
		protected function is_webhook_signature_accepted(string $raw_body, array $app): bool
		{
			// The headers are only compared and hashed, never stored or shown, and
			// sanitising them would change the bytes the signature covers.
			$server = wp_unslash($_SERVER); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			$all_headers = function_exists('getallheaders') ? getallheaders() : array();
			$headers = PaymentHood_Webhook_Signature::read_headers(
				is_array($server) ? $server : array(),
				is_array($all_headers) ? $all_headers : array()
			);
			$clock_difference = null;
			$result = PaymentHood_Webhook_Signature::verify(
				$raw_body,
				$headers['id'],
				$headers['timestamp'],
				$headers['signature'],
				$app['webhook_signing_secret'],
				time(),
				$clock_difference
			);

			if ($result === 'valid') {
				return true;
			}

			$context = array(
				'reason' => $result,
				'environment' => $app['environment'],
			);

			if ($result === 'outside_window') {
				$context['clock_difference_seconds'] = $clock_difference;
			}

			$this->log(
				'Webhook refused: its signature is not valid.' . ($result === 'mismatch'
					? ' If the shop’s signing secret was rotated in the PaymentHood console, connect again (Connect to another project, and choose the same project) to fetch the new one.'
					: ''),
				'error',
				$context
			);

			return false;
		}

		/**
		 * PaymentHood's events, which each app's shop posts to ?wc-api=payment_webhook.
		 */
		public function payment_webhook_handler()
		{
			$answer = $this->handle_payment_event(function (): ?string {
				return $this->read_event_body();
			});

			status_header($answer[0]);
			exit(esc_html($answer[1]));
		}

		/**
		 * The request's body, up to 64 KB: null for a longer one, which is read no further.
		 */
		protected function read_event_body(): ?string
		{
			$length = isset($_SERVER['CONTENT_LENGTH']) ? (int) $_SERVER['CONTENT_LENGTH'] : 0; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Cast to a number.

			if ($length > self::EVENT_BODY_LIMIT) {
				return null;
			}

			$body = file_get_contents('php://input', false, null, 0, self::EVENT_BODY_LIMIT + 1);

			return is_string($body) && strlen($body) <= self::EVENT_BODY_LIMIT ? $body : null;
		}

		/**
		 * Takes one event, a CloudEvent of the merchant API v2 telling that a payment
		 * changed: the payment is read back from PaymentHood, and its order takes what it
		 * says. The event itself is trusted for nothing more.
		 *
		 * The event carries, as its Bearer token, the webhook token of the app its source
		 * names, and that app's shop's signature (Standard Webhooks), made at most 5
		 * minutes from the store's clock. The app is the event's, not the active mode's,
		 * so a switch between sandbox and live strands none of the other app's events. The
		 * body is not read before the token is found to be one of the store's apps', nor
		 * read past 64 KB, and nothing is acted on before the signature is checked.
		 *
		 * @param callable(): ?string $read_body The body exactly as it came (the signature
		 *                                       covers its bytes), or null where it is
		 *                                       longer than 64 KB.
		 * @return array{0: int, 1: string} The HTTP status and the answer's text: 2xx only for
		 *                                  an event processed, 4xx for one that can never be
		 *                                  taken, 5xx for one that may be taken later
		 *                                  (PaymentHood sends a non-2xx one again).
		 */
		public function handle_payment_event(callable $read_body): array
		{
			$apps = $this->get_connected_apps();
			$token = preg_match('/^Bearer\s+(\S+)$/i', $this->get_request_authorization_header(), $m) ? $m[1] : '';
			$is_store_token = false;

			// Every app's token is compared, so the time taken does not tell which one matched.
			foreach ($apps as $candidate) {
				$is_store_token = ($token !== '' && hash_equals($candidate['webhook_token'], $token)) || $is_store_token;
			}

			if (!$is_store_token) {
				return $this->refuse_event(401, 'Invalid authorization token');
			}

			$raw_body = $read_body();

			if ($raw_body === null) {
				return $this->refuse_event(413, 'The event is too large');
			}

			$event = json_decode($raw_body, true);
			$source = is_array($event) && is_string($event['source'] ?? null) ? $event['source'] : '';
			$app = null;

			foreach ($apps as $candidate) {
				if ($source === '/v2/apps/' . $candidate['app_id']) {
					$app = $candidate;
				}
			}

			if ($app === null) {
				return $this->refuse_event(400, 'The event names no app of this store');
			}

			if (!hash_equals($app['webhook_token'], $token)) {
				return $this->refuse_event(401, 'Invalid authorization token');
			}

			if (!$this->is_webhook_signature_accepted($raw_body, $app)) {
				return array(401, 'Invalid webhook signature');
			}

			$type = $event['type'] ?? null;

			if (!is_string($type) || $type === '') {
				return $this->refuse_event(400, 'The event has no type');
			}

			// A test event shows the subscription works. A type this version does not act on
			// is skipped, and answered so: more come, and none is for it.
			if ($type !== 'payment.updated') {
				$this->log('Webhook event taken with nothing to do', 'info', array(
					'type' => preg_match('/^[A-Za-z0-9._-]{1,64}$/D', $type) === 1 ? $type : '',
					'environment' => $app['environment'],
				));

				return array(200, 'OK');
			}

			$payment_id = $event['data']['paymentId'] ?? null;

			if (!$this->is_payment_id($payment_id)) {
				return $this->refuse_event(400, 'The event names no payment');
			}

			// Read to find the payment's order; read again under the order's lock to act on it
			$payment = $this->payment_service->get_payment($app['app_id'], $app['key'], $payment_id);

			if (is_wp_error($payment)) {
				if ($this->get_problem($payment)['status'] === 404) {
					// A payment the shop does not have can never be read
					return $this->refuse_event(404, 'Unknown payment');
				}

				return $payment->get_error_code() === 'paymenthood_unusable_answer'
					? $this->refuse_event(502, 'PaymentHood\'s answer could not be read')
					: $this->refuse_event(503, 'PaymentHood could not be read');
			}

			if (!$this->is_usable_payment($payment, $payment_id)) {
				return $this->refuse_event(502, 'PaymentHood\'s answer is not the payment');
			}

			// Every payment of the plugin is made with its order's id as its reference: the order
			// is the one whose id reads back as exactly that reference.
			$reference_id = $payment['referenceId'];
			$order = preg_match('/^[1-9][0-9]{0,18}$/D', $reference_id) === 1 ? wc_get_order($reference_id) : false;

			if (!$this->is_paymenthood_order($order) || (string) $order->get_id() !== $reference_id) {
				return $this->refuse_event(404, 'The payment names no order of this store');
			}

			if ($this->get_order_binding($order)['payment_id'] === '') {
				// The order is bound as its payment is made: a binding on its way comes later
				return $this->refuse_event(503, 'The order is not bound to its payment yet');
			}

			// Only the order's own payment, of the app and shop that sent the event, changes it
			if (!$this->is_bound_to($order, $app, $payment_id)) {
				$this->log('Webhook event ignored: the order is bound to another payment, app or shop', 'warning', array(
					'order_id' => $order->get_id(),
					'payment_id' => $payment_id,
					'environment' => $app['environment'],
				));

				return array(200, 'OK');
			}

			$this->log('Webhook state transition', 'info', array(
				'order_id' => $order->get_id(),
				'payment_status' => $payment['status'],
				'environment' => $app['environment'],
			));

			switch ($this->apply_payment_to_order((int) $order->get_id(), $app, $payment_id)) {
				case self::APPLIED:
				case self::UNCHANGED:
					return array(200, 'OK');

				case self::INVALID:
					return $this->refuse_event(422, 'The payment cannot be put on its order');

				default:
					return $this->refuse_event(500, 'The order did not take the payment\'s state');
			}
		}

		/**
		 * An event not taken: logged with its reason alone, never with the token, a header or
		 * the body.
		 *
		 * @return array{0: int, 1: string}
		 */
		protected function refuse_event(int $status, string $reason): array
		{
			$this->log('Webhook request failed', $status === 503 ? 'warning' : 'error', array(
				'reason' => $reason,
				'code'   => $status,
			));

			return array($status, $reason);
		}

		/**
		 * What a payment of the merchant API v2 means for its order: paid (captured and
		 * ready to fulfil), refunded (all of it), dispute_lost, dispute_open,
		 * partly_refunded, failed (ended unpaid: failed, canceled or expired), pending (not
		 * paid yet), held (captured, but held for review, its refund on its way, its
		 * amounts in two currencies, or not ready to fulfil for another reason), or
		 * indeterminate (captured, with an amount that does not read as money). '' for a
		 * status this version does not know.
		 */
		protected function get_payment_state(array $payment): string
		{
			switch ((string) ($payment['status'] ?? '')) {
				case 'captured':
					if (($payment['pendingOperation'] ?? null) === 'refund') {
						return 'held';
					}

					$refunded = $payment['refundedAmount'] ?? null;
					$captured = $payment['capturedAmount'] ?? null;

					// An amount that is there but does not read as money tells nothing: never zero
					if (($refunded !== null && !$this->is_money($refunded)) || ($captured !== null && !$this->is_money($captured))) {
						return 'indeterminate';
					}

					$refunded_units = $this->get_money_units($refunded);
					$is_partly_refunded = false;

					if ($refunded_units !== null && $refunded_units > 0) {
						$captured_units = $this->get_money_units($captured);

						// Compared in one currency alone: amounts in two are a person's to judge
						if ($captured_units === null || !is_string($refunded['currency'] ?? null) || $refunded['currency'] !== ($captured['currency'] ?? null)) {
							return 'held';
						}

						if ($refunded_units >= $captured_units) {
							return 'refunded';
						}

						$is_partly_refunded = true;
					}

					$dispute = $payment['dispute']['status'] ?? null;

					if ($dispute === 'lost') {
						return 'dispute_lost';
					}

					if ($dispute === 'open') {
						return 'dispute_open';
					}

					if ($is_partly_refunded) {
						return 'partly_refunded';
					}

					return ($payment['review']['status'] ?? '') !== 'held' && ($payment['readyForFulfillment'] ?? false) === true
						? 'paid'
						: 'held';

				case 'failed':
				case 'canceled':
				case 'expired':
					return 'failed';

				case 'created':
				case 'pending':
				case 'authorized':
					return 'pending';

				default:
					return '';
			}
		}

		/**
		 * Reads the order's payment from PaymentHood and puts its state on the order, as
		 * the order-received page does when the payer comes back.
		 */
		public function update_order_status($order_id)
		{
			$order = wc_get_order($order_id);

			// Block truly terminal statuses that should never be overwritten, before
			// anything is asked of PaymentHood. 'completed' is intentionally excluded so
			// that a PaymentHood refund can still move a completed order to 'refunded'.
			if (!$this->is_paymenthood_order($order) || in_array($order->get_status(), ['cancelled', 'failed', 'refunded'], true)) {
				return;
			}

			$app = $this->get_order_app($order);

			if ($app === null) {
				return;
			}

			$this->apply_payment_to_order((int) $order->get_id(), $app, $this->get_order_binding($order)['payment_id']);
		}

		/**
		 * Puts a payment's state on its order, all under the order's lock: the payment read
		 * again from PaymentHood, then the order read again past the caches (so an older
		 * read of either never wins), and only the payment the order is bound to, of the
		 * app and shop it is bound to, under the order's reference.
		 *
		 * @return string APPLIED (the order changed), UNCHANGED (nothing to change, on
		 *                purpose), INVALID (the payment cannot be put on the order), or RETRY
		 *                (the order is busy, not bound yet or could not be read fresh,
		 *                PaymentHood could not be read, or WooCommerce did not save the
		 *                change).
		 */
		protected function apply_payment_to_order(int $order_id, array $app, string $payment_id): string
		{
			[$locked, $outcome] = $this->with_order_lock($order_id, function () use ($order_id, $app, $payment_id): string {
				$payment = $this->payment_service->get_payment($app['app_id'], $app['key'], $payment_id);

				if (is_wp_error($payment)) {
					return $this->get_problem($payment)['status'] === 404 ? self::INVALID : self::RETRY;
				}

				if (!$this->is_usable_payment($payment, $payment_id)) {
					return self::RETRY;
				}

				// The order as it is after the payment's read: what is done is decided on it
				$order = $this->read_order_fresh($order_id);

				if ($order === null) {
					return self::RETRY;
				}

				if (!$this->is_paymenthood_order($order)) {
					return self::INVALID;
				}

				if ($this->get_order_binding($order)['payment_id'] === '') {
					return self::RETRY;
				}

				if (!$this->is_bound_to($order, $app, $payment_id)) {
					$this->log('Payment ignored: the order is bound to another payment, app or shop', 'warning', array(
						'order_id' => $order_id,
						'payment_id' => $payment_id,
					));

					return self::UNCHANGED;
				}

				if ($payment['referenceId'] !== (string) $order_id) {
					$this->log('Payment not put on the order: it names another order', 'error', array(
						'order_id' => $order_id,
						'payment_id' => $payment_id,
					));

					return self::INVALID;
				}

				return $this->put_payment_on_order($order, $payment);
			});

			return $locked ? $outcome : self::RETRY;
		}

		/**
		 * The order's change for its own payment's state, under the order's guards: a
		 * cancelled, failed or refunded order never changes (money kept for one that ended
		 * unpaid is told to the admin), and an order the store recorded a payment of (a paid
		 * status, custom ones too, or the date it was paid) is never cancelled or put back
		 * on hold.
		 *
		 * An order the store recorded no payment of is paid only by a payment ready to
		 * fulfil, whatever its first read shows. Refunded whole, or its dispute lost: the
		 * payment did not go through, and the order is cancelled (its stock comes back),
		 * never passing through processing. A part refunded, a dispute open, a review hold or
		 * another hold: the order waits for its merchant (on hold, where it was pending). The
		 * note names the amounts.
		 */
		protected function put_payment_on_order(WC_Order $order, array $payment): string
		{
			$order_status = $order->get_status();
			$payment_id = $payment['paymentId'];
			$state = $this->get_payment_state($payment);

			if (in_array($order_status, ['cancelled', 'failed', 'refunded'], true)) {
				// Money PaymentHood keeps of the payment: its capture, a part of it refunded, or
				// under a dispute still open
				$is_money_received = in_array($state, array('paid', 'partly_refunded', 'dispute_open'), true)
					|| ($state === 'held' && ($payment['pendingOperation'] ?? null) !== 'refund');

				return $order_status !== 'refunded' && $is_money_received ? $this->flag_capture_of_ended_order($order, $payment, $state) : self::UNCHANGED;
			}

			// Always sync the fees and the gateway, regardless of status change.
			$this->sync_payment_details($order, $payment);

			$this->log('Payment state fetched', 'info', [
				'order_id' => $order->get_id(),
				'current_status' => $order_status,
				'payment_status' => $payment['status'],
				'payment_state' => $state,
			]);

			// The store's record decides, never the events' order: an order it recorded no
			// payment of is paid only by a payment ready to fulfil
			$is_paid = $this->has_recorded_payment($order);

			switch ($state) {
				case 'paid':
					return $this->complete_order($order, $payment);

				case 'refunded':
					// A paid order reflects a PaymentHood refund of the whole payment, even from 'completed'.
					if ($is_paid) {
						return $this->set_order_status($order, 'refunded', __( 'Order status synced from PaymentHood.', 'paymenthood' ));
					}

					// Refunded whole before the store recorded the payment: one that did not go
					// through. Cancelled, the order gives back the stock its hold took.
					return $this->set_order_status($order, 'cancelled', sprintf(
						/* translators: %s: what PaymentHood captured and refunded, with their currencies. */
						__( 'PaymentHood refunded this payment in full before the order was marked paid (%s): the payment did not go through, so the order is cancelled.', 'paymenthood' ),
						$this->get_payment_amounts_text($payment)
					));

				case 'partly_refunded':
					// A part refunded at the provider: the order is not refunded, and its admin is told
					$refunded = $this->get_money_text($payment['refundedAmount']);

					if ($is_paid) {
						return $this->get_note_outcome($this->add_order_note_once($order, $payment_id, 'refund:' . $refunded, sprintf(
							/* translators: %s: the amount refunded, with its currency. */
							__( 'PaymentHood shows %s of this payment refunded, a part of it: the order stays as it is.', 'paymenthood' ),
							$refunded
						)));
					}

					return $this->wait_for_merchant($order, $payment_id, 'refund:' . $refunded, sprintf(
						/* translators: %s: what PaymentHood captured and refunded, with their currencies. */
						__( 'PaymentHood shows a part of this payment refunded before the order was marked paid (%s): the order waits for you to check it.', 'paymenthood' ),
						$this->get_payment_amounts_text($payment)
					));

				case 'dispute_open':
					// A chargeback filed: the admin is told at once, and the order waits for its outcome
					// (on hold, where it is not paid yet and still pending)
					if (!$is_paid) {
						return $this->wait_for_merchant($order, $payment_id, 'dispute:open', $this->get_unpaid_dispute_note($payment), function (WC_Order $order): void {
							$this->notify_admin_disputed_order($order);
						});
					}

					$noted = $this->add_order_note_once($order, $payment_id, 'dispute:open', __('Payment disputed (chargeback). Review this order immediately — do not ship if not yet fulfilled.', 'paymenthood'));

					if ($noted === self::NOTE_ADDED) {
						$this->notify_admin_disputed_order($order);
					}

					return $this->get_note_outcome($noted);

				case 'dispute_lost':
					// A paid order is marked failed to flag it for the admin's review; stock has
					// likely already been fulfilled, so it is not restored.
					if ($is_paid) {
						$outcome = $this->set_order_status(
							$order,
							'failed',
							__('Payment disputed (chargeback). Review this order immediately — do not ship if not yet fulfilled.', 'paymenthood')
						);

						if ($outcome === self::APPLIED) {
							$this->notify_admin_of_lost_dispute($order, $payment);
						}

						return $outcome;
					}

					// An order not paid yet is cancelled, as its payment did not go through, and its
					// admin is told that nothing is to be shipped
					$outcome = $this->set_order_status($order, 'cancelled', sprintf(
						/* translators: %s: what PaymentHood captured and refunded, with their currencies. */
						__( 'Payment dispute (chargeback) lost before the order was marked paid (%s): the order is cancelled, and nothing is to be shipped.', 'paymenthood' ),
						$this->get_payment_amounts_text($payment)
					));

					if ($outcome === self::APPLIED) {
						$this->notify_admin_of_cancel_by_lost_dispute($order, $payment);
					}

					return $outcome;

				case 'failed':
					// Ended unpaid (failed, canceled or expired): cancel so WooCommerce restores
					// reserved stock automatically. An order the store recorded a payment of (put
					// on hold by a person since, too) is never cancelled by it.
					return $is_paid
						? self::UNCHANGED
						: $this->set_order_status($order, 'cancelled', __( 'Order status synced from PaymentHood.', 'paymenthood' ));

				case 'pending':
					// Not paid yet: an order still pending waits on hold, and no other changes
					return $order_status === 'pending'
						? $this->set_order_status($order, 'on-hold', __( 'Order status synced from PaymentHood.', 'paymenthood' ))
						: self::UNCHANGED;

				case 'held':
					// Held for review, a refund on its way, amounts in two currencies, or not ready to
					// fulfil for another reason (a refund told without its amount, say): a paid order
					// stays as it is. One not paid yet waits for its merchant, the hold told once.
					if ($is_paid) {
						return self::UNCHANGED;
					}

					if (($payment['review']['status'] ?? '') === 'held') {
						return $this->wait_for_merchant($order, $payment_id, 'review:held', sprintf(
							/* translators: %s: what PaymentHood captured, with its currency. */
							__( 'PaymentHood holds this payment for review (%s): the order waits for you to check it. Once you release the payment (Unhold, in PaymentHood’s console), the order is marked paid, unless something else still holds the payment back.', 'paymenthood' ),
							$this->get_payment_amounts_text($payment)
						));
					}

					return $this->wait_for_merchant($order, $payment_id, 'held', sprintf(
						/* translators: %s: what PaymentHood captured and refunded, with their currencies. */
						__( 'PaymentHood does not show this payment ready to ship yet (%s): the order waits for you to check the payment in PaymentHood’s console.', 'paymenthood' ),
						$this->get_payment_amounts_text($payment)
					));

				case 'indeterminate':
					// An amount that does not read as money tells nothing, and is never taken for none
					$this->log('Payment not put on its order: an amount PaymentHood tells of it does not read as money', 'warning', array(
						'order_id' => $order->get_id(),
						'payment_id' => $payment_id,
					));

					return self::UNCHANGED;

				default:
					// A status of a later version of PaymentHood's: nothing to do now, and no reason to be sent it again
					$this->log('Payment not put on its order: its status is one this version does not know', 'warning', array(
						'order_id' => $order->get_id(),
						'payment_status' => preg_match('/^[A-Za-z]{1,32}$/D', $payment['status']) === 1 ? $payment['status'] : '',
					));

					return self::UNCHANGED;
			}
		}

		/**
		 * The order paid by its captured payment, its transaction id the payment's id, its
		 * completion run once, on the order as it is just before (one a person changed since
		 * it was read is left as it is), and checked as WooCommerce saved it, and the capture
		 * kept on the order (a refund takes back that, whole). An order the store recorded a
		 * payment of already (paid by hand, say, or put on hold by a person since it was paid)
		 * keeps its status: it takes the transaction id it lacks, with a note, and nothing
		 * more. A payment that tells no captured amount completes nothing yet (a later read
		 * does); one in another currency, or short of the order's total, completes nothing:
		 * the order waits for its merchant (on hold, where it was pending and not paid), with
		 * a note.
		 */
		protected function complete_order(WC_Order $order, array $payment): string
		{
			$order_id = (int) $order->get_id();
			$payment_id = $payment['paymentId'];
			$order_status = $order->get_status();
			$captured = $payment['capturedAmount'] ?? null;
			$captured_units = $this->get_money_units($captured);

			// What was captured, never what was asked for: none told yet is nothing to act on
			if ($captured_units === null || !is_string($captured['currency'] ?? null) || $captured['currency'] === '') {
				$this->log('Payment not completed: PaymentHood tells no captured amount yet', 'warning', array(
					'order_id' => $order_id,
					'payment_id' => $payment_id,
				));

				return self::UNCHANGED;
			}

			$order_units = $this->get_order_total_units($order);
			$is_covered = $captured['currency'] === (string) $order->get_currency() && $order_units !== null && $captured_units >= $order_units;
			$short_note = $is_covered ? '' : sprintf(
				/* translators: 1: the amount captured, with its currency, 2: the order's total, with its currency. */
				__( 'PaymentHood captured %1$s, which does not cover the order’s total of %2$s: the payment does not mark the order paid. Check the order.', 'paymenthood' ),
				$this->format_units($captured_units, $captured['currency']) . ' ' . $captured['currency'],
				($order_units !== null ? $this->format_units($order_units, (string) $order->get_currency()) : (string) $order->get_total()) . ' ' . $order->get_currency()
			);

			if ($this->has_recorded_payment($order)) {
				// Paid already, by this payment or by hand, though a person may have put it on
				// hold since: completion (its mails, woocommerce_payment_complete) does not run
				// again, and the order keeps its status whatever the payment captured
				if (!$is_covered) {
					return $this->get_note_outcome($this->add_order_note_once($order, $payment_id, 'short', $short_note));
				}

				$this->keep_capture($order, $captured_units, $captured['currency']);

				if ((string) $order->get_transaction_id() !== '') {
					return self::UNCHANGED;
				}

				$noted = $this->add_order_note_once($order, $payment_id, 'paid-before', sprintf(
					/* translators: %s: PaymentHood payment ID. */
					__( 'PaymentHood captured this order’s payment (Payment ID: %s); the order was marked paid already.', 'paymenthood' ),
					$payment_id
				));

				if ($noted === self::NOTE_FAILED) {
					return self::RETRY;
				}

				$order->set_transaction_id($payment_id);
				$order->save();

				return self::APPLIED;
			}

			if (!$is_covered) {
				return $this->wait_for_merchant($order, $payment_id, 'short', $short_note);
			}

			// The order as it is now: one a person changed since it was read (cancelled it, say)
			// is left as it is, and never completed
			$order = $this->get_unchanged_order($order);

			if ($order === null) {
				return self::RETRY;
			}

			$this->keep_capture($order, $captured_units, $captured['currency']);

			// The payment's id is the order's transaction id.
			if (!$order->payment_complete($payment_id)) {
				$this->log('WooCommerce did not complete the order\'s payment', 'error', array('order_id' => $order_id));

				return self::RETRY;
			}

			// What WooCommerce saved: a status a hook or a filter changed is no completed payment
			$saved = $this->read_order_fresh($order_id);

			if (!$saved instanceof WC_Order || !$this->is_paid_status($saved->get_status())) {
				$this->log('The order\'s payment was completed, but its status saved is not a paid one', 'error', array(
					'order_id' => $order_id,
					'saved_status' => $saved instanceof WC_Order ? $saved->get_status() : '',
				));

				return self::RETRY;
			}

			$this->log('Order status updated', 'info', [
				'order_id' => $order_id,
				'old_status' => $order_status,
				'new_status' => $saved->get_status(),
				'payment_state' => 'paid',
			]);

			return self::APPLIED;
		}

		/**
		 * The capture verified to pay the order, kept on it: a refund takes back this, whole.
		 */
		protected function keep_capture(WC_Order $order, int $captured_units, string $currency): void
		{
			if (
				(string) $order->get_meta('_paymenthood_captured_amount') !== $this->format_units($captured_units, $currency)
				|| (string) $order->get_meta('_paymenthood_captured_currency') !== $currency
			) {
				$order->update_meta_data('_paymenthood_captured_amount', $this->format_units($captured_units, $currency));
				$order->update_meta_data('_paymenthood_captured_currency', $currency);
				$order->save_meta_data();
			}
		}

		/**
		 * The order as it is now, read again just before a write (under its lock, where the
		 * caller holds it), where nobody changed it since it was read: its status, and whether
		 * the store recorded a payment of it, the same. Null where a person changed it
		 * meanwhile (marked it paid, say, or cancelled it), or it could not be read fresh: the
		 * write is left for the payment's next delivery, which takes the order as it is then.
		 * WooCommerce's admin takes no lock of the plugin's, so a write of theirs landing after
		 * this read is not seen.
		 */
		protected function get_unchanged_order(WC_Order $order): ?WC_Order
		{
			$fresh = $this->read_order_fresh((int) $order->get_id());

			if ($fresh === null) {
				return null;
			}

			if (
				!$fresh instanceof WC_Order
				|| $fresh->get_status() !== $order->get_status()
				|| $this->has_recorded_payment($fresh) !== $this->has_recorded_payment($order)
			) {
				$this->log('The order changed since it was read: it is left as it is, and its payment is put on it again later', 'warning', array(
					'order_id' => $order->get_id(),
					'read_status' => $order->get_status(),
					'status_now' => $fresh instanceof WC_Order ? $fresh->get_status() : '',
				));

				return null;
			}

			return $fresh;
		}

		/**
		 * The order moved to a status, where it is not in it already, and only as it was read
		 * (get_unchanged_order()): an order a person changed since is left as it is. $order is
		 * then the order as written, for what follows to go on with.
		 */
		protected function set_order_status(WC_Order &$order, string $status, string $note): string
		{
			$old_status = $order->get_status();

			if ($old_status === $status) {
				return self::UNCHANGED;
			}

			$fresh = $this->get_unchanged_order($order);

			if ($fresh === null) {
				return self::RETRY;
			}

			$order = $fresh;

			if (!$order->update_status($status, $note)) {
				$this->log('WooCommerce did not change the order\'s status', 'error', array(
					'order_id' => $order->get_id(),
					'new_status' => $status,
				));

				return self::RETRY;
			}

			$this->log('Order status updated', 'info', [
				'order_id' => $order->get_id(),
				'old_status' => $old_status,
				'new_status' => $status,
			]);

			return self::APPLIED;
		}

		/**
		 * An order whose payment needs a person (a capture short of its total, a part
		 * refunded, a dispute open, a hold): one still pending is put on hold first, so
		 * WooCommerce's hold time for unpaid orders never cancels it while its note is tried
		 * again; any other stays in its status. Then the note is told, once, on the order as
		 * written, and $on_told runs with that order as the note is added.
		 *
		 * @param callable(WC_Order): void|null $on_told
		 */
		protected function wait_for_merchant(WC_Order $order, string $payment_id, string $what, string $note, ?callable $on_told = null): string
		{
			$held = $order->get_status() === 'pending'
				? $this->set_order_status($order, 'on-hold', __( 'Order status synced from PaymentHood.', 'paymenthood' ))
				: self::UNCHANGED;

			if ($held === self::RETRY) {
				return self::RETRY;
			}

			$noted = $this->add_order_note_once($order, $payment_id, $what, $note);

			if ($noted === self::NOTE_ADDED && $on_told !== null) {
				$on_told($order);
			}

			$outcome = $this->get_note_outcome($noted);

			return $outcome === self::UNCHANGED ? $held : $outcome;
		}

		/**
		 * What PaymentHood captured of a payment, and refunded of it where it did, as an
		 * order's note names them: "25.50 USD captured, 5.00 USD refunded".
		 */
		protected function get_payment_amounts_text(array $payment): string
		{
			$captured = $this->get_money_text($payment['capturedAmount'] ?? null);

			if (($this->get_money_units($payment['refundedAmount'] ?? null) ?? 0) === 0) {
				return sprintf(
					/* translators: %s: the amount captured, with its currency. */
					__( '%s captured', 'paymenthood' ),
					$captured
				);
			}

			return sprintf(
				/* translators: 1: the amount captured, 2: the amount refunded, each with its currency. */
				__( '%1$s captured, %2$s refunded', 'paymenthood' ),
				$captured,
				$this->get_money_text($payment['refundedAmount'])
			);
		}

		/**
		 * A money object as a note names it: its value with its currency's decimals and its
		 * currency ("1234 JPY", "25.50 USD"), or "?" where it does not read as money.
		 *
		 * @param mixed $money
		 */
		protected function get_money_text($money): string
		{
			return $this->is_money($money) ? $this->format_units((int) $this->get_money_units($money), $money['currency']) . ' ' . $money['currency'] : '?';
		}

		/**
		 * A payment's dispute's reason as a note names it, where its provider gave one; ''
		 * where it gave none.
		 */
		protected function get_dispute_reason(array $payment): string
		{
			return is_string($payment['dispute']['reason'] ?? null) ? sanitize_text_field($payment['dispute']['reason']) : '';
		}

		/**
		 * The note of a dispute opened before the order was paid: the amounts, and the
		 * dispute's reason where its provider gave one.
		 */
		protected function get_unpaid_dispute_note(array $payment): string
		{
			$amounts = $this->get_payment_amounts_text($payment);
			$reason = $this->get_dispute_reason($payment);

			if ($reason === '') {
				return sprintf(
					/* translators: %s: what PaymentHood captured and refunded, with their currencies. */
					__( 'Payment disputed (chargeback) before the order was marked paid (%s): the order waits for you to check it. Do not ship it while the dispute is open.', 'paymenthood' ),
					$amounts
				);
			}

			return sprintf(
				/* translators: 1: what PaymentHood captured and refunded, with their currencies, 2: the dispute's reason, as the payment's provider gives it. */
				__( 'Payment disputed (chargeback, reason: %2$s) before the order was marked paid (%1$s): the order waits for you to check it. Do not ship it while the dispute is open.', 'paymenthood' ),
				$amounts,
				$reason
			);
		}

		/**
		 * The payment's fees, once it is captured, and its gateway, as the order shows them.
		 */
		protected function sync_payment_details(WC_Order $order, array $payment): void
		{
			$changed = false;
			$fees = $payment['fees'] ?? null;

			if (is_array($fees)) {
				foreach (array('_provider_fee' => 'providerFee', '_app_fee' => 'appFee', '_net_amount' => 'net') as $meta_key => $field) {
					if (is_string($fees[$field]['value'] ?? null)) {
						$order->update_meta_data($meta_key, (float) $fees[$field]['value']);
						$changed = true;
					}
				}
			}

			$gateway = $payment['gateway']['type'] ?? null;

			if (is_string($gateway) && $gateway !== '' && $gateway !== (string) $order->get_meta('_paymenthood_provider_name')) {
				$order->update_meta_data('_paymenthood_provider_name', sanitize_text_field($gateway));
				$changed = true;
			}

			if ($changed) {
				$order->save_meta_data();
			}
		}

		public function thankyou_page_handler($order_id)
		{
			$this->update_order_status($order_id);
		}

		protected function notify_admin_disputed_order(WC_Order $order): void
		{
			$order_id = $order->get_id();

			$this->notify_admin(
				$order,
				sprintf(
					/* translators: 1: site name, 2: order number. */
					__( '[%1$s] Payment dispute on order #%2$d', 'paymenthood' ),
					get_bloginfo('name'),
					$order_id
				),
				array(
					sprintf(
						/* translators: %d: order number. */
						__( 'A chargeback or payment dispute has been filed for order #%d.', 'paymenthood' ),
						$order_id
					),
					__( 'Review this order immediately. If the goods have not yet been shipped, put the order on hold and do not fulfil it until the dispute is resolved.', 'paymenthood' ),
				),
				'dispute'
			);
		}

		/**
		 * Mails the admin of a paid order marked failed as its payment's dispute was lost.
		 * PaymentHood tells no disputed amount: the mail names what was captured.
		 */
		protected function notify_admin_of_lost_dispute(WC_Order $order, array $payment): void
		{
			$order_id = $order->get_id();

			$this->notify_admin(
				$order,
				sprintf(
					/* translators: 1: site name, 2: order number. */
					__( '[%1$s] Payment dispute lost on order #%2$d', 'paymenthood' ),
					get_bloginfo('name'),
					$order_id
				),
				array(
					sprintf(
						/* translators: 1: order number, 2: what PaymentHood captured and refunded, with their currencies. */
						__( 'The dispute (chargeback) of the payment of order #%1$d was lost (%2$s): the order is marked failed.', 'paymenthood' ),
						$order_id,
						$this->get_payment_amounts_text($payment)
					),
				),
				'dispute'
			);
		}

		/**
		 * Mails the admin of an order the store recorded no payment of, cancelled as its
		 * payment's dispute was lost: what was captured, and that nothing is to be shipped.
		 */
		protected function notify_admin_of_cancel_by_lost_dispute(WC_Order $order, array $payment): void
		{
			$order_id = $order->get_id();

			$this->notify_admin(
				$order,
				sprintf(
					/* translators: 1: site name, 2: order number. */
					__( '[%1$s] Order #%2$d cancelled: payment dispute lost', 'paymenthood' ),
					get_bloginfo('name'),
					$order_id
				),
				array(
					sprintf(
						/* translators: 1: order number, 2: what PaymentHood captured and refunded, with their currencies. */
						__( 'Order #%1$d was cancelled because the dispute (chargeback) of its payment was lost before the store recorded a payment (%2$s).', 'paymenthood' ),
						$order_id,
						$this->get_payment_amounts_text($payment)
					),
					__( 'Nothing is to be shipped for this order.', 'paymenthood' ),
				),
				'dispute'
			);
		}

		/**
		 * Money PaymentHood keeps of a payment whose order ended unpaid here (cancelled, as
		 * an unpaid order's hold time runs out, or failed). The order stays as it is, and a
		 * note and a mail naming the amounts tell the admin once of each kind: a capture
		 * ready to fulfil, to refund the payment or restore the order and fulfil it; a part
		 * refunded, a dispute open (its reason, where given) or a payment held from shipping,
		 * to check the payment in PaymentHood's console, never to fulfil the order.
		 */
		protected function flag_capture_of_ended_order(WC_Order $order, array $payment, string $state): string
		{
			$order_id = (int) $order->get_id();
			$status = $order->get_status();
			$amounts = $this->get_payment_amounts_text($payment);
			$reason = $this->get_dispute_reason($payment);

			switch ($state) {
				case 'paid':
					$what = 'captured-after-end';
					$note = sprintf(
						/* translators: 1: what PaymentHood captured and refunded, with their currencies, 2: the order's status. */
						__( 'PaymentHood received this order’s payment (%1$s), but the order is %2$s here. Refund the payment in PaymentHood’s console, or restore the order.', 'paymenthood' ),
						$amounts,
						$status
					);
					$told = sprintf(
						/* translators: 1: what PaymentHood captured and refunded, with their currencies, 2: order number, 3: the order's status. */
						__( 'PaymentHood received the payment of order #%2$d (%1$s), but the order is %3$s in the store.', 'paymenthood' ),
						$amounts,
						$order_id,
						$status
					);
					$advice = __( 'Refund the payment in PaymentHood’s console, or restore the order and fulfil it.', 'paymenthood' );
					break;

				case 'partly_refunded':
					$what = 'captured-after-end:refund';
					$note = sprintf(
						/* translators: 1: what PaymentHood captured and refunded, with their currencies, 2: the order's status. */
						__( 'PaymentHood shows a part of this order’s payment refunded (%1$s), and the order is %2$s here. Check the payment in PaymentHood’s console.', 'paymenthood' ),
						$amounts,
						$status
					);
					$told = sprintf(
						/* translators: 1: what PaymentHood captured and refunded, with their currencies, 2: order number, 3: the order's status. */
						__( 'PaymentHood shows a part of the payment of order #%2$d refunded (%1$s), and the order is %3$s in the store.', 'paymenthood' ),
						$amounts,
						$order_id,
						$status
					);
					$advice = __( 'Check the payment in PaymentHood’s console.', 'paymenthood' );
					break;

				case 'dispute_open':
					$what = 'captured-after-end:dispute';
					$note = $reason === ''
						? sprintf(
							/* translators: 1: what PaymentHood captured and refunded, with their currencies, 2: the order's status. */
							__( 'The payment of this order (%1$s) is disputed (chargeback), and the order is %2$s here. Check the dispute in PaymentHood’s console.', 'paymenthood' ),
							$amounts,
							$status
						)
						: sprintf(
							/* translators: 1: what PaymentHood captured and refunded, with their currencies, 2: the order's status, 3: the dispute's reason, as the payment's provider gives it. */
							__( 'The payment of this order (%1$s) is disputed (chargeback, reason: %3$s), and the order is %2$s here. Check the dispute in PaymentHood’s console.', 'paymenthood' ),
							$amounts,
							$status,
							$reason
						);
					$told = $reason === ''
						? sprintf(
							/* translators: 1: what PaymentHood captured and refunded, with their currencies, 2: order number, 3: the order's status. */
							__( 'The payment of order #%2$d (%1$s) is disputed (chargeback), and the order is %3$s in the store.', 'paymenthood' ),
							$amounts,
							$order_id,
							$status
						)
						: sprintf(
							/* translators: 1: what PaymentHood captured and refunded, with their currencies, 2: order number, 3: the order's status, 4: the dispute's reason, as the payment's provider gives it. */
							__( 'The payment of order #%2$d (%1$s) is disputed (chargeback, reason: %4$s), and the order is %3$s in the store.', 'paymenthood' ),
							$amounts,
							$order_id,
							$status,
							$reason
						);
					$advice = __( 'Check the dispute in PaymentHood’s console.', 'paymenthood' );
					break;

				default:
					// Captured, but held from shipping: held for review, or of an unknown outcome, say
					$what = 'captured-after-end:held';
					$note = sprintf(
						/* translators: 1: what PaymentHood captured and refunded, with their currencies, 2: the order's status. */
						__( 'PaymentHood received this order’s payment (%1$s), not ready to ship yet, and the order is %2$s here. Check the payment in PaymentHood’s console.', 'paymenthood' ),
						$amounts,
						$status
					);
					$told = sprintf(
						/* translators: 1: what PaymentHood captured and refunded, with their currencies, 2: order number, 3: the order's status. */
						__( 'PaymentHood received the payment of order #%2$d (%1$s), not ready to ship yet, and the order is %3$s in the store.', 'paymenthood' ),
						$amounts,
						$order_id,
						$status
					);
					$advice = __( 'Check the payment in PaymentHood’s console.', 'paymenthood' );
			}

			$noted = $this->add_order_note_once($order, $payment['paymentId'], $what, $note);

			if ($noted === self::NOTE_ADDED) {
				$this->notify_admin(
					$order,
					sprintf(
						/* translators: 1: site name, 2: order number. */
						__( '[%1$s] Payment received for ended order #%2$d', 'paymenthood' ),
						get_bloginfo('name'),
						$order_id
					),
					array($told, $advice),
					'captured-after-end'
				);
			}

			return $this->get_note_outcome($noted);
		}

		/**
		 * Mails the store's admin of an order: what happened, then the order's link, its
		 * customer and its total. A mail that could not be sent is logged so; the order's
		 * note tells it all the same.
		 *
		 * @param string[] $lines What happened, and what to do.
		 * @param string   $what  The mail's kind, as the log names it.
		 */
		protected function notify_admin(WC_Order $order, string $subject, array $lines, string $what): void
		{
			$order_id   = $order->get_id();
			$order_link = admin_url('post.php?post=' . $order_id . '&action=edit');
			$message    = implode("\n\n", array_merge($lines, [
				/* translators: %s: admin order edit URL. */
				sprintf( __( 'Order details: %s', 'paymenthood' ), $order_link ),
				sprintf(
					/* translators: 1: customer first name, 2: customer last name, 3: customer email address. */
					__( 'Customer: %1$s %2$s (%3$s)', 'paymenthood' ),
					$order->get_billing_first_name(),
					$order->get_billing_last_name(),
					$order->get_billing_email()
				),
				sprintf(
					/* translators: %s: formatted order total. */
					__( 'Order total: %s', 'paymenthood' ),
					html_entity_decode(wp_strip_all_tags(wc_price($order->get_total(), array(
						'currency' => $order->get_currency(),
						'decimals' => PaymentHood_Currency_Decimals::of((string) $order->get_currency()),
					))), ENT_QUOTES | ENT_HTML5)
				),
			]));

			if (!wp_mail(get_option('admin_email'), $subject, $message)) {
				$this->log('The mail to the admin could not be sent: the order\'s note tells it', 'error', [
					'order_id' => $order_id,
					'mail' => $what,
				]);

				return;
			}

			$this->log('Admin mailed of the order', 'warning', [
				'order_id' => $order_id,
				'mail' => $what,
			]);
		}

		/**
		 * Refunds the order's payment through PaymentHood: its whole captured amount, the
		 * one refund PaymentHood makes of a payment, which it never sends to the provider
		 * twice: a try while another is on its way, or after it is done, is refused.
		 */
		public function process_refund($order_id, $amount = null, $reason = '')
		{
			$order = wc_get_order($order_id);

			if (!$order) {
				return new WP_Error('invalid_order', __( 'Invalid order ID.', 'paymenthood' ));
			}

			// The admin's amount as written, in the order's currency's decimals (9.999 of USD, or
			// 1234.5 of JPY, is no amount)
			$currency = (string) $order->get_currency();
			$amount_units = $amount !== null ? $this->parse_units($amount, $currency) : null;

			if ($amount !== null && $amount_units === null) {
				return new WP_Error('refund_amount_invalid', PaymentHood_Currency_Decimals::of($currency) === 0
					/* translators: %s: the order's currency, as JPY. */
					? sprintf(__( 'PaymentHood refunds an amount as its currency has it: %s takes no decimals.', 'paymenthood' ), $currency)
					/* translators: 1: the order's currency, as USD, 2: the decimals it has, as 2. */
					: sprintf(__( 'PaymentHood refunds an amount as its currency has it: %1$s takes %2$d decimals at most.', 'paymenthood' ), $currency, PaymentHood_Currency_Decimals::of($currency)));
			}

			$payment_id = $this->get_order_binding($order)['payment_id'];

			if ($payment_id === '') {
				return new WP_Error('missing_payment_id', __( 'Payment ID not found.', 'paymenthood' ));
			}

			// The app the payment was made in, whatever mode the store is in now
			$app = $this->get_order_app($order);

			if ($app === null) {
				return new WP_Error(
					'paymenthood_not_connected',
					__( 'This store is not connected to the PaymentHood app this order was paid through. Connect it again, or refund the payment in PaymentHood’s console.', 'paymenthood' )
				);
			}

			// A refund takes back the capture the order was paid by, whole, as kept at its
			// completion: a partial amount is refused here, before anything is asked
			$kept = $this->get_kept_capture($order);

			// A capture in another currency than the order's now (the order edited since) is
			// none to weigh the amount against, in either currency: refused as not refundable
			if ($kept !== null && $kept['currency'] !== $currency) {
				return new WP_Error('paymenthood_refund_paymentNotRefundable', $this->get_refund_messages()['paymentNotRefundable']);
			}

			if ($kept !== null && ($amount_units ?? $kept['units']) !== $kept['units']) {
				return $this->get_partial_refund_error($kept['units'], $kept['currency']);
			}

			// The payment read from PaymentHood, to check it is this order's, captured as kept
			$payment = $this->payment_service->get_payment($app['app_id'], $app['key'], $payment_id);
			$unreachable = new WP_Error(
				'paymenthood_unreachable',
				__( 'PaymentHood could not tell the order’s payment just now. Try again in a moment.', 'paymenthood' )
			);

			if (is_wp_error($payment)) {
				// A refusal PaymentHood made (an inactive project, say) is said in its own words
				$problem = $this->get_problem($payment);

				return $problem['status'] > 0 && $problem['status'] < 500 && $payment->get_error_code() !== 'paymenthood_unusable_answer'
					? $this->get_refund_error($payment)
					: $unreachable;
			}

			$captured = $payment['capturedAmount'] ?? null;

			if (!$this->is_usable_payment($payment, $payment_id) || ($captured !== null && !$this->is_money($captured))) {
				return $unreachable;
			}

			if ($payment['referenceId'] !== (string) $order->get_id()) {
				$this->log('Refund not sent: the order\'s payment names another order', 'error', array('order_id' => $order_id));

				return new WP_Error(
					'paymenthood_payment_of_another_order',
					__( 'The PaymentHood payment this order is bound to names another order, so nothing was refunded. Check the payment in PaymentHood’s console.', 'paymenthood' )
				);
			}

			$captured_units = $this->get_money_units($captured);

			if ($captured_units === null || $captured['currency'] !== $currency) {
				return new WP_Error('paymenthood_refund_paymentNotRefundable', $this->get_refund_messages()['paymentNotRefundable']);
			}

			if ($kept !== null && ($kept['units'] !== $captured_units || $kept['currency'] !== $captured['currency'])) {
				$this->log('Refund not sent: PaymentHood\'s capture is not the one the order was paid by', 'error', array('order_id' => $order_id));

				return new WP_Error(
					'paymenthood_capture_changed',
					__( 'PaymentHood’s captured amount of this order’s payment is not the one the order was paid by, so nothing was refunded. Check the payment in PaymentHood’s console.', 'paymenthood' )
				);
			}

			// An order paid before its capture was kept: compared with PaymentHood's
			if (($amount_units ?? $captured_units) !== $captured_units) {
				return $this->get_partial_refund_error($captured_units, $currency);
			}

			// Prevent duplicate refund calls
			$lock_key = 'paymenthood_refund_lock_' . $order_id;
			if (get_transient($lock_key)) {
				return new WP_Error('refund_in_progress', __( 'Refund already in progress.', 'paymenthood' ));
			}

			// Each try has a reference of its own, so a refund that failed, or that a person
			// rejected, leaves the order free for another one: PaymentHood refunds a payment
			// once and whole, and refuses a try while another is on its way or done. A try
			// whose outcome was not heard (no answer, a fault of PaymentHood's, or an answer
			// that is not a refund of the capture with a status that goes with it) leaves its
			// reference, with the reason it was sent with, to the next one: the same
			// reference always carries the same request.
			$reference_id = (string) $order->get_meta('_paymenthood_refund_reference');
			$description = (string) $order->get_meta('_paymenthood_refund_reason');

			if ($reference_id === '' || $description === '') {
				try {
					$reference_id = 'order-' . $order_id . '-refund-' . bin2hex(random_bytes(4));
				} catch (\Throwable $e) {
					return new WP_Error(
						'refund_no_random_source',
						__( 'The server could not make a secure random value, so nothing was refunded. Please try again.', 'paymenthood' )
					);
				}

				$base_description = sprintf(
					/* translators: %s: order number. */
					__( 'Refund for order #%s issued from WooCommerce.', 'paymenthood' ),
					$order_id
				);
				// PaymentHood keeps a reason of 500 characters at most
				$description = mb_substr(trim((string) $reason) !== '' ? $base_description . ' ' . trim((string) $reason) : $base_description, 0, 500);

				$order->update_meta_data('_paymenthood_refund_reference', $reference_id);
				$order->update_meta_data('_paymenthood_refund_reason', $description);
				$order->save_meta_data();
			}

			set_transient($lock_key, 1, 60);

			$this->log('Starting refund process', 'info', [
				'order_id' => $order_id,
				'payment_id' => $payment_id,
				'environment' => $app['environment'],
			]);

			$result = $this->payment_service->create_refund($app['app_id'], $app['key'], $payment_id, array(
				'referenceId' => $reference_id,
				'reason' => $description,
			));

			delete_transient($lock_key);

			$refund = is_wp_error($result) ? array() : $result['refund'];
			$refund_status = is_wp_error($result) ? '' : $this->get_refund_answer_status($result['status'], $refund, $captured_units, $captured['currency']);
			$heard = is_wp_error($result)
				? $this->get_problem($result)['status'] > 0 && $this->get_problem($result)['status'] < 500 && $result->get_error_code() !== 'paymenthood_unusable_answer'
				: $refund_status !== '';

			if ($heard) {
				$order->delete_meta_data('_paymenthood_refund_reference');
				$order->delete_meta_data('_paymenthood_refund_reason');
				$order->save_meta_data();
			}

			if (is_wp_error($result)) {
				// Refunded already, by an earlier try whose answer was lost, or in the console: a
				// refund of the whole captured amount that went through is this one, and
				// WooCommerce records it.
				if ($this->get_problem($result)['code'] === 'alreadyRefunded') {
					$whole = $this->find_whole_refund($app, $payment_id, $captured_units, $captured['currency']);

					if ($whole !== null) {
						/* translators: 1: the amount PaymentHood refunded, with its currency, 2: PaymentHood refund ID. */
						$this->add_refund_note($order, $payment_id, $whole, 'succeeded', __( 'Refunded %1$s through PaymentHood (refund %2$s).', 'paymenthood' ));

						return true;
					}
				}

				return $this->get_refund_error($result);
			}

			// An answer that is not a refund of the capture, with a status that goes with it,
			// may have made one all the same: the next try sends the same
			if ($refund_status === '') {
				$this->log('Refund answered with no refund of the capture, or a status that does not go with its answer: the next try sends it again', 'warning', array(
					'order_id' => $order_id,
					'http_status' => $result['status'],
				));

				return new WP_Error(
					'paymenthood_refund_unknown',
					__( 'PaymentHood’s answer to the refund could not be read. Try again in a moment: the refund is made once, however often it is sent.', 'paymenthood' )
				);
			}

			$this->log('Refund answered', 'info', [
				'order_id' => $order_id,
				'refund_id' => is_string($refund['refundId'] ?? null) ? $refund['refundId'] : '',
				'reference_id' => $reference_id,
				'refund_status' => $refund_status,
				'http_status' => $result['status'],
			]);

			// The refund's name in its notes: its id, or the try's reference where the answer has none
			$refund['refundId'] = is_string($refund['refundId'] ?? null) && $refund['refundId'] !== '' ? $refund['refundId'] : $reference_id;

			switch ($refund_status) {
				case 'succeeded':
					/* translators: 1: the amount PaymentHood refunded, with its currency, 2: PaymentHood refund ID. */
					$this->add_refund_note($order, $payment_id, $refund, 'succeeded', __( 'Refunded %1$s through PaymentHood (refund %2$s).', 'paymenthood' ));

					return true;

				case 'pending':
					/* translators: 1: the amount PaymentHood refunds, with its currency, 2: PaymentHood refund ID. */
					$this->add_refund_note($order, $payment_id, $refund, 'pending', __( 'Refund of %1$s sent through PaymentHood; its provider has not settled it yet (refund %2$s).', 'paymenthood' ));

					return true;

				case 'awaitingApproval':
					// Above the shop's daily refund limits for its key: nothing moved yet, so
					// WooCommerce records no refund. Once a person approves it, its event
					// marks the order refunded.
					/* translators: 1: the amount, with its currency, 2: PaymentHood refund ID. */
					$this->add_refund_note($order, $payment_id, $refund, 'awaitingApproval', __( 'PaymentHood holds the refund of %1$s (refund %2$s) for a person’s approval in its console, as it is above the shop’s daily refund limits. Nothing is refunded yet.', 'paymenthood' ));

					return new WP_Error(
						'paymenthood_refund_awaiting_approval',
						__( 'Nothing is refunded yet: the refund is above the shop’s daily refund limits, so it waits for a person’s approval on the Shops page of PaymentHood’s console. Once it is approved and its provider completes the refund, the order is marked refunded, or cancelled if it was never marked paid.', 'paymenthood' )
					);

				case 'rejected':
					return new WP_Error(
						'paymenthood_refund_rejected',
						__( 'A person rejected this order’s refund in PaymentHood’s console, so nothing was refunded.', 'paymenthood' )
					);

				case 'unknown':
					return new WP_Error('paymenthood_refund_outcome_unknown', $this->get_refund_messages()['refundOutcomeUnknown']);

				default:
					// failed: the try whose outcome was not heard did not go through; the next
					// try has a reference of its own. Its reason is PaymentHood's to show, in
					// its console.
					return new WP_Error(
						'paymenthood_refund_failed',
						__( 'PaymentHood’s refund of this order did not go through. Refund the order again, or see the payment in PaymentHood’s console.', 'paymenthood' )
					);
			}
		}

		/**
		 * The status of the refund PaymentHood answered, where the answer is one: a refund
		 * of the whole capture, in its currency, with a status that goes with the answer's
		 * HTTP status (201: succeeded or pending; 202: awaitingApproval; 200, the same
		 * refund sent again: any status this version knows). '' for any other answer,
		 * whose outcome is not known.
		 *
		 * @param mixed $refund
		 */
		protected function get_refund_answer_status(int $http_status, $refund, int $captured_units, string $currency): string
		{
			$statuses = array(
				201 => array('succeeded', 'pending'),
				202 => array('awaitingApproval'),
				200 => array('succeeded', 'pending', 'awaitingApproval', 'rejected', 'failed', 'unknown'),
			);
			$status = is_array($refund) && is_string($refund['status'] ?? null) ? $refund['status'] : '';

			if (!in_array($status, $statuses[$http_status] ?? array(), true) || !$this->is_money($refund['amount'] ?? null)) {
				return '';
			}

			return $this->get_money_units($refund['amount']) === $captured_units && $refund['amount']['currency'] === $currency ? $status : '';
		}

		/**
		 * The partial amount's refusal, naming the whole captured amount to enter, with its
		 * currency's symbol and decimals (¥1,234, $25.50).
		 */
		protected function get_partial_refund_error(int $captured_units, string $currency): WP_Error
		{
			$whole = wc_price($this->format_units($captured_units, $currency), array(
				'currency' => $currency,
				'decimals' => PaymentHood_Currency_Decimals::of($currency),
			));

			return new WP_Error(
				'partial_refund_not_supported',
				sprintf(
					/* translators: %s: the payment's whole captured amount. */
					__( 'PaymentHood only supports full refunds. To refund this order, enter the full amount of %s.', 'paymenthood' ),
					html_entity_decode( wp_strip_all_tags( $whole ), ENT_QUOTES | ENT_HTML5 )
				)
			);
		}

		/**
		 * The capture the order was paid by, as kept at its completion: its amount in its
		 * currency's minor units, and its currency; null for an order paid before it was
		 * kept, or not by a capture.
		 *
		 * @return array{units: int, currency: string}|null
		 */
		protected function get_kept_capture(WC_Order $order): ?array
		{
			$currency = (string) $order->get_meta('_paymenthood_captured_currency');
			$units = preg_match('/^[A-Z]{3}$/D', $currency) === 1
				? $this->parse_units((string) $order->get_meta('_paymenthood_captured_amount'), $currency)
				: null;

			return $units !== null ? array('units' => $units, 'currency' => $currency) : null;
		}

		/**
		 * The order's note of a refund, once for each refund and status: what PaymentHood
		 * refunds, as it answered, and the refund's id.
		 *
		 * @param string $format The note, with the amount (%1$s) and the refund's id (%2$s).
		 */
		protected function add_refund_note(WC_Order $order, string $payment_id, array $refund, string $status, string $format): void
		{
			$amount = $this->get_money_text($refund['amount'] ?? null);

			$this->add_order_note_once($order, $payment_id, 'refund:' . $refund['refundId'] . ':' . $status, sprintf($format, $amount, $refund['refundId']));
		}

		/**
		 * A refund of the payment that went through and took back exactly its whole captured
		 * amount, in its currency, as PaymentHood lists the payment's refunds; null where
		 * there is none.
		 */
		protected function find_whole_refund(array $app, string $payment_id, int $captured_units, string $currency): ?array
		{
			$refunds = $this->payment_service->list_refunds($app['app_id'], $app['key'], $payment_id);

			if (!is_array($refunds)) {
				return null;
			}

			foreach ($refunds as $refund) {
				if (
					is_array($refund)
					&& ($refund['status'] ?? null) === 'succeeded'
					&& is_string($refund['refundId'] ?? null) && $refund['refundId'] !== ''
					&& ($refund['amount']['currency'] ?? null) === $currency
					&& $this->get_money_units($refund['amount'] ?? null) === $captured_units
				) {
					return $refund;
				}
			}

			return null;
		}

		/**
		 * What the admin is told of each refusal of a refund, by the problem's code.
		 */
		protected function get_refund_messages(): array
		{
			return array(
				'alreadyRefunded' => __( 'PaymentHood shows this payment refunded already, or its refund on its way.', 'paymenthood' ),
				'paymentNotRefundable' => __( 'PaymentHood refunds a captured payment alone, and this order’s payment is not captured.', 'paymenthood' ),
				'refundOnItsWay' => __( 'A refund of this payment is on its way in PaymentHood already.', 'paymenthood' ),
				'refundAwaitingApproval' => __( 'A refund of this payment already waits for a person’s approval on the Shops page of PaymentHood’s console.', 'paymenthood' ),
				'refundOutcomeUnknown' => __( 'The outcome of this payment’s last refund was lost at its provider. Check the payment at the provider: if it was refunded there, a person records the refund in PaymentHood’s console.', 'paymenthood' ),
				'referenceConflict' => __( 'PaymentHood holds another refund under this try’s reference. Refund the order again.', 'paymenthood' ),
				'providerCapability' => __( 'The payment’s provider takes no refund through PaymentHood. Refund the customer at the provider, then use Mark as refund on the payment in PaymentHood’s console: the order follows by itself.', 'paymenthood' ),
				'appInactive' => __( 'This store’s PaymentHood project is inactive (unpaid or closed), so its key takes no refund. Renew the project, or refund the payment in PaymentHood’s console.', 'paymenthood' ),
				'forbidden' => __( 'This store’s key may not refund: turn on “Refund payments” for the store’s shop on the Shops page of PaymentHood’s console, then refund again.', 'paymenthood' ),
			);
		}

		/**
		 * A refused refund as the admin sees it, and WooCommerce records none: the plugin's
		 * own words for a refusal it knows, and for another its HTTP status, its code and
		 * its trace id, by which PaymentHood's support finds it. PaymentHood's own text is
		 * never shown.
		 */
		protected function get_refund_error(WP_Error $error): WP_Error
		{
			$problem = $this->get_problem($error);
			$code = $problem['code'] === '' && $problem['status'] === 403 ? 'forbidden' : $problem['code'];
			$messages = $this->get_refund_messages();

			if (isset($messages[$code])) {
				return new WP_Error('paymenthood_refund_' . $code, $messages[$code]);
			}

			// The outcome was not heard: the next try sends the same refund again
			if ($problem['status'] === 0) {
				return new WP_Error(
					'paymenthood_unreachable',
					__( 'PaymentHood could not be reached. Try again in a moment: the refund is made once, however often it is sent.', 'paymenthood' )
				);
			}

			$named = sprintf(
				/* translators: 1: HTTP status code, 2: PaymentHood's code of the refusal, 3: PaymentHood's trace id. */
				__( 'HTTP %1$d, code %2$s, trace %3$s', 'paymenthood' ),
				$problem['status'],
				$code !== '' ? $code : '-',
				$problem['trace_id'] !== '' ? $problem['trace_id'] : '-'
			);

			if ($problem['status'] >= 500 || $error->get_error_code() === 'paymenthood_unusable_answer') {
				return new WP_Error(
					'paymenthood_refund_fault',
					sprintf(
						/* translators: %s: the HTTP status, code and trace id of PaymentHood's answer. */
						__( 'PaymentHood could not answer the refund (%s). Try again in a moment: the refund is made once, however often it is sent.', 'paymenthood' ),
						$named
					)
				);
			}

			return new WP_Error(
				'paymenthood_refund_refused',
				sprintf(
					/* translators: %s: the HTTP status, code and trace id of PaymentHood's answer. */
					__( 'PaymentHood did not refund the payment (%s).', 'paymenthood' ),
					$named
				)
			);
		}

		/**
		 * The tokens PaymentHood sends back with this store's webhooks, one per app.
		 *
		 * The stored ones are kept only while both apps stay the same. Other apps get
		 * new tokens: the people of the project connected before can read the old
		 * ones in their own console, and would hold a token this store still accepts.
		 *
		 * @throws \Exception When the server has no secure random source.
		 */
		protected function get_webhook_tokens(array $settings, bool $same_apps): array
		{
			$tokens = array();

			foreach (array('sandbox_webhook_token', 'live_webhook_token') as $key) {
				$token = $same_apps ? (string) ($settings[$key] ?? '') : '';
				$tokens[$key] = $token !== '' ? $token : bin2hex(random_bytes(32));
			}

			return $tokens;
		}

		/**
		 * A plain page for a connect or a disconnect that did not go through, with a
		 * way back to the settings.
		 *
		 * The message is always one of this plugin's own short sentences. Nothing that
		 * came with the request or in PaymentHood's answer is ever passed here.
		 */
		protected function paymenthood_render_admin_error_page($code, $message, $status = 400)
		{
			wp_die(
				'<h1>' . esc_html__( 'Something went wrong', 'paymenthood' ) . '</h1>' .
				'<p>' . esc_html( $message ) . '</p>' .
				'<p><small>' . esc_html(
					sprintf(
						/* translators: %s: short error code. */
						__( 'Error code: %s', 'paymenthood' ),
						$code
					)
				) . '</small></p>',
				esc_html__( 'PaymentHood Setup Error', 'paymenthood' ),
				array(
					'response' => (int) $status,
					'link_url' => esc_url_raw($this->get_settings_page_url()),
					'link_text' => esc_html__( 'Back to the PaymentHood settings', 'paymenthood' ),
				)
			);
		}

		protected function log($message, $level = 'info', $context = [])
		{
			// Verbose levels are opt-in (WooCommerce best practice). Errors/warnings
			// are always recorded so genuine failures remain diagnosable.
			if (in_array($level, array('debug', 'info'), true) && !paymenthood_bootstrap_debug_enabled()) {
				return;
			}

			if (!isset($this->logger)) {
				$this->logger = wc_get_logger();
			}

			$context = array_merge(
				['source' => 'paymenthood'], // IMPORTANT
				$context
			);

			$this->logger->log($level, $message, $context);
		}
	}
}

// --- Display Fees next to order items (global scope) ---
add_action('woocommerce_admin_order_totals_after_total', function($order_id){
    $order = wc_get_order($order_id);

    if (!$order instanceof WC_Order) {
        return;
    }

    $provider_fee = (float) $order->get_meta('_provider_fee');
    $app_fee      = (float) $order->get_meta('_app_fee');
    $net_amount   = $order->get_meta('_net_amount');

    $total_fee = $provider_fee + $app_fee;

    if ($total_fee > 0) {
        // In the order's currency, the payment's, and in its decimals, whatever the store's own are
        $price           = array('currency' => $order->get_currency(), 'decimals' => PaymentHood_Currency_Decimals::of((string) $order->get_currency()));
        $fee_html        = wc_price($total_fee, $price);
        $net_amount_html = $net_amount !== '' ? wc_price($net_amount, $price) : '';
        include plugin_dir_path(__FILE__) . 'templates/order-fee-rows.php';
    }
});