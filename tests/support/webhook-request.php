<?php
// One request to the store's webhook address, handed to the plugin as WordPress hands one over. PHP's built-in web
// server runs this file for every request that tests/webhook-signature-check.php sends. The check describes the
// store in the X-Check-Store header (JSON in base64); once the plugin has ended the request, the shutdown function
// below adds what the plugin did, as JSON after World::REPORT_MARKER.

use PaymentHoodChecks\World;

// For the built-in server of the checks alone. (The plugin's zip leaves tests/ out.)
if (PHP_SAPI !== 'cli-server') {
    http_response_code(404);

    exit;
}

define('ABSPATH', dirname(__DIR__, 2) . '/');

require __DIR__ . '/fake-wordpress.php';

$store = json_decode((string) base64_decode((string) ($_SERVER['HTTP_X_CHECK_STORE'] ?? ''), true), true);

if (!is_array($store) || !is_array($store['settings'] ?? null)) {
    http_response_code(500);

    exit('The check sent no store.');
}

World::$options['woocommerce_paymenthood_settings'] = $store['settings'];
World::$orders[42] = new WC_Order(42, 'on-hold');
World::$api = $store['api'] ?? array(200, '{"paymentState":"Captured","canRefund":true}');

// A web server that hands these headers to PHP only through getallheaders().
if (!empty($store['headersOnlyInGetallheaders'])) {
    unset($_SERVER['HTTP_WEBHOOK_ID'], $_SERVER['HTTP_WEBHOOK_TIMESTAMP'], $_SERVER['HTTP_WEBHOOK_SIGNATURE']);
}

// What WordPress does to $_SERVER on every request, before any plugin reads it.
$_SERVER = add_magic_quotes($_SERVER);

register_shutdown_function(static function (): void {
    echo "\n" . World::REPORT_MARKER . "\n" . json_encode(World::report(), JSON_UNESCAPED_SLASHES);
});

require dirname(__DIR__, 2) . '/paymenthood.php';

paymenthood_init_gateway_class();
(new PaymentHood_Gateway())->payment_webhook_handler();

echo 'The handler did not end the request.';
