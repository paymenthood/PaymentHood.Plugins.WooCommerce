<?php
// Plain-PHP checks for the signature of the webhooks PaymentHood sends (Standard Webhooks), and for the addresses by
// which a request reaches the plugin. No WordPress needed:
//   php tests/webhook-signature-check.php
// Exits 1 when an expectation fails.
//
// The verifier, PaymentHood_Webhook_Signature, is checked as it is. The webhook handler is checked through PHP's
// built-in web server (tests/support/webhook-request.php), with WordPress and WooCommerce replaced by the stand-ins in
// tests/support/fake-wordpress.php: so these check the plugin's own decisions, and not what WordPress and WooCommerce
// do around them.

use PaymentHoodChecks\World;

// A check for the command line, and nothing a web server should answer with. (The plugin's zip leaves tests/ out.)
if (PHP_SAPI !== 'cli') {
    http_response_code(404);

    exit;
}

define('ABSPATH', dirname(__DIR__) . '/');

require __DIR__ . '/support/fake-wordpress.php';
// By the path the plugin's own require_once takes, so that loading the plugin below does not declare the class again.
require_once dirname(__DIR__) . '/includes/class-paymenthood-webhook-signature.php';

$failures   = 0;
$finished   = false;
$deliveries = array();

// Code under test that ends the process (an exit where none is expected) must not pass for a clean run.
register_shutdown_function(static function () use (&$finished): void {
    if (!$finished) {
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
section('The webhook handler, through PHP\'s built-in web server');

/** A port of this machine that nothing listens on. */
function free_port(): int
{
    $socket = stream_socket_server('tcp://127.0.0.1:0');
    $name   = (string) stream_socket_get_name($socket, false);
    fclose($socket);

    return (int) substr($name, strrpos($name, ':') + 1);
}

/** One webhook to the store's webhook address: the answer's status and body, and what the plugin did. */
function deliver(array $settings, array $headers, string $body, array $store = array()): array
{
    global $port, $deliveries;

    $lines = array(
        'Content-Type: application/json',
        'X-Check-Store: ' . base64_encode((string) json_encode(array('settings' => $settings) + $store)),
    );

    foreach ($headers as $name => $value) {
        $lines[] = $name . ': ' . $value;
    }

    $context = stream_context_create(array('http' => array(
        'method'        => 'POST',
        'header'        => implode("\r\n", $lines),
        'content'       => $body,
        'ignore_errors' => true,
        'timeout'       => 10,
    )));
    $answer  = (string) @file_get_contents('http://127.0.0.1:' . $port . '/?wc-api=payment_webhook', false, $context);
    $status  = function_exists('http_get_last_response_headers') ? (http_get_last_response_headers()[0] ?? '') : ($http_response_header[0] ?? '');
    $parts   = explode("\n" . World::REPORT_MARKER . "\n", $answer, 2);
    $did     = json_decode($parts[1] ?? '', true);

    return $deliveries[] = array(
        'status' => (int) (explode(' ', $status)[1] ?? 0),
        'body'   => $parts[0],
        'did'    => is_array($did) ? $did : array('ordersRead' => null, 'orderChanges' => null, 'httpCalls' => null, 'logs' => array()),
        'sent'   => $headers,
    );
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

/** The webhook was taken: the order read, its payment asked of PaymentHood with the active app, and the order paid. */
function taken(array $answer, string $app_id): bool
{
    return $answer['status'] === 200 && $answer['body'] === 'OK' && $answer['did']['ordersRead'] === array(42)
        && $answer['did']['httpCalls'] === array('GET https://merchant-api.paymenthood.com/api/v1/apps/' . $app_id . '/payments/referenceId:42')
        && in_array('42 payment_complete', (array) $answer['did']['orderChanges'], true);
}

/** The webhook was refused for its signature with $reason: HTTP 401, no order read or changed, one log line. */
function refused(array $answer, string $reason): bool
{
    $logs = $answer['did']['logs'];

    return $answer['status'] === 401 && $answer['body'] === 'Invalid webhook signature'
        && $answer['did']['ordersRead'] === array() && $answer['did']['orderChanges'] === array() && $answer['did']['httpCalls'] === array()
        && count($logs) === 1 && $logs[0]['level'] === 'error' && ($logs[0]['context']['reason'] ?? '') === $reason;
}

$port      = free_port();
$serverLog = sys_get_temp_dir() . '/paymenthood-webhook-check-server.log';
$server    = proc_open(
    array(PHP_BINARY, '-S', '127.0.0.1:' . $port, __DIR__ . '/support/webhook-request.php'),
    array(0 => array('pipe', 'r'), 1 => array('file', $serverLog, 'a'), 2 => array('file', $serverLog, 'a')),
    $pipes,
    sys_get_temp_dir()
);
$started = false;

for ($deadline = microtime(true) + 10; !$started && microtime(true) < $deadline; usleep(50000)) {
    $socket = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.2);

    if ($socket !== false) {
        fclose($socket);
        $started = true;
    }
}

check('the built-in web server is up', is_resource($server) && $started);

$sandboxKey = random_bytes(32);
$liveKey    = random_bytes(32);
$connected  = array(
    'enabled'                        => 'yes',
    'testmode'                       => 'yes',
    'project_id'                     => '5f0c9a1e-2b3c-4d5e-8f90-a1b2c3d4e5f6',
    'project_name'                   => 'Shop A',
    'sandbox_app_id'                 => 'sandboxapp',
    'sandbox_token'                  => 'sandbox.key',
    'sandbox_webhook_signing_secret' => 'whsec_' . base64_encode($sandboxKey),
    'sandbox_webhook_token'          => bin2hex(random_bytes(32)),
    'live_app_id'                    => 'liveapp',
    'live_token'                     => 'live.key',
    'live_webhook_signing_secret'    => 'whsec_' . base64_encode($liveKey),
    'live_webhook_token'             => bin2hex(random_bytes(32)),
);
$live          = array('testmode' => 'no') + $connected;
$sandboxToken  = $connected['sandbox_webhook_token'];
$webhook       = '{"payment":{"referenceId":"42","paymentState":"Captured"}}';

$answer = deliver($connected, signed($sandboxToken, $sandboxKey, $webhook), $webhook);
check('signed with the sandbox app\'s secret, in sandbox mode: taken, and the order is paid, with nothing in the log',
    taken($answer, 'sandboxapp') && $answer['did']['logs'] === array());

$answer = deliver($connected, signed($sandboxToken, $liveKey, $webhook), $webhook);
check('signed with the live app\'s secret, in sandbox mode: refused, and nothing of any order read or changed', refused($answer, 'mismatch'));

$answer = deliver($live, signed($live['live_webhook_token'], $liveKey, $webhook), $webhook);
check('in live mode, the live app\'s token and secret: taken', taken($answer, 'liveapp'));

$answer = deliver($live, signed($live['live_webhook_token'], $sandboxKey, $webhook), $webhook);
check('in live mode, signed with the sandbox app\'s secret: refused', refused($answer, 'mismatch'));

$answer = deliver($connected, signed($sandboxToken, random_bytes(32), $webhook), $webhook);
check('a secret rotated in the console: refused, and the log line says to connect again', refused($answer, 'mismatch')
    && strpos($answer['did']['logs'][0]['message'], 'rotated') !== false
    && strpos($answer['did']['logs'][0]['message'], 'Connect to another project') !== false);

$answer = deliver($connected, signed($sandboxToken, $sandboxKey, $webhook), str_replace('"42"', '"43"', $webhook));
check('another order in the body than the signed one: refused, and no order is read', refused($answer, 'mismatch'));

$answer = deliver($connected, array('Authorization' => 'Bearer ' . $sandboxToken), $webhook);
check('no signature at all: refused as missing, and the log line has the reason alone', refused($answer, 'missing')
    && $answer['did']['logs'][0]['context'] === array('source' => 'paymenthood', 'reason' => 'missing'));

$answer = deliver($connected, array('webhook-timestamp' => 'yesterday') + signed($sandboxToken, $sandboxKey, $webhook), $webhook);
check('a time that is not a number: refused as malformed', refused($answer, 'malformed'));

$answer     = deliver($connected, signed($sandboxToken, $sandboxKey, $webhook, time() - 400), $webhook);
$difference = $answer['did']['logs'][0]['context']['clock_difference_seconds'] ?? null;
check('signed 400 seconds ago: refused as outside the window, with the clock difference', refused($answer, 'outside_window')
    && is_int($difference) && $difference >= 400 && $difference <= 410);

$answer     = deliver($connected, signed($sandboxToken, $sandboxKey, $webhook, time() + 400), $webhook);
$difference = $answer['did']['logs'][0]['context']['clock_difference_seconds'] ?? null;
check('signed 400 seconds ahead: refused as outside the window, the clock difference negative', refused($answer, 'outside_window')
    && is_int($difference) && $difference <= -390 && $difference >= -400);

$answer = deliver($connected, array('Authorization' => 'Bearer ' . $connected['live_webhook_token']) + signed($sandboxToken, $sandboxKey, $webhook), $webhook);
check('the token comes first: the live app\'s token in sandbox mode is refused for it, before the signature is looked at',
    $answer['status'] === 401 && $answer['body'] === 'Invalid authorization token' && $answer['did']['ordersRead'] === array()
    && count($answer['did']['logs']) === 1 && ($answer['did']['logs'][0]['context']['reason'] ?? '') === 'Invalid authorization token');

$headers = signed($sandboxToken, $sandboxKey, $webhook);
$answer  = deliver($connected, array(
    'Authorization'     => $headers['Authorization'],
    'Webhook-Id'        => $headers['webhook-id'],
    'WEBHOOK-TIMESTAMP' => $headers['webhook-timestamp'],
    'WebHook-Signature' => $headers['webhook-signature'],
), $webhook);
check('header names in other cases: taken', taken($answer, 'sandboxapp'));

$answer = deliver($connected, signed($sandboxToken, $sandboxKey, $webhook), $webhook, array('headersOnlyInGetallheaders' => true));
check('headers that reach PHP only through getallheaders(): taken', taken($answer, 'sandboxapp'));

$answer = deliver($connected, signed($sandboxToken, $sandboxKey, $webhook, null, 'msg_"quoted"\\x'), $webhook);
check('an id with a quote and a backslash, which WordPress slashes in $_SERVER: taken', taken($answer, 'sandboxapp'));

$older  = array_diff_key($connected, array('sandbox_webhook_signing_secret' => true, 'live_webhook_signing_secret' => true));
$answer = deliver($older, array('Authorization' => 'Bearer ' . $sandboxToken), $webhook);
$logs   = $answer['did']['logs'];
check('a store connected by an older version, without a signing secret: taken on the token alone', taken($answer, 'sandboxapp'));
check('with one warning that the signature was not checked, and how to fetch the secret', count($logs) === 1
    && $logs[0]['level'] === 'warning' && strpos($logs[0]['message'], 'not checked') !== false
    && strpos($logs[0]['message'], 'Connect to another project') !== false);

$answer = deliver($older, array('Authorization' => 'Bearer ' . $older['live_webhook_token']), $webhook);
check('and its webhooks with another token are still refused', $answer['status'] === 401
    && $answer['body'] === 'Invalid authorization token' && $answer['did']['ordersRead'] === array());

if (is_resource($server)) {
    proc_terminate($server);
    proc_close($server);
}

$values = array(
    $connected['sandbox_webhook_signing_secret'],
    $connected['live_webhook_signing_secret'],
    base64_encode($sandboxKey),
    base64_encode($liveKey),
    $connected['sandbox_webhook_token'],
    $connected['live_webhook_token'],
    $webhook,
    substr((string) json_encode($webhook), 1, -1),
);
$written = array();

foreach ($deliveries as $delivery) {
    foreach (array('webhook-id', 'webhook-timestamp', 'webhook-signature', 'Webhook-Id', 'WEBHOOK-TIMESTAMP', 'WebHook-Signature') as $name) {
        if (isset($delivery['sent'][$name])) {
            $values[] = $delivery['sent'][$name];
            $values[] = substr($delivery['sent'][$name], 3);
        }
    }

    foreach ($delivery['did']['logs'] as $line) {
        $written[] = $line['message'] . ' ' . json_encode($line['context'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
}

$found = array();

foreach (array_unique($values) as $secretValue) {
    foreach ($written as $line) {
        if (strlen($secretValue) >= 8 && strpos($line, $secretValue) !== false) {
            $found[] = $secretValue;
        }
    }
}

check(sprintf('no log line holds a secret, a token, a header\'s value or the body (%d lines, %d values)', count($written), count($values))
    . ($found === array() ? '' : ': found ' . implode(', ', array_slice(array_unique($found), 0, 3))),
    $found === array() && count($written) >= 10);

// ---------------------------------------------------------------------------------------------------------------------
section('An order in the address: the plugin has no page of its own that takes one');

World::$options['woocommerce_paymenthood_settings'] = $connected;
World::$hooks = array();

require dirname(__DIR__) . '/paymenthood.php';

paymenthood_init_gateway_class();
new PaymentHood_Gateway();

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

echo "\n" . ($failures === 0 ? 'All checks passed.' : "$failures check(s) FAILED.") . "\n";
$finished = true;

exit($failures === 0 ? 0 : 1);
