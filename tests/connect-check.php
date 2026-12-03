<?php
// Plain-PHP checks of the connect to a PaymentHood project: the console asked for keys of the merchant API v2, the
// exchange of its code, what the store keeps, and where each shop's events go. No WordPress needed:
//   php tests/connect-check.php
// Exits 1 when an expectation fails.

use PaymentHoodChecks\World;

require __DIR__ . '/support/check-kit.php';

const PROJECT_ID = '5f0c9a1e-2b3c-4d5e-8f90-a1b2c3d4e5f6';
const WEBHOOK_URL = 'https://shop.example/?wc-api=payment_webhook';

$keys = array(
    'sandbox' => new_key('sandbox'),
    'live'    => new_key('live'),
);
$secrets = array(
    'sandbox' => 'whsec_' . base64_encode(random_bytes(32)),
    'live'    => 'whsec_' . base64_encode(random_bytes(32)),
);
$logLines = array();
$codes = array();

/**
 * The signed-in admin, as WordPress sees them on a request over https to the store, its Host and X-Forwarded-Host
 * headers what a sender wrote: the store's addresses must come from its own configuration.
 */
function as_admin(): void
{
    World::$userId = 7;
    World::$userCanManage = true;
    $_SERVER = array('REQUEST_METHOD' => 'POST', 'HTTP_HOST' => 'evil.example', 'HTTP_X_FORWARDED_HOST' => 'attacker.example',
        'HTTPS' => 'on');
}

/** The connect's answer for a v2 code, its apps with some fields replaced. */
function connection(array $sandbox = array(), array $live = array()): array
{
    global $keys, $secrets;

    return array(
        'projectId'   => PROJECT_ID,
        'projectName' => 'Shop A',
        'apps'        => array(
            $live + array('isSandbox' => false, 'appId' => 'liveapp', 'shopId' => LIVE_SHOP, 'authorizationCode' => $keys['live'],
                'apiKey' => $keys['live'], 'webhookSigningSecret' => $secrets['live']),
            $sandbox + array('isSandbox' => true, 'appId' => 'sandboxapp', 'shopId' => SANDBOX_SHOP,
                'authorizationCode' => $keys['sandbox'], 'apiKey' => $keys['sandbox'], 'webhookSigningSecret' => $secrets['sandbox']),
        ),
    );
}

/**
 * The console's return to the store after a connect started for $settings: the exchange answered with $answer, and
 * each app's subscription with 200, or as $subscriptions says by app id; $failWriteAt: the update_option() call,
 * counted from 1, that does not go through.
 */
function callback(array $settings, array $answer, array $subscriptions = array(), int $failWriteAt = 0): array
{
    global $logLines, $codes;

    $gateway = store($settings);
    World::$failOptionWriteAt = $failWriteAt;
    as_admin();
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $state = bin2hex(random_bytes(32));
    $verifier = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    World::$transients['paymenthood_pending_connect_7'] = array(
        'state'         => $state,
        'code_verifier' => $verifier,
        'user_id'       => 7,
        'created_at'    => time(),
    );
    $code = 'code.' . bin2hex(random_bytes(16));
    $codes[] = $code;
    $codes[] = $verifier;
    $_GET = add_magic_quotes(array('paymenthood_state' => $state, 'projectId' => PROJECT_ID, 'authorizationCode' => $code));

    World::answer('POST', CONSOLE_API . '/projects/' . PROJECT_ID . '/connections', $answer[0], $answer[1]);

    foreach ($answer[1]['apps'] ?? array() as $app) {
        if (is_array($app) && is_string($app['appId'] ?? null) && is_string($app['shopId'] ?? null)) {
            $reply = $subscriptions[$app['appId']] ?? array(200, array('url' => WEBHOOK_URL, 'isSigningEnabled' => true));
            World::answer('PUT', CONSOLE_API . '/apps/' . $app['appId'] . '/shops/' . $app['shopId'] . '/event-subscription', $reply[0], $reply[1]);
        }
    }

    $halt = halted(static function () use ($gateway): void {
        $gateway->setup_handler();
    });
    $logLines = array_merge($logLines, log_lines());

    return array(
        'halt'     => $halt,
        'code'     => $code,
        'verifier' => $verifier,
        'requests' => World::$requests,
        'calls'    => World::$httpCalls,
        'settings' => World::$options['woocommerce_paymenthood_settings'] ?? array(),
    );
}

/** The error page of a connect that did not go through, with its code. */
function error_page(array $run, string $code): bool
{
    return $run['halt'] !== null && $run['halt']->kind === 'die' && strpos($run['halt']->target, 'Error code: ' . $code) !== false;
}

// ---------------------------------------------------------------------------------------------------------------------
section('Starting a connect: the console makes a code for keys of the merchant API v2');

$gateway = store(array('enabled' => 'yes', 'testmode' => 'yes'));
as_admin();
$_POST = add_magic_quotes(array('paymenthood_connect_nonce' => 'nonce-paymenthood_connect'));
$halt = halted(static function () use ($gateway): void {
    $gateway->connect_start_handler();
});
$pending = World::$transients['paymenthood_pending_connect_7'] ?? array();
$query = array();
parse_str((string) parse_url($halt !== null ? $halt->target : '', PHP_URL_QUERY), $query);

check('the browser goes to the console\'s connect page', $halt !== null && $halt->kind === 'redirect'
    && strpos($halt->target, 'https://console.paymenthood.com/connect?') === 0);
check('asking for the merchant API v2 (apiVersion=2)', ($query['apiVersion'] ?? null) === '2');
check('with the return address and the verifier\'s challenge it keeps for the admin', isset($pending['state'], $pending['code_verifier'])
    && ($query['returnUrl'] ?? '') === 'https://shop.example/?wc-api=paymenthood_setup&paymenthood_state=' . $pending['state']
    && ($query['codeChallenge'] ?? '') === rtrim(strtr(base64_encode(hash('sha256', $pending['code_verifier'], true)), '+/', '-_'), '='));
check('and nothing is sent to PaymentHood yet', World::$httpCalls === array());

// ---------------------------------------------------------------------------------------------------------------------
section('The console\'s return: the exchange, what the store keeps, and the two event subscriptions');

$before = array('enabled' => 'yes', 'testmode' => 'yes', 'title' => 'Pay with PaymentHood');
$run = callback($before, array(200, connection()));
$settings = $run['settings'];
$exchange = $run['requests'][0] ?? array();

check('the store goes back to its settings, connected', $run['halt'] !== null && $run['halt']->kind === 'redirect'
    && strpos($run['halt']->target, 'paymenthood_setup=success') !== false);
check('the exchange: POST {console}/projects/{projectId}/connections with the one-minute code as Bearer',
    ($exchange['method'] ?? '') === 'POST' && ($exchange['url'] ?? '') === CONSOLE_API . '/projects/' . PROJECT_ID . '/connections'
    && ($exchange['headers']['Authorization'] ?? '') === 'Bearer ' . $run['code']);
check('its body exactly {"codeVerifier": ..., "apiVersion": 2}', ($exchange['body'] ?? null) === array(
    'codeVerifier' => $run['verifier'],
    'apiVersion'   => 2,
));
check('it follows no redirect, and stops after 30 seconds', ($exchange['redirection'] ?? null) === 0 && ($exchange['timeout'] ?? null) === 30);

$expected = array();

foreach (array('sandbox' => array('sandboxapp', SANDBOX_SHOP), 'live' => array('liveapp', LIVE_SHOP)) as $mode => [$app_id, $shop_id]) {
    $expected[$mode . '_app_id'] = $app_id;
    $expected[$mode . '_token'] = $keys[$mode];
    $expected[$mode . '_shop_id'] = $shop_id;
    $expected[$mode . '_webhook_signing_secret'] = $secrets[$mode];
}

check('each app is kept with its shop\'s key, its shop and its signing secret, by its mode',
    array_intersect_key($settings, $expected) == $expected);
check('with the project, a webhook token of its own for each app, and the store\'s other settings as they were',
    ($settings['project_id'] ?? '') === PROJECT_ID && ($settings['project_name'] ?? '') === 'Shop A'
    && preg_match('/^[0-9a-f]{64}$/', $settings['sandbox_webhook_token'] ?? '') === 1
    && preg_match('/^[0-9a-f]{64}$/', $settings['live_webhook_token'] ?? '') === 1
    && $settings['sandbox_webhook_token'] !== $settings['live_webhook_token']
    && ($settings['title'] ?? '') === 'Pay with PaymentHood' && ($settings['enabled'] ?? '') === 'yes'
    && ($settings['testmode'] ?? '') === 'yes');

$subscriptions = array_slice($run['requests'], 1);
$put = static function (string $app_id, string $shop_id, string $key, string $token) use ($subscriptions): bool {
    foreach ($subscriptions as $request) {
        if ($request['method'] === 'PUT' && $request['url'] === CONSOLE_API . '/apps/' . $app_id . '/shops/' . $shop_id . '/event-subscription') {
            return ($request['headers']['Authorization'] ?? '') === 'Bearer ' . $key
                && $request['body'] === array(
                    'url'                          => WEBHOOK_URL,
                    'authorizationHeaderScheme'    => 'Bearer',
                    'authorizationHeaderParameter' => $token,
                )
                && $request['redirection'] === 0 && $request['timeout'] === 30;
        }
    }

    return false;
};

check('then PUT {console}/apps/{sandbox app}/shops/{its shop}/event-subscription with the sandbox key and token, the store\'s own address, never the request\'s Host',
    $put('sandboxapp', SANDBOX_SHOP, $keys['sandbox'], $settings['sandbox_webhook_token'] ?? ''));
check('and PUT {console}/apps/{live app}/shops/{its shop}/event-subscription with the live key and token',
    $put('liveapp', LIVE_SHOP, $keys['live'], $settings['live_webhook_token'] ?? ''));
check('three calls in all, and no PATCH of an app (v1\'s webhook header)', count($run['calls']) === 3
    && preg_grep('/^PATCH /', $run['calls']) === array());
check('each app kept as subscribed, once its subscription was set', ($settings['sandbox_subscribed'] ?? '') === 'yes'
    && ($settings['live_subscribed'] ?? '') === 'yes');

World::$options['woocommerce_paymenthood_settings'] = $settings;
World::answer('GET', MERCHANT_API . '/v2/apps/sandboxapp/payment-profiles?currency=USD', 200, array(array('profileId' => 'p1',
    'name' => 'Stripe', 'providerType' => 'Stripe', 'currency' => 'USD', 'paymentMethodType' => 'CreditCard', 'canSaveMethods' => true)));
$connected = new PaymentHood_Gateway();
check('the store is connected, and offers PaymentHood at checkout', !$connected->needs_setup() && $connected->is_available());

// ---------------------------------------------------------------------------------------------------------------------
section('The settings\' cards of the two apps');

/** The app as GET /v2/apps/{appId} answers it: its onboarding not done (no payment captured yet). */
function app_answer(string $app_id, bool $is_sandbox, string $shop_id): array
{
    return array('appId' => $app_id, 'isSandbox' => $is_sandbox, 'isActive' => true, 'projectEndTime' => null,
        'isSetupCompleted' => false, 'client' => array('shopId' => $shop_id, 'scopes' => array('payments.write')));
}

$gateway = store($settings);
World::answer('GET', MERCHANT_API . '/v2/apps/sandboxapp', 200, app_answer('sandboxapp', true, SANDBOX_SHOP));
World::answer('GET', MERCHANT_API . '/v2/apps/liveapp', 200, app_answer('liveapp', false, LIVE_SHOP));
World::answer('GET', MERCHANT_API . '/v2/apps/sandboxapp/payment-profiles?currency=USD', 200, array());
World::answer('GET', MERCHANT_API . '/v2/apps/liveapp/payment-profiles?currency=USD', 200, array(array('profileId' => 'p2',
    'name' => 'Stripe', 'providerType' => 'Stripe', 'currency' => 'USD', 'paymentMethodType' => 'CreditCard', 'canSaveMethods' => true)));
$html = $gateway->generate_paymenthood_app_setup_html('app_setup', $gateway->form_fields['app_setup']);
$byUrl = array();

foreach (World::$requests as $request) {
    $byUrl[$request['url']] = $request['headers']['Authorization'] ?? '';
}

check('each app is read with its own key, and its gateways in the store\'s currency too, as the checkout asks for them',
    ($byUrl[MERCHANT_API . '/v2/apps/sandboxapp'] ?? null) === 'Bearer ' . $keys['sandbox']
    && ($byUrl[MERCHANT_API . '/v2/apps/liveapp'] ?? null) === 'Bearer ' . $keys['live']
    && ($byUrl[MERCHANT_API . '/v2/apps/sandboxapp/payment-profiles?currency=USD'] ?? null) === 'Bearer ' . $keys['sandbox']
    && ($byUrl[MERCHANT_API . '/v2/apps/liveapp/payment-profiles?currency=USD'] ?? null) === 'Bearer ' . $keys['live']);
check('an app with no gateway for the store\'s currency: setup incomplete; one with a gateway (the sandbox\'s Test Provider '
    . 'too): complete, whatever its onboarding says',
    strpos($html, 'paymenthood-env-card--sandbox paymenthood-env-card--pending') !== false
    && strpos($html, 'paymenthood-env-card--live paymenthood-env-card--complete') !== false);
check('and the one with none names the store\'s currency, as the Joomla plugins\' cards do', substr_count($html, 'No gateway takes USD') === 1
    && strpos($html, 'Setup incomplete') === false);
check('both buttons open the app\'s gateways page in the console',
    strpos($html, 'href="https://console.paymenthood.com/apps/sandboxapp/gateways"') !== false
    && strpos($html, 'href="https://console.paymenthood.com/apps/liveapp/gateways"') !== false);

$gateway = store($settings);
World::answer('GET', MERCHANT_API . '/v2/apps/sandboxapp', 401, problem(401, 'unauthenticated'));
World::answer('GET', MERCHANT_API . '/v2/apps/liveapp', 200, app_answer('liveapp', false, LIVE_SHOP));
World::answer('GET', MERCHANT_API . '/v2/apps/liveapp/payment-profiles?currency=USD', 200, array());
World::$requests = array();
$html = $gateway->generate_paymenthood_app_setup_html('app_setup', $gateway->form_fields['app_setup']);
check('a key PaymentHood no longer takes: its card says the app could not be loaded, and its gateways are not asked',
    substr_count($html, 'Unable to load app details') === 1
    && array_filter(World::$requests, function ($request) {
        return strpos($request['url'], '/v2/apps/sandboxapp/payment-profiles') !== false;
    }) === array());

// Astra, review 17b: the cards read the gateways as the checkout does, a list is kept per key, and a card names what it
// can't load
function profile_requests(): array
{
    return array_values(array_filter(World::$requests, function ($request) {
        return strpos($request['url'], '/payment-profiles') !== false;
    }));
}

$gateway = store($settings);
World::answer('GET', MERCHANT_API . '/v2/apps/sandboxapp', 200, app_answer('sandboxapp', true, SANDBOX_SHOP));
World::answer('GET', MERCHANT_API . '/v2/apps/liveapp', 200, app_answer('liveapp', false, LIVE_SHOP));
World::answer('GET', MERCHANT_API . '/v2/apps/sandboxapp/payment-profiles?currency=USD', 200, array(null));
World::answer('GET', MERCHANT_API . '/v2/apps/liveapp/payment-profiles?currency=USD', 200, array('error' => 'unavailable'));
$html = $gateway->generate_paymenthood_app_setup_html('app_setup', $gateway->form_fields['app_setup']);
check('a gateway list that does not read as one leaves both cards "Setup incomplete", never complete',
    substr_count($html, 'Setup incomplete') === 2 && strpos($html, 'paymenthood-env-card--complete') === false);

$gateway = store($settings);
World::$storeCurrency = 'USDT';
World::answer('GET', MERCHANT_API . '/v2/apps/sandboxapp', 200, app_answer('sandboxapp', true, SANDBOX_SHOP));
World::answer('GET', MERCHANT_API . '/v2/apps/liveapp', 200, app_answer('liveapp', false, LIVE_SHOP));
World::$requests = array();
$html = $gateway->generate_paymenthood_app_setup_html('app_setup', $gateway->form_fields['app_setup']);
World::$storeCurrency = 'USD';
check('a currency PaymentHood has no code for (a custom one, as USDT): both cards name it, and no list is asked',
    substr_count($html, 'No gateway takes USDT') === 2 && profile_requests() === array());

$partial = $settings;
$partial['live_app_id'] = '';
$gateway = store($partial);
World::answer('GET', MERCHANT_API . '/v2/apps/sandboxapp', 200, app_answer('sandboxapp', true, SANDBOX_SHOP));
World::answer('GET', MERCHANT_API . '/v2/apps/liveapp', 200, app_answer('liveapp', false, LIVE_SHOP));
World::answer('GET', MERCHANT_API . '/v2/apps/sandboxapp/payment-profiles?currency=USD', 200, array());
World::$requests = array();
$html = $gateway->generate_paymenthood_app_setup_html('app_setup', $gateway->form_fields['app_setup']);
check('an app the store holds no connection of: its card says so, and nothing is asked of it',
    substr_count($html, 'Not connected. Connect the store again.') === 1
    && strpos($html, 'Unable to load app details') === false
    && array_filter(World::$requests, function ($request) {
        return strpos($request['url'], '/v2/apps/liveapp') !== false;
    }) === array());

$gateway = store($settings);
$read = new ReflectionMethod($gateway, 'get_currency_profiles');
$read->setAccessible(true);
$live = array('environment' => 'live', 'app_id' => 'liveapp', 'key' => $keys['live'], 'shop_id' => LIVE_SHOP);
World::answer('GET', MERCHANT_API . '/v2/apps/liveapp/payment-profiles?currency=EUR', 200, array(array('profileId' => 'p2',
    'name' => 'Stripe', 'providerType' => 'Stripe', 'currency' => 'EUR', 'paymentMethodType' => 'CreditCard')));
$first = $read->invoke($gateway, $live, 'EUR');
World::$answers['GET ' . MERCHANT_API . '/v2/apps/liveapp/payment-profiles?currency=EUR'] = array();
World::answer('GET', MERCHANT_API . '/v2/apps/liveapp/payment-profiles?currency=EUR', 200, array());
World::$requests = array();
$again = $read->invoke($gateway, $live, 'EUR');
$live['key'] = $keys['live'] . 'x';
$rotated = $read->invoke($gateway, $live, 'EUR');
check('a list is kept for its key alone: the same key reads the kept one, a new key asks again',
    is_array($first) && count($first) === 1 && $again === $first && $rotated === array() && count(profile_requests()) === 1);

// the settings page's failed read leaves the checkout's kept list as it was
World::$answers['GET ' . MERCHANT_API . '/v2/apps/liveapp/payment-profiles?currency=EUR'] = array();
World::answer('GET', MERCHANT_API . '/v2/apps/liveapp/payment-profiles?currency=EUR', 429, problem(429, 'tooManyRequests'));
$failed = $read->invoke($gateway, $live, 'EUR', true);
$kept = $read->invoke($gateway, $live, 'EUR');
check('a failed read from the settings page keeps the checkout\'s list', $failed === null && $kept === array());

// ---------------------------------------------------------------------------------------------------------------------
section('A connect again, and answers the store refuses');

$run2 = callback($settings, array(200, connection()));
check('to the same apps: the webhook tokens are kept', ($run2['settings']['sandbox_webhook_token'] ?? '') === $settings['sandbox_webhook_token']
    && ($run2['settings']['live_webhook_token'] ?? '') === $settings['live_webhook_token']
    && strpos((string) ($run2['halt'] !== null ? $run2['halt']->target : ''), 'paymenthood_setup=success') !== false);

$run3 = callback($settings, array(200, connection(array('appId' => 'sandboxapp2'), array('appId' => 'liveapp2'))));
check('to other apps: new webhook tokens, and the settings say the project was replaced',
    ($run3['settings']['sandbox_webhook_token'] ?? '') !== $settings['sandbox_webhook_token']
    && in_array('PUT ' . CONSOLE_API . '/apps/sandboxapp2/shops/' . SANDBOX_SHOP . '/event-subscription', $run3['calls'], true)
    && strpos((string) ($run3['halt'] !== null ? $run3['halt']->target : ''), 'paymenthood_setup=replaced') !== false);

$v1 = array('sandbox_app_id' => 'sandboxapp', 'sandbox_token' => 'eyJhbGciOiJIUzI1NiJ9.e30.v1sandbox', 'live_app_id' => 'liveapp',
    'live_token' => 'eyJhbGciOiJIUzI1NiJ9.e30.v1live', 'sandbox_webhook_token' => bin2hex(random_bytes(32)),
    'live_webhook_token' => bin2hex(random_bytes(32))) + $before;
$run4 = callback($v1, array(200, connection()));
World::$options['woocommerce_paymenthood_settings'] = $run4['settings'];
check('a store connected by an earlier version, connected again: its v1 tokens replaced by v2 keys, and connected',
    ($run4['settings']['sandbox_token'] ?? '') === $keys['sandbox'] && ($run4['settings']['live_token'] ?? '') === $keys['live']
    && !(new PaymentHood_Gateway())->needs_setup());

foreach (array(
    'v1\'s tokens (no apiKey)'                 => connection(array('apiKey' => null, 'authorizationCode' => 'eyJhbGciOiJIUzI1NiJ9.e30.x'),
        array('apiKey' => null)),
    'a live key for the sandbox app'          => connection(array('apiKey' => $keys['live'])),
    'no signing secret'                       => connection(array('webhookSigningSecret' => '')),
    'a shop that is no id'                    => connection(array(), array('shopId' => 'shop-1')),
    'one app'                                 => array('projectId' => PROJECT_ID, 'projectName' => 'Shop A', 'apps' => array(connection()['apps'][0])),
) as $what => $body) {
    $run = callback($before, array(200, $body));
    check("an answer with $what: refused, nothing kept and no subscription set", error_page($run, 'connect_invalid_answer')
        && $run['settings'] === $before && count($run['calls']) === 1);
}

$run = callback($before, array(401, array('typeName' => 'UnauthorizedAccessException')));
check('a code that ran out of time: refused with its own message, nothing kept', error_page($run, 'connect_code_expired')
    && $run['settings'] === $before);

$run = callback($before, array(200, connection()), array('liveapp' => array(403, array('typeName' => 'UnauthorizedAccessException'))));
check('a subscription PaymentHood refuses: the error page names the app, the keys stay kept', error_page($run, 'connect_webhook_not_registered')
    && strpos($run['halt']->target, 'Live') !== false && strpos($run['halt']->target, 'Sandbox') === false
    && ($run['settings']['live_token'] ?? '') === $keys['live']);
check('and that app is kept as not subscribed, the other as subscribed', !isset($run['settings']['live_subscribed'])
    && ($run['settings']['sandbox_subscribed'] ?? '') === 'yes');

$liveRefused = $run['settings'];
$gateway = store(array('testmode' => 'no') + $liveRefused);
$liveOffered = $gateway->is_available();
$liveCalls = World::$httpCalls;
$gateway = store($liveRefused);
World::answer('GET', MERCHANT_API . '/v2/apps/sandboxapp/payment-profiles?currency=USD', 200, array(array('profileId' => 'p1',
    'name' => 'Stripe', 'providerType' => 'Stripe', 'currency' => 'USD', 'paymentMethodType' => 'CreditCard', 'canSaveMethods' => true)));
check('so the store offers no checkout through the live app until a connect again, and still does through the sandbox app',
    $liveOffered === false && $liveCalls === array() && $gateway->is_available() && $gateway->needs_setup());

$run = callback($settings, array(200, connection()), array('liveapp' => array(500, array('typeName' => 'Exception'))));
check('a connect again whose live subscription fails: the live app no longer kept as subscribed', !isset($run['settings']['live_subscribed'])
    && ($run['settings']['sandbox_subscribed'] ?? '') === 'yes');

// The connection's write, the auto-enable flag's, then the subscriptions'
$run = callback($before, array(200, connection()), array(), 3);
check('the subscriptions\' write not going through: the error page, never the connect\'s success', error_page($run, 'connect_not_saved')
    && !isset($run['settings']['sandbox_subscribed']) && !isset($run['settings']['live_subscribed']));

$run = callback($before, array(200, connection()), array('sandboxapp' => array(500, array('typeName' => 'Exception'))));
check('the first subscription refused: the second is still set, and the error page names the first', error_page($run, 'connect_webhook_not_registered')
    && strpos($run['halt']->target, 'Sandbox') !== false && strpos($run['halt']->target, 'Live') === false
    && in_array('PUT ' . CONSOLE_API . '/apps/liveapp/shops/' . LIVE_SHOP . '/event-subscription', $run['calls'], true));

$run = callback($before, array(200, connection()), array('sandboxapp' => array(500, array()), 'liveapp' => array(0, '')));
check('both refused: the error page names both', error_page($run, 'connect_webhook_not_registered')
    && strpos($run['halt']->target, 'Sandbox, Live') !== false);

// ---------------------------------------------------------------------------------------------------------------------
section('Ready only with each app\'s key, shop, webhook token, signing secret and subscription');

foreach (array('sandbox_shop_id', 'sandbox_webhook_token', 'sandbox_webhook_signing_secret', 'sandbox_subscribed') as $part) {
    $partial = array_diff_key($settings, array($part => true));
    $gateway = store($partial);
    check("a store without its $part: not connected, and not offered at checkout in that mode", $gateway->needs_setup()
        && !$gateway->is_available() && World::$httpCalls === array());
}

check('a store without its live shop id: not connected', store(array_diff_key($settings, array('live_shop_id' => true)))->needs_setup());

// ---------------------------------------------------------------------------------------------------------------------
section('Disconnecting ends both shops\' events first');

$gateway = store($settings);
as_admin();
$_POST = add_magic_quotes(array('paymenthood_disconnect_nonce' => 'nonce-paymenthood_disconnect'));
World::answer('PUT', CONSOLE_API . '/apps/sandboxapp/shops/' . SANDBOX_SHOP . '/event-subscription', 200, array('url' => null));
World::answer('PUT', CONSOLE_API . '/apps/liveapp/shops/' . LIVE_SHOP . '/event-subscription', 500, array('typeName' => 'Exception'));
$halt = halted(static function () use ($gateway): void {
    $gateway->disconnect_handler();
});
$ends = array_values(array_filter(World::$requests, static function (array $request): bool {
    return $request['method'] === 'PUT';
}));
check('each shop\'s subscription ended (no url) with its own key, before the keys are gone', count($ends) === 2
    && $ends[0]['rawBody'] === '{"url":null}' && $ends[1]['rawBody'] === '{"url":null}'
    && ($ends[0]['headers']['Authorization'] ?? '') === 'Bearer ' . $keys['sandbox']
    && ($ends[1]['headers']['Authorization'] ?? '') === 'Bearer ' . $keys['live']);
check('one PaymentHood refuses does not stop the disconnect: the connection is gone', $halt !== null && $halt->kind === 'redirect'
    && strpos($halt->target, 'paymenthood_setup=disconnected') !== false
    && array_intersect_key(World::$options['woocommerce_paymenthood_settings'], array_flip(array('sandbox_token', 'live_token',
        'sandbox_shop_id', 'live_shop_id', 'sandbox_webhook_signing_secret'))) === array());

$found = secrets_in($logLines, array_merge(array_values($keys), array_values($secrets), $codes, array(
    $settings['sandbox_webhook_token'],
    $settings['live_webhook_token'],
    $run3['settings']['sandbox_webhook_token'] ?? '',
)));
check(sprintf('no log line holds a key, a secret, a webhook token, the code or the verifier (%d lines)', count($logLines))
    . ($found === array() ? '' : ': found ' . implode(', ', array_slice($found, 0, 3))), $found === array() && count($logLines) >= 10);

// ---------------------------------------------------------------------------------------------------------------------
section('The connect names the store\'s currency, in which the console adds the Test provider to the sandbox app');

foreach (array('EUR' => 'EUR', 'usd' => 'USD', 'EURO' => null, '' => null, 'THROW' => null) as $storeCurrency => $sent) {
    $gateway = store(array('enabled' => 'yes', 'testmode' => 'yes'));
    as_admin();
    World::$storeCurrency = (string) $storeCurrency;
    $_POST = add_magic_quotes(array('paymenthood_connect_nonce' => 'nonce-paymenthood_connect'));
    $halt = halted(static function () use ($gateway): void {
        $gateway->connect_start_handler();
    });
    $query = array();
    parse_str((string) parse_url($halt !== null ? $halt->target : '', PHP_URL_QUERY), $query);
    check(sprintf('a store in "%s": %s', $storeCurrency, $sent === null ? 'no currency, and the connect goes on' : 'currency=' . $sent),
        $halt !== null && $halt->kind === 'redirect' && ($query['apiVersion'] ?? null) === '2' && ($query['currency'] ?? null) === $sent);
}
World::$storeCurrency = 'USD';

finish();
