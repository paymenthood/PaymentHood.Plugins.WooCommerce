<?php
// Plain-PHP checks for the signature of the events PaymentHood sends (Standard Webhooks), for the handler that takes
// them, and for the addresses by which a request reaches the plugin. No WordPress needed:
//   php tests/webhook-signature-check.php
// Exits 1 when an expectation fails.
//
// The verifier, PaymentHood_Webhook_Signature, is checked as it is. The handler is checked in this process, as
// WordPress hands it a request ($_SERVER slashed, the raw body), with WordPress and WooCommerce replaced by the
// stand-ins in tests/support/fake-wordpress.php: so these check the plugin's own decisions, and not what WordPress and
// WooCommerce do around them.

use PaymentHoodChecks\World;

require __DIR__ . '/support/check-kit.php';

/** What PaymentHood sends in webhook-signature, computed here on its own: "v1," and the base64 of the HMAC-SHA256. */
function sign(string $key, string $id, string $timestamp, string $body): string
{
    return 'v1,' . base64_encode(hash_hmac('sha256', $id . '.' . $timestamp . '.' . $body, $key, true));
}

const SPEC_SECRET    = 'whsec_MfKQ9r8GKYqrTwjUPD8ILPZIo2LaLaSw';
const SPEC_ID        = 'msg_p5jXN8AQM9LWM0D4loKWxJek';
const SPEC_TIMESTAMP = '1614265330';
const SPEC_BODY      = '{"test": 2432232314}';
const SPEC_SIGNATURE = 'v1,g0hM9SsE+OTPJTGt/tmIKtSyZlE3uFJELVlNIOLJ1OE=';
const SPEC_NOW       = 1614265330;

/** The verifier on the specification's example, with some of its headers or its body, secret or clock replaced. */
function verify(array $replaced = array(), ?int &$difference = null): string
{
    $webhook = $replaced + array(
        'body'      => SPEC_BODY,
        'id'        => SPEC_ID,
        'timestamp' => SPEC_TIMESTAMP,
        'signature' => SPEC_SIGNATURE,
        'secret'    => SPEC_SECRET,
        'now'       => SPEC_NOW,
    );

    return PaymentHood_Webhook_Signature::verify($webhook['body'], $webhook['id'], $webhook['timestamp'], $webhook['signature'],
        $webhook['secret'], $webhook['now'], $difference);
}

// ---------------------------------------------------------------------------------------------------------------------
section('The example of the Standard Webhooks specification');

check('its signature is valid', verify() === 'valid');
check('and is the one this check computes on its own', sign(base64_decode('MfKQ9r8GKYqrTwjUPD8ILPZIo2LaLaSw'), SPEC_ID, SPEC_TIMESTAMP,
    SPEC_BODY) === SPEC_SIGNATURE);
check('the same secret without whsec_ gives the same signature', verify(array('secret' => 'MfKQ9r8GKYqrTwjUPD8ILPZIo2LaLaSw')) === 'valid');
check('a body with one byte more is a mismatch', verify(array('body' => SPEC_BODY . ' ')) === 'mismatch');
check('the body decoded and encoded again is a mismatch', verify(array('body' => json_encode(json_decode(SPEC_BODY)))) === 'mismatch');
check('another id is a mismatch', verify(array('id' => 'msg_p5jXN8AQM9LWM0D4loKWxJel')) === 'mismatch');
check('another time, inside the window, is a mismatch', verify(array('timestamp' => '1614265331')) === 'mismatch');
check('another secret is a mismatch', verify(array('secret' => 'whsec_' . base64_encode(random_bytes(32)))) === 'mismatch');
check('an empty secret matches nothing, not even a signature made with an empty key', verify(array(
    'secret'    => '',
    'signature' => sign('', SPEC_ID, SPEC_TIMESTAMP, SPEC_BODY),
)) === 'mismatch');

// ---------------------------------------------------------------------------------------------------------------------
section('The time window: 300 seconds from the store\'s clock, either way');

$difference = null;
check('300 seconds old is inside it', verify(array('now' => SPEC_NOW + 300)) === 'valid');
check('300 seconds ahead is inside it', verify(array('now' => SPEC_NOW - 300)) === 'valid');
check('301 seconds old is outside it, with the clock difference', verify(array('now' => SPEC_NOW + 301), $difference) === 'outside_window'
    && $difference === 301);
check('301 seconds ahead is outside it, with the clock difference', verify(array('now' => SPEC_NOW - 301), $difference) === 'outside_window'
    && $difference === -301);

// ---------------------------------------------------------------------------------------------------------------------
section('Missing and malformed headers');

foreach (array('id', 'timestamp', 'signature') as $part) {
    foreach (array('none' => null, 'an empty one' => '', 'blanks' => '   ') as $what => $value) {
        $difference = 0;
        check("webhook-$part: $what is missing", verify(array($part => $value), $difference) === 'missing' && $difference === null);
    }
}

foreach (array(
    'letters after the digits' => '1614265330a',
    'a minus'                  => '-1614265330',
    'a plus'                   => '+1614265330',
    'a fraction'               => '1614265330.0',
    'a space before it'        => ' 1614265330',
    'a line break after it'    => "1614265330\n",
    '13 digits'                => '1614265330000',
) as $what => $timestamp) {
    $difference = 0;
    check("webhook-timestamp with $what is malformed", verify(array('timestamp' => $timestamp), $difference) === 'malformed'
        && $difference === null);
}

check('webhook-timestamp of 12 digits is read, and is far outside the window', verify(array('timestamp' => '999999999999')) === 'outside_window');

$value = substr(SPEC_SIGNATURE, 3);

foreach (array(
    'no version'                                 => $value,
    '"=" in place of ","'                        => 'v1=' . $value,
    'the form of the older X-...-Signature'      => 't=' . SPEC_TIMESTAMP . ',v1=' . bin2hex((string) base64_decode($value)),
    'an empty v1 entry'                          => 'v1,',
    'a v1 entry without its padding'             => 'v1,' . rtrim($value, '='),
    'a v1 entry too short'                       => 'v1,' . substr($value, 4),
    'a v1 entry that is not base64'              => 'v1,' . str_repeat('!', 43) . '=',
    'a v1 entry in base64url'                    => 'v1,' . strtr($value, '+/', '-_'),
    'V1 in capitals'                             => 'V1,' . $value,
    'only a v2 entry, even with the right value' => 'v2,' . $value,
    'only a v1a entry'                           => 'v1a,' . base64_encode(random_bytes(64)),
) as $what => $signature) {
    check("webhook-signature with $what is malformed", verify(array('signature' => $signature)) === 'malformed');
}

// ---------------------------------------------------------------------------------------------------------------------
section('A signature header with more than one entry');

$wrong      = sign(random_bytes(32), SPEC_ID, SPEC_TIMESTAMP, SPEC_BODY);
$otherWrong = sign(random_bytes(32), SPEC_ID, SPEC_TIMESTAMP, SPEC_BODY);

check('two entries, the second one right: valid', verify(array('signature' => "$wrong " . SPEC_SIGNATURE)) === 'valid');
check('two entries, the first one right: valid', verify(array('signature' => SPEC_SIGNATURE . " $wrong")) === 'valid');
check('two entries, neither right: a mismatch', verify(array('signature' => "$wrong $otherWrong")) === 'mismatch');
check('a v2 entry beside a right v1 entry is ignored', verify(array('signature' => 'v2,' . base64_encode(random_bytes(32)) . ' '
    . SPEC_SIGNATURE)) === 'valid');
check('a v2 entry with the right value does not make a wrong v1 entry valid', verify(array('signature' => "v2,$value $wrong")) === 'mismatch');
check('a v1a entry (an asymmetric signature) beside a right v1 entry is ignored', verify(array('signature' => 'v1a,'
    . base64_encode(random_bytes(64)) . ' ' . SPEC_SIGNATURE)) === 'valid');
check('a malformed v1 entry beside a right one is ignored', verify(array('signature' => 'v1,abc ' . SPEC_SIGNATURE)) === 'valid');
check('entries several spaces apart, with spaces around them', verify(array('signature' => "  $wrong    " . SPEC_SIGNATURE . '  ')) === 'valid');

// ---------------------------------------------------------------------------------------------------------------------
section('The key of a secret, as PaymentHood\'s server reads it (GetStandardKey)');

// 32 bytes whose base64 has "+", "/" and "=", so that their base64url has "-" and "_" and no padding.
$key       = str_repeat("\xfb\xef\xbe\xff\xff\xff", 5) . "\xfb\xef";
$base64    = base64_encode($key);
$base64url = rtrim(strtr($base64, '+/', '-_'), '=');
$signed    = sign($key, SPEC_ID, SPEC_TIMESTAMP, SPEC_BODY);

check('the key\'s base64 has "+", "/" and "=", as the checks below need', strlen($key) === 32 && strpos($base64, '+') !== false
    && strpos($base64, '/') !== false && substr($base64, -1) === '=');

foreach (array(
    'whsec_ and base64'                    => 'whsec_' . $base64,
    'base64 alone'                         => $base64,
    'whsec_ and base64url without padding' => 'whsec_' . $base64url,
    'base64url alone'                      => $base64url,
) as $what => $secret) {
    check("a secret in $what is the bytes it stands for", PaymentHood_Webhook_Signature::get_key($secret) === $key
        && verify(array('secret' => $secret, 'signature' => $signed)) === 'valid');
}

foreach (array(
    'plain text'               => 'a secret, in plain text',
    'whsec_ and plain text'    => 'whsec_not base64!',
    'whsec_ alone'             => 'whsec_',
    'whsec_ and padding alone' => 'whsec_====',
    'whsec_ and one character' => 'whsec_A',
) as $what => $secret) {
    check("a secret in $what is its own text, whsec_ included", PaymentHood_Webhook_Signature::get_key($secret) === $secret
        && verify(array('secret' => $secret, 'signature' => sign($secret, SPEC_ID, SPEC_TIMESTAMP, SPEC_BODY))) === 'valid');
}

check('so a signature made with that text without its whsec_ is a mismatch', verify(array(
    'secret'    => 'whsec_not base64!',
    'signature' => sign('not base64!', SPEC_ID, SPEC_TIMESTAMP, SPEC_BODY),
)) === 'mismatch');

// ---------------------------------------------------------------------------------------------------------------------
section('Reading the headers');

$none = array('id' => null, 'timestamp' => null, 'signature' => null);
$all  = array('id' => 'msg_1', 'timestamp' => '1614265330', 'signature' => 'v1,x');

check('by $_SERVER\'s names', PaymentHood_Webhook_Signature::read_headers(array(
    'HTTP_WEBHOOK_ID'        => 'msg_1',
    'HTTP_WEBHOOK_TIMESTAMP' => '1614265330',
    'HTTP_WEBHOOK_SIGNATURE' => 'v1,x',
), array()) === $all);
check('by getallheaders()\'s, names in any case', PaymentHood_Webhook_Signature::read_headers(array(), array(
    'Webhook-Id'        => 'msg_1',
    'WEBHOOK-TIMESTAMP' => '1614265330',
    'webhook-signature' => 'v1,x',
)) === $all);
check('getallheaders() only for what $_SERVER lacks', PaymentHood_Webhook_Signature::read_headers(array('HTTP_WEBHOOK_ID' => 'msg_1'), array(
    'webhook-id'        => 'msg_2',
    'Webhook-Timestamp' => '1614265330',
    'Webhook-Signature' => 'v1,x',
)) === $all);
check('headers of other names are none of them', PaymentHood_Webhook_Signature::read_headers(array('HTTP_X_WEBHOOK_ID' => 'msg_1'), array(
    'X-Webhook-Signature' => 'v1,x',
    'webhook_timestamp'   => '1614265330',
)) === $none);


// ---------------------------------------------------------------------------------------------------------------------
section('The event handler: the token and the signature of the app the event names');

$settings   = connected_settings();
$live       = array('testmode' => 'no') + $settings;
$sandboxKey = (string) base64_decode(substr($settings['sandbox_webhook_signing_secret'], 6));
$liveKey    = (string) base64_decode(substr($settings['live_webhook_signing_secret'], 6));
$logLines   = array();
$sentValues = array();

/** A CloudEvent of the merchant API v2, as PaymentHood posts it; a type of null leaves it out. */
function event(string $app_id, ?string $type = 'payment.updated', array $data = array('paymentId' => PAYMENT_ID, 'revision' => '639010134724410000')): string
{
    $event = array(
        'specversion'     => '1.0',
        'id'              => '5f0c7f6e-2a8e-4c86-9a8c-0f1d4a0c2f11',
        'source'          => '/v2/apps/' . $app_id,
        'type'            => $type,
        'subject'         => 'payments/' . ($data['paymentId'] ?? ''),
        'time'            => '2026-12-02T09:31:12.4410000Z',
        'datacontenttype' => 'application/json',
        'data'            => $data,
    );

    if ($type === null) {
        unset($event['type']);
    }

    return (string) json_encode($event, JSON_UNESCAPED_SLASHES);
}

/** The headers PaymentHood sends: the app's webhook token, and the signature made with $key, now or at $time. */
function signed(string $token, string $key, string $body, ?int $time = null, string $id = 'msg_6f1f0c2a9b8d4e7fa3c5b1d2e4f60718'): array
{
    $timestamp = (string) ($time ?? time());

    return array(
        'Authorization'     => 'Bearer ' . $token,
        'webhook-id'        => $id,
        'webhook-timestamp' => $timestamp,
        'webhook-signature' => sign($key, $id, $timestamp, $body),
    );
}

/**
 * One event to the store's webhook address, as WordPress hands it to the plugin: $_SERVER slashed, the body read only
 * when the handler asks for it (null where $setup says it is too large). Order 42 is a PaymentHood order on hold,
 * bound to PAYMENT_ID of the sandbox app, unless $setup says otherwise; each app answers that payment as payment()
 * has it, unless $setup's answers say otherwise.
 */
function deliver(array $settings, array $headers, string $body, array $setup = array()): array
{
    global $logLines, $sentValues;

    $gateway = store($settings);
    // An order an earlier delivery left, for the same event again; else a new one
    World::$orders[42] = $setup['order'] ?? new WC_Order(42, $setup['status'] ?? 'on-hold', $setup['method'] ?? 'paymenthood', array(
        'total'          => $setup['total'] ?? '25.50',
        'currency'       => $setup['currency'] ?? 'USD',
        'meta'           => $setup['meta'] ?? binding(),
        'transaction_id' => $setup['transaction_id'] ?? '',
        'date_paid'      => $setup['date_paid'] ?? null,
    ));

    // A store whose WooCommerce reads another id as order 42 (an order-number plugin, say)
    if (isset($setup['alias'])) {
        World::$orders[$setup['alias']] = World::$orders[42];
    }

    foreach (array('sandboxapp', 'liveapp') as $app_id) {
        World::answer('GET', MERCHANT_API . '/v2/apps/' . $app_id . '/payments/' . ($setup['paymentId'] ?? PAYMENT_ID), 200,
            payment($setup['payment'] ?? array()));
    }

    foreach ($setup['answers'] ?? array() as $call => $answer) {
        World::$answers[$call] = array(array($answer[0], is_string($answer[1]) ? $answer[1] : (string) json_encode($answer[1])));
    }

    // The payment's reads in turn: the one that finds the order, then the one under the order's lock
    if (isset($setup['reads'])) {
        World::$answers['GET ' . MERCHANT_API . '/v2/apps/sandboxapp/payments/' . PAYMENT_ID] = array_map(static function (array $read): array {
            return array(200, (string) json_encode(payment($read)));
        }, $setup['reads']);
    }

    World::$paidStatuses = $setup['paidStatuses'] ?? World::$paidStatuses;
    World::$failWrites = $setup['failWrites'] ?? false;
    World::$completeTo = $setup['completeTo'] ?? 'processing';
    World::$completeAnswer = $setup['completeAnswer'] ?? true;
    World::$failNotes = $setup['failNotes'] ?? false;
    World::$failMail = $setup['failMail'] ?? false;
    World::$lockAnswer = array_key_exists('lockAnswer', $setup) ? $setup['lockAnswer'] : '1';
    World::$lockError = $setup['lockError'] ?? World::$lockError;
    World::$failCacheEviction = $setup['failCacheEviction'] ?? false;
    World::$onCall = $setup['onCall'] ?? array();
    World::$onNote = $setup['onNote'] ?? null;
    World::$onOrderRead = $setup['onOrderRead'] ?? array();
    $server = array('REQUEST_METHOD' => 'POST', 'CONTENT_TYPE' => 'application/json');

    foreach ($headers as $name => $value) {
        $server['HTTP_' . strtoupper(str_replace('-', '_', $name))] = $value;
        $sentValues[] = $value;
        $sentValues[] = (string) substr($value, 7);
    }

    // A web server that hands these headers to PHP only through getallheaders()
    if (!empty($setup['headersOnlyInGetallheaders'])) {
        unset($server['HTTP_WEBHOOK_ID'], $server['HTTP_WEBHOOK_TIMESTAMP'], $server['HTTP_WEBHOOK_SIGNATURE']);
    }

    // What WordPress does to $_SERVER on every request, before any plugin reads it
    $_SERVER = add_magic_quotes($server);
    World::$allHeaders = $headers;
    $bodyRead = false;

    [$status, $text] = $gateway->handle_payment_event(static function () use ($body, $setup, &$bodyRead): ?string {
        $bodyRead = true;

        return !empty($setup['tooLarge']) ? null : $body;
    });
    $logLines = array_merge($logLines, log_lines());
    $sentValues[] = $body;

    return array(
        'status'   => $status,
        'body'     => $text,
        'bodyRead' => $bodyRead,
        'did'      => World::report(),
        'requests' => World::$requests,
        'order'    => World::$orders[42],
        'mails'    => World::$mails,
        'cleans'   => World::$cacheCleans,
    );
}

/**
 * The event was taken: its payment read from the app it names with that app's key (to find its order, then again under
 * the order's lock), and order 42 paid with it.
 */
function taken(array $answer, string $app_id, string $key): bool
{
    $read = 'GET ' . MERCHANT_API . '/v2/apps/' . $app_id . '/payments/' . PAYMENT_ID;

    return $answer['status'] === 200 && $answer['body'] === 'OK'
        && $answer['did']['httpCalls'] === array($read, $read)
        && ($answer['requests'][0]['headers']['Authorization'] ?? '') === 'Bearer ' . $key
        && ($answer['requests'][1]['headers']['Authorization'] ?? '') === 'Bearer ' . $key
        && in_array('42 payment_complete ' . PAYMENT_ID, $answer['did']['orderChanges'], true);
}

/** The event was refused before anything of it was acted on: no call, no order read or changed. */
function untouched(array $answer): bool
{
    return $answer['did']['ordersRead'] === array() && $answer['did']['orderChanges'] === array()
        && $answer['did']['httpCalls'] === array();
}

/** The event was refused for its signature with $reason: HTTP 401, nothing acted on, one error line with the reason. */
function refused(array $answer, string $reason): bool
{
    $errors = array_values(array_filter($answer['did']['logs'], static function (array $line): bool {
        return $line['level'] === 'error';
    }));

    return $answer['status'] === 401 && $answer['body'] === 'Invalid webhook signature' && untouched($answer)
        && count($errors) === 1 && ($errors[0]['context']['reason'] ?? '') === $reason;
}

$sandboxEvent = event('sandboxapp');
$liveEvent    = event('liveapp');
$sandboxToken = $settings['sandbox_webhook_token'];
$liveToken    = $settings['live_webhook_token'];

$answer = deliver($settings, signed($sandboxToken, $sandboxKey, $sandboxEvent), $sandboxEvent);
check('a sandbox app\'s event, its token and signature, in sandbox mode: taken, its payment read with the sandbox key and the order paid',
    taken($answer, 'sandboxapp', $settings['sandbox_token']));
check('the order\'s write runs under its named lock, which is given back', count(World::$locks) >= 2
    && strpos(World::$locks[0], 'GET paymenthood_order_') === 0 && strpos((string) end(World::$locks), 'RELEASE paymenthood_order_') === 0);
check('the lock\'s name is of this site\'s database and table prefix, and the order', World::$locks[0] === 'GET paymenthood_order_' . md5('wordpress|wp_42'));

$unsubscribed = array_diff_key($settings, array('sandbox_subscribed' => true));
$answer = deliver($unsubscribed, signed($sandboxToken, $sandboxKey, $sandboxEvent), $sandboxEvent);
check('an app whose events were not subscribed at the connect: its events taken all the same, as its payments go on',
    taken($answer, 'sandboxapp', $settings['sandbox_token']));

$oddToken = 'a1%41b2<b>c3';
$answer = deliver(array('sandbox_webhook_token' => $oddToken) + $settings, array('Authorization' => '  Bearer ' . $oddToken . '  ')
    + signed($oddToken, $sandboxKey, $sandboxEvent), $sandboxEvent);
check('a token is compared as it was sent, trimmed alone, never sanitized', taken($answer, 'sandboxapp', $settings['sandbox_token']));

$answer = deliver($live, signed($sandboxToken, $sandboxKey, $sandboxEvent), $sandboxEvent);
check('the same event in live mode: still taken by the sandbox app it names (a mode switch strands nothing)',
    taken($answer, 'sandboxapp', $settings['sandbox_token']));

$answer = deliver($settings, signed($liveToken, $liveKey, $liveEvent), $liveEvent, array('meta' => binding(PAYMENT_ID, 'liveapp', LIVE_SHOP)));
check('a live app\'s event in sandbox mode: taken by the live app, with the live key', taken($answer, 'liveapp', $settings['live_token']));

$answer = deliver($settings, signed($sandboxToken, $liveKey, $sandboxEvent), $sandboxEvent);
check('a sandbox app\'s event signed with the live shop\'s secret: refused as a mismatch, nothing acted on', refused($answer, 'mismatch'));

$answer = deliver($settings, signed($liveToken, $liveKey, $sandboxEvent), $sandboxEvent);
check('the live app\'s token on an event of the sandbox app: refused for the token, before the signature is looked at',
    $answer['status'] === 401 && $answer['body'] === 'Invalid authorization token' && untouched($answer)
    && count($answer['did']['logs']) === 1 && ($answer['did']['logs'][0]['context']['reason'] ?? '') === 'Invalid authorization token');

$answer = deliver($settings, array('Authorization' => 'Bearer ' . bin2hex(random_bytes(32))) + signed($sandboxToken, $sandboxKey, $sandboxEvent), $sandboxEvent);
check('a token of no app of the store: refused (401) before the body is read, nothing acted on', $answer['status'] === 401
    && $answer['body'] === 'Invalid authorization token' && untouched($answer) && $answer['bodyRead'] === false);

$answer = deliver($settings, array_diff_key(signed($sandboxToken, $sandboxKey, $sandboxEvent), array('Authorization' => true)), $sandboxEvent);
check('no token at all: refused (401) before the body is read', $answer['status'] === 401 && $answer['bodyRead'] === false && untouched($answer));

$answer = deliver($settings, signed($sandboxToken, $sandboxKey, $sandboxEvent), $sandboxEvent, array('tooLarge' => true));
check('a body over 64 KB: refused (413), nothing acted on', $answer['status'] === 413 && untouched($answer));

$answer = deliver($settings, signed($sandboxToken, random_bytes(32), $sandboxEvent), $sandboxEvent);
check('a secret rotated in the console: refused, and the log line says to connect again', refused($answer, 'mismatch')
    && strpos($answer['did']['logs'][0]['message'], 'rotated') !== false
    && strpos($answer['did']['logs'][0]['message'], 'Connect to another project') !== false);

$other = event('sandboxapp', 'payment.updated', array('paymentId' => '06ABQ3Z1M8K2XRWE', 'revision' => '1'));
$answer = deliver($settings, signed($sandboxToken, $sandboxKey, $sandboxEvent), $other);
check('another payment in the body than the signed one: refused, and no payment is read', refused($answer, 'mismatch'));

$answer = deliver($settings, array('Authorization' => 'Bearer ' . $sandboxToken), $sandboxEvent);
check('no signature at all: refused as missing, the log line with its reason and app alone', refused($answer, 'missing')
    && $answer['did']['logs'][0]['context'] === array('source' => 'paymenthood', 'reason' => 'missing', 'environment' => 'sandbox'));

$answer = deliver($settings, array('webhook-timestamp' => 'yesterday') + signed($sandboxToken, $sandboxKey, $sandboxEvent), $sandboxEvent);
check('a time that is not a number: refused as malformed', refused($answer, 'malformed'));

$answer     = deliver($settings, signed($sandboxToken, $sandboxKey, $sandboxEvent, time() - 400), $sandboxEvent);
$difference = $answer['did']['logs'][0]['context']['clock_difference_seconds'] ?? null;
check('signed 400 seconds ago: refused as outside the window, with the clock difference', refused($answer, 'outside_window')
    && is_int($difference) && $difference >= 400 && $difference <= 410);

$answer     = deliver($settings, signed($sandboxToken, $sandboxKey, $sandboxEvent, time() + 400), $sandboxEvent);
$difference = $answer['did']['logs'][0]['context']['clock_difference_seconds'] ?? null;
check('signed 400 seconds ahead: refused as outside the window, the clock difference negative', refused($answer, 'outside_window')
    && is_int($difference) && $difference <= -390 && $difference >= -400);

$headers = signed($sandboxToken, $sandboxKey, $sandboxEvent);
$answer  = deliver($settings, array(
    'Authorization'     => $headers['Authorization'],
    'Webhook-Id'        => $headers['webhook-id'],
    'WEBHOOK-TIMESTAMP' => $headers['webhook-timestamp'],
    'WebHook-Signature' => $headers['webhook-signature'],
), $sandboxEvent);
check('header names in other cases: taken', taken($answer, 'sandboxapp', $settings['sandbox_token']));

$answer = deliver($settings, signed($sandboxToken, $sandboxKey, $sandboxEvent), $sandboxEvent, array('headersOnlyInGetallheaders' => true));
check('headers that reach PHP only through getallheaders(): taken', taken($answer, 'sandboxapp', $settings['sandbox_token']));

$answer = deliver($settings, signed($sandboxToken, $sandboxKey, $sandboxEvent, null, 'msg_"quoted"\\x'), $sandboxEvent);
check('an id with a quote and a backslash, which WordPress slashes in $_SERVER: taken', taken($answer, 'sandboxapp', $settings['sandbox_token']));

$unsigned = array('sandbox_webhook_signing_secret' => '', 'live_webhook_signing_secret' => '') + $settings;
$answer   = deliver($unsigned, signed($sandboxToken, '', $sandboxEvent), $sandboxEvent);
check('a store whose apps hold no signing secret is not connected, and takes no event', $answer['status'] === 401
    && $answer['bodyRead'] === false && untouched($answer));

// ---------------------------------------------------------------------------------------------------------------------
section('The event handler: what an event names');

$test   = event('sandboxapp', 'test', array('shopId' => SANDBOX_SHOP));
$answer = deliver($settings, signed($sandboxToken, $sandboxKey, $test), $test);
check('a test event: 200, and nothing read or changed', $answer['status'] === 200 && untouched($answer));

$unknown = event('sandboxapp', 'payment.archived');
$answer  = deliver($settings, signed($sandboxToken, $sandboxKey, $unknown), $unknown);
check('an event of a type this version does not act on: 200, and nothing read or changed', $answer['status'] === 200 && untouched($answer));

foreach (array('no type' => event('sandboxapp', null), 'an empty type' => event('sandboxapp', '')) as $what => $typeless) {
    $answer = deliver($settings, signed($sandboxToken, $sandboxKey, $typeless), $typeless);
    check("a signed event with $what: 400, nothing acted on", $answer['status'] === 400 && untouched($answer));
}

$foreign = event('anotherapp');
$answer  = deliver($settings, signed($sandboxToken, $sandboxKey, $foreign), $foreign);
check('an event of an app the store is not connected to: 400, nothing acted on', $answer['status'] === 400 && untouched($answer));

$answer = deliver($settings, signed($sandboxToken, $sandboxKey, 'not json'), 'not json');
check('a body that is no event: 400, nothing acted on', $answer['status'] === 400 && untouched($answer));

foreach (array('no payment' => array('revision' => '1'), 'a payment id with a slash' => array('paymentId' => '06ABQ3Z1/M8K2XRWD'),
    'a payment id of 65 characters' => array('paymentId' => str_repeat('A', 65))) as $what => $data) {
    $nameless = event('sandboxapp', 'payment.updated', $data);
    $answer   = deliver($settings, signed($sandboxToken, $sandboxKey, $nameless), $nameless);
    check("an event that names $what: 400, nothing acted on", $answer['status'] === 400 && untouched($answer));
}

$underscored = event('sandboxapp', 'payment.updated', array('paymentId' => 'pay_06AB-Q3Z1'));
$answer      = deliver($settings, signed($sandboxToken, $sandboxKey, $underscored), $underscored, array(
    'paymentId' => 'pay_06AB-Q3Z1',
    'payment'   => array('paymentId' => 'pay_06AB-Q3Z1'),
    'meta'      => binding('pay_06AB-Q3Z1'),
));
check('a payment id of letters, digits, "_" and "-": one rule everywhere, and the payment is taken', $answer['status'] === 200
    && $answer['did']['httpCalls'] === array_fill(0, 2, 'GET ' . MERCHANT_API . '/v2/apps/sandboxapp/payments/pay_06AB-Q3Z1')
    && $answer['order']->get_status() === 'processing');

$paymentUrl = 'GET ' . MERCHANT_API . '/v2/apps/sandboxapp/payments/' . PAYMENT_ID;

foreach (array(
    'a reference that is not digits'       => array('order-42', array()),
    'a reference with a leading zero'      => array('042', array()),
    'a reference with a space'             => array('42 ', array()),
    'a reference with a plus'              => array('+42', array()),
    'an empty reference'                   => array('', array()),
    'a reference of no order of the store' => array('43', array('43')),
) as $what => [$reference, $read]) {
    $answer = deliver($settings, signed($sandboxToken, $sandboxKey, $sandboxEvent), $sandboxEvent, array(
        'payment' => array('referenceId' => $reference),
    ));
    check("a payment with $what: 404, and no order changed", $answer['status'] === 404 && $answer['did']['ordersRead'] === $read
        && $answer['did']['orderChanges'] === array());
}

$answer = deliver($settings, signed($sandboxToken, $sandboxKey, $sandboxEvent), $sandboxEvent, array('method' => 'cod'));
check('a payment whose order another gateway took: 404, and the order unchanged', $answer['status'] === 404
    && $answer['did']['orderChanges'] === array());

$answer = deliver($settings, signed($sandboxToken, $sandboxKey, $sandboxEvent), $sandboxEvent, array(
    'payment' => array('referenceId' => '43'),
    'alias'   => '43',
));
check('a reference WooCommerce reads as another order (its id is not the reference): 404, that order unchanged', $answer['status'] === 404
    && $answer['did']['orderChanges'] === array());

$answer = deliver($settings, signed($sandboxToken, $sandboxKey, $sandboxEvent), $sandboxEvent, array(
    'answers' => array($paymentUrl => array(404, problem(404, 'notFound'))),
));
check('a payment PaymentHood does not have for the app: 404 (it can never be taken)', $answer['status'] === 404
    && $answer['did']['ordersRead'] === array());

foreach (array('answers 500' => array(500, problem(500, 'internalError')), 'cannot be reached' => array(0, '')) as $what => $reply) {
    $answer = deliver($settings, signed($sandboxToken, $sandboxKey, $sandboxEvent), $sandboxEvent, array('answers' => array($paymentUrl => $reply)));
    check("a payment read while PaymentHood $what: 503, which PaymentHood sends again", $answer['status'] === 503
        && $answer['did']['ordersRead'] === array());
}

foreach (array(
    'a body that is no JSON object'     => array(200, '<html>maintenance</html>'),
    'another payment than the one asked' => array(200, payment(array('paymentId' => '06ABQ3Z1M8K2XRWE'))),
    'a payment with no status'          => array(200, payment(array('status' => null))),
) as $what => $reply) {
    $answer = deliver($settings, signed($sandboxToken, $sandboxKey, $sandboxEvent), $sandboxEvent, array('answers' => array($paymentUrl => $reply)));
    check("PaymentHood answering the payment's read with $what: 502, no order changed", $answer['status'] === 502
        && $answer['did']['orderChanges'] === array());
}

$answer = deliver($settings, signed($sandboxToken, $sandboxKey, $sandboxEvent), $sandboxEvent, array('meta' => array()));
check('an order not bound to its payment yet: 503 (PaymentHood sends it again), and the order unchanged', $answer['status'] === 503
    && $answer['did']['orderChanges'] === array());

foreach (array(
    'another payment'                       => binding('06ABQ3Z1M8K2XRWE', 'liveapp', LIVE_SHOP),
    'this payment of another app'          => binding(PAYMENT_ID, 'liveapp', LIVE_SHOP),
    'this payment of another shop of the app' => binding(PAYMENT_ID, 'sandboxapp', '7d0e1f2a-3b4c-4d5e-8f60-718293a4b5c6'),
) as $what => $meta) {
    $answer = deliver($settings, signed($sandboxToken, $sandboxKey, $sandboxEvent), $sandboxEvent, array('meta' => $meta));
    $warned = array_filter($answer['did']['logs'], static function (array $line): bool {
        return $line['level'] === 'warning' && strpos($line['message'], 'bound to another payment, app or shop') !== false;
    });
    check("an order bound to $what than the event's: 200, the order unchanged, and the log says so", $answer['status'] === 200
        && $answer['did']['orderChanges'] === array() && count($warned) === 1);
}

$answer = deliver($settings, signed($sandboxToken, $sandboxKey, $sandboxEvent), $sandboxEvent, array(
    'reads' => array(array('status' => 'created', 'readyForFulfillment' => false), array()),
));
check('the payment read again under the order\'s lock is the one acted on (an older read never wins)', $answer['status'] === 200
    && in_array('42 payment_complete ' . PAYMENT_ID, $answer['did']['orderChanges'], true) && in_array(42, $answer['cleans'], true));

$answer = deliver($settings, signed($sandboxToken, $sandboxKey, $sandboxEvent), $sandboxEvent, array(
    'reads' => array(array(), array('referenceId' => '43')),
));
check('a payment that names another order when read again: 422, the order unchanged', $answer['status'] === 422
    && preg_grep('/^42 (payment_complete|update_status)/', $answer['did']['orderChanges']) === array());

// ---------------------------------------------------------------------------------------------------------------------
section('The event handler: the payment\'s state on its order');

/** Order 42 after an event of the sandbox app whose payment has these fields. */
function after(array $payment, string $status = 'on-hold', array $setup = array()): array
{
    global $settings, $sandboxKey;

    $event = event('sandboxapp');

    return deliver($settings, signed($settings['sandbox_webhook_token'], $sandboxKey, $event), $event,
        array('payment' => $payment, 'status' => $status) + $setup);
}

/** The order's status changes, as the plugin made them. */
function status_changes(array $answer): array
{
    return array_values(array_filter($answer['did']['orderChanges'], static function (string $change): bool {
        return preg_match('/^42 (payment_complete|update_status|set_transaction_id)/', $change) === 1;
    }));
}

/** The notes the plugin added to order 42. */
function notes(array $answer): array
{
    return array_values(preg_grep('/^42 add_order_note /', $answer['did']['orderChanges']));
}

$answer = after(array());
$order  = $answer['order'];
check('captured and ready to fulfil: paid once, the payment\'s id its transaction id', $answer['status'] === 200
    && status_changes($answer) === array('42 payment_complete ' . PAYMENT_ID) && $order->get_status() === 'processing'
    && $order->get_transaction_id() === PAYMENT_ID);
check('with PaymentHood\'s fees and the gateway on the order', $order->get_meta('_app_fee') === 0.25
    && $order->get_meta('_provider_fee') === 1.04 && $order->get_meta('_net_amount') === 24.21
    && $order->get_meta('_paymenthood_provider_name') === 'Stripe');
check('and the capture it is paid by kept on it, which its refund takes back', $order->get_meta('_paymenthood_captured_amount') === '25.50'
    && $order->get_meta('_paymenthood_captured_currency') === 'USD');

$answer = after(array(), 'processing');
check('an order paid by hand, with no transaction id: the payment\'s id recorded with a note, its completion not run again',
    status_changes($answer) === array('42 set_transaction_id ' . PAYMENT_ID) && count(notes($answer)) === 1);

$answer = after(array(), 'completed');
check('a completed order stays completed, its completion not run again', status_changes($answer) === array('42 set_transaction_id ' . PAYMENT_ID)
    && $answer['order']->get_status() === 'completed');

$answer = after(array(), 'processing', array('transaction_id' => PAYMENT_ID));
check('an order paid by hand that has its transaction id already: unchanged', status_changes($answer) === array() && notes($answer) === array());

$answer = after(array('capturedAmount' => array('value' => '20.00', 'currency' => 'USD')), 'pending');
check('a capture short of the order\'s total: not paid, on hold with a note', status_changes($answer) === array('42 update_status on-hold')
    && count(preg_grep('/does not cover/', notes($answer))) === 1);

$answer = after(array('capturedAmount' => array('value' => '25.50', 'currency' => 'EUR')));
check('a capture in another currency: not paid, a note on the order kept on hold', status_changes($answer) === array()
    && count(preg_grep('/does not cover/', notes($answer))) === 1);

$answer = after(array('capturedAmount' => array('value' => '26.00', 'currency' => 'USD')));
check('a capture above the order\'s total: paid', status_changes($answer) === array('42 payment_complete ' . PAYMENT_ID));

$answer = after(array('refundedAmount' => array('value' => '25.50', 'currency' => 'USD'), 'readyForFulfillment' => false), 'completed');
check('captured and refunded whole: refunded, from completed too', status_changes($answer) === array('42 update_status refunded'));

// A yen order: PaymentHood writes yen with no decimals ("1234"), the order keeps two ("1234.00")
$yenOrder = array('total' => '1234.00', 'currency' => 'JPY');
$yenPaid = array('amount' => array('value' => '1234', 'currency' => 'JPY'), 'capturedAmount' => array('value' => '1234', 'currency' => 'JPY'),
    'fees' => array('appFee' => array('value' => '12', 'currency' => 'JPY'), 'providerFee' => array('value' => '50', 'currency' => 'JPY'),
        'net' => array('value' => '1172', 'currency' => 'JPY'), 'isProviderFeeActual' => false));

$answer = after($yenPaid, 'on-hold', $yenOrder);
$order  = $answer['order'];
check('a yen order of 1234.00 captured as "1234" JPY: paid once, the capture kept as "1234" JPY, its fees in yen', $answer['status'] === 200
    && status_changes($answer) === array('42 payment_complete ' . PAYMENT_ID) && $order->get_status() === 'processing'
    && $order->get_meta('_paymenthood_captured_amount') === '1234' && $order->get_meta('_paymenthood_captured_currency') === 'JPY'
    && $order->get_meta('_app_fee') === 12.0 && $order->get_meta('_net_amount') === 1172.0);

$answer = after(array('capturedAmount' => array('value' => '1000', 'currency' => 'JPY')) + $yenPaid, 'pending', $yenOrder);
check('a yen capture short of the order (1000 of 1234): not paid, on hold, the note naming both in yen',
    status_changes($answer) === array('42 update_status on-hold')
    && noted($answer, 'PaymentHood captured 1000 JPY, which does not cover the order’s total of 1234 JPY'));

$answer = after(array('refundedAmount' => array('value' => '234', 'currency' => 'JPY'), 'readyForFulfillment' => false) + $yenPaid, 'processing', $yenOrder);
check('a yen payment refunded in part ("234" of "1234"): a note, the order unchanged', status_changes($answer) === array()
    && noted($answer, 'PaymentHood shows 234 JPY of this payment refunded, a part of it'));

$answer = after(array('refundedAmount' => array('value' => '1234', 'currency' => 'JPY'), 'readyForFulfillment' => false) + $yenPaid, 'completed', $yenOrder);
check('a yen payment refunded whole ("1234"): refunded', status_changes($answer) === array('42 update_status refunded'));

$answer = after(array('capturedAmount' => array('value' => '1234.5', 'currency' => 'JPY')) + $yenPaid, 'on-hold', $yenOrder);
check('a captured amount of yen with a fraction ("1234.5"), no amount of yen: not read as money, nothing paid', status_changes($answer) === array());

$answer = after(array('refundedAmount' => array('value' => '5.00', 'currency' => 'USD'), 'readyForFulfillment' => false), 'processing');
check('a part refunded at the provider: a note, the order as it is', status_changes($answer) === array()
    && count(preg_grep('/5\.00 USD of this payment refunded/', notes($answer))) === 1);

$answer = after(array('pendingOperation' => 'refund', 'readyForFulfillment' => false), 'processing');
check('captured with a refund on its way: the order stays as it is', status_changes($answer) === array() && notes($answer) === array());

$open   = array('dispute' => array('status' => 'open', 'reason' => 'fraudulent'), 'readyForFulfillment' => false);
$answer = after($open, 'processing');
check('a dispute open: a note and the admin mailed, the order\'s status unchanged', status_changes($answer) === array()
    && count(notes($answer)) === 1 && count($answer['mails']) === 1);
check('its note and its mail are a paid order\'s: review it at once, and hold back what is not shipped',
    notes($answer) === array('42 add_order_note Payment disputed (chargeback). Review this order immediately — do not ship if not yet fulfilled.')
    && strpos($answer['mails'][0]['subject'] ?? '', 'Payment dispute on order #42') !== false
    && strpos($answer['mails'][0]['message'] ?? '', 'put the order on hold and do not fulfil it until the dispute is resolved') !== false);

$answer = after($open, 'processing', array('meta' => binding() + array('_paymenthood_noted' => array(PAYMENT_ID . ':dispute:open'))));
check('the same dispute\'s event again: no second note or mail', notes($answer) === array() && $answer['mails'] === array());

$answer = after(array('dispute' => array('status' => 'lost', 'reason' => 'fraudulent'), 'readyForFulfillment' => false), 'processing');
check('a dispute lost: failed, and the admin is mailed', status_changes($answer) === array('42 update_status failed')
    && count($answer['mails']) === 1);
check('its mail says the dispute was lost and the order is marked failed, no more: never to put it on hold, nor where the money went',
    strpos($answer['mails'][0]['subject'] ?? '', 'Payment dispute lost on order #42') !== false
    && strpos($answer['mails'][0]['message'] ?? '', 'The dispute (chargeback) of the payment of order #42 was lost (25.50 USD captured): the order is marked failed.') !== false
    && strpos($answer['mails'][0]['message'] ?? '', 'put the order on hold') === false
    && strpos($answer['mails'][0]['message'] ?? '', 'went back') === false);

$answer = after(array('dispute' => array('status' => 'lost', 'reason' => 'fraudulent'), 'readyForFulfillment' => false) + $yenPaid, 'processing', $yenOrder);
check('a yen order\'s lost dispute: its mail names the capture in yen and the order\'s total with the yen\'s sign, as plain text',
    strpos($answer['mails'][0]['message'] ?? '', 'was lost (1234 JPY captured)') !== false
    && strpos($answer['mails'][0]['message'] ?? '', 'Order total: ¥1,234') !== false && strpos($answer['mails'][0]['message'] ?? '', '&yen;') === false);

$answer = after(array('dispute' => array('status' => 'won', 'reason' => 'fraudulent')));
check('a dispute won, ready to fulfil: paid', status_changes($answer) === array('42 payment_complete ' . PAYMENT_ID));

$answer = after(array('review' => array('status' => 'held', 'reasons' => array('velocity')), 'readyForFulfillment' => false));
check('captured but held for review: the order stays on hold, its status unchanged', status_changes($answer) === array()
    && $answer['order']->get_status() === 'on-hold');

$answer = after(array('review' => array('status' => 'held', 'reasons' => array('velocity')), 'readyForFulfillment' => false), 'processing');
check('held for review, on a paid order: no note, no change', $answer['status'] === 200 && notes($answer) === array()
    && status_changes($answer) === array());

$answer = after(array('lastOperationResult' => 'unknown', 'readyForFulfillment' => false));
check('captured but not ready for another reason: unchanged', status_changes($answer) === array());

// The first read of a payment that shows several steps at once: an order the store recorded no payment of is paid only by
// a payment ready to fulfil. Refunded whole or its dispute lost, the payment did not go through: cancelled (its stock comes
// back), never passing through processing. A part refunded, a dispute open, a review hold or another hold: the order
// waits for its merchant (on hold, where it was pending). The note names the amounts.
$refundedWhole = array('refundedAmount' => array('value' => '25.50', 'currency' => 'USD'), 'readyForFulfillment' => false);
$refundedPart  = array('refundedAmount' => array('value' => '5.00', 'currency' => 'USD'), 'readyForFulfillment' => false);
$disputeLost   = array('dispute' => array('status' => 'lost', 'reason' => 'fraudulent'), 'readyForFulfillment' => false);
$reviewHeld    = array('review' => array('status' => 'held', 'reasons' => array('velocity')), 'readyForFulfillment' => false);
// Captured, nothing refunded, disputed, held for review or of an unknown outcome, and still not ready to fulfil
$notReady      = array('readyForFulfillment' => false);

/** Whether exactly one of the notes order 42 got holds these words. */
function noted(array $answer, string $words): bool
{
    return count(array_filter(notes($answer), static function (string $note) use ($words): bool {
        return strpos($note, $words) !== false;
    })) === 1;
}

foreach (array('pending' => 'a pending order', 'on-hold' => 'an order on hold') as $status => $which) {
    $held = $status === 'pending' ? array('42 update_status on-hold') : array();

    $answer = after($refundedWhole, $status);
    check("the first read, for $which, of a payment captured and refunded whole: cancelled, never paid or refunded, the amounts noted",
        $answer['status'] === 200 && status_changes($answer) === array('42 update_status cancelled') && $answer['mails'] === array()
        && noted($answer, 'PaymentHood refunded this payment in full before the order was marked paid (25.50 USD captured, 25.50 USD refunded)'));

    $answer = after($refundedPart, $status);
    check("the first read, for $which, of a payment with a part refunded: on hold, never paid, the amounts noted",
        $answer['status'] === 200 && status_changes($answer) === $held && $answer['order']->get_status() === 'on-hold'
        && noted($answer, 'a part of this payment refunded before the order was marked paid (25.50 USD captured, 5.00 USD refunded)'));

    $answer = after($open, $status);
    check("the first read, for $which, of a payment disputed: on hold, never paid, its capture and the dispute's reason noted, the admin mailed",
        $answer['status'] === 200 && status_changes($answer) === $held && $answer['order']->get_status() === 'on-hold'
        && in_array('42 add_order_note Payment disputed (chargeback, reason: fraudulent) before the order was marked paid (25.50 USD captured):'
            . ' the order waits for you to check it. Do not ship it while the dispute is open.', notes($answer), true)
        && count($answer['mails']) === 1 && strpos($answer['mails'][0]['subject'], 'Payment dispute on order #42') !== false);

    $answer = after($disputeLost, $status);
    check("the first read, for $which, of a payment whose dispute is lost: cancelled, never failed, its capture noted, the admin mailed",
        $answer['status'] === 200 && status_changes($answer) === array('42 update_status cancelled')
        && noted($answer, 'Payment dispute (chargeback) lost before the order was marked paid (25.50 USD captured): the order is cancelled, and nothing is to be shipped.')
        && count($answer['mails']) === 1);

    $answer = after($reviewHeld, $status);
    check("the first read, for $which, of a payment held for review: on hold, never paid, its capture noted, paid on its release only where nothing else holds it",
        $answer['status'] === 200 && status_changes($answer) === $held && $answer['order']->get_status() === 'on-hold'
        && noted($answer, 'PaymentHood holds this payment for review (25.50 USD captured)')
        && noted($answer, 'the order is marked paid, unless something else still holds the payment back'));

    $answer = after($notReady, $status);
    check("the first read, for $which, of a payment captured but not ready to fulfil, nothing else told: on hold, never paid, its capture noted",
        $answer['status'] === 200 && status_changes($answer) === $held && $answer['order']->get_status() === 'on-hold'
        && noted($answer, 'PaymentHood does not show this payment ready to ship yet (25.50 USD captured)'));
}

$answer = after($disputeLost, 'on-hold');
$mail   = $answer['mails'][0] ?? array('subject' => '', 'message' => '');
check('the mail of a dispute lost before the store recorded a payment: the order cancelled, nothing to ship, never to put it on hold',
    count($answer['mails']) === 1 && strpos($mail['subject'], 'Order #42 cancelled: payment dispute lost') !== false
    && strpos($mail['message'], 'Order #42 was cancelled because the dispute (chargeback) of its payment was lost before the store recorded a payment (25.50 USD captured).') !== false
    && strpos($mail['message'], 'Nothing is to be shipped for this order.') !== false
    && strpos($mail['message'], 'put the order on hold') === false && strpos($mail['message'], 'went back') === false);

$first = after($reviewHeld, 'pending');
$again = after($reviewHeld, 'on-hold', array('order' => $first['order']));
check('the same review hold\'s event again, on the order the first one left: no second note, no change', noted($first, 'holds this payment for review')
    && $again['status'] === 200 && notes($again) === array() && status_changes($again) === array());

foreach (array('refunded whole' => $refundedWhole, 'whose dispute is lost' => $disputeLost) as $what => $fields) {
    $first = after($fields, 'on-hold');
    $again = after($fields, 'on-hold', array('order' => $first['order']));
    check("a payment $what, sent again to the order its first delivery cancelled: 200, nothing changed, noted or mailed again",
        $first['order']->get_status() === 'cancelled' && count($first['mails']) === ($fields === $disputeLost ? 1 : 0)
        && $again['status'] === 200 && status_changes($again) === array() && notes($again) === array() && $again['mails'] === array());
}

$answer = after(array('dispute' => array('status' => 'open', 'reason' => null), 'readyForFulfillment' => false), 'on-hold');
check('a dispute with no reason given, on an order not paid: its capture noted alone',
    noted($answer, 'Payment disputed (chargeback) before the order was marked paid (25.50 USD captured)'));

$answer = after($open + $refundedPart, 'on-hold');
check('a dispute after a part refunded, on an order not paid: the refund and the dispute\'s reason noted, the admin mailed',
    noted($answer, 'Payment disputed (chargeback, reason: fraudulent) before the order was marked paid (25.50 USD captured, 5.00 USD refunded)')
    && count($answer['mails']) === 1);

$answer = after(array('lastOperationResult' => 'unknown', 'readyForFulfillment' => false), 'pending');
check('captured, its outcome unknown, on an order still pending: on hold, its capture noted, no word of a review',
    status_changes($answer) === array('42 update_status on-hold') && preg_grep('/review/', notes($answer)) === array()
    && noted($answer, 'PaymentHood does not show this payment ready to ship yet (25.50 USD captured)'));

foreach (array('a part refunded' => $refundedPart, 'a dispute open' => $open, 'a review hold' => $reviewHeld, 'no readiness' => $notReady) as $what => $fields) {
    $answer = after($fields, 'awaiting-docs');
    check("$what, for an order not paid in a status of its own: the status kept, and its note never says it is on hold",
        $answer['status'] === 200 && status_changes($answer) === array() && $answer['order']->get_status() === 'awaiting-docs'
        && count(notes($answer)) === 1 && preg_grep('/on hold/', notes($answer)) === array());
}

// A person marks the order paid in WooCommerce's admin, which takes no lock of the plugin's, as its payment is put on it.
// The event's reads of the order in turn: the one that finds it, the one under its lock, the one just before its status
// changes.
$markedPaid = array('onOrderRead' => array(null, null, static function (): void {
    World::$orders[42] = new WC_Order(42, 'processing', 'paymenthood', array('meta' => binding(), 'date_paid' => '2026-12-03 10:00:00'));
}));

foreach (array('refunded whole' => $refundedWhole, 'whose dispute is lost' => $disputeLost,
    'that failed' => array('status' => 'failed', 'readyForFulfillment' => false)) as $what => $fields) {
    $answer = after($fields, 'on-hold', $markedPaid);
    check("a payment $what, its order marked paid by a person just before it was cancelled: left as the person left it, and sent again (500)",
        $answer['status'] === 500 && status_changes($answer) === array() && $answer['order']->get_status() === 'processing'
        && notes($answer) === array() && $answer['mails'] === array());
}

// Marked paid and put back on hold, both before that read: the status reads as it was read, but the store has recorded a
// payment of the order
$paidAndHeldAgain = array('onOrderRead' => array(null, null, static function (): void {
    World::$orders[42] = new WC_Order(42, 'on-hold', 'paymenthood', array('meta' => binding(), 'date_paid' => '2026-12-03 10:00:00'));
}));

foreach (array('refunded whole' => $refundedWhole, 'whose dispute is lost' => $disputeLost) as $what => $fields) {
    $answer = after($fields, 'on-hold', $paidAndHeldAgain);
    check("a payment $what, its order marked paid and put back on hold by a person before it was cancelled: never cancelled or restocked, sent again (500)",
        $answer['status'] === 500 && status_changes($answer) === array() && $answer['order']->get_status() === 'on-hold'
        && notes($answer) === array() && $answer['mails'] === array());
}

// Before its completion: the event's reads of the order are the one that finds it, the one under its lock, and the one
// just before payment_complete()
foreach (array(
    'cancelled'   => new WC_Order(42, 'cancelled', 'paymenthood', array('meta' => binding())),
    'marked paid' => new WC_Order(42, 'processing', 'paymenthood', array('meta' => binding(), 'date_paid' => '2026-12-03 10:00:00')),
) as $what => $changed) {
    $answer = after(array(), 'on-hold', array('onOrderRead' => array(null, null, static function () use ($changed): void {
        World::$orders[42] = $changed;
    })));
    check("a payment ready to fulfil, its order $what by a person just before its completion: never completed, left as they left it, sent again (500)",
        $answer['status'] === 500 && status_changes($answer) === array() && $answer['order']->get_status() === $changed->get_status()
        && $answer['mails'] === array());
}

$answer = after($refundedPart, 'pending', array('failNotes' => true));
check('a part refunded, on a pending order whose note WooCommerce did not add: on hold first, so WooCommerce\'s hold time never cancels it, and sent again (500)',
    $answer['status'] === 500 && status_changes($answer) === array('42 update_status on-hold') && $answer['order']->get_status() === 'on-hold');

$answer = after($disputeLost, 'on-hold', array('failWrites' => true));
check('a dispute lost, on an order not paid that WooCommerce did not cancel: 500, and no mail yet', $answer['status'] === 500
    && $answer['mails'] === array());

// An order paid, then put on hold by a person: the store recorded its payment, so its payment's steps are taken as before
$paidThenHeld = array('date_paid' => '2026-12-02 09:31:12');

$answer = after($refundedWhole, 'on-hold', $paidThenHeld);
check('an order paid, then put on hold by hand: refunded whole, it is refunded', status_changes($answer) === array('42 update_status refunded'));

$answer = after($disputeLost, 'on-hold', $paidThenHeld);
check('and a dispute lost marks it failed, with the mail of a paid order\'s lost dispute', status_changes($answer) === array('42 update_status failed')
    && count($answer['mails']) === 1 && strpos($answer['mails'][0]['subject'], 'Payment dispute lost on order #42') !== false);

$answer = after($refundedPart, 'on-hold', $paidThenHeld);
check('and a part refunded is noted as for a paid order', status_changes($answer) === array()
    && noted($answer, 'PaymentHood shows 5.00 USD of this payment refunded, a part of it'));

$answer = after($reviewHeld, 'on-hold', $paidThenHeld);
check('and a review hold of its payment: no note, no change', notes($answer) === array() && status_changes($answer) === array());

$answer = after(array(), 'on-hold', $paidThenHeld + array('transaction_id' => PAYMENT_ID));
check('and its payment read again, ready: never completed again (no paid mails, no woocommerce_payment_complete), left on hold',
    $answer['status'] === 200 && status_changes($answer) === array() && notes($answer) === array() && $answer['order']->get_status() === 'on-hold');

$answer = after(array(), 'on-hold', $paidThenHeld);
check('one paid by hand, then put on hold: the payment\'s id recorded with a note, never completed', status_changes($answer) === array('42 set_transaction_id ' . PAYMENT_ID)
    && count(notes($answer)) === 1 && $answer['order']->get_status() === 'on-hold');

$answer = after(array('status' => 'expired', 'readyForFulfillment' => false, 'capturedAmount' => null, 'fees' => null), 'on-hold', $paidThenHeld);
check('and its payment expired: never cancelled', status_changes($answer) === array() && $answer['order']->get_status() === 'on-hold');

foreach (array('short of its total' => array('value' => '20.00', 'currency' => 'USD'), 'in another currency' => array('value' => '25.50', 'currency' => 'EUR')) as $what => $captured) {
    $answer = after(array('capturedAmount' => $captured), 'pending', $paidThenHeld);
    check("one a person put back to pending, its capture $what: never put on hold by it, the capture noted",
        $answer['status'] === 200 && status_changes($answer) === array() && $answer['order']->get_status() === 'pending'
        && noted($answer, 'which does not cover the order’s total of 25.50 USD'));
}

// Money PaymentHood keeps for an order cancelled here, each kind in its own words: only a capture ready to fulfil may say
// to restore the order and fulfil it
$ended = array(
    'a part refunded'                => array($refundedPart,
        'PaymentHood shows a part of this order’s payment refunded (25.50 USD captured, 5.00 USD refunded), and the order is cancelled here.',
        'PaymentHood shows a part of the payment of order #42 refunded (25.50 USD captured, 5.00 USD refunded), and the order is cancelled in the store.'),
    'a dispute open'                 => array($open,
        'The payment of this order (25.50 USD captured) is disputed (chargeback, reason: fraudulent), and the order is cancelled here.',
        'The payment of order #42 (25.50 USD captured) is disputed (chargeback, reason: fraudulent), and the order is cancelled in the store.'),
    'a dispute open with no reason'  => array(array('dispute' => array('status' => 'open', 'reason' => null), 'readyForFulfillment' => false),
        'The payment of this order (25.50 USD captured) is disputed (chargeback), and the order is cancelled here.',
        'The payment of order #42 (25.50 USD captured) is disputed (chargeback), and the order is cancelled in the store.'),
    'a review hold'                  => array($reviewHeld,
        'PaymentHood received this order’s payment (25.50 USD captured), not ready to ship yet, and the order is cancelled here.',
        'PaymentHood received the payment of order #42 (25.50 USD captured), not ready to ship yet, and the order is cancelled in the store.'),
);

foreach ($ended as $what => [$fields, $note, $line]) {
    $answer = after($fields, 'cancelled');
    $mail   = $answer['mails'][0] ?? array('subject' => '', 'message' => '');
    check("a payment with $what, for an order cancelled here: told once in its own words, the amounts named, never to fulfil the order",
        $answer['status'] === 200 && status_changes($answer) === array() && noted($answer, $note) && count($answer['mails']) === 1
        && strpos($mail['subject'], 'Payment received for ended order #42') !== false && strpos($mail['message'], $line) !== false
        && stripos($mail['message'], 'fulfil') === false && preg_grep('/restore the order/', notes($answer)) === array());
}

$first = after($open, 'cancelled');
$again = after(array(), 'cancelled', array('order' => $first['order']));
check('the dispute won, the payment ready, for the same cancelled order: told again, now to refund or to restore the order and fulfil it',
    count($first['mails']) === 1 && count($again['mails']) === 1
    && strpos($again['mails'][0]['message'], 'Refund the payment in PaymentHood’s console, or restore the order and fulfil it.') !== false);

foreach (array('failed', 'canceled', 'expired') as $status) {
    $answer = after(array('status' => $status, 'readyForFulfillment' => false, 'capturedAmount' => null, 'fees' => null));
    check("$status: cancelled", status_changes($answer) === array('42 update_status cancelled'));
}

$answer = after(array('status' => 'failed', 'readyForFulfillment' => false), 'processing');
check('a paid order is never cancelled by a failed payment', status_changes($answer) === array()
    && $answer['order']->get_status() === 'processing');

$answer = after(array('status' => 'failed', 'readyForFulfillment' => false), 'shipped', array('paidStatuses' => array('processing', 'completed', 'shipped')));
check('nor one of a custom paid status', status_changes($answer) === array() && $answer['order']->get_status() === 'shipped');

foreach (array('created', 'pending', 'authorized') as $status) {
    $answer = after(array('status' => $status, 'readyForFulfillment' => false), 'pending');
    check("$status: an order still pending goes on hold", status_changes($answer) === array('42 update_status on-hold'));
}

$answer = after(array('status' => 'pending', 'readyForFulfillment' => false), 'processing');
check('a paid order never goes back on hold', status_changes($answer) === array());

foreach (array('cancelled', 'failed', 'refunded') as $status) {
    $answer = after(array(), $status);
    check("a $status order never changes its status", $answer['status'] === 200 && status_changes($answer) === array()
        && $answer['order']->get_status() === $status);
}

$answer = after(array(), 'cancelled');
check('a capture for an order cancelled here: 200, the order left cancelled, and a note and a mail tell the money received',
    $answer['status'] === 200 && status_changes($answer) === array()
    && noted($answer, 'PaymentHood received this order’s payment (25.50 USD captured), but the order is cancelled here')
    && count($answer['mails']) === 1 && strpos($answer['mails'][0]['subject'], 'Payment received for ended order #42') !== false
    && strpos($answer['mails'][0]['message'], 'PaymentHood received the payment of order #42 (25.50 USD captured), but the order is cancelled in the store.') !== false
    && strpos($answer['mails'][0]['message'], 'Refund the payment in PaymentHood’s console, or restore the order and fulfil it.') !== false);

$answer = after(array(), 'failed', array('meta' => binding() + array('_paymenthood_noted' => array(PAYMENT_ID . ':captured-after-end'))));
check('the same capture\'s event again: no second note or mail', $answer['status'] === 200 && notes($answer) === array() && $answer['mails'] === array());

$answer = after(array(), 'cancelled', array('failNotes' => true));
check('its note WooCommerce did not add: 500, so the event comes again, and no mail yet', $answer['status'] === 500 && $answer['mails'] === array());

$answer = after(array('pendingOperation' => 'refund', 'readyForFulfillment' => false), 'cancelled');
check('a capture whose refund is on its way, for a cancelled order: nothing told', notes($answer) === array() && $answer['mails'] === array());

$answer = after(array(), 'refunded');
check('a capture for an order refunded here: nothing told', notes($answer) === array() && $answer['mails'] === array());

$answer = after(array('status' => 'archived'));
check('a payment status this version does not know: 200 (logged), the order unchanged', $answer['status'] === 200
    && status_changes($answer) === array() && count(array_filter($answer['did']['logs'], static function (array $line): bool {
        return strpos($line['message'], 'one this version does not know') !== false;
    })) === 1);

foreach (array('no captured amount' => array('capturedAmount' => null), 'a captured amount with no currency' => array('capturedAmount' => array('value' => '25.50'))) as $what => $fields) {
    $answer = after($fields, 'pending');
    check("captured, ready, but $what: nothing completed, and never on the amount asked for", $answer['status'] === 200
        && status_changes($answer) === array() && notes($answer) === array());
}

$answer = after(array(), 'on-hold', array('completeTo' => 'on-hold'));
check('a completion WooCommerce saved with no paid status: 500, sent again', $answer['status'] === 500);

$answer = after(array(), 'on-hold', array('completeAnswer' => false));
check('a completion WooCommerce answered as failed (a hook threw after the save): 500, sent again, and the log says so',
    $answer['status'] === 500 && count(array_filter($answer['did']['logs'], static function (array $line): bool {
        return $line['level'] === 'error' && strpos($line['message'], 'did not complete the order') !== false;
    })) === 1);

$answer = after(array('refundedAmount' => array('value' => '25.50', 'currency' => 'EUR'), 'readyForFulfillment' => false), 'processing');
check('refunded in another currency than captured: nothing done, a person\'s to judge', status_changes($answer) === array() && notes($answer) === array());

foreach (array(
    'a refunded amount that does not read as money' => array('refundedAmount' => array('value' => '5.0.0', 'currency' => 'USD')),
    'a refunded amount with no currency'            => array('refundedAmount' => array('value' => '25.50')),
    'a captured amount that does not read as money' => array('capturedAmount' => array('value' => 'abc', 'currency' => 'USD')),
) as $what => $fields) {
    $answer = after($fields);
    check("captured, with $what: nothing done (200, logged), never read as none", $answer['status'] === 200
        && status_changes($answer) === array() && notes($answer) === array() && count(array_filter($answer['did']['logs'], static function (array $line): bool {
            return strpos($line['message'], 'does not read as money') !== false;
        })) === 1);
}

$answer = after(array('refundedAmount' => array('value' => '5.00', 'currency' => 'USD'), 'dispute' => array('status' => 'open', 'reason' => 'fraudulent'),
    'readyForFulfillment' => false), 'processing');
check('an open dispute and a part refunded: the dispute told first', count(preg_grep('/Payment disputed/', notes($answer))) === 1
    && count($answer['mails']) === 1);

$told = binding() + array('_paymenthood_noted' => array(PAYMENT_ID . ':dispute:open', PAYMENT_ID . ':refund:5.00 USD'));
$answer = after($open, 'processing', array('meta' => $told));
check('every category told of a payment is remembered, not the last one alone: the dispute not told again', notes($answer) === array()
    && $answer['mails'] === array());

$answer = after(array('refundedAmount' => array('value' => '5.00', 'currency' => 'USD'), 'readyForFulfillment' => false), 'processing', array('meta' => $told));
check('nor the part refunded', notes($answer) === array());

$answer = after($open, 'processing', array('meta' => binding() + array('_paymenthood_noted' => array('06ABQ3Z1M8K2XRWE:dispute:open'))));
check('what was told of another payment does not count for this one', count(notes($answer)) === 1);

$answer = after(array('refundedAmount' => array('value' => '5.00', 'currency' => 'USD'), 'readyForFulfillment' => false), 'processing',
    array('meta' => binding() + array('_paymenthood_noted' => array(PAYMENT_ID . ':dispute:open'))));
check('a category told after another: both remembered', count(notes($answer)) === 1
    && $answer['order']->get_meta('_paymenthood_noted') === array(PAYMENT_ID . ':dispute:open', PAYMENT_ID . ':refund:5.00 USD'));

$answer = after($open, 'processing', array('failNotes' => true));
check('a note WooCommerce did not add: 500, not remembered as told, so the event comes again and tells it',
    $answer['status'] === 500 && $answer['order']->get_meta('_paymenthood_noted') === '' && $answer['mails'] === array());

$answer = after(array('refundedAmount' => array('value' => '5.00', 'currency' => 'USD'), 'readyForFulfillment' => false), 'processing', array(
    'meta'   => binding() + array('_paymenthood_noted' => array(PAYMENT_ID . ':dispute:open')),
    'onNote' => static function (): void {
        // Another request remembers what it told as this note is added
        World::$orders[42]->update_meta_data('_paymenthood_noted', array(PAYMENT_ID . ':dispute:open', PAYMENT_ID . ':refund:06ABQ5R2PZK8M1TD:succeeded'));
    },
));
check('what is told is merged into the list as a fresh read of the order has it, another request\'s kept',
    $answer['order']->get_meta('_paymenthood_noted') === array(PAYMENT_ID . ':dispute:open', PAYMENT_ID . ':refund:06ABQ5R2PZK8M1TD:succeeded',
        PAYMENT_ID . ':refund:5.00 USD'));

$answer = after(array(), 'on-hold', array('failCacheEviction' => true));
check('an order whose cache could not be emptied: 500, the order unchanged, as a read that may be older is never taken for fresh',
    $answer['status'] === 500 && status_changes($answer) === array());

$answer = after(array(), 'on-hold', array('onCall' => array('GET ' . MERCHANT_API . '/v2/apps/sandboxapp/payments/' . PAYMENT_ID => array(
    null,
    static function (): void {
        // Cancelled by the admin while the payment is read under the order's lock
        World::$orders[42] = new WC_Order(42, 'cancelled', 'paymenthood', array('meta' => binding()));
    },
))));
check('the order read after the payment\'s read decides, never one read before it: a cancelled order is not paid',
    $answer['status'] === 200 && preg_grep('/payment_complete/', $answer['did']['orderChanges']) === array()
    && $answer['order']->get_status() === 'cancelled');

$answer = after($open, 'processing', array('failMail' => true));
check('a dispute mail that could not be sent: logged as such', count(array_filter($answer['did']['logs'], static function (array $line): bool {
    return $line['level'] === 'error' && strpos($line['message'], 'could not be sent') !== false;
})) === 1);

$answer = after(array(), 'on-hold', array('failWrites' => true));
check('WooCommerce not completing the payment: 500, which PaymentHood sends again', $answer['status'] === 500);

$answer = after(array('status' => 'failed', 'readyForFulfillment' => false), 'on-hold', array('failWrites' => true));
check('WooCommerce not saving a status: 500', $answer['status'] === 500);

$answer = after(array(), 'on-hold', array('lockAnswer' => '0'));
check('an order another request holds the lock of: 500, the order unchanged', $answer['status'] === 500
    && status_changes($answer) === array());

$answer = after(array(), 'on-hold', array('lockAnswer' => null, 'lockError' => 'Lock wait timeout exceeded; try restarting transaction'));
check('an error of the database\'s at the lock: 500, the order unchanged', $answer['status'] === 500 && status_changes($answer) === array());

$answer = after(array(), 'on-hold', array('lockAnswer' => null));
check('a database without named locks: the order still paid, a warning logged', status_changes($answer) === array('42 payment_complete ' . PAYMENT_ID)
    && count(array_filter($answer['did']['logs'], static function (array $line): bool {
        return $line['level'] === 'warning' && strpos($line['message'], 'no named lock') !== false;
    })) >= 1);

$found = secrets_in($logLines, array_merge($sentValues, array(
    $settings['sandbox_token'],
    $settings['live_token'],
    $settings['sandbox_webhook_signing_secret'],
    $settings['live_webhook_signing_secret'],
    base64_encode($sandboxKey),
    base64_encode($liveKey),
    $sandboxToken,
    $liveToken,
)));
check(sprintf('no log line holds a key, a secret, a token, a header\'s value or the body (%d lines)', count($logLines))
    . ($found === array() ? '' : ': found ' . implode(', ', array_slice($found, 0, 3))), $found === array() && count($logLines) >= 40);

// ---------------------------------------------------------------------------------------------------------------------
section('An order in the address: the plugin has no page of its own that takes one');

World::$hooks = $plugin_file_hooks;
store(connected_settings());

$reachable = array_values(array_filter(World::$hooks, static function (string $hook): bool {
    return preg_match('/^(woocommerce_api_|wp_ajax_|admin_post_)/', $hook) === 1
        || in_array($hook, array('init', 'wp_loaded', 'parse_request', 'wp', 'template_redirect', 'rest_api_init'), true);
}));
sort($reachable);

// The buyer's pages are WooCommerce's own (order received, pay for order, view order), which check the order key or
// the customer's sign-in before the plugin's hooks on them run. A new address of the plugin that takes an order must
// check $order->key_is_valid() first, and be added here.
check('a request reaches the plugin only at the webhook, the connect\'s return, the provider icons and the admin\'s connect and disconnect',
    $reachable === array(
        'admin_post_paymenthood_connect',
        'admin_post_paymenthood_disconnect',
        'woocommerce_api_payment_webhook',
        'woocommerce_api_paymenthood_setup',
        'wp_ajax_nopriv_paymenthood_provider_icon',
        'wp_ajax_paymenthood_provider_icon',
    ));

finish();
