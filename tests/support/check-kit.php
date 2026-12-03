<?php
// What the plain-PHP checks of the plugin share: the stand-ins for WordPress and WooCommerce, the plugin loaded once,
// a connected store's settings, the report of each expectation, and the end that fails a check that stopped early.

use PaymentHoodChecks\Halt;
use PaymentHoodChecks\World;

// A check for the command line, and nothing a web server should answer with. (The plugin's zip leaves tests/ out.)
if (PHP_SAPI !== 'cli') {
    http_response_code(404);

    exit;
}

define('ABSPATH', dirname(__DIR__, 2) . '/');
// Every log line is written, the info ones too, so the checks see each one the plugin could write
define('PAYMENTHOOD_DEBUG', true);

require __DIR__ . '/fake-wordpress.php';
require dirname(__DIR__, 2) . '/paymenthood.php';

paymenthood_init_gateway_class();

// The hooks the plugin's file adds as WordPress loads it, before any gateway is made
$plugin_file_hooks = World::$hooks;

$failures = 0;
$finished = false;

// Code under test that ends the process (an exit where none is expected) must not pass for a clean run.
register_shutdown_function(static function (): void {
    if (!$GLOBALS['finished']) {
        echo "\nFAIL  the checks ended early: something ended the process before the last check.\n";

        exit(1);
    }
});

function check(string $name, bool $condition): void
{
    global $failures;

    if (!$condition) {
        $failures++;
        echo "FAIL  $name\n";

        return;
    }

    echo "ok    $name\n";
}

function section(string $title): void
{
    echo "\n$title\n";
}

function finish(): void
{
    global $failures, $finished;

    echo "\n" . ($failures === 0 ? 'All checks passed.' : "$failures check(s) FAILED.") . "\n";
    $finished = true;

    exit($failures === 0 ? 0 : 1);
}

const MERCHANT_API = 'https://merchant-api.paymenthood.com';
const CONSOLE_API = 'https://console-api.paymenthood.com/api';
const PAYMENT_ID = '06ABQ3Z1M8K2XRWD';
const SANDBOX_SHOP = '3f2b1c4d-5e6f-4a7b-8c9d-0e1f2a3b4c5d';
const LIVE_SHOP = '9a8b7c6d-5e4f-4321-8fed-cba987654321';

/** A shop key of the merchant API v2, as the connect answers it: its mode's prefix, 40 characters and a checksum. */
function new_key(string $mode): string
{
    return 'ph_' . $mode . '_' . substr(str_replace(array('+', '/', '='), '', base64_encode(random_bytes(48))), 0, 46);
}

/** A store connected to a project by version 1.2.0: both apps' shop keys, shops, signing secrets and webhook tokens. */
function connected_settings(array $replaced = array()): array
{
    static $values = null;

    $values = $values ?? array(
        'sandbox_token'                  => new_key('sandbox'),
        'sandbox_webhook_signing_secret' => 'whsec_' . base64_encode(random_bytes(32)),
        'sandbox_webhook_token'          => bin2hex(random_bytes(32)),
        'live_token'                     => new_key('live'),
        'live_webhook_signing_secret'    => 'whsec_' . base64_encode(random_bytes(32)),
        'live_webhook_token'             => bin2hex(random_bytes(32)),
    );

    return $replaced + array(
        'enabled'                        => 'yes',
        'testmode'                       => 'yes',
        'project_id'                     => '5f0c9a1e-2b3c-4d5e-8f90-a1b2c3d4e5f6',
        'project_name'                   => 'Shop A',
        'sandbox_app_id'                 => 'sandboxapp',
        'sandbox_shop_id'                => SANDBOX_SHOP,
        'sandbox_subscribed'             => 'yes',
        'live_app_id'                    => 'liveapp',
        'live_shop_id'                   => LIVE_SHOP,
        'live_subscribed'                => 'yes',
    ) + $values;
}

/** An order's binding to its payment, as the plugin saves it: its app, its shop and its id. */
function binding(string $payment_id = PAYMENT_ID, string $app_id = 'sandboxapp', string $shop_id = SANDBOX_SHOP): array
{
    return array(
        '_payment_service_payment_id' => $payment_id,
        '_paymenthood_app_id'         => $app_id,
        '_paymenthood_shop_id'        => $shop_id,
    );
}

/** A new request to a store with these settings, and its gateway as WooCommerce makes it. */
function store(array $settings): PaymentHood_Gateway
{
    World::reset();
    World::$options['woocommerce_paymenthood_settings'] = $settings;

    return new PaymentHood_Gateway();
}

/** Runs what may end the request: the Halt that ended it, or null where it returned. */
function halted(callable $run): ?Halt
{
    try {
        $run();
    } catch (Halt $halt) {
        return $halt;
    }

    return null;
}

/** A payment of the merchant API v2, as PaymentHood answers it, with some of its fields replaced. */
function payment(array $replaced = array()): array
{
    return $replaced + array(
        'paymentId'           => PAYMENT_ID,
        'referenceId'         => '42',
        'status'              => 'captured',
        'amount'              => array('value' => '25.50', 'currency' => 'USD'),
        'capturedAmount'      => array('value' => '25.50', 'currency' => 'USD'),
        'refundedAmount'      => null,
        'dispute'             => null,
        'captureMode'         => 'automatic',
        'customer'            => array('customerId' => '7'),
        'order'               => array('id' => '42', 'description' => 'Order #42 from Bob & Co'),
        'review'              => array('status' => 'notRequired', 'reasons' => array()),
        'pendingOperation'    => null,
        'lastOperationResult' => null,
        'failureReason'       => null,
        'readyForFulfillment' => true,
        'revision'            => '639010134724410000',
        'profileId'           => '8d1c3a52-1e0b-4c55-9a39-7b1f9c0e2d44',
        'gateway'             => array('type' => 'Stripe', 'transactionId' => 'pi_3Q'),
        'fees'                => array(
            'appFee'              => array('value' => '0.25', 'currency' => 'USD'),
            'providerFee'         => array('value' => '1.04', 'currency' => 'USD'),
            'net'                 => array('value' => '24.21', 'currency' => 'USD'),
            'isProviderFeeActual' => false,
        ),
        'createTime'          => '2026-12-02T09:30:00Z',
        'updateTime'          => '2026-12-02T09:31:12Z',
        'expireTime'          => null,
    );
}

/** A problem (RFC 9457) as the merchant API v2 answers a refusal. */
function problem(int $status, string $code, string $detail = ''): array
{
    return array(
        'type'    => 'https://paymenthood.com/developer/v2/#errors',
        'title'   => 'The request was refused',
        'status'  => $status,
        'detail'  => $detail,
        'code'    => $code,
        'traceId' => '00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01',
    );
}

/** Every log line written so far, as one text each: its message and its context. */
function log_lines(): array
{
    return array_map(static function (array $line): string {
        return $line['message'] . ' ' . json_encode($line['context'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }, World::$logs);
}

/** Which of these secret values (8 characters or more) a log line holds. */
function secrets_in(array $lines, array $values): array
{
    $found = array();

    foreach (array_unique($values) as $value) {
        foreach ($lines as $line) {
            if (strlen((string) $value) >= 8 && strpos($line, (string) $value) !== false) {
                $found[] = $value;
            }
        }
    }

    return array_values(array_unique($found));
}
