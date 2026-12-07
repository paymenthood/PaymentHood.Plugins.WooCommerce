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
function callback(array $settings, array $answer, array $subscriptions = array(), int $failWriteAt = 0,
    ?callable $before = null): array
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

    if ($before !== null) {
        $before();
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

// The console API names an error's type TypeName, as GrayMint's error body does; an older answer named it typeName
$run = callback($before, array(400, array('TypeName' => 'ProjectClosedException', 'Message' => 'Project ' . PROJECT_ID . ' is closed.',
    'Data' => array('ProblemCode' => 'projectClosed'))));
check('a closed project, as the console API answers it (TypeName): refused with its own message, nothing kept',
    error_page($run, 'connect_project_closed') && $run['settings'] === $before);
check('and the log says so by a reason of the plugin\'s own, never the answer\'s type name',
    count(preg_grep('/refused the connect.*"reason":"project_closed"/', log_lines())) === 1
    && preg_grep('/ProjectClosedException/', log_lines()) === array());

$run = callback($before, array(400, array('typeName' => 'PaymentHood.Services.Exceptions.ProjectClosedException')));
check('a closed project named as an older answer did (typeName): refused with its own message', error_page($run, 'connect_project_closed')
    && $run['settings'] === $before);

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

// ---------------------------------------------------------------------------------------------------------------------
section('Disconnecting retires each app\'s key at PaymentHood, and says which it could not');

const RETIRE_URL = CONSOLE_API . '/shop-keys/current';

/**
 * A disconnect of a store with $settings by admin 7, each shop's events ended (200) and each key's retirement answered
 * as $retire says by mode (204 where none is named; 0: no answer); then the settings page it is sent back to, seen first
 * by $viewer, then by the admin who disconnected: the halt, the requests, the page's notices and the settings left.
 */
function disconnect(array $settings, array $retire = array(), int $viewer = 7, array $ends = array(),
    ?callable $meanwhile = null): array
{
    global $logLines;

    $gateway = store($settings);
    as_admin();
    $_POST = add_magic_quotes(array('paymenthood_disconnect_nonce' => 'nonce-paymenthood_disconnect'));

    foreach (array('sandbox' => 'sandboxapp', 'live' => 'liveapp') as $mode => $app_id) {
        $shop_id = $mode === 'sandbox' ? SANDBOX_SHOP : LIVE_SHOP;
        $end = $ends[$mode] ?? array(200, array('url' => null));
        World::answer('PUT', CONSOLE_API . '/apps/' . $app_id . '/shops/' . $shop_id . '/event-subscription', $end[0], $end[1]);
    }

    answer_retirements($settings, $retire);

    // another request's write while the last retirement is on its way
    if ($meanwhile !== null) {
        $last = array_pop(World::$onCall['DELETE ' . RETIRE_URL]);
        World::$onCall['DELETE ' . RETIRE_URL][] = static function () use ($last, $meanwhile): void {
            $last();
            $meanwhile();
        };
    }

    $halt = halted(static function () use ($gateway): void {
        $gateway->disconnect_handler();
    });
    $requests = World::$requests;

    // the settings page the admin is sent back to, in the same session
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_POST = array();
    $seen = array();

    // the result the disconnect named in the address it sent its admin to
    $result = $halt !== null && preg_match('/paymenthood_setup=([a-z_]+)/', $halt->target, $named) === 1 ? $named[1] : 'disconnected';

    foreach (array_unique(array($viewer, 7)) as $user_id) {
        World::$userId = $user_id;
        $seen[$user_id] = settings_page_notices($result);
    }

    $logLines = array_merge($logLines, log_lines());

    return array(
        'halt'     => $halt,
        'requests' => $requests,
        'notices'  => $seen[7],
        'viewer'   => $seen[$viewer],
        'settings' => World::$options['woocommerce_paymenthood_settings'] ?? array(),
        'logs'     => log_lines(),
    );
}

/**
 * The retirements of the keys $settings hold, each answered by the key it carries, as PaymentHood answers each key alone:
 * as $retire says by mode, 204 where none is named; any other key 500.
 */
function answer_retirements(array $settings, array $retire): void
{
    $answers = array();

    foreach (array('sandbox', 'live') as $mode) {
        $key = (string) ($settings[$mode . '_token'] ?? '');
        $answers[$key] = $retire[$mode] ?? array(204, '');
    }

    World::$onCall['DELETE ' . RETIRE_URL] = array();
    World::$answers['DELETE ' . RETIRE_URL] = array();

    foreach (array('sandbox', 'live') as $mode) {
        World::$onCall['DELETE ' . RETIRE_URL][] = static function () use ($answers): void {
            $request = World::$requests[count(World::$requests) - 1];
            $key = substr((string) ($request['headers']['Authorization'] ?? ''), strlen('Bearer '));
            $answer = $answers[$key] ?? array(500, '');
            World::$answers['DELETE ' . RETIRE_URL] = array(array($answer[0], is_string($answer[1]) ? $answer[1] : (string) json_encode($answer[1])));
        };
    }
}

/** The notices of the settings page a connect or a disconnect sends its admin back to, as the signed-in user sees them. */
function settings_page_notices(string $result = 'disconnected'): string
{
    $_GET = add_magic_quotes(array('page' => 'wc-settings', 'tab' => 'checkout', 'section' => 'paymenthood',
        'paymenthood_setup' => $result));
    ob_start();
    (new PaymentHood_Gateway())->render_admin_notices();

    return (string) ob_get_clean();
}

/** The run's requests of a method and address, in order. */
function requests_to(array $run, string $method, string $url): array
{
    return array_values(array_filter($run['requests'], static function (array $request) use ($method, $url): bool {
        return $request['method'] === $method && $request['url'] === $url;
    }));
}

/** Whether the run's settings hold nothing of the connection. */
function connection_gone(array $run): bool
{
    return $run['halt'] !== null && $run['halt']->kind === 'redirect'
        && strpos($run['halt']->target, 'paymenthood_setup=disconnected') !== false
        && array_intersect_key($run['settings'], array_flip(array('project_id', 'sandbox_token', 'live_token', 'sandbox_app_id',
            'live_app_id', 'sandbox_shop_id', 'live_shop_id'))) === array();
}

/** The console's page a warning links: the app's shop's, or the console's apps where an id is not known. */
function shop_page(string $app_id, string $shop_id): string
{
    return $app_id === '' || $shop_id === ''
        ? 'https://console.paymenthood.com/apps'
        : 'https://console.paymenthood.com/apps/' . $app_id . '/shops/' . $shop_id;
}

/** Whether the page warns that the key of $label's app ($app_id, its shop $shop_id) may be active, with its shop's page. */
function warns_of(array $run, string $label, string $app_id, string $shop_id): bool
{
    return strpos($run['notices'], 'PaymentHood could not confirm that the store’s key of the ' . $label . ' app was retired; if it is still active, revoke it in the PaymentHood console, <a href="' . shop_page($app_id, $shop_id) . '"') !== false;
}

/** Whether the page warns that the events of $label's app may still come, with its shop's page. */
function warns_of_events(array $run, string $label, string $app_id, string $shop_id): bool
{
    return strpos($run['notices'], 'PaymentHood could not confirm that the store’s events of the ' . $label . ' app were stopped, so it may still send them; stop them in the PaymentHood console, <a href="' . shop_page($app_id, $shop_id) . '"') !== false;
}

$run = disconnect($settings);
$retirements = requests_to($run, 'DELETE', RETIRE_URL);
$order = array_map(static function (array $request): string {
    return $request['method'] . ' ' . $request['url'] . ' ' . ($request['headers']['Authorization'] ?? '');
}, $run['requests']);

check('each key retires itself: DELETE {console}/shop-keys/current with that app\'s own key as Bearer, no body, JSON accepted',
    count($retirements) === 2
    && ($retirements[0]['headers']['Authorization'] ?? '') === 'Bearer ' . $keys['sandbox']
    && ($retirements[1]['headers']['Authorization'] ?? '') === 'Bearer ' . $keys['live']
    && $retirements[0]['rawBody'] === null && $retirements[1]['rawBody'] === null
    && ($retirements[0]['headers']['Accept'] ?? '') === 'application/json');
check('each after its own shop\'s events ended, with the same key', $order === array(
    'PUT ' . CONSOLE_API . '/apps/sandboxapp/shops/' . SANDBOX_SHOP . '/event-subscription Bearer ' . $keys['sandbox'],
    'DELETE ' . RETIRE_URL . ' Bearer ' . $keys['sandbox'],
    'PUT ' . CONSOLE_API . '/apps/liveapp/shops/' . LIVE_SHOP . '/event-subscription Bearer ' . $keys['live'],
    'DELETE ' . RETIRE_URL . ' Bearer ' . $keys['live'],
));
$ends = array_values(array_filter($run['requests'], static function (array $request): bool {
    return $request['method'] === 'PUT';
}));
check('following no redirect, and stopping after 10 seconds, the ends and the retirements alike, as each carries a key',
    count($retirements) === 2 && $retirements[0]['redirection'] === 0 && $retirements[1]['redirection'] === 0
    && $retirements[0]['timeout'] === 10 && $retirements[1]['timeout'] === 10
    && count($ends) === 2 && $ends[0]['timeout'] === 10 && $ends[1]['timeout'] === 10);
check('both retired (204): the connection is gone, and the page says so with no warning', connection_gone($run)
    && strpos($run['notices'], 'This store is disconnected.') !== false
    && strpos($run['notices'], 'could not confirm') === false);
check('and the log says each app\'s key was retired, by its app', count(preg_grep('/key retired.*sandboxapp/i', $run['logs'])) === 1
    && count(preg_grep('/key retired.*liveapp/i', $run['logs'])) === 1);

foreach (array(
    'PaymentHood not reached for the live key'      => array('live', array(0, '')),
    'the sandbox key answered 500'                  => array('sandbox', array(500, array('TypeName' => 'BodyMarkerException',
        'Message' => 'body-marker-text'))),
    'the live key answered 401'                     => array('live', array(401, array('TypeName' => 'BodyMarkerException',
        'Message' => 'body-marker-text'))),
    'the live key answered 200, not 204'            => array('live', array(200, 'body-marker-text')),
) as $what => [$mode, $answer]) {
    $run = disconnect($settings, array($mode => $answer));
    $label = $mode === 'live' ? 'Live' : 'Sandbox';
    $other = $mode === 'live' ? 'Sandbox' : 'Live';
    $app_id = $mode . 'app';
    $shop_id = $mode === 'live' ? LIVE_SHOP : SANDBOX_SHOP;

    check("$what: the store is disconnected all the same, both keys asked", connection_gone($run)
        && count(requests_to($run, 'DELETE', RETIRE_URL)) === 2
        && strpos($run['notices'], 'This store is disconnected.') !== false);
    check("$what: the page warns that the $label app's key stays valid, with its shop's page in the console, and of no other",
        warns_of($run, $label, $app_id, $shop_id) && strpos($run['notices'], 'key of the ' . $other . ' app') === false);
    $why = $answer[0] === 0 ? '/"reason":"unreachable"/' : '/"status_code":' . $answer[0] . ',"reason":"unexpected_status"/';
    check("$what: the log names the app whose key was not retired, its status and a reason of the plugin's own",
        count($not_retired = preg_grep('/key not retired.*' . $app_id . '/i', $run['logs'])) === 1
        && count(preg_grep($why, $not_retired)) === 1);
    check("$what: and no log line holds the answer's body, its type's name nor a transport's words",
        preg_grep('/body-marker|BodyMarker|cURL error/i', $run['logs']) === array());
}

$run = disconnect($settings, array('sandbox' => array(0, ''), 'live' => array(503, '')));
check('neither key retired: the page warns of both', warns_of($run, 'Sandbox', 'sandboxapp', SANDBOX_SHOP)
    && warns_of($run, 'Live', 'liveapp', LIVE_SHOP) && connection_gone($run));

$shown = $run['notices'];
$again = settings_page_notices();
check('the warning is shown once: the page opened again says the store is disconnected alone',
    strpos($shown, 'could not confirm') !== false && strpos($again, 'This store is disconnected.') !== false
    && strpos($again, 'could not confirm') === false);

$other_admin = disconnect($settings, array('live' => array(0, '')), 8);
check('the warning is the admin\'s who disconnected: another admin\'s page shows none, and theirs shows it after',
    strpos($other_admin['viewer'], 'This store is disconnected.') !== false && strpos($other_admin['viewer'], 'could not confirm') === false
    && warns_of($other_admin, 'Live', 'liveapp', LIVE_SHOP));

$run = disconnect($v1);
check('a store connected by an earlier version (v1 tokens): no token is sent to be retired, and it is disconnected',
    requests_to($run, 'DELETE', RETIRE_URL) === array() && connection_gone($run)
    && strpos($run['notices'], 'could not confirm') === false);

$found = secrets_in(array($shown, $again, $other_admin['notices'], $other_admin['viewer']), array_values($keys));
check('no notice of a disconnect holds a key', $found === array());

// E5: a shop's events not confirmed ended are named apart from its key, even where the key was retired
$run = disconnect($settings, array(), 7, array('live' => array(500, array('TypeName' => 'Exception'))));
check('the live shop\'s events end refused, its key retired: the page warns that the live events may still come, with its '
    . 'shop\'s page, and of no key', connection_gone($run) && warns_of_events($run, 'Live', 'liveapp', LIVE_SHOP)
    && strpos($run['notices'], 'store’s events of the Sandbox app') === false
    && strpos($run['notices'], 'store’s key of the') === false);
$run = disconnect($settings, array(), 7, array('sandbox' => array(0, '')));
check('the sandbox shop\'s events end not answered: the page warns of the sandbox events', warns_of_events($run, 'Sandbox',
    'sandboxapp', SANDBOX_SHOP));

// E8: a key the store holds without its shop or app: retired by the key alone, its events not ended for want of an
// address, and both warnings link the console's apps
$run = disconnect(array('live_shop_id' => '') + $settings, array('live' => array(0, '')));
check('a live key with no shop id: retired all the same, its events not asked, and the warnings link the console\'s apps',
    count(requests_to($run, 'DELETE', RETIRE_URL)) === 2
    && requests_to($run, 'PUT', CONSOLE_API . '/apps/liveapp/shops//event-subscription') === array()
    && warns_of($run, 'Live', 'liveapp', '') && warns_of_events($run, 'Live', 'liveapp', '')
    && strpos($run['notices'], '/apps//shops') === false && strpos($run['notices'], '/apps/liveapp/shops"') === false);
$run = disconnect(array('live_app_id' => '') + $settings, array('live' => array(0, '')));
check('a live key with no app id: retired all the same, and the warning links the console\'s apps',
    count(requests_to($run, 'DELETE', RETIRE_URL)) === 2 && warns_of($run, 'Live', '', LIVE_SHOP)
    && strpos($run['notices'], '/apps//shops') === false);

// E8: a key's mode is its own, by its prefix, whatever slot it sits in
$misplaced = new_key('live');
$run = disconnect(array('sandbox_token' => $misplaced) + $settings, array('sandbox' => array(0, '')));
check('a live key in the sandbox slot: retired with that key, and named the Live app\'s',
    ($retired = requests_to($run, 'DELETE', RETIRE_URL)) !== array()
    && ($retired[0]['headers']['Authorization'] ?? '') === 'Bearer ' . $misplaced
    && warns_of($run, 'Live', 'sandboxapp', SANDBOX_SHOP)
    && strpos($run['notices'], 'store’s key of the Sandbox app') === false);

// E2: a connection saved meanwhile, by another admin's connect while the retirements were on their way, is never cleared
$newer = array('sandbox_token' => new_key('sandbox'), 'live_token' => new_key('live'), 'sandbox_app_id' => 'sandboxapp3',
    'live_app_id' => 'liveapp3') + $settings;
$run = disconnect($settings, array('live' => array(0, '')), 7, array(), static function () use ($newer): void {
    World::$options['woocommerce_paymenthood_settings'] = $newer;
});
check('a connection saved meanwhile survives the disconnect, which retired the one it read', count(requests_to($run, 'DELETE',
    RETIRE_URL)) === 2 && array_intersect_key($run['settings'], $newer) === $newer
    && ($run['requests'][3]['headers']['Authorization'] ?? '') === 'Bearer ' . $keys['live']);
check('and the page says the newer connection was kept, beside the warning of the key it read',
    strpos($run['notices'], 'The store was connected again while it was being disconnected, so that newer connection was kept.') !== false
    && warns_of($run, 'Live', 'liveapp', LIVE_SHOP));

// E7: a disconnect that finds no keys (a second press, its page not seen yet) never erases the warning waiting for its admin
$gateway = store($settings);
as_admin();
$_POST = add_magic_quotes(array('paymenthood_disconnect_nonce' => 'nonce-paymenthood_disconnect'));
answer_retirements($settings, array('live' => array(0, '')));
halted(static function () use ($gateway): void {
    $gateway->disconnect_handler();
});
$_SERVER['REQUEST_METHOD'] = 'POST';
$_POST = add_magic_quotes(array('paymenthood_disconnect_nonce' => 'nonce-paymenthood_disconnect'));
$second = new PaymentHood_Gateway();
halted(static function () use ($second): void {
    $second->disconnect_handler();
});
$_SERVER['REQUEST_METHOD'] = 'GET';
$run = array('notices' => settings_page_notices());
check('a second Disconnect, finding no keys, keeps the first one\'s warning for its admin', warns_of($run, 'Live', 'liveapp',
    LIVE_SHOP));

// and one that finds keys again (the store connected in between) adds its own warnings to those still waiting
$gateway = store($settings);
as_admin();
$_POST = add_magic_quotes(array('paymenthood_disconnect_nonce' => 'nonce-paymenthood_disconnect'));
answer_retirements($settings, array('live' => array(0, '')));
halted(static function () use ($gateway): void {
    $gateway->disconnect_handler();
});
World::$options['woocommerce_paymenthood_settings'] = $settings;
$_SERVER['REQUEST_METHOD'] = 'POST';
$_POST = add_magic_quotes(array('paymenthood_disconnect_nonce' => 'nonce-paymenthood_disconnect'));
answer_retirements($settings, array('sandbox' => array(0, '')));
$second = new PaymentHood_Gateway();
halted(static function () use ($second): void {
    $second->disconnect_handler();
});
$_SERVER['REQUEST_METHOD'] = 'GET';
$run = array('notices' => settings_page_notices());
check('a second Disconnect that finds keys again keeps the first one\'s warning beside its own', warns_of($run, 'Live', 'liveapp',
    LIVE_SHOP) && warns_of($run, 'Sandbox', 'sandboxapp', SANDBOX_SHOP));

// E10: the warnings' words are in the translation template
$pot = (string) file_get_contents(dirname(__DIR__) . '/languages/paymenthood.pot');
check('the .pot holds the warnings\' words and the newer connection\'s', strpos($pot, 'PaymentHood could not confirm that the store’s key of the %1$s app was retired') !== false
    && strpos($pot, 'PaymentHood could not confirm that the store’s events of the %1$s app were stopped') !== false
    && strpos($pot, 'The store was connected again while it was being disconnected, so that newer connection was kept.') !== false);

// ---------------------------------------------------------------------------------------------------------------------
section('A connect that replaces a working connection retires the old keys, once the new ones are in hand');

const SANDBOX_SHOP_2 = '0c1d2e3f-4a5b-4c6d-8e7f-9a0b1c2d3e4f';
const LIVE_SHOP_2 = '7e6d5c4b-3a29-4180-9f7e-6d5c4b3a2910';

$newKeys = array('sandbox' => new_key('sandbox'), 'live' => new_key('live'));

/** The connect's answer with new keys: another project's apps and shops, or the same apps' same shops. */
function replacing(bool $sameShops = false): array
{
    global $newKeys;

    $other = static function (string $app_id, string $shop_id) use ($sameShops): array {
        return $sameShops ? array() : array('appId' => $app_id, 'shopId' => $shop_id);
    };

    return connection(
        array('apiKey' => $newKeys['sandbox'], 'authorizationCode' => $newKeys['sandbox']) + $other('sandboxapp2', SANDBOX_SHOP_2),
        array('apiKey' => $newKeys['live'], 'authorizationCode' => $newKeys['live']) + $other('liveapp2', LIVE_SHOP_2)
    );
}

/**
 * The console's return to a store connected as $settings, the exchange answered with $answer; the old shops' ends answered
 * 200 and the old keys' retirements as $retire says by mode (204 where none is named); then the settings page the admin is
 * sent back to.
 */
function reconnect(array $settings, array $answer, array $retire = array(), int $failWriteAt = 0, array $ends = array()): array
{
    $run = callback($settings, $answer, array(), $failWriteAt, static function () use ($settings, $retire, $ends): void {
        foreach (array('sandbox', 'live') as $mode) {
            $old = CONSOLE_API . '/apps/' . ($settings[$mode . '_app_id'] ?? '') . '/shops/' . ($settings[$mode . '_shop_id'] ?? '')
                . '/event-subscription';

            if (!isset(World::$answers['PUT ' . $old])) {
                $end = $ends[$mode] ?? array(200, array('url' => null));
                World::answer('PUT', $old, $end[0], $end[1]);
            }
        }

        answer_retirements($settings, $retire);
    });

    $_SERVER['REQUEST_METHOD'] = 'GET';
    World::$userId = 7;
    $run['notices'] = settings_page_notices($run['halt'] !== null && strpos($run['halt']->target, 'paymenthood_setup=replaced') !== false
        ? 'replaced' : 'success');
    $run['logs'] = log_lines();

    return $run;
}

/** Each request of the run, as its method, its address and its key. */
function call_order(array $run): array
{
    return array_map(static function (array $request): string {
        return $request['method'] . ' ' . $request['url'] . ' ' . ($request['headers']['Authorization'] ?? '');
    }, $run['requests']);
}

$run = reconnect($settings, array(200, replacing()));
$sub = static function (string $app_id, string $shop_id): string {
    return CONSOLE_API . '/apps/' . $app_id . '/shops/' . $shop_id . '/event-subscription';
};
check('to another project: the old shops\' events end and the old keys retire, each with its own key, once the exchange has '
    . 'answered and before the new shops are subscribed', call_order($run) === array(
    'POST ' . CONSOLE_API . '/projects/' . PROJECT_ID . '/connections Bearer ' . $run['code'],
    'PUT ' . $sub('sandboxapp', SANDBOX_SHOP) . ' Bearer ' . $keys['sandbox'],
    'DELETE ' . RETIRE_URL . ' Bearer ' . $keys['sandbox'],
    'PUT ' . $sub('liveapp', LIVE_SHOP) . ' Bearer ' . $keys['live'],
    'DELETE ' . RETIRE_URL . ' Bearer ' . $keys['live'],
    'PUT ' . $sub('sandboxapp2', SANDBOX_SHOP_2) . ' Bearer ' . $newKeys['sandbox'],
    'PUT ' . $sub('liveapp2', LIVE_SHOP_2) . ' Bearer ' . $newKeys['live'],
));
$ends = array_values(array_filter($run['requests'], static function (array $request): bool {
    return $request['method'] === 'PUT' && $request['rawBody'] === '{"url":null}';
}));
$retirements = requests_to($run, 'DELETE', RETIRE_URL);
check('each old end with no address, each retirement with no body, neither following a redirect', count($ends) === 2
    && count($retirements) === 2 && $retirements[0]['rawBody'] === null && $retirements[1]['rawBody'] === null
    && $ends[0]['redirection'] === 0 && $retirements[0]['redirection'] === 0 && $retirements[1]['redirection'] === 0);
check('the new connection is stored and subscribed as before, and the page says the project was replaced, with no warning',
    ($run['settings']['sandbox_token'] ?? '') === $newKeys['sandbox'] && ($run['settings']['live_token'] ?? '') === $newKeys['live']
    && ($run['settings']['live_app_id'] ?? '') === 'liveapp2' && ($run['settings']['sandbox_subscribed'] ?? '') === 'yes'
    && ($run['settings']['live_subscribed'] ?? '') === 'yes' && $run['halt'] !== null
    && strpos($run['halt']->target, 'paymenthood_setup=replaced') !== false
    && strpos($run['notices'], 'could not confirm') === false);
check('and the log says each old key was retired, by its old app', count(preg_grep('/key retired.*sandboxapp"?[^2]/i', $run['logs'])) === 1
    && count(preg_grep('/key retired.*liveapp"?[^2]/i', $run['logs'])) === 1);

$run = reconnect($settings, array(200, replacing(true)));
check('to the same shops: no end of their events, as the new subscriptions replace them, and the old keys still retire',
    call_order($run) === array(
        'POST ' . CONSOLE_API . '/projects/' . PROJECT_ID . '/connections Bearer ' . $run['code'],
        'DELETE ' . RETIRE_URL . ' Bearer ' . $keys['sandbox'],
        'DELETE ' . RETIRE_URL . ' Bearer ' . $keys['live'],
        'PUT ' . $sub('sandboxapp', SANDBOX_SHOP) . ' Bearer ' . $newKeys['sandbox'],
        'PUT ' . $sub('liveapp', LIVE_SHOP) . ' Bearer ' . $newKeys['live'],
    ) && ($run['settings']['sandbox_token'] ?? '') === $newKeys['sandbox']
    && ($run['settings']['sandbox_webhook_token'] ?? '') === $settings['sandbox_webhook_token']);

foreach (array(
    'PaymentHood not reached for the old live key' => array('live', array(0, '')),
    'the old sandbox key answered 500'             => array('sandbox', array(500, array('TypeName' => 'Exception'))),
    'the old live key answered 401'                => array('live', array(401, array('TypeName' => 'AuthenticationException'))),
) as $what => [$mode, $answer]) {
    $run = reconnect($settings, array(200, replacing()), array($mode => $answer));
    $label = $mode === 'live' ? 'Live' : 'Sandbox';
    $other = $mode === 'live' ? 'Sandbox' : 'Live';

    check("$what: the new connection is stored and subscribed all the same", ($run['settings'][$mode . '_token'] ?? '') === $newKeys[$mode]
        && ($run['settings']['sandbox_subscribed'] ?? '') === 'yes' && ($run['settings']['live_subscribed'] ?? '') === 'yes'
        && $run['halt'] !== null && strpos($run['halt']->target, 'paymenthood_setup=replaced') !== false);
    check("$what: the page warns that the old $label app's key stays valid, with the old shop's page in the console, and of no other",
        warns_of($run, $label, $mode . 'app', $mode === 'live' ? LIVE_SHOP : SANDBOX_SHOP)
        && strpos($run['notices'], 'key of the ' . $other . ' app') === false);
    check("$what: the log names the old app whose key was not retired", count(preg_grep('/key not retired.*' . $mode . 'app/i', $run['logs'])) === 1);
}

$run = reconnect($settings, array(403, array('TypeName' => 'UnauthorizedAccessException')));
check('a connect PaymentHood refuses: no old key retired, no old shop\'s events ended, the old connection kept',
    requests_to($run, 'DELETE', RETIRE_URL) === array() && count($run['calls']) === 1 && $run['settings'] === $settings);

$run = reconnect($settings, array(200, connection(array('webhookSigningSecret' => ''))));
check('a connect whose answer the store refuses: no old key retired, the old connection kept',
    requests_to($run, 'DELETE', RETIRE_URL) === array() && count($run['calls']) === 1 && $run['settings'] === $settings);

$run = reconnect($settings, array(200, replacing()), array(), 1);
check('a connect whose store the database refuses: no old key retired, no old shop\'s events ended, the error page said',
    error_page($run, 'connect_not_saved') && requests_to($run, 'DELETE', RETIRE_URL) === array() && count($run['calls']) === 1);

$run = reconnect($settings, array(200, replacing()), array(), 0, array('live' => array(500, array('TypeName' => 'Exception'))));
check('an old shop\'s events end refused at a connect to another project: the page warns of the old live events',
    warns_of_events($run, 'Live', 'liveapp', LIVE_SHOP) && ($run['settings']['live_token'] ?? '') === $newKeys['live']);

$run = reconnect($settings, array(200, connection()));
check('an answer that gives back the keys the store holds: none of them retired, no shop\'s events ended',
    requests_to($run, 'DELETE', RETIRE_URL) === array() && count($run['calls']) === 3
    && ($run['settings']['live_token'] ?? '') === $keys['live']);

$run = reconnect($v1, array(200, replacing()));
check('a store connected by v1 tokens, connected again: no token sent to be retired, and the new keys stored',
    requests_to($run, 'DELETE', RETIRE_URL) === array() && ($run['settings']['live_token'] ?? '') === $newKeys['live']);

$found = secrets_in(array_merge($logLines, array($run['notices'])), array_merge(array_values($keys), array_values($newKeys)));
check('no log line nor notice of a connect holds an old or a new key', $found === array());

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
