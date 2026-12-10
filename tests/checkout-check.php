<?php
// Plain-PHP checks of the checkout on the merchant API v2: one payment per order, made by the order's reference and
// bound to the order; the payer's checkout session of that payment alone; an order that comes back to pay; the answers
// that cannot go on; whether the gateway is offered; and the cards on the order's pages. No WordPress needed:
//   php tests/checkout-check.php
// Exits 1 when an expectation fails.

use PaymentHoodChecks\World;

require __DIR__ . '/support/check-kit.php';

const PAYMENTS = MERCHANT_API . '/v2/apps/sandboxapp/payments';
const SESSIONS = PAYMENTS . '/' . PAYMENT_ID . '/checkout-sessions';
const SESSION_URL = 'https://checkout-api.paymenthood.com/api/sessions/06ABQ41C2NVJ7H5T';
const RETURN_URL = 'https://shop.example/checkout/order-received/42/?key=wc_order_k3y';

$settings = connected_settings();
$logLines = array();

/** A checkout session, as PaymentHood answers one. */
function session(string $url = SESSION_URL, ?string $expire_time = null, string $payment_id = PAYMENT_ID): array
{
    return array(
        'sessionId'  => '06ABQ41C2NVJ7H5T',
        'paymentId'  => $payment_id,
        'url'        => $url,
        'status'     => 'open',
        'createTime' => gmdate('Y-m-d\TH:i:s\Z'),
        'expireTime' => $expire_time ?? gmdate('Y-m-d\TH:i:s\Z', time() + 86400),
    );
}

/** A payment just made, open to pay, with some of its fields replaced. */
function open_payment(array $replaced = array()): array
{
    return payment($replaced + array('status' => 'created', 'readyForFulfillment' => false, 'capturedAmount' => null,
        'fees' => null, 'gateway' => null));
}

/**
 * process_payment() for order 42 of a store with $settings: what it answered, what it sent and what the order became.
 * $answers by "METHOD url", each a list of replies; $world: onLock (another request's write as the lock is had),
 * lockAnswer, failWrites, failCacheEviction, publicBase (the site's public address) and homeScheme.
 */
function pay(array $settings, array $order = array(), array $answers = array(), array $world = array()): array
{
    global $logLines;

    $gateway = store($settings);
    World::$orders[42] = new WC_Order(42, $order['status'] ?? 'pending', 'paymenthood', $order);

    foreach ($answers as $call => $replies) {
        foreach ($replies as $reply) {
            [$method, $url] = explode(' ', $call, 2);
            World::answer($method, $url, $reply[0], $reply[1]);
        }
    }

    World::$onLock = $world['onLock'] ?? null;
    World::$lockAnswer = array_key_exists('lockAnswer', $world) ? $world['lockAnswer'] : '1';
    World::$failWrites = $world['failWrites'] ?? false;
    World::$failCacheEviction = $world['failCacheEviction'] ?? false;
    World::$homeScheme = $world['homeScheme'] ?? 'https';

    if (isset($world['publicBase'])) {
        World::$filters['paymenthood_public_base_url'] = $world['publicBase'];
    }

    $result = $gateway->process_payment(42);
    $logLines = array_merge($logLines, log_lines());

    return array(
        'result'   => $result,
        'calls'    => World::$httpCalls,
        'requests' => World::$requests,
        'order'    => World::$orders[42],
        'changes'  => World::$orderChanges,
        'notices'  => World::$notices,
        'locks'    => World::$locks,
    );
}

/** The answers of a payment made new (201) and its session. */
function made(): array
{
    return array(
        'POST ' . PAYMENTS => array(array(201, open_payment())),
        'POST ' . SESSIONS => array(array(201, session())),
    );
}

/** The one notice of the checkout holds these words. */
function told(array $run, string $words): bool
{
    return count($run['notices']) === 1 && $run['notices'][0]['type'] === 'error' && strpos($run['notices'][0]['message'], $words) !== false;
}

const COULD_NOT_START = 'There was a problem starting your PaymentHood payment';
const TRY_AGAIN = 'could not be opened just now';

// ---------------------------------------------------------------------------------------------------------------------
section('A new payment, bound to its order, and the payer sent to its checkout session');

$run = pay($settings, array(), made());
$create = $run['requests'][0] ?? array();
$order = $run['order'];

check('the payer goes to the checkout session\'s link', $run['result'] === array('result' => 'success', 'redirect' => SESSION_URL));
check('two calls: the payment, then its session, with the active (sandbox) app and its key', $run['calls'] === array(
    'POST ' . PAYMENTS,
    'POST ' . SESSIONS,
) && ($create['headers']['Authorization'] ?? '') === 'Bearer ' . $settings['sandbox_token']
    && ($run['requests'][1]['headers']['Authorization'] ?? '') === 'Bearer ' . $settings['sandbox_token']);
check('the payment\'s body is exactly the fields the merchant API v2 knows, no webhookUrl among them', ($create['body'] ?? null) === array(
    'referenceId' => '42',
    'amount'      => array('value' => '25.50', 'currency' => 'USD'),
    'captureMode' => 'automatic',
    'customer'    => array(
        'customerId' => '7',
        'givenName'  => 'Ada',
        'familyName' => 'Lovelace',
        'email'      => 'ada@example.com',
        'telephone'  => '+14155550123',
    ),
    'order'       => array('id' => '42', 'description' => 'Order #42 from Bob & Co'),
    'returnUrl'   => RETURN_URL,
));
check('the session\'s body is {}', ($run['requests'][1]['rawBody'] ?? null) === '{}');
check('each call stops after 30 seconds and follows no redirect', $create['timeout'] === 30 && $create['redirection'] === 0
    && $run['requests'][1]['timeout'] === 30 && $run['requests'][1]['redirection'] === 0);
check('the order is bound to the payment: its app, its shop and its id, saved together under the order\'s lock',
    $order->get_meta('_paymenthood_app_id') === 'sandboxapp' && $order->get_meta('_paymenthood_shop_id') === SANDBOX_SHOP
    && $order->get_meta('_payment_service_payment_id') === PAYMENT_ID
    && count(preg_grep('/^GET paymenthood_order_/', $run['locks'])) >= 1);
check('the link is kept with its end and the payment it belongs to', $order->get_meta('_payment_service_redirect_url') === SESSION_URL
    && $order->get_meta('_payment_service_redirect_expires') > time() + 86000
    && $order->get_meta('_payment_service_redirect_payment_id') === PAYMENT_ID);
check('the order waits on hold, with one note of the payment', $order->get_status() === 'on-hold'
    && count(preg_grep('/^42 add_order_note PaymentHood payment initiated\. Payment ID: ' . PAYMENT_ID . '$/', $run['changes'])) === 1);

$run = pay(array('testmode' => 'no') + $settings, array(), array(
    'POST ' . MERCHANT_API . '/v2/apps/liveapp/payments' => array(array(201, open_payment())),
    'POST ' . MERCHANT_API . '/v2/apps/liveapp/payments/' . PAYMENT_ID . '/checkout-sessions' => array(array(201, session())),
));
check('in live mode, the live app with the live key, and the order bound to the live app and shop',
    ($run['requests'][0]['url'] ?? '') === MERCHANT_API . '/v2/apps/liveapp/payments'
    && ($run['requests'][0]['headers']['Authorization'] ?? '') === 'Bearer ' . $settings['live_token']
    && $run['order']->get_meta('_paymenthood_app_id') === 'liveapp' && $run['order']->get_meta('_paymenthood_shop_id') === LIVE_SHOP);

// ---------------------------------------------------------------------------------------------------------------------
section('The customer and the amount, as PaymentHood takes them');

$customer = static function (array $order) use ($settings): array {
    $run = pay($settings, $order, made());

    return $run['requests'][0]['body']['customer'] ?? array();
};

check('a phone written as "+44 20 7946 0958" is sent as +442079460958', ($customer(array('billing_phone' => '+44 20 7946 0958'))['telephone'] ?? '') === '+442079460958');

foreach (array('a local number' => '0412 345 678', 'no plus' => '14155550123', 'letters' => '+1 415 CALL ME', 'none' => '') as $what => $phone) {
    check("a phone with $what is left out", !array_key_exists('telephone', $customer(array('billing_phone' => $phone))));
}

$guest = $customer(array('customer_id' => 0, 'billing_first_name' => '', 'billing_last_name' => ''));
check('a guest: the order\'s own id stands for them ("guest-42"), the same on every try, and no empty names',
    ($guest['customerId'] ?? '') === 'guest-42' && !array_key_exists('givenName', $guest) && !array_key_exists('familyName', $guest)
    && ($guest['email'] ?? '') === 'ada@example.com');

foreach (array(
    'USD 12.50'                             => array('12.50', 'USD', '12.50'),
    'USD 25.5'                              => array('25.5', 'USD', '25.50'),
    'USD 10'                                => array('10', 'USD', '10.00'),
    'USD 25.5 (a float)'                    => array(25.5, 'USD', '25.50'),
    'USD 25.500 (a shop of three decimals)' => array('25.500', 'USD', '25.50'),
    'JPY 1234'                              => array('1234', 'JPY', '1234'),
    'JPY 1234.00 (a shop of two decimals)'  => array('1234.00', 'JPY', '1234'),
    'JPY 1234 (a float)'                    => array(1234.0, 'JPY', '1234'),
    'KRW 50000'                             => array('50000.00', 'KRW', '50000'),
    'KWD 1.5'                               => array('1.5', 'KWD', '1.500'),
    'EUR 7'                                 => array('7', 'EUR', '7.00'),
) as $what => [$total, $currency, $value]) {
    $run = pay($settings, array('total' => $total, 'currency' => $currency), made());
    check("an order of $what is sent with its currency's own decimals, as \"$value\" $currency",
        ($run['requests'][0]['body']['amount'] ?? null) === array('value' => $value, 'currency' => $currency));
}

foreach (array(
    'USD 9.999'            => array('9.999', 'USD'),
    'USD 10.001'           => array('10.001', 'USD'),
    'USD -5.00'            => array('-5.00', 'USD'),
    'USD 1e3'              => array('1e3', 'USD'),
    'JPY 1234.56 (a yen fraction from tax)' => array('1234.56', 'JPY'),
    'JPY 1234.5'           => array('1234.5', 'JPY'),
    'JPY 1234.5 (a float)' => array(1234.5, 'JPY'),
    'KWD 1.5005'           => array('1.5005', 'KWD'),
) as $what => [$total, $currency]) {
    $run = pay($settings, array('total' => $total, 'currency' => $currency), made());
    check("an order of $what, no amount of its currency's decimals: refused, never rounded, nothing sent", told($run, COULD_NOT_START)
        && $run['calls'] === array() && $run['order']->get_status() === 'pending');
}

check('and the log says why, with the total and its currency', preg_grep('/^Payment not started: the order\'s total has more decimals than its currency takes .*"total":"1234\.56","currency":"JPY"/',
    $logLines) !== array());

World::reset();
$withTunnel = static function () use ($settings): array {
    $gateway = store($settings);
    World::$filters['paymenthood_public_base_url'] = 'https://tunnel.example';
    World::$orders[42] = new WC_Order(42, 'pending', 'paymenthood');
    World::answer('POST', PAYMENTS, 201, open_payment());
    World::answer('POST', SESSIONS, 201, session());
    $gateway->process_payment(42);

    return World::$requests;
};
check('a site that sets its public address (a tunnel): the payer comes back to it, as its events reach it',
    ($withTunnel()[0]['body']['returnUrl'] ?? '') === 'https://tunnel.example/checkout/order-received/42/?key=wc_order_k3y');

$run = pay($settings, array(), made(), array('publicBase' => 'https://tunnel.example', 'homeScheme' => 'http'));
check('a site whose home is http, its checkout forced to https: the payer still comes back to its public address',
    ($run['requests'][0]['body']['returnUrl'] ?? '') === 'https://tunnel.example/checkout/order-received/42/?key=wc_order_k3y');

/** parse_units() of a gateway, in $currency, on a PHP whose int holds $max at most. */
function units($amount, string $currency = 'USD', int $max = PHP_INT_MAX): ?int
{
    global $settings;

    store($settings);
    $gateway = new class ($max) extends PaymentHood_Gateway {
        private $max;

        public function __construct(int $max)
        {
            $this->max = $max;
            parent::__construct();
        }

        public function units($amount, string $currency): ?int
        {
            return $this->parse_units($amount, $currency);
        }

        protected function get_max_units(): int
        {
            return $this->max;
        }
    };

    return $gateway->units($amount, $currency);
}

check('amounts are read as given: "25.50", "25.5", 25.5 and 10.0 are whole cents', units('25.50') === 2550 && units('25.5') === 2550
    && units(25.5) === 2550 && units(10.0) === 1000 && units(19.99) === 1999 && units(7) === 700);
check('never rounded first: 9.999 and 0.1 + 0.2 as floats, " 25.50" with a space, are no amount', units(9.999) === null && units(0.1 + 0.2) === null
    && units(' 25.50') === null && units('25.50 ') === null && units(-5) === null);
check('the largest amount of 13 digits and two decimals on 64-bit PHP', units('9999999999999.99') === 999999999999999);
check('on 32-bit PHP, no more cents than its int holds: 21474836.47 is, 21474836.48 is refused', units('21474836.47', 'USD', 2147483647) === 2147483647
    && units('21474836.48', 'USD', 2147483647) === null && units('100000000.00', 'USD', 2147483647) === null);
check('in the currency\'s own minor unit: "1234" and "1234.00" of JPY are 1234 yen, "1.5" of KWD 1500 fils, "25.500" of USD 2550 cents',
    units('1234', 'JPY') === 1234 && units('1234.00', 'JPY') === 1234 && units(1234.0, 'JPY') === 1234 && units('1.5', 'KWD') === 1500
    && units('25.500') === 2550 && units('0.0001', 'CLF') === 1);
check('a fraction its currency does not have is no amount: 1234.5 and 1234.01 of JPY, 1.0005 of KWD, never rounded',
    units('1234.5', 'JPY') === null && units('1234.01', 'JPY') === null && units(1234.5, 'JPY') === null && units('1.0005', 'KWD') === null);

section('Each currency\'s decimals, as PaymentHood\'s own table (ISO 4217) has them');

$decimals = array();

foreach (array('USD', 'EUR', 'GBP', 'JPY', 'jpy', ' JPY ', 'KRW', 'CLP', 'VND', 'XOF', 'BHD', 'KWD', 'TND', 'CLF', 'UYW', 'XYZ') as $code) {
    $decimals[$code] = PaymentHood_Currency_Decimals::of($code);
}

check('two for USD, EUR, GBP and an unknown code; none for JPY (in any case or with spaces), KRW, CLP, VND and XOF; three for BHD, KWD and TND; four for CLF and UYW',
    $decimals === array('USD' => 2, 'EUR' => 2, 'GBP' => 2, 'JPY' => 0, 'jpy' => 0, ' JPY ' => 0, 'KRW' => 0, 'CLP' => 0, 'VND' => 0, 'XOF' => 0,
        'BHD' => 3, 'KWD' => 3, 'TND' => 3, 'CLF' => 4, 'UYW' => 4, 'XYZ' => 2));
check('written with exactly its decimals: 1234 yen "1234", 1250 cents "12.50", 5 cents "0.05", 1500 fils "1.500", 1 of CLF "0.0001"',
    PaymentHood_Currency_Decimals::format(1234, 'JPY') === '1234' && PaymentHood_Currency_Decimals::format(1250, 'USD') === '12.50'
    && PaymentHood_Currency_Decimals::format(5, 'USD') === '0.05' && PaymentHood_Currency_Decimals::format(1500, 'KWD') === '1.500'
    && PaymentHood_Currency_Decimals::format(1, 'CLF') === '0.0001' && PaymentHood_Currency_Decimals::format(0, 'JPY') === '0');

// ---------------------------------------------------------------------------------------------------------------------
section('A try again goes on with the order\'s own payment, never another');

$bound = array('status' => 'on-hold', 'meta' => binding());

$run = pay($settings, $bound, array(
    'GET ' . PAYMENTS . '/' . PAYMENT_ID => array(array(200, open_payment())),
    'POST ' . SESSIONS                   => array(array(201, session())),
));
check('an open payment: read by its id, a new session of it, no payment made, and an order on hold left as it is', $run['calls'] === array(
    'GET ' . PAYMENTS . '/' . PAYMENT_ID,
    'POST ' . SESSIONS,
) && $run['result']['redirect'] === SESSION_URL && preg_grep('/add_order_note|update_status/', $run['changes']) === array());

$run = pay(array('testmode' => 'no') + $settings, $bound, array(
    'GET ' . PAYMENTS . '/' . PAYMENT_ID => array(array(200, open_payment())),
    'POST ' . SESSIONS                   => array(array(201, session())),
));
check('bound to the sandbox app while the store is live: the sandbox app and its key still', ($run['requests'][0]['headers']['Authorization'] ?? '')
    === 'Bearer ' . $settings['sandbox_token'] && $run['result']['redirect'] === SESSION_URL);

// The payment is read again under the order's lock before the order takes its state
$readTwice = array_fill(0, 2, 'GET ' . PAYMENTS . '/' . PAYMENT_ID);

$run = pay($settings, $bound, array('GET ' . PAYMENTS . '/' . PAYMENT_ID => array(array(200, payment()))));
check('a payment captured meanwhile: no session, the order paid, the payer sent to its order-received page',
    $run['calls'] === $readTwice && $run['order']->get_status() === 'processing'
    && $run['result'] === array('result' => 'success', 'redirect' => RETURN_URL));

$run = pay($settings, $bound, array('GET ' . PAYMENTS . '/' . PAYMENT_ID => array(array(200, open_payment(array('status' => 'expired'))))));
check('a payment that expired: no session and no new payment, the order cancelled, a failure with a notice',
    $run['calls'] === $readTwice && $run['order']->get_status() === 'cancelled'
    && $run['result']['result'] === 'failure' && count($run['notices']) === 1);

$run = pay($settings, $bound, array('GET ' . PAYMENTS . '/' . PAYMENT_ID => array(array(200, payment()), array(0, ''))));
check('a payment captured, its read under the lock not answered: "try again", the order kept as it is',
    told($run, TRY_AGAIN) && $run['calls'] === $readTwice && $run['order']->get_status() === 'on-hold');

$run = pay($settings, $bound, array('GET ' . PAYMENTS . '/' . PAYMENT_ID => array(array(200, payment(array('capturedAmount' => null))))));
check('a payment captured with no captured amount: the order not paid, and no link', $run['order']->get_status() === 'on-hold'
    && $run['result']['result'] === 'failure' && $run['order']->get_meta('_payment_service_redirect_url') === '');

$run = pay($settings, $bound, array('GET ' . PAYMENTS . '/' . PAYMENT_ID => array(array(200, payment()))), array('publicBase' => 'https://tunnel.example'));
check('a payment captured meanwhile, on a site with a public address: the payer sent to the order-received page there',
    $run['result'] === array('result' => 'success', 'redirect' => 'https://tunnel.example/checkout/order-received/42/?key=wc_order_k3y'));

$run = pay($settings, $bound, array('GET ' . PAYMENTS . '/' . PAYMENT_ID => array(array(200, open_payment(array('status' => 'expired'))))),
    array('publicBase' => 'https://tunnel.example'));
check('a payment that expired, on a site with a public address: the order\'s page there', $run['result']['redirect'] === 'https://tunnel.example/my-account/view-order/42/');

$run = pay($settings, $bound, array(
    'GET ' . PAYMENTS . '/' . PAYMENT_ID => array(array(200, open_payment())),
    'POST ' . SESSIONS                   => array(array(201, session())),
), array('failCacheEviction' => true));
check('an order whose cache could not be emptied: "try again", no session, as a read that may be older is never taken for fresh',
    told($run, TRY_AGAIN) && !in_array('POST ' . SESSIONS, $run['calls'], true));

$noEvents = array_diff_key($settings, array('sandbox_subscribed' => true));
$run = pay($noEvents, array(), made());
check('a new order in an app whose events are not subscribed: the could-not-start notice, nothing sent', told($run, COULD_NOT_START)
    && $run['calls'] === array());

$run = pay($noEvents, $bound, array(
    'GET ' . PAYMENTS . '/' . PAYMENT_ID => array(array(200, open_payment())),
    'POST ' . SESSIONS                   => array(array(201, session())),
));
check('an order bound to a payment of that app: goes on with it, as its payment does', $run['result']['redirect'] === SESSION_URL);

$gateway = store($noEvents);
World::$orders[42] = new WC_Order(42, 'on-hold', 'paymenthood', array('meta' => binding()));
World::answer('GET', PAYMENTS . '/' . PAYMENT_ID, 200, payment());
$gateway->update_order_status(42);
check('and its payer\'s return puts the payment on the order all the same', World::$orders[42]->get_status() === 'processing');

// A payment refunded whole before the store recorded it did not go through, however its first read comes
$refundedWhole = payment(array('refundedAmount' => array('value' => '25.50', 'currency' => 'USD'), 'readyForFulfillment' => false));

$gateway = store($settings);
World::$orders[42] = new WC_Order(42, 'on-hold', 'paymenthood', array('meta' => binding()));
World::answer('GET', PAYMENTS . '/' . PAYMENT_ID, 200, $refundedWhole);
$gateway->update_order_status(42);
check('a payer\'s return to an order whose payment was refunded whole before the order was paid: cancelled, never paid or refunded',
    World::$orders[42]->get_status() === 'cancelled' && preg_grep('/payment_complete/', World::$orderChanges) === array());

$run = pay($settings, array('status' => 'pending', 'meta' => binding()), array('GET ' . PAYMENTS . '/' . PAYMENT_ID => array(array(200, $refundedWhole))));
check('a try to pay such an order: cancelled, never paid, and the payer told it cannot be continued', $run['order']->get_status() === 'cancelled'
    && preg_grep('/payment_complete/', $run['changes']) === array() && told($run, 'cannot be continued'));

// WooCommerce's checkout resumes an order still pending or failed with the same cart, and completes as a free one
// (payment_complete()) an order that needs no payment. In the checkout's own processing, classic or Store API, the
// plugin leaves WooCommerce's answer as it is, so its process_payment() reads the payment and acts on it.
foreach (array('the classic checkout\'s' => 'woocommerce_checkout_order_processed', 'the Store API\'s' => 'woocommerce_store_api_checkout_order_processed') as $what => $processed) {
    store($settings);
    World::$orders[42] = new WC_Order(42, 'pending', 'paymenthood', array('meta' => binding()));
    World::answer('GET', PAYMENTS . '/' . PAYMENT_ID, 200, open_payment(array('status' => 'expired')));
    $outside = World::$orders[42]->needs_payment();
    do_action($processed, World::$orders[42]);
    check("an order whose payment expired takes no payment on its pay page, but needs one in $what processing, never completed as a free order",
        $outside === false && World::$orders[42]->needs_payment() === true);
}

foreach (array('authorized' => open_payment(array('status' => 'authorized')),
    'captured and held for review' => payment(array('review' => array('status' => 'held', 'reasons' => array('velocity')), 'readyForFulfillment' => false))) as $what => $received) {
    $run = pay($settings, array('status' => 'pending', 'meta' => binding()), array('GET ' . PAYMENTS . '/' . PAYMENT_ID => array(array(200, $received))));
    check("a payment $what: \"received, awaiting confirmation\", the payer sent to the order-received page, the order on hold, no failure",
        $run['result'] === array('result' => 'success', 'redirect' => RETURN_URL) && $run['notices'] === array()
        && $run['order']->get_status() === 'on-hold' && $run['calls'] === array('GET ' . PAYMENTS . '/' . PAYMENT_ID));
}

$run = pay($settings, array('status' => 'processing', 'meta' => binding()), array('GET ' . PAYMENTS . '/' . PAYMENT_ID => array(array(200, open_payment(array('status' => 'authorized'))))));
check('a payment authorized of an order paid by hand meanwhile: the order left as it is, never put back on hold',
    $run['order']->get_status() === 'processing' && $run['result'] === array('result' => 'success', 'redirect' => RETURN_URL));

$run = pay($settings, array('status' => 'pending', 'meta' => binding()), array('GET ' . PAYMENTS . '/' . PAYMENT_ID => array(array(200, open_payment(array('status' => 'authorized'))))),
    array('failWrites' => true));
check('a payment authorized, the order not put on hold: "try again", never the order-received page', told($run, TRY_AGAIN)
    && $run['result']['result'] === 'failure');

$run = pay($settings, array('status' => 'on-hold', 'meta' => binding(PAYMENT_ID, 'sandboxapp', LIVE_SHOP)), array());
check('bound to a shop the store holds no key of: the could-not-start notice, and no call', told($run, COULD_NOT_START) && $run['calls'] === array());

$run = pay($settings, $bound, array('GET ' . PAYMENTS . '/' . PAYMENT_ID => array(array(0, ''))));
check('the payment\'s read not answered: "try again", the order kept as it is', told($run, TRY_AGAIN) && $run['order']->get_status() === 'on-hold');

$run = pay($settings, $bound, array('GET ' . PAYMENTS . '/' . PAYMENT_ID => array(array(200, open_payment(array('referenceId' => '43'))))));
check('the bound payment naming another order: the could-not-start notice, no session', told($run, COULD_NOT_START)
    && $run['calls'] === array('GET ' . PAYMENTS . '/' . PAYMENT_ID));

$run = pay($settings, array('status' => 'cancelled', 'meta' => binding()), array('GET ' . PAYMENTS . '/' . PAYMENT_ID => array(array(200, open_payment()))));
check('an order cancelled meanwhile, its payment still open: no session, "cannot be continued"', told($run, 'cannot be continued')
    && $run['calls'] === array('GET ' . PAYMENTS . '/' . PAYMENT_ID));

$run = pay($settings, array('status' => 'processing', 'meta' => binding()), array('GET ' . PAYMENTS . '/' . PAYMENT_ID => array(array(200, open_payment()))));
check('an order paid by hand meanwhile: no session, the payer sent to its order-received page', $run['result'] === array('result' => 'success', 'redirect' => RETURN_URL)
    && $run['calls'] === array('GET ' . PAYMENTS . '/' . PAYMENT_ID));

$run = pay($settings, array('status' => 'processing', 'meta' => binding()), array('GET ' . PAYMENTS . '/' . PAYMENT_ID => array(array(200, open_payment()))),
    array('publicBase' => 'https://tunnel.example'));
check('and on a site with a public address, to that page there', $run['result']['redirect'] === 'https://tunnel.example/checkout/order-received/42/?key=wc_order_k3y');

$run = pay($settings, $bound, array('GET ' . PAYMENTS . '/' . PAYMENT_ID => array(array(200, open_payment(array('amount' => array('value' => '30.00', 'currency' => 'USD')))))));
check('an order whose total no longer is its payment\'s amount: no session, the could-not-start notice', told($run, COULD_NOT_START)
    && $run['calls'] === array('GET ' . PAYMENTS . '/' . PAYMENT_ID));

$retry = array('GET ' . PAYMENTS . '/' . PAYMENT_ID => array(array(200, open_payment())), 'POST ' . SESSIONS => array(array(201, session())));

$run = pay($settings, $bound, $retry, array('onLock' => static function (): void {
    World::$orders[42]->update_meta_data('_payment_service_payment_id', '06ABQ3Z1M8K2XRWE');
}));
check('an order bound to another payment by the final check under its lock: no link, the could-not-start notice', told($run, COULD_NOT_START)
    && $run['order']->get_meta('_payment_service_redirect_url') === '');

$run = pay($settings, $bound, $retry, array('onLock' => static function (): void {
    World::$orders[42] = new WC_Order(42, 'cancelled', 'paymenthood', array('meta' => binding()));
}));
check('an order cancelled by the final check under its lock: no link, the could-not-start notice', told($run, COULD_NOT_START)
    && $run['result']['result'] === 'failure');

$run = pay($settings, $bound, $retry, array('lockAnswer' => '0'));
check('the order\'s lock timing out at the final check: "try again", no link', told($run, TRY_AGAIN) && $run['result']['result'] === 'failure');

$run = pay($settings, array('status' => 'pending', 'meta' => binding()), $retry, array('failWrites' => true));
check('an order WooCommerce did not put on hold: "try again", and no link given or kept', told($run, TRY_AGAIN) && $run['result']['result'] === 'failure'
    && $run['order']->get_meta('_payment_service_redirect_url') === '');

$run = pay($settings, $bound, $retry, array('onLock' => static function (): void {
    World::$orders[42] = new WC_Order(42, 'on-hold', 'paymenthood', array('total' => '30.00', 'meta' => binding()));
}));
check('an order whose total changed by the final check under its lock: no link, the could-not-start notice', told($run, COULD_NOT_START)
    && $run['order']->get_meta('_payment_service_redirect_url') === '');

// ---------------------------------------------------------------------------------------------------------------------
section('A payment made before (200), and the order\'s reference taken');

$run = pay($settings, array(), array(
    'POST ' . PAYMENTS => array(array(200, open_payment())),
    'POST ' . SESSIONS => array(array(201, session())),
));
check('the same input again (200): bound, its session, and the order still pending put on hold', $run['result']['redirect'] === SESSION_URL
    && $run['order']->get_meta('_payment_service_payment_id') === PAYMENT_ID && $run['order']->get_status() === 'on-hold');

$run = pay($settings, array(), array('POST ' . PAYMENTS => array(array(201, open_payment(array('referenceId' => '43'))))));
check('a payment answered under another reference than the order\'s: not bound, the could-not-start notice', told($run, COULD_NOT_START)
    && $run['changes'] === array() && $run['calls'] === array('POST ' . PAYMENTS));

$conflict = array(409, problem(409, 'referenceConflict', 'The reference names another payment of this shop, made with other input.'));
$lookup = 'GET ' . PAYMENTS . '?referenceId=42&pageSize=1';

$run = pay($settings, array(), array(
    'POST ' . PAYMENTS => array($conflict),
    $lookup            => array(array(200, array('payments' => array(open_payment(array('status' => 'pending'))), 'nextPageToken' => null))),
    'POST ' . SESSIONS => array(array(201, session())),
));
check('a payment of the order\'s amount and currency under its reference: read, bound, and the payer sent to it',
    $run['calls'] === array('POST ' . PAYMENTS, $lookup, 'POST ' . SESSIONS)
    && $run['result']['redirect'] === SESSION_URL && $run['order']->get_meta('_payment_service_payment_id') === PAYMENT_ID);

foreach (array(
    'another amount'   => open_payment(array('amount' => array('value' => '30.00', 'currency' => 'USD'))),
    'another currency' => open_payment(array('amount' => array('value' => '25.50', 'currency' => 'EUR'))),
) as $what => $other) {
    $run = pay($settings, array(), array(
        'POST ' . PAYMENTS => array($conflict),
        $lookup            => array(array(200, array('payments' => array($other), 'nextPageToken' => null))),
    ));
    check("a payment of $what under the order's reference: not the order's, the could-not-start notice, nothing bound",
        told($run, COULD_NOT_START) && $run['calls'] === array('POST ' . PAYMENTS, $lookup) && $run['changes'] === array());
}

$run = pay($settings, array('total' => '1234.00', 'currency' => 'JPY'), array(
    'POST ' . PAYMENTS => array($conflict),
    $lookup            => array(array(200, array('payments' => array(open_payment(array('status' => 'pending',
        'amount' => array('value' => '1234', 'currency' => 'JPY')))), 'nextPageToken' => null))),
    'POST ' . SESSIONS => array(array(201, session())),
));
check('a yen order of 1234.00, its payment read back as PaymentHood writes yen ("1234"): the order\'s, bound, and the payer sent to it',
    ($run['requests'][0]['body']['amount'] ?? null) === array('value' => '1234', 'currency' => 'JPY')
    && $run['result']['redirect'] === SESSION_URL && $run['order']->get_meta('_payment_service_payment_id') === PAYMENT_ID);

$run = pay($settings, array(), array('POST ' . PAYMENTS => array($conflict), $lookup => array(array(200, array('payments' => array())))));
check('no payment found under the taken reference: the could-not-start notice', told($run, COULD_NOT_START) && $run['changes'] === array());

$run = pay($settings, array(), array('POST ' . PAYMENTS => array($conflict), $lookup => array(array(0, ''))));
check('the lookup after the conflict not answered: "try again"', told($run, TRY_AGAIN) && $run['changes'] === array());

// ---------------------------------------------------------------------------------------------------------------------
section('A payment that cannot be started, or whose page cannot be opened');

foreach (array(
    'no gateway takes the order\'s currency (400 invalidPaymentProfile)' => array(
        array(400, problem(400, 'invalidPaymentProfile', 'App does not have any active profiles.')),
        'cannot take payments in this order’s currency',
        'No gateway of the app takes the order\'s currency',
    ),
    'an inactive app (400 appInactive)' => array(
        array(400, problem(400, 'appInactive', 'App is not active.')),
        'not available in this store right now',
        'Renew the project',
    ),
    'a request PaymentHood refuses (400 invalidRequest)' => array(
        array(400, problem(400, 'invalidRequest', '\'XYZ\' is no currency PaymentHood takes: write its ISO 4217 code, as USD.')),
        COULD_NOT_START,
        'Payment not started',
    ),
    'a fault of PaymentHood (500)' => array(array(500, problem(500, 'internalError')), TRY_AGAIN, 'Payment not started'),
    'no answer' => array(array(0, ''), TRY_AGAIN, 'Payment not started'),
    'an answer that is no JSON object' => array(array(201, 'Created'), TRY_AGAIN, 'Payment not started'),
) as $what => [$reply, $notice, $logged]) {
    $run = pay($settings, array(), array('POST ' . PAYMENTS => array($reply)));
    $said = preg_grep('/' . preg_quote($logged, '/') . '/', array_slice($logLines, -10));
    check("$what: one notice in the customer's words, the log saying why, nothing bound", told($run, $notice) && $said !== array()
        && $run['changes'] === array() && $run['calls'] === array('POST ' . PAYMENTS));
}

foreach (array(
    'an inactive app (400 appInactive)'  => array(array(400, problem(400, 'appInactive')), 'not available in this store right now'),
    'a fault of PaymentHood (500)'       => array(array(500, problem(500, 'internalError')), TRY_AGAIN),
    'no answer'                          => array(array(0, ''), TRY_AGAIN),
    'a link that is not https'           => array(array(201, session('http://checkout.example/pay')), TRY_AGAIN),
    'a session of another payment'       => array(array(201, session(SESSION_URL, null, '06ABQ3Z1M8K2XRWE')), TRY_AGAIN),
) as $what => [$reply, $notice]) {
    $run = pay($settings, array(), array('POST ' . PAYMENTS => array(array(201, open_payment())), 'POST ' . SESSIONS => array($reply)));
    check("the session answered with $what: the order bound, the payer told \"$notice\", no link kept", told($run, $notice)
        && $run['order']->get_meta('_payment_service_payment_id') === PAYMENT_ID && $run['order']->get_meta('_payment_service_redirect_url') === '');
}

// ---------------------------------------------------------------------------------------------------------------------
section('One binding per order');

$run = pay($settings, array(), made(), array('onLock' => static function (): void {
    // Another request binds the order to another payment meanwhile
    foreach (binding('06ABQ3Z1M8K2XRWE', 'liveapp', LIVE_SHOP) as $key => $value) {
        World::$orders[42]->update_meta_data($key, $value);
    }
}));
check('an order bound to another payment meanwhile: the binding refused (and logged so), no session, the other binding kept',
    told($run, COULD_NOT_START) && $run['calls'] === array('POST ' . PAYMENTS)
    && $run['order']->get_meta('_payment_service_payment_id') === '06ABQ3Z1M8K2XRWE'
    && preg_grep('/Payment not bound: the order is bound to another payment/', array_slice($logLines, -5)) !== array());

$run = pay($settings, array(), made(), array('lockAnswer' => '0'));
check('the order\'s lock busy at the binding: "try again", nothing bound, no session', told($run, TRY_AGAIN)
    && $run['calls'] === array('POST ' . PAYMENTS) && $run['order']->get_meta('_payment_service_payment_id') === '');

// ---------------------------------------------------------------------------------------------------------------------
section('PaymentHood is offered at checkout only where a gateway of the app takes the currency');

/** Whether the gateway is offered, with the payment profiles answered as $reply says; the calls it made. */
function offered(array $settings, array $replies, string $currency = 'USD', int $asks = 1): array
{
    $gateway = store($settings);
    World::$storeCurrency = $currency;

    foreach ($replies as $reply) {
        World::answer('GET', MERCHANT_API . '/v2/apps/sandboxapp/payment-profiles?currency=' . $currency, $reply[0], $reply[1]);
    }

    $answers = array();

    for ($i = 0; $i < $asks; $i++) {
        $answers[] = $gateway->is_available();
    }

    return array('answers' => $answers, 'calls' => World::$httpCalls);
}

$profile = array('profileId' => '8d1c3a52-1e0b-4c55-9a39-7b1f9c0e2d44', 'name' => 'Stripe', 'providerType' => 'Stripe', 'currency' => 'USD',
    'paymentMethodType' => 'CreditCard', 'canSaveMethods' => true);

$profilesKey = 'paymenthood_currency_profiles_' . md5('sandboxapp|' . SANDBOX_SHOP . '|USD|'
    . hash('sha256', (string) $settings['sandbox_token']));

$asked = offered($settings, array(array(200, array($profile))), 'USD', 2);
check('a gateway takes USD: offered, the list asked once (kept 10 minutes)', $asked['answers'] === array(true, true)
    && $asked['calls'] === array('GET ' . MERCHANT_API . '/v2/apps/sandboxapp/payment-profiles?currency=USD')
    && (World::$transientLifetimes[$profilesKey] ?? 0) === 600);

$asked = offered($settings, array(array(200, array())), 'EUR');
check('none takes the store\'s EUR: not offered', $asked['answers'] === array(false)
    && $asked['calls'] === array('GET ' . MERCHANT_API . '/v2/apps/sandboxapp/payment-profiles?currency=EUR'));

$asked = offered($settings, array(array(500, problem(500, 'internalError'))), 'USD', 2);
check('the list not answered: not offered, and not asked again within the minute', $asked['answers'] === array(false, false)
    && count($asked['calls']) === 1 && (World::$transientLifetimes[$profilesKey] ?? 0) === 60);

$asked = offered(array('enabled' => 'no') + $settings, array(array(200, array($profile))));
check('a gateway disabled in WooCommerce: not offered, nothing asked', $asked['answers'] === array(false) && $asked['calls'] === array());

foreach (array('429' => array(429, problem(429, 'tooManyRequests')), 'another 4xx' => array(403, problem(403, 'forbidden')),
    'an answer that is no list' => array(200, array('profiles' => array($profile))), 'a list of [{}]' => array(200, '[{}]'),
    'a gateway whose method type is no text' => array(200, array(array('paymentMethodType' => 5) + $profile)),
    'a gateway with no provider type' => array(200, array($profile, array('providerType' => null) + $profile)),
    'a gateway whose provider type is blank' => array(200, array($profile, array('providerType' => '   ') + $profile))) as $what => $reply) {
    $asked = offered($settings, array($reply), 'USD', 2);
    check("the list answered with $what: not offered, and not asked again within the minute", $asked['answers'] === array(false, false)
        && count($asked['calls']) === 1 && get_transient($profilesKey) === array('profiles' => null)
        && (World::$transientLifetimes[$profilesKey] ?? 0) === 60);
}

// The order-pay page of an order bound to the sandbox app, while the store is live
$gateway = store(array('testmode' => 'no') + $settings);
World::$orders[42] = new WC_Order(42, 'pending', 'paymenthood', array('currency' => 'EUR', 'meta' => binding()));
World::$payPageOrderId = 42;
World::answer('GET', MERCHANT_API . '/v2/apps/sandboxapp/payment-profiles?currency=EUR', 200, array($profile));
check('on its pay page, a bound order is offered by the app of its payment, in its currency, whatever the mode', $gateway->is_available()
    && World::$httpCalls === array('GET ' . MERCHANT_API . '/v2/apps/sandboxapp/payment-profiles?currency=EUR'));

/** The checkout's chips, with v2's list for USD as $profiles and the console's methods as $methods. */
function chips(array $settings, array $profiles, array $methods): array
{
    $gateway = store($settings);
    World::answer('GET', MERCHANT_API . '/v2/apps/sandboxapp/payment-profiles?currency=USD', 200, $profiles);
    World::answer('GET', CONSOLE_API . '/apps/sandboxapp/payment-profiles/payment-checkout-methods', 200, $methods);

    return array_map(static function (array $method): string {
        return $method['type'] === 'credit_card' ? 'card' : $method['label'];
    }, $gateway->get_supported_checkout_methods_for_display());
}

$icon = 'https://phpaymentstorageaccount.blob.core.windows.net/icons/';
$consoleMethods = array(
    array('checkoutMethod' => 'CreditCard', 'paymentCheckoutMethodItems' => array(array('paymentProfile' => null))),
    array('checkoutMethod' => 'ProviderHostedPage', 'paymentCheckoutMethodItems' => array(
        array('paymentProfile' => array('paymentProvider' => array('provider' => 'Stripe', 'iconUri1' => $icon . 'stripe.svg'))),
        array('paymentProfile' => array('paymentProvider' => array('provider' => 'PayPal', 'iconUri1' => $icon . 'paypal.svg'))),
    )),
);

check('the chips show the gateways v2 lists for the currency alone (a card gateway: the card chip too)',
    chips($settings, array($profile), $consoleMethods) === array('card', 'Stripe'));
check('a PayPal gateway alone: the PayPal chip alone', chips($settings, array(array('providerType' => 'PayPal', 'paymentMethodType' => 'Paypal')
    + $profile), $consoleMethods) === array('PayPal'));
check('none for the currency: no chip', chips($settings, array(), $consoleMethods) === array());

// ---------------------------------------------------------------------------------------------------------------------
section('The sandbox badge: an order\'s by the app of its payment, a new order\'s by the store\'s mode');

$badged = static function (string $title): bool {
    return strpos($title, 'paymenthood-sandbox-badge') !== false;
};

$gateway = store($settings);
check('a new order\'s checkout in sandbox mode: the badge', $badged($gateway->add_sandbox_badge_to_title('PaymentHood', 'paymenthood'))
    && $gateway->is_sandbox_checkout());

$gateway = store(array('testmode' => 'no') + $settings);
check('in live mode: none', $gateway->add_sandbox_badge_to_title('PaymentHood', 'paymenthood') === 'PaymentHood' && !$gateway->is_sandbox_checkout());

World::$orders[42] = new WC_Order(42, 'pending', 'paymenthood', array('meta' => binding()));
World::$payPageOrderId = 42;
check('in live mode, the pay page of an order whose payment is in sandbox: the badge, for the Blocks checkout too',
    $badged($gateway->add_sandbox_badge_to_title('PaymentHood', 'paymenthood')) && $gateway->is_sandbox_checkout());
check('and on that order\'s payment method', $badged($gateway->add_sandbox_badge_to_order_payment_title('PaymentHood', World::$orders[42])));

$gateway = store($settings);
check('in sandbox mode, an order whose payment is in live: no badge, its title as it is',
    $gateway->add_sandbox_badge_to_order_payment_title('PaymentHood', new WC_Order(43, 'processing', 'paymenthood', array('meta' => binding(PAYMENT_ID, 'liveapp', LIVE_SHOP)))) === 'PaymentHood');
World::$orders[43] = new WC_Order(43, 'pending', 'paymenthood', array('meta' => binding(PAYMENT_ID, 'liveapp', LIVE_SHOP)));
World::$payPageOrderId = 43;
check('nor on its pay page', $gateway->add_sandbox_badge_to_title('PaymentHood', 'paymenthood') === 'PaymentHood' && !$gateway->is_sandbox_checkout());
check('an order with no payment yet: by the store\'s mode', $badged($gateway->add_sandbox_badge_to_order_payment_title('PaymentHood', new WC_Order(44, 'pending', 'paymenthood'))));
check('another gateway\'s order: its title untouched', $gateway->add_sandbox_badge_to_order_payment_title('<b>Bank</b>', new WC_Order(45, 'pending', 'bacs')) === '<b>Bank</b>');

// ---------------------------------------------------------------------------------------------------------------------
section('The cards on the order\'s pages');

/** The card on the order-received page for order 42 ($order: its status and total) with $meta, whose payment is $payment: its text and link. */
function card(array $settings, array $meta, array $payment, array $order = array()): array
{
    $gateway = store($settings);
    World::$orders[42] = new WC_Order(42, $order['status'] ?? 'on-hold', 'paymenthood', array('meta' => $meta) + $order);
    World::answer('GET', PAYMENTS . '/' . PAYMENT_ID, 200, $payment);
    World::answer('POST', SESSIONS, 201, session('https://checkout-api.paymenthood.com/api/sessions/NEW'));

    ob_start();
    $gateway->render_paymenthood_order_payment_box(World::$orders[42]);
    $html = (string) ob_get_clean();

    return array(
        'html'  => $html,
        'link'  => preg_match('/class="ph-pending-card__cta" href="([^"]+)"/', $html, $m) === 1 ? html_entity_decode($m[1]) : '',
        'calls' => World::$httpCalls,
    );
}

function is_wc_endpoint_url($endpoint)
{
    return $endpoint === 'order-received';
}

$kept = binding() + array('_payment_service_redirect_url' => SESSION_URL, '_payment_service_redirect_expires' => time() + 3600,
    '_payment_service_redirect_payment_id' => PAYMENT_ID);

$card = card($settings, $kept, open_payment());
check('an open payment whose link lasts: the link the order keeps, with no new session', $card['link'] === SESSION_URL
    && $card['calls'] === array('GET ' . PAYMENTS . '/' . PAYMENT_ID));

$card = card($settings, array('_payment_service_redirect_expires' => time() + 60) + $kept, open_payment(array('status' => 'pending')));
check('an open payment whose link ends within five minutes: a new session\'s link', $card['link'] === 'https://checkout-api.paymenthood.com/api/sessions/NEW'
    && in_array('POST ' . SESSIONS, $card['calls'], true));

$card = card($settings, array('_payment_service_redirect_payment_id' => '06ABQ3Z1M8K2XRWE') + $kept, open_payment());
check('a link kept for another payment is not given: a new session of the order\'s own', $card['link'] === 'https://checkout-api.paymenthood.com/api/sessions/NEW');

$card = card($settings, $kept, open_payment(), array('status' => 'cancelled'));
check('an order cancelled, its payment still open: no card and no link, no session made', $card['html'] === ''
    && !in_array('POST ' . SESSIONS, $card['calls'], true));

$card = card($settings, $kept, open_payment(), array('total' => '30.00'));
check('an order whose total no longer is its payment\'s amount: no link, no session made', $card['link'] === ''
    && !in_array('POST ' . SESSIONS, $card['calls'], true));

$card = card($settings, $kept, open_payment(array('referenceId' => '43')));
check('a payment that names another order: no card', $card['html'] === '' && !in_array('POST ' . SESSIONS, $card['calls'], true));

foreach (array('authorized' => open_payment(array('status' => 'authorized')),
    'captured and held for review' => payment(array('review' => array('status' => 'held', 'reasons' => array()), 'readyForFulfillment' => false))) as $what => $received) {
    $card = card($settings, $kept, $received);
    check("a payment $what: \"Payment received, awaiting confirmation\", with no way to pay again",
        strpos($card['html'], 'Payment received, awaiting confirmation') !== false && $card['link'] === '');
}

$card = card($settings, $kept, payment());
check('a paid payment: no card', $card['html'] === '');

$gateway = store($settings);
$order = new WC_Order(42, 'processing', 'paymenthood', array('meta' => binding(PAYMENT_ID, 'liveapp', LIVE_SHOP)
    + array('_paymenthood_provider_name' => 'Stripe')));
ob_start();
$gateway->render_admin_order_payment_id($order);
$html = (string) ob_get_clean();
check('the admin\'s order card links the payment\'s page in the console, by its app and its v2 id, and names its gateway',
    strpos($html, 'href="https://console.paymenthood.com/apps/liveapp/payments/' . PAYMENT_ID . '"') !== false
    && strpos($html, '>' . PAYMENT_ID . '<') !== false && strpos($html, '>Stripe<') !== false && World::$httpCalls === array());

$found = secrets_in($logLines, array($settings['sandbox_token'], $settings['live_token'], SESSION_URL, 'ada@example.com', '+14155550123'));
check(sprintf('no log line holds a key, the payer\'s link or the customer\'s contact (%d lines)', count($logLines))
    . ($found === array() ? '' : ': found ' . implode(', ', array_slice($found, 0, 3))), $found === array() && count($logLines) >= 10);

finish();
