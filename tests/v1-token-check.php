<?php
// Plain-PHP checks that a store still holding the tokens an earlier version stored (v1's, not "ph_" keys) counts as
// not connected: PaymentHood is hidden at checkout, the settings ask to connect again, and no call to PaymentHood is
// ever made with such a token. No WordPress needed:
//   php tests/v1-token-check.php
// Exits 1 when an expectation fails.

use PaymentHoodChecks\World;

require __DIR__ . '/support/check-kit.php';

// What version 1.1.0 stored: v1's tokens for both apps, their signing secrets and webhook tokens
$v1 = array(
    'enabled'                        => 'yes',
    'testmode'                       => 'yes',
    'project_id'                     => '5f0c9a1e-2b3c-4d5e-8f90-a1b2c3d4e5f6',
    'project_name'                   => 'Shop A',
    'sandbox_app_id'                 => 'sandboxapp',
    'sandbox_token'                  => 'eyJhbGciOiJIUzI1NiIsInR5cCI6IkpXVCJ9.eyJzdWIiOiJzYW5kYm94In0.v1sandboxsignature',
    'sandbox_webhook_signing_secret' => 'whsec_' . base64_encode(random_bytes(32)),
    'sandbox_webhook_token'          => bin2hex(random_bytes(32)),
    'live_app_id'                    => 'liveapp',
    'live_token'                     => 'eyJhbGciOiJIUzI1NiIsInR5cCI6IkpXVCJ9.eyJzdWIiOiJsaXZlIn0.v1livesignature',
    'live_webhook_signing_secret'    => 'whsec_' . base64_encode(random_bytes(32)),
    'live_webhook_token'             => bin2hex(random_bytes(32)),
);
$order_meta = binding();

/** A store holding $settings, with order 42 paid through PaymentHood, and every call answered as if PaymentHood took it. */
function v1_store(array $settings, string $status = 'on-hold'): PaymentHood_Gateway
{
    global $order_meta;

    $gateway = store($settings);
    World::$orders[42] = new WC_Order(42, $status, 'paymenthood', array('meta' => $order_meta));

    return $gateway;
}

// ---------------------------------------------------------------------------------------------------------------------
section('A store connected by an earlier version is not connected');

$gateway = v1_store($v1);
check('it needs setup, and WooCommerce\'s payments list shows it unconnected', $gateway->needs_setup() && !$gateway->is_account_connected());
check('PaymentHood is not offered at checkout', !$gateway->is_available());
check('the settings offer no gateway setup cards (which would read the apps)', !isset($gateway->form_fields['app_setup'])
    && !isset($gateway->form_fields['testmode']));

$data = $gateway->form_fields['setup_status'];
$html = $gateway->generate_paymenthood_setup_status_html('setup_status', $data);
check('where the connection is shown, the settings say "Reconnect to PaymentHood", with its button', $data['needs_reconnect'] === true
    && substr_count($html, 'Reconnect to PaymentHood') === 2 && strpos($html, 'earlier version of the plugin') !== false);

$fresh = store(array('enabled' => 'yes'));
$freshHtml = $fresh->generate_paymenthood_setup_status_html('setup_status', $fresh->form_fields['setup_status']);
check('a store never connected is asked to connect, not to reconnect', strpos($freshHtml, 'Reconnect') === false
    && strpos($freshHtml, 'Connect to PaymentHood') !== false);

$mixed = array('sandbox_token' => new_key('sandbox'), 'sandbox_shop_id' => SANDBOX_SHOP, 'sandbox_subscribed' => 'yes',
    'live_shop_id' => LIVE_SHOP, 'live_subscribed' => 'yes') + $v1;
check('a store with one app\'s v2 key and the other\'s v1 token is not connected either', store($mixed)->needs_setup());

$live = array('testmode' => 'no') + $mixed;
check('nor offered at checkout in the mode whose app holds a v1 token', !store($live)->is_available());

// ---------------------------------------------------------------------------------------------------------------------
section('No call to PaymentHood is made with a v1 token');

$gateway = v1_store($v1, 'pending');
$result  = $gateway->process_payment(42);
check('a checkout: a failure with the checkout\'s notice, and no call', $result['result'] === 'failure' && count(World::$notices) === 1
    && World::$httpCalls === array());

$gateway = v1_store($v1);
$gateway->update_order_status(42);
check('the order-received page\'s sync: no call, the order unchanged', World::$httpCalls === array() && World::$orderChanges === array());

$gateway = v1_store($v1, 'pending');
$needs = $gateway->prevent_terminal_paymenthood_order_payment(true, World::$orders[42], array('pending'));
check('the "needs payment" filter: no call, the answer WooCommerce gave', $needs === true && World::$httpCalls === array());

$gateway = v1_store($v1, 'processing');
$refund = $gateway->process_refund(42, '25.50', '');
check('a refund: refused, no call', $refund instanceof WP_Error && World::$httpCalls === array());

$gateway = v1_store($v1);
check('the checkout\'s gateways: none shown, no call', $gateway->get_supported_checkout_methods_for_display() === array()
    && World::$httpCalls === array());

$gateway = v1_store($v1);
$body = (string) json_encode(array('payment' => array('referenceId' => '42', 'paymentState' => 'Captured')));
$_SERVER = add_magic_quotes(array('REQUEST_METHOD' => 'POST', 'HTTP_AUTHORIZATION' => 'Bearer ' . $v1['sandbox_webhook_token']));
$bodyRead = false;
$answer = $gateway->handle_payment_event(static function () use ($body, &$bodyRead): string {
    $bodyRead = true;

    return $body;
});
check('a v1 webhook with the v1 webhook token: refused (401) before its body is read, no order read, no call', $answer[0] === 401
    && $bodyRead === false && World::$ordersRead === array() && World::$httpCalls === array());

// Each app's events subscribed, as this version's connect leaves them, so that only what is named differs below
$subscribed = array('sandbox_subscribed' => 'yes', 'live_subscribed' => 'yes');

$noShops = array('sandbox_token' => new_key('sandbox'), 'live_token' => new_key('live')) + $subscribed + $v1;
check('v2 keys without their shops (no connect of this version): not connected either', store($noShops)->needs_setup());

$v1WithShops = array('sandbox_shop_id' => SANDBOX_SHOP, 'live_shop_id' => LIVE_SHOP) + $subscribed + $v1;
$gateway = v1_store($v1WithShops);
$gateway->update_order_status(42);
check('v1 tokens beside shops and subscriptions: still not connected, and no call made with them', $gateway->needs_setup() && !$gateway->is_available()
    && World::$httpCalls === array());

// The control: the same calls with this version's connection do reach PaymentHood
$v2 = array('sandbox_shop_id' => SANDBOX_SHOP, 'live_shop_id' => LIVE_SHOP) + $noShops;
$gateway = v1_store($v2);
$gateway->update_order_status(42);
check('with v2 keys and their shops in their place, the same sync calls PaymentHood', World::$httpCalls === array(
    'GET ' . MERCHANT_API . '/v2/apps/sandboxapp/payments/' . PAYMENT_ID,
));

finish();
