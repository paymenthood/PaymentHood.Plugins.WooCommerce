<?php
// Plain-PHP checks of WooCommerce's refunds through the merchant API v2: the bound payment's whole captured amount,
// read from PaymentHood first; a partial or malformed amount refused before any refund is sent; each try's reference,
// kept with its reason for the next try where the outcome was not heard; a refund that waits for a person's approval
// is no refund yet; and each refusal said in the admin's words. No WordPress needed:
//   php tests/refund-check.php
// Exits 1 when an expectation fails.

use PaymentHoodChecks\World;

require __DIR__ . '/support/check-kit.php';

const PAYMENT_READ = MERCHANT_API . '/v2/apps/sandboxapp/payments/' . PAYMENT_ID;
const REFUNDS = PAYMENT_READ . '/refunds';

$settings = connected_settings();
$logLines = array();

/** A refund of PAYMENT_ID, as PaymentHood answers one. */
function refund(string $status, array $replaced = array()): array
{
    return $replaced + array(
        'refundId'      => '06ABQ5R2PZK8M1TD',
        'paymentId'     => PAYMENT_ID,
        'referenceId'   => 'order-42-refund-0a1b2c3d',
        'status'        => $status,
        'amount'        => array('value' => '25.50', 'currency' => 'USD'),
        'recorded'      => false,
        'reason'        => 'Refund for order #42 issued from WooCommerce.',
        'failureReason' => null,
        'createTime'    => '2026-12-02T10:00:00Z',
        'completeTime'  => $status === 'succeeded' ? '2026-12-02T10:00:02Z' : null,
    );
}

/** The capture an order was paid by, as the plugin keeps it on the order at its completion. */
function kept(string $value = '25.50', string $currency = 'USD'): array
{
    return array('_paymenthood_captured_amount' => $value, '_paymenthood_captured_currency' => $currency);
}

/**
 * process_refund() of order 42, bound to PAYMENT_ID and paid by a capture of 25.50 USD, with the refund answered as
 * $reply says ($reply['url']: another refunds address). $setup: the order's total, currency and meta, its kept capture
 * (none: an empty array), the payment's address and the payment PaymentHood answers, and failNotes.
 */
function refund_order(array $settings, $amount, array $reply, array $setup = array(), string $reason = 'Damaged in transit'): array
{
    global $logLines;

    $gateway = store($settings);
    World::$failNotes = $setup['failNotes'] ?? false;
    World::$orders[42] = new WC_Order(42, 'processing', 'paymenthood', array(
        'total'    => $setup['total'] ?? '25.50',
        'currency' => $setup['currency'] ?? 'USD',
        'meta'     => ($setup['meta'] ?? array()) + binding() + ($setup['kept'] ?? kept()),
    ));

    $read = $setup['read'] ?? array(200, payment());
    World::answer('GET', $setup['readUrl'] ?? PAYMENT_READ, $read[0], $read[1]);
    World::answer('POST', $reply['url'] ?? REFUNDS, $reply[0], $reply[1]);

    $result = $gateway->process_refund(42, $amount, $reason);
    $logLines = array_merge($logLines, log_lines());

    return array(
        'result'     => $result,
        'calls'      => World::$httpCalls,
        'requests'   => World::$requests,
        'changes'    => World::$orderChanges,
        'transients' => World::$transients,
        'order'      => World::$orders[42],
    );
}

/** The refund was refused with a message that holds $words, and WooCommerce records no refund. */
function refused_with(array $run, string $words): bool
{
    return $run['result'] instanceof WP_Error && strpos($run['result']->get_error_message(), $words) !== false;
}

/** The refund's POST request of a run. */
function refund_post(array $run): array
{
    foreach ($run['requests'] as $request) {
        if ($request['method'] === 'POST') {
            return $request;
        }
    }

    return array();
}

$sent = array('GET ' . PAYMENT_READ, 'POST ' . REFUNDS);

// ---------------------------------------------------------------------------------------------------------------------
section('A full refund');

$run = refund_order($settings, '25.50', array(201, refund('succeeded')));
$request = refund_post($run);

check('refunded: true, and the order notes what PaymentHood refunded and the refund\'s id', $run['result'] === true
    && preg_grep('/^42 add_order_note Refunded 25\.50 USD through PaymentHood \(refund 06ABQ5R2PZK8M1TD\)\.$/', $run['changes']) !== array());
check('the payment read first, then POST {merchant}/v2/apps/{appId}/payments/{paymentId}/refunds, with no two-factor code',
    $run['calls'] === $sent);
check('with the order\'s app key, after 30 seconds at most, following no redirect', ($request['headers']['Authorization'] ?? '') === 'Bearer ' . $settings['sandbox_token']
    && $request['timeout'] === 30 && $request['redirection'] === 0);
check('its body exactly a reference of this try and the reason, no amount', array_keys($request['body'] ?? array()) === array('referenceId', 'reason')
    && preg_match('/^order-42-refund-[0-9a-f]{8}$/D', $request['body']['referenceId']) === 1
    && $request['body']['reason'] === 'Refund for order #42 issued from WooCommerce. Damaged in transit');
check('and the lock against a second click is released, and the try\'s reference and reason with it', !isset($run['transients']['paymenthood_refund_lock_42'])
    && $run['order']->get_meta('_paymenthood_refund_reference') === '' && $run['order']->get_meta('_paymenthood_refund_reason') === '');

$run = refund_order($settings, null, array(201, refund('succeeded')), array(), '');
check('no amount given (the whole payment): refunded, the reason the plugin\'s own', $run['result'] === true
    && (refund_post($run)['body']['reason'] ?? '') === 'Refund for order #42 issued from WooCommerce.');

$run = refund_order($settings, '25.50', array(201, refund('pending')));
check('a refund its provider has not settled yet (pending): true, and the order notes it', $run['result'] === true
    && preg_grep('/^42 add_order_note Refund of 25\.50 USD sent through PaymentHood; its provider has not settled it yet/', $run['changes']) !== array());

$run = refund_order($settings, '25.50', array(200, refund('succeeded')));
check('the same refund sent again (200 succeeded): true, nothing sent to the provider twice', $run['result'] === true);

$run = refund_order(array('testmode' => 'no') + $settings, '25.50', array(201, refund('succeeded')));
check('an order paid in sandbox, refunded while the store is live: through the sandbox app and its key', $run['result'] === true
    && $run['calls'] === $sent && (refund_post($run)['headers']['Authorization'] ?? '') === 'Bearer ' . $settings['sandbox_token']);

$livePayment = MERCHANT_API . '/v2/apps/liveapp/payments/' . PAYMENT_ID;
$run = refund_order($settings, '25.50', array(201, refund('succeeded'), 'url' => $livePayment . '/refunds'), array(
    'meta'    => binding(PAYMENT_ID, 'liveapp', LIVE_SHOP),
    'readUrl' => $livePayment,
));
check('an order paid in live: through the live app and its key', $run['result'] === true
    && (refund_post($run)['headers']['Authorization'] ?? '') === 'Bearer ' . $settings['live_token']);

// ---------------------------------------------------------------------------------------------------------------------
section('The whole capture the order was paid by, to the cent, compared before anything is asked');

$run = refund_order($settings, '10.00', array(201, refund('succeeded')));
check('a partial amount: refused with the whole amount to enter, before any call', refused_with($run, '$25.50')
    && $run['result']->get_error_code() === 'partial_refund_not_supported' && $run['calls'] === array());

$hundred = array('total' => '100.00', 'kept' => kept('100.00'), 'read' => array(200, payment(array('amount' => array('value' => '100.00', 'currency' => 'USD'),
    'capturedAmount' => array('value' => '100.00', 'currency' => 'USD')))));
$run = refund_order($settings, '99.99', array(201, refund('succeeded')), $hundred);
check('99.99 of a capture of 100.00: compared to the cent, a partial amount, refused before any call', $run['result'] instanceof WP_Error
    && $run['result']->get_error_code() === 'partial_refund_not_supported' && $run['calls'] === array());

$run = refund_order($settings, '25.00', array(201, refund('succeeded')));
check('25.00 of 25.50: refused', refused_with($run, '$25.50') && $run['calls'] === array());

$run = refund_order($settings, '25.5', array(201, refund('succeeded')));
check('25.5 of 25.50: the whole amount', $run['result'] === true);

foreach (array('25.505', '10.001', '9.999', '-25.50', 'abc') as $written) {
    $run = refund_order($settings, $written, array(201, refund('succeeded')));
    check("an amount written \"$written\", no amount of whole cents: refused before anything is asked", $run['result'] instanceof WP_Error
        && $run['result']->get_error_code() === 'refund_amount_invalid' && $run['calls'] === array());
}

$twenty = array('kept' => kept('20.00'), 'read' => array(200, payment(array('capturedAmount' => array('value' => '20.00', 'currency' => 'USD')))));
$run = refund_order($settings, '20.00', array(201, refund('succeeded', array('amount' => array('value' => '20.00', 'currency' => 'USD')))), $twenty);
check('a capture of 20.00 on an order of 25.50: 20.00 is its whole amount, refunded, and the note says 20.00', $run['result'] === true
    && preg_grep('/^42 add_order_note Refunded 20\.00 USD through PaymentHood/', $run['changes']) !== array());

$run = refund_order($settings, '25.50', array(201, refund('succeeded')), $twenty);
check('and the order\'s 25.50 is refused before any call, naming the 20.00 captured', refused_with($run, '$20.00') && $run['calls'] === array());

$run = refund_order($settings, '10.00', array(201, refund('succeeded')), array('kept' => array()));
check('an order paid before its capture was kept: the amount compared with PaymentHood\'s capture, read first', refused_with($run, '$25.50')
    && $run['calls'] === array('GET ' . PAYMENT_READ));

$run = refund_order($settings, '25.50', array(201, refund('succeeded')), array('kept' => array()));
check('and its whole capture refunded', $run['result'] === true);

// ---------------------------------------------------------------------------------------------------------------------
section('A yen order: its whole capture, in yen, which have no decimals');

$yen = array('total' => '1234.00', 'currency' => 'JPY', 'kept' => kept('1234', 'JPY'), 'read' => array(200, payment(array(
    'amount' => array('value' => '1234', 'currency' => 'JPY'), 'capturedAmount' => array('value' => '1234', 'currency' => 'JPY')))));
$yenRefund = refund('succeeded', array('amount' => array('value' => '1234', 'currency' => 'JPY')));

foreach (array('"1234"' => '1234', '"1234.00" (a shop of two decimals)' => '1234.00', 'no amount (the whole payment)' => null) as $what => $written) {
    $run = refund_order($settings, $written, array(201, $yenRefund), $yen);
    check("$what of a capture of 1234 yen: refunded, PaymentHood's \"1234\" read as the whole capture, the note says 1234 JPY", $run['result'] === true
        && $run['calls'] === $sent && array_keys(refund_post($run)['body'] ?? array()) === array('referenceId', 'reason')
        && preg_grep('/^42 add_order_note Refunded 1234 JPY through PaymentHood \(refund 06ABQ5R2PZK8M1TD\)\.$/', $run['changes']) !== array());
}

$run = refund_order($settings, '1000', array(201, $yenRefund), $yen);
check('a part of it (1000 of 1234 yen): refused with the whole amount to enter in yen, "¥1,234", before any call', refused_with($run, '¥1,234.')
    && !refused_with($run, '1,234.00') && $run['result']->get_error_code() === 'partial_refund_not_supported' && $run['calls'] === array());

foreach (array('1234.5', '1233.99', '0.5') as $written) {
    $run = refund_order($settings, $written, array(201, $yenRefund), $yen);
    check("an amount written \"$written\" of a yen order: no amount of yen, refused before anything is asked, as JPY takes no decimals",
        $run['result'] instanceof WP_Error && $run['result']->get_error_code() === 'refund_amount_invalid' && refused_with($run, 'JPY takes no decimals')
        && $run['calls'] === array());
}

$run = refund_order($settings, '1234', array(201, $yenRefund), array('kept' => kept('1234.00', 'JPY')) + $yen);
check('a capture kept as "1234.00" of JPY (as earlier versions kept every currency with two decimals): the same 1234 yen, refunded', $run['result'] === true);

$run = refund_order($settings, '1234', array(201, $yenRefund), array('kept' => array()) + $yen);
check('a yen order paid before its capture was kept: compared with PaymentHood\'s "1234", refunded', $run['result'] === true && $run['calls'] === $sent);

$run = refund_order($settings, '1234', array(201, refund('succeeded', array('amount' => array('value' => '12.34', 'currency' => 'JPY')))), $yen);
check('a refund answered as "12.34" JPY: no refund of the capture, the outcome not known, the next try sends it again',
    $run['result'] instanceof WP_Error && $run['result']->get_error_code() === 'paymenthood_refund_unknown');

$kwd = array('total' => '12.345', 'currency' => 'KWD', 'kept' => kept('12.345', 'KWD'), 'read' => array(200, payment(array(
    'amount' => array('value' => '12.345', 'currency' => 'KWD'), 'capturedAmount' => array('value' => '12.345', 'currency' => 'KWD')))));
$run = refund_order($settings, '12.345', array(201, refund('succeeded', array('amount' => array('value' => '12.345', 'currency' => 'KWD')))), $kwd);
check('a dinar order of 12.345 (three decimals): refunded whole, the note says 12.345 KWD', $run['result'] === true
    && preg_grep('/^42 add_order_note Refunded 12\.345 KWD through PaymentHood/', $run['changes']) !== array());
$run = refund_order($settings, '12.3456', array(201, refund('succeeded')), $kwd);
check('and 12.3456 of it refused, as KWD takes 3 decimals at most', refused_with($run, 'KWD takes 3 decimals at most') && $run['calls'] === array());

$run = refund_order($settings, '1234', array(201, $yenRefund), array('currency' => 'USD') + $yen);
check('an order whose currency was edited since its capture (yen kept, the order in USD now): refused as not refundable, before any'
    . ' amount is weighed or anything asked', $run['result'] instanceof WP_Error
    && $run['result']->get_error_code() === 'paymenthood_refund_paymentNotRefundable' && $run['calls'] === array());

// ---------------------------------------------------------------------------------------------------------------------
section('The payment read from PaymentHood, to check it is the order\'s, captured as kept');

foreach (array(
    'no captured amount'            => payment(array('capturedAmount' => null)),
    'a capture in another currency' => payment(array('capturedAmount' => array('value' => '25.50', 'currency' => 'EUR'))),
) as $what => $read) {
    $run = refund_order($settings, '25.50', array(201, refund('succeeded')), array('read' => array(200, $read)));
    check("a payment with $what: refused as not captured, no refund sent", refused_with($run, 'not captured')
        && $run['calls'] === array('GET ' . PAYMENT_READ));
}

$run = refund_order($settings, '25.50', array(201, refund('succeeded')), array('read' => array(200, payment(array('capturedAmount' => array('value' => '20.00', 'currency' => 'USD'))))));
check('a capture PaymentHood tells otherwise than the one kept: nothing refunded, the admin told to check it', refused_with($run, 'not the one the order was paid by')
    && $run['calls'] === array('GET ' . PAYMENT_READ));

$run = refund_order($settings, '25.50', array(201, refund('succeeded')), array('read' => array(200, payment(array('referenceId' => '43')))));
check('a payment that names another order: nothing refunded', refused_with($run, 'names another order') && $run['calls'] === array('GET ' . PAYMENT_READ));

$run = refund_order($settings, '25.50', array(201, refund('succeeded')), array('read' => array(200, payment(array('capturedAmount' => array('value' => 'abc', 'currency' => 'USD'))))));
check('a captured amount that does not read as money: try again, no refund sent', refused_with($run, 'Try again') && $run['calls'] === array('GET ' . PAYMENT_READ));

$run = refund_order($settings, '25.50', array(201, refund('succeeded')), array('read' => array(0, '')));
check('the payment not read: try again, no refund sent', refused_with($run, 'Try again') && $run['calls'] === array('GET ' . PAYMENT_READ));

$run = refund_order($settings, '25.50', array(201, refund('succeeded')), array('read' => array(500, problem(500, 'internalError'))));
check('a fault of PaymentHood at the read: try again, no refund sent', refused_with($run, 'Try again') && $run['calls'] === array('GET ' . PAYMENT_READ));

$run = refund_order($settings, '25.50', array(201, refund('succeeded')), array('read' => array(400, problem(400, 'appInactive', 'App is not active.'))));
check('a refusal at the read (an inactive project): said in its own words, no refund sent', refused_with($run, 'inactive')
    && $run['calls'] === array('GET ' . PAYMENT_READ));

$run = refund_order(array_diff_key($settings, array('sandbox_subscribed' => true)), '25.50', array(201, refund('succeeded')));
check('an order of an app whose events are not subscribed: refunded all the same', $run['result'] === true && $run['calls'] === $sent);

// ---------------------------------------------------------------------------------------------------------------------
section('Refunds the store cannot send');

$run = refund_order($settings, '25.50', array(201, refund('succeeded')), array('meta' => array('_payment_service_payment_id' => '')));
check('an order with no PaymentHood payment: refused, no call', $run['result'] instanceof WP_Error && $run['calls'] === array());

$run = refund_order($settings, '25.50', array(201, refund('succeeded')), array('meta' => array('_paymenthood_app_id' => 'anotherapp')));
check('an order paid through an app the store is no longer connected to: refused, no call', refused_with($run, 'not connected')
    && $run['calls'] === array());

$gateway = store($settings);
World::$orders[42] = new WC_Order(42, 'processing', 'paymenthood', array('meta' => binding()));
World::answer('GET', PAYMENT_READ, 200, payment());
World::$transients['paymenthood_refund_lock_42'] = 1;
$result = $gateway->process_refund(42, '25.50', '');
check('a refund of the order already in progress: refused, no refund sent', $result instanceof WP_Error
    && $result->get_error_code() === 'refund_in_progress' && World::$httpCalls === array('GET ' . PAYMENT_READ));

// ---------------------------------------------------------------------------------------------------------------------
section('A refund that waits for a person\'s approval is no refund yet');

$run = refund_order($settings, '25.50', array(202, refund('awaitingApproval')));
check('202 awaitingApproval: an error, so WooCommerce records no refund, saying a person approves it in the console',
    refused_with($run, 'approval') && refused_with($run, 'Shops page') && $run['result']->get_error_code() === 'paymenthood_refund_awaiting_approval');
check('and the order notes the refund that waits', preg_grep('/^42 add_order_note PaymentHood holds the refund of 25\.50 USD \(refund 06ABQ5R2PZK8M1TD\)/', $run['changes']) !== array());

$run = refund_order($settings, '25.50', array(200, refund('awaitingApproval')));
check('the same refund sent again while it waits (200 awaitingApproval): still no refund', refused_with($run, 'approval'));

$run = refund_order($settings, '25.50', array(202, array('status' => 'awaitingApproval', 'amount' => array('value' => '25.50', 'currency' => 'USD'))));
check('202 awaitingApproval with no refund id: still a refund that waits, the note naming the try\'s reference', refused_with($run, 'approval')
    && preg_grep('/^42 add_order_note PaymentHood holds the refund of 25\.50 USD \(refund order-42-refund-[0-9a-f]{8}\)/', $run['changes']) !== array());

// ---------------------------------------------------------------------------------------------------------------------
section('Each try has its own reference, but one whose outcome was not heard leaves it, with its reason, to the next');

/** Two tries to refund order 42, the refund answered in turn as $first and $second: results, references and reasons sent. */
function two_tries(array $settings, array $first, array $second, string $second_reason = ''): array
{
    $gateway = store($settings);
    World::$orders[42] = new WC_Order(42, 'processing', 'paymenthood', array('meta' => binding()));
    World::answer('GET', PAYMENT_READ, 200, payment());
    World::answer('POST', REFUNDS, $first[0], $first[1]);
    World::answer('POST', REFUNDS, $second[0], $second[1]);
    $results = array($gateway->process_refund(42, '25.50', 'Damaged'), $gateway->process_refund(42, '25.50', $second_reason));
    $posts = array_values(array_filter(World::$requests, static function (array $request): bool {
        return $request['method'] === 'POST';
    }));

    return array(
        'results'    => $results,
        'references' => array_map(static function (array $request): string {
            return (string) ($request['body']['referenceId'] ?? '');
        }, $posts),
        'reasons'    => array_map(static function (array $request): string {
            return (string) ($request['body']['reason'] ?? '');
        }, $posts),
        'kept'       => World::$orders[42]->get_meta('_paymenthood_refund_reference'),
        'notes'      => array_values(preg_grep('/^42 add_order_note /', World::$orderChanges)),
    );
}

$tries = two_tries($settings, array(200, refund('failed', array('failureReason' => 'The provider refused the refund.'))), array(201, refund('succeeded')));
check('a try that failed, then another: two references, and the second refunds', $tries['results'][0] instanceof WP_Error
    && $tries['results'][1] === true && count($tries['references']) === 2 && $tries['references'][0] !== $tries['references'][1]);

$tries = two_tries($settings, array(409, problem(409, 'refundOnItsWay')), array(409, problem(409, 'alreadyRefunded')));
check('a try refused (409), then another: two references, each refused for what PaymentHood says', $tries['references'][0] !== $tries['references'][1]
    && refused_with(array('result' => $tries['results'][1]), 'refunded already'));

foreach (array(
    'no answer'                                          => array(0, ''),
    'a fault of PaymentHood (500)'                       => array(500, problem(500, 'internalError')),
    'an answer that is no JSON object'                   => array(201, 'Created'),
    'a JSON answer with no refund\'s status'             => array(201, array('refundId' => '06ABQ5R2PZK8M1TD')),
    'a 202 with nothing'                                 => array(202, '{}'),
    'a 202 that waits, with no amount'                   => array(202, array('status' => 'awaitingApproval')),
    'a 202 that says succeeded'                          => array(202, refund('succeeded')),
    'a 201 that says awaitingApproval'                   => array(201, refund('awaitingApproval')),
    'a 201 that says failed'                             => array(201, refund('failed')),
    'a status this version does not know'                => array(200, refund('reversed')),
    'a refund of another amount'                         => array(201, refund('succeeded', array('amount' => array('value' => '20.00', 'currency' => 'USD')))),
    'a refund in another currency'                       => array(201, refund('succeeded', array('amount' => array('value' => '25.50', 'currency' => 'EUR')))),
) as $what => $unheard) {
    $tries = two_tries($settings, $unheard, array(201, refund('succeeded')), 'Another reason the admin typed');
    check("a try answered with $what, then another: the same reference and the same reason sent again, and the refund done",
        $tries['results'][0] instanceof WP_Error && $tries['results'][1] === true && count($tries['references']) === 2
        && $tries['references'][0] === $tries['references'][1] && $tries['reasons'][0] === $tries['reasons'][1]
        && $tries['reasons'][1] === 'Refund for order #42 issued from WooCommerce. Damaged' && $tries['kept'] === '');
}

$tries = two_tries($settings, array(201, refund('succeeded')), array(200, refund('succeeded')));
check('the same refund answered twice: one note of it', count(preg_grep('/Refunded 25\.50 USD through PaymentHood/', $tries['notes'])) === 1);

$run = refund_order($settings, '25.50', array(201, refund('succeeded')), array('failNotes' => true));
check('a refund whose note WooCommerce did not add: refunded all the same, and the log says so', $run['result'] === true
    && count(preg_grep('/note could not be added/', log_lines())) === 1);

// ---------------------------------------------------------------------------------------------------------------------
section('A refund PaymentHood refuses or ended otherwise: the admin is told why, and WooCommerce records none');

foreach (array(
    'alreadyRefunded'        => 'refunded already',
    'paymentNotRefundable'   => 'not captured',
    'refundOnItsWay'         => 'on its way',
    'refundAwaitingApproval' => 'waits for a person',
    'refundOutcomeUnknown'   => 'lost at its provider',
) as $code => $words) {
    $run = refund_order($settings, '25.50', array(409, problem(409, $code, 'A refund conflict.')));
    check("409 {$code}: \"…{$words}…\"", refused_with($run, $words) && $run['result']->get_error_code() === 'paymenthood_refund_' . $code);
}

$run = refund_order($settings, '25.50', array(403, problem(403, 'forbidden')));
check('403 forbidden: turn on "Refund payments" for the shop in the console', refused_with($run, 'Refund payments'));

$run = refund_order($settings, '25.50', array(400, problem(400, 'providerCapability', 'PaymentProvider does not support Refund.')));
check('400 providerCapability: refund at the provider, then Mark as refund in the console', refused_with($run, 'at the provider')
    && refused_with($run, 'Mark as refund'));

$run = refund_order($settings, '25.50', array(400, problem(400, 'appInactive', 'App is not active.')));
check('400 appInactive: the project is inactive, so its key takes no refund', refused_with($run, 'inactive'));

$run = refund_order($settings, '25.50', array(400, problem(400, 'maxThresholdRefundCountDaily', 'Only 3 payment can refund daily. Please try another day.')));
check('a refusal this version has no words for: its HTTP status, code and trace id, never PaymentHood\'s detail',
    refused_with($run, 'HTTP 400, code maxThresholdRefundCountDaily, trace 00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01')
    && !refused_with($run, 'Please try another day'));

$run = refund_order($settings, '25.50', array(500, problem(500, 'internalError', 'Its trace id names it in PaymentHood\'s log.')));
check('a fault of PaymentHood: try again, with the HTTP status, code and trace id', refused_with($run, 'could not answer the refund (HTTP 500, code internalError, trace 00-')
    && !refused_with($run, 'names it in'));

$run = refund_order($settings, '25.50', array(0, ''));
check('PaymentHood not reached: try again, as the refund is made once whatever the tries', refused_with($run, 'could not be reached')
    && !isset($run['transients']['paymenthood_refund_lock_42']));

$run = refund_order($settings, '25.50', array(200, refund('failed', array('failureReason' => 'The provider refused the refund.'))));
check('a try answered failed (200 failed): no refund, and PaymentHood\'s reason not shown raw', refused_with($run, 'did not go through')
    && !refused_with($run, 'The provider refused the refund.'));

$run = refund_order($settings, '25.50', array(200, refund('rejected')));
check('rejected by a person in the console (200 rejected): no refund', refused_with($run, 'rejected'));

$run = refund_order($settings, '25.50', array(200, refund('unknown')));
check('an outcome lost at the provider (200 unknown): no refund, check it at the provider', refused_with($run, 'lost at its provider'));

// ---------------------------------------------------------------------------------------------------------------------
section('Refunded already: a whole refund of the capture that went through is the refund WooCommerce records');

/** A refund answered 409 alreadyRefunded, the payment captured as $captured and its refunds listed as $listed. */
function refunded_already(array $settings, array $listed, array $captured = array('value' => '25.50', 'currency' => 'USD')): array
{
    $gateway = store($settings);
    World::$orders[42] = new WC_Order(42, 'processing', 'paymenthood', array('meta' => binding()));
    World::answer('GET', PAYMENT_READ, 200, payment(array('capturedAmount' => $captured)));
    World::answer('POST', REFUNDS, 409, problem(409, 'alreadyRefunded', 'The payment is refunded already.'));
    World::answer('GET', REFUNDS, $listed[0], $listed[1]);

    return array('result' => $gateway->process_refund(42, $captured['value'], ''), 'calls' => World::$httpCalls, 'changes' => World::$orderChanges);
}

$run = refunded_already($settings, array(200, array(refund('failed'), refund('succeeded', array('refundId' => '06ABQ5R2PZK8M1TE')))));
check('a whole refund that succeeded among the payment\'s refunds: true, and the order notes it with its id', $run['result'] === true
    && $run['calls'] === array('GET ' . PAYMENT_READ, 'POST ' . REFUNDS, 'GET ' . REFUNDS)
    && preg_grep('/^42 add_order_note Refunded 25\.50 USD through PaymentHood \(refund 06ABQ5R2PZK8M1TE\)\.$/', $run['changes']) !== array());

$run = refunded_already($settings, array(200, array(refund('succeeded', array('amount' => array('value' => '20.00', 'currency' => 'USD'))))),
    array('value' => '20.00', 'currency' => 'USD'));
check('a capture of 20.00 refunded whole (20.00): true, measured by the capture and not the order\'s total', $run['result'] === true);

$run = refunded_already($settings, array(200, array(refund('succeeded', array('amount' => array('value' => '10.00', 'currency' => 'USD'))))));
check('only a part refunded: no refund recorded, the admin told it is refunded already', refused_with($run, 'refunded already'));

$run = refunded_already($settings, array(200, array(refund('succeeded', array('amount' => array('value' => '26.00', 'currency' => 'USD'))))));
check('a refund of more than the capture: not the one sent, no refund recorded', refused_with($run, 'refunded already'));

$run = refunded_already($settings, array(200, array(refund('pending'))));
check('a refund still pending: no refund recorded', refused_with($run, 'refunded already'));

$run = refunded_already($settings, array(0, ''));
check('the refunds not listed: no refund recorded', refused_with($run, 'refunded already'));

$found = secrets_in($logLines, array($settings['sandbox_token'], $settings['live_token']));
check(sprintf('no log line holds a key (%d lines)', count($logLines)) . ($found === array() ? '' : ': found a key'),
    $found === array() && count($logLines) >= 10);

$found = secrets_in($logLines, array('Please try another day', 'does not support Refund', 'names it in PaymentHood', 'refunded already.'));
check('no log line holds a problem\'s detail, which is PaymentHood\'s text' . ($found === array() ? '' : ': found ' . implode(', ', $found)),
    $found === array());

// ---------------------------------------------------------------------------------------------------------------------
section('No refund notice on an order\'s page for a user who may not edit the order');

// 1.1.0 told any back-office user on an order's page whether its payment could be refunded, through an admin notice of
// its own; 1.2.0 took it away. The plugin's one admin notice is its settings page's, and its order card is WooCommerce's
// order screen's, which WooCommerce opens only to a user who may edit that order.
// the hooks one gateway adds, as World keeps every gateway's of the run
store($settings);
$added = count(World::$hooks);
new PaymentHood_Gateway();
$hooks = array_count_values(array_slice(World::$hooks, $added));
World::$orders[42] = new WC_Order(42, 'processing', 'paymenthood', binding() + kept() + array('_paymenthood_provider_name' => 'Stripe'));
$notices = '';

foreach (array(array('post' => '42'), array('page' => 'wc-orders', 'action' => 'edit', 'id' => '42')) as $query) {
    World::$userId = 9;
    World::$userCanManage = false;
    $_GET = add_magic_quotes($query);
    ob_start();
    (new PaymentHood_Gateway())->render_admin_notices();
    $notices .= (string) ob_get_clean();
}

check('a gateway adds one admin notice, and no order screen\'s notice of a refund', ($hooks['admin_notices'] ?? 0) === 1
    && !method_exists('PaymentHood_Gateway', 'render_manual_refund_admin_notice'));
check('on an order\'s page (classic and HPOS), a user who may not edit orders is shown nothing', $notices === '');

finish();
