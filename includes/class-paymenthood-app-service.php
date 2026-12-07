<?php

defined( 'ABSPATH' ) || exit;

/**
 * PaymentHood's console API (https://console-api.paymenthood.com/api): the connect, each shop's event subscription, and
 * the two anonymous reads the store's pages show gateways with.
 */
class PaymentHood_App_Service
{
    private const SANDBOX_KEY_PREFIX = 'ph_sandbox_';
    private const LIVE_KEY_PREFIX = 'ph_live_';

    // A disconnect's and a replaced connection's calls, each a key's: four at most in one admin's request, which a host
    // may end early.
    private const RETIRE_TIMEOUT_SECONDS = 10;

    private string $base_url;
    private $logger;

    public function __construct(string $base_url, callable $logger)
    {
        $this->base_url = rtrim($base_url, '/');
        $this->logger = $logger;
    }

    /**
     * Completes a connect the store's admin started: trades the console's connection code, together with the secret
     * behind this store's challenge, for the project and a merchant API v2 key of each of its two apps' shops.
     *
     * Neither the code nor the secret nor anything of the answer's body is logged or put in an error message: the body
     * holds the apps' keys. Every error message below is one of this plugin's own sentences.
     *
     * @return array|WP_Error What a connect stores, keyed as the settings are: project_id, project_name, and for
     *                        sandbox_ and live_ each app_id, token (the v2 key), shop_id and webhook_signing_secret.
     */
    public function connect_project(string $project_id, string $authorization_code, string $code_verifier)
    {
        $this->log('Start connecting to project. ProjectId: ' . $project_id, 'info');

        $response = wp_remote_post(
            $this->base_url . '/api/projects/' . rawurlencode($project_id) . '/connections',
            array(
                'timeout' => PaymentHood_Payment_Service::TIMEOUT_SECONDS,
                // The request carries a connection code and the answer carries keys:
                // neither follows a redirect to wherever it points.
                'redirection' => 0,
                'headers' => array(
                    'Authorization' => 'Bearer ' . $authorization_code,
                    'Content-Type' => 'application/json',
                    'Accept' => 'application/json',
                ),
                // The keys of the merchant API v2, the one this version calls
                'body' => wp_json_encode(array(
                    'codeVerifier' => $code_verifier,
                    'apiVersion' => 2,
                )),
            )
        );

        if (is_wp_error($response)) {
            $this->log('PaymentHood could not be reached to connect', 'error', array(
                'project_id' => $project_id,
                'error' => $response->get_error_message(),
            ));

            return new WP_Error(
                'connect_unreachable',
                __( 'The store’s server could not reach PaymentHood. Please try again in a moment.', 'paymenthood' )
            );
        }

        $status_code = wp_remote_retrieve_response_code($response);
        $body = json_decode(wp_remote_retrieve_body($response), true);

        if ($status_code !== 200) {
            $error_type = $this->get_error_type_name($body);
            $is_project_closed = $status_code === 400 && str_ends_with($error_type, 'ProjectClosedException');

            // What the answer says stays out of the log: its status, and the plugin's own reason
            $this->log('PaymentHood refused the connect', 'error', array(
                'project_id' => $project_id,
                'status_code' => $status_code,
                'reason' => $is_project_closed ? 'project_closed' : 'refused',
            ));

            if ($is_project_closed) {
                return new WP_Error(
                    'connect_project_closed',
                    __( 'This project is closed. Start again and choose another project.', 'paymenthood' )
                );
            }

            if ($status_code === 401) {
                return new WP_Error(
                    'connect_code_expired',
                    __( 'The connection code ran out of time. Start again from the PaymentHood settings.', 'paymenthood' )
                );
            }

            if ($status_code === 403) {
                return new WP_Error(
                    'connect_code_refused',
                    __( 'PaymentHood did not accept this connection request. Start again from the PaymentHood settings.', 'paymenthood' )
                );
            }

            return new WP_Error(
                'connect_failed',
                sprintf(
                    /* translators: %d: HTTP status code. */
                    __( 'PaymentHood could not complete the connection (HTTP %d). Please try again.', 'paymenthood' ),
                    (int) $status_code
                )
            );
        }

        $connection = $this->read_project_connection($body, $project_id);

        if ($connection === null) {
            $this->log('PaymentHood answered the connect with something unexpected', 'error', array(
                'project_id' => $project_id,
            ));

            return new WP_Error(
                'connect_invalid_answer',
                __( 'PaymentHood’s answer was not what the plugin expected, so nothing was saved. Please try again.', 'paymenthood' )
            );
        }

        return $connection;
    }

    /**
     * Reads the answer of a connect, whole or not at all: the project that was asked for, and exactly one sandbox app
     * and one live app, each with its id, its shop's id, a merchant API v2 key of its own mode and its shop's signing
     * secret. An answer of v1's tokens (no apiKey) is refused: v2 takes none of them.
     *
     * @param mixed $body The decoded answer.
     * @return array|null Null when anything is missing, doubled or of the wrong kind.
     */
    private function read_project_connection($body, string $requested_project_id): ?array
    {
        if (!is_array($body) || !isset($body['apps']) || !is_array($body['apps'])) {
            return null;
        }

        $project_id = $this->read_connection_value($body['projectId'] ?? null);

        if ($project_id === '' || strcasecmp($project_id, $requested_project_id) !== 0) {
            return null;
        }

        $connection = array(
            'project_id' => $project_id,
            // A name is only shown, so it is cleaned instead of refused.
            'project_name' => isset($body['projectName']) && is_string($body['projectName'])
                ? sanitize_text_field($body['projectName'])
                : '',
        );
        $environments = array();

        foreach ($body['apps'] as $app) {
            if (!is_array($app) || !isset($app['isSandbox']) || !is_bool($app['isSandbox'])) {
                return null;
            }

            $environment = $app['isSandbox'] ? 'sandbox' : 'live';

            if (isset($environments[$environment])) {
                return null;
            }

            $app_id = $this->read_connection_value($app['appId'] ?? null);
            $shop_id = $this->read_connection_value($app['shopId'] ?? null);
            $key = $this->read_connection_value($app['apiKey'] ?? null);
            $signing_secret = $this->read_connection_value($app['webhookSigningSecret'] ?? null);

            // The key of the app's own mode: a live key is never stored as the sandbox app's, nor the other way.
            $key_prefix = $app['isSandbox'] ? self::SANDBOX_KEY_PREFIX : self::LIVE_KEY_PREFIX;

            if (
                $app_id === ''
                || !preg_match('/^[0-9a-fA-F]{8}-([0-9a-fA-F]{4}-){3}[0-9a-fA-F]{12}$/D', $shop_id)
                || !str_starts_with($key, $key_prefix)
                || !preg_match('/^[A-Za-z0-9_]+$/D', $key)
                // Every event is checked against it: a shop without one could not be heard
                || $signing_secret === ''
            ) {
                return null;
            }

            $environments[$environment] = true;
            $connection[$environment . '_app_id'] = $app_id;
            $connection[$environment . '_token'] = $key;
            $connection[$environment . '_shop_id'] = $shop_id;
            $connection[$environment . '_webhook_signing_secret'] = $signing_secret;
        }

        if (count($environments) !== 2) {
            return null;
        }

        return $connection;
    }

    /**
     * A value of a connect's answer as it will be stored: a string that WordPress's text sanitiser leaves untouched.
     * Anything else reads as empty, so a key is never stored in another form than the one PaymentHood gave.
     *
     * @param mixed $value
     */
    private function read_connection_value($value): string
    {
        if (!is_string($value) || $value === '') {
            return '';
        }

        return sanitize_text_field($value) === $value ? $value : '';
    }

    /**
     * The exception name in one of the console API's error answers, where there is one: TypeName, as the console API
     * writes it, or typeName, as an older answer did. The plugin branches on it, and never logs it.
     *
     * @param mixed $body The decoded answer.
     */
    private function get_error_type_name($body): string
    {
        $type_name = is_array($body) ? ($body['TypeName'] ?? $body['typeName'] ?? '') : '';
        $type_name = is_string($type_name) ? $type_name : '';

        return preg_match('/^[A-Za-z0-9_.]{1,200}$/D', $type_name) ? $type_name : '';
    }

    /**
     * Sets where a shop's events go: the store's webhook address, with the Authorization header PaymentHood sends
     * there. The address and its header are set together, with the shop's own key (its "Set its webhook" scope, on by
     * default).
     *
     * @return true|WP_Error
     */
    public function set_event_subscription(string $app_id, string $shop_id, string $key, string $webhook_url, string $webhook_token)
    {
        return $this->put_event_subscription($app_id, $shop_id, $key, array(
            'url' => $webhook_url,
            'authorizationHeaderScheme' => 'Bearer',
            'authorizationHeaderParameter' => $webhook_token,
        ), PaymentHood_Payment_Service::TIMEOUT_SECONDS);
    }

    /**
     * Ends a shop's events: no address, and with it no header. A store that disconnects
     * does so first, while it still holds the shop's key, so no event goes on to an
     * address that refuses it.
     *
     * @return true|WP_Error
     */
    public function end_event_subscription(string $app_id, string $shop_id, string $key)
    {
        return $this->put_event_subscription($app_id, $shop_id, $key, array('url' => null), self::RETIRE_TIMEOUT_SECONDS);
    }

    /**
     * Retires a shop's key at PaymentHood, as the store forgets it at a disconnect: the key that calls retires itself
     * (DELETE /api/shop-keys/current). Only 204 says it works no more, retired now or before; any other answer, or none,
     * leaves it as it may be, working, and the admin is told to revoke it in the console.
     *
     * @return true|WP_Error
     */
    public function retire_key(string $app_id, string $key)
    {
        $response = wp_remote_request(
            $this->base_url . '/api/shop-keys/current',
            array(
                'method' => 'DELETE',
                'timeout' => self::RETIRE_TIMEOUT_SECONDS,
                // The request carries the key: it follows no redirect.
                'redirection' => 0,
                'headers' => array(
                    'Authorization' => 'Bearer ' . $key,
                    'Accept' => 'application/json',
                ),
            )
        );

        $status_code = wp_remote_retrieve_response_code($response);

        if (!is_wp_error($response) && $status_code === 204) {
            $this->log('Shop key retired at PaymentHood. AppId: ' . $app_id, 'info');

            return true;
        }

        // Nothing the answer or the transport said goes into the log: its status, and the plugin's own reason
        $this->log('Shop key not retired at PaymentHood. AppId: ' . $app_id, 'warning', array(
            'status_code' => $status_code,
            'reason' => is_wp_error($response) ? 'unreachable' : 'unexpected_status',
        ));

        return is_wp_error($response)
            ? $response
            : new WP_Error('key_not_retired', sprintf('PaymentHood answered the retirement of the key with HTTP %d.', (int) $status_code));
    }

    /**
     * A shop's subscription set whole, with the shop's own key.
     *
     * @return true|WP_Error
     */
    private function put_event_subscription(string $app_id, string $shop_id, string $key, array $subscription, int $timeout)
    {
        $this->log('Start setting the event subscription. AppId: ' . $app_id . ', ShopId: ' . $shop_id, 'info', array(
            'ends_events' => $subscription['url'] === null,
        ));

        $response = wp_remote_request(
            $this->base_url . '/api/apps/' . rawurlencode($app_id) . '/shops/' . rawurlencode($shop_id) . '/event-subscription',
            array(
                'method' => 'PUT',
                'timeout' => $timeout,
                // The request carries the key and the webhook token: it follows no redirect.
                'redirection' => 0,
                'headers' => array(
                    'Authorization' => 'Bearer ' . $key,
                    'Content-Type' => 'application/json',
                    'Accept' => 'application/json',
                ),
                'body' => wp_json_encode($subscription),
            )
        );

        $status_code = wp_remote_retrieve_response_code($response);

        if (is_wp_error($response) || $status_code !== 200) {
            // Nothing the answer or the transport said goes into the log or the error: this
            // request carried the shop's key and its webhook token, and what an answer
            // repeats of them is not this plugin's to know. Its status, and a reason.
            $this->log('Error in setting the event subscription', 'error', array(
                'app_id' => $app_id,
                'shop_id' => $shop_id,
                'status_code' => $status_code,
                'reason' => is_wp_error($response) ? 'unreachable' : 'unexpected_status',
            ));

            if (is_wp_error($response)) {
                return $response;
            }

            return new WP_Error(
                'error_setting_event_subscription',
                sprintf(
                    /* translators: %d: HTTP status code. */
                    __( 'PaymentHood did not save the webhook address (HTTP %d).', 'paymenthood' ),
                    (int) $status_code
                )
            );
        }

        $this->log('Event subscription set. AppId: ' . $app_id, 'info');

        return true;
    }

    /**
     * Fetch all available payment providers from the PaymentHood public providers API.
     * Result is cached for 6 hours — the list changes infrequently.
     *
     * @return array  Each element: ['id' => string, 'title' => string, 'icon_light' => string, 'icon_dark' => string]
     */
    public function get_all_providers(bool $force_refresh = false): array
    {
        $cache_key = 'paymenthood_all_providers';
        $cached = $force_refresh ? false : get_transient($cache_key);

        if (is_array($cached)) {
            $this->log('Returning cached providers list', 'info', array(
                'providers_count' => count($cached),
                'cache_key' => $cache_key,
            ));

            return $cached;
        }

        if ($force_refresh) {
            $this->log('Bypassing cached providers list for refresh', 'info', array(
                'cache_key' => $cache_key,
            ));
        }

        $request_url = $this->base_url . '/api/apps/providers';

        // Anonymous: it lists what PaymentHood offers, and takes no key
        $response = wp_remote_get(
            $request_url,
            array(
                'timeout' => PaymentHood_Payment_Service::TIMEOUT_SECONDS,
                'redirection' => 0,
            )
        );

        $status_code = wp_remote_retrieve_response_code($response);
        $body = json_decode(wp_remote_retrieve_body($response), true);

        if (is_wp_error($response) || $status_code !== 200 || !is_array($body)) {
            $this->log('Error fetching providers list', 'error', array(
                'status_code' => $status_code,
                'error' => is_wp_error($response) ? $response->get_error_message() : '',
            ));

            return array();
        }

        $providers = array();

        foreach ($body as $item) {
            $provider_name = $item['provider'] ?? '';

            if (empty($provider_name)) {
                continue;
            }

            $providers[] = array(
                'id'         => sanitize_key(strtolower($provider_name)),
                'title'      => $provider_name,
                'icon_light' => $item['iconUri1'] ?? '',
                'icon_dark'  => $item['iconUri2'] ?? '',
            );
        }

        set_transient($cache_key, $providers, 6 * HOUR_IN_SECONDS);
        return $providers;
    }

    private function deduplicate_checkout_methods(array $methods): array
    {
        $seen = array();
        $deduplicated = array();

        foreach ($methods as $method) {
            $key = $method['type'] . '|' . $method['label'];

            if (isset($seen[$key])) {
                continue;
            }

            $seen[$key] = true;
            $deduplicated[] = $method;
        }

        return $deduplicated;
    }

    /**
     * Fetch payment profile checkout methods from GET /api/apps/{appId}/payment-profiles/payment-checkout-methods.
     * Filters to CreditCard and ProviderHostedPage groups only.
     * Result is cached for 15 minutes.
     *
     * The console answers it to anyone, so no key is sent. It stays where the merchant API v2's list of gateways
     * (GET /v2/apps/{appId}/payment-profiles) falls short: that one has neither the providers' icons nor the card group.
     *
     * @param string $app_id App ID.
     * @return array Normalized method entries.
     */
    public function get_payment_profiles_checkout_methods(string $app_id): array
    {
        if ($app_id === '') {
            return array();
        }

        $cache_key = 'paymenthood_profile_checkout_methods_' . md5($app_id);
        $cached    = get_transient($cache_key);

        if (is_array($cached)) {
            return $cached;
        }

        $request_url = $this->base_url . '/api/apps/' . rawurlencode($app_id) . '/payment-profiles/payment-checkout-methods';

        $response = wp_remote_get(
            $request_url,
            array(
                'timeout' => PaymentHood_Payment_Service::TIMEOUT_SECONDS,
                'redirection' => 0,
            )
        );

        $status_code = wp_remote_retrieve_response_code($response);
        $body        = json_decode(wp_remote_retrieve_body($response), true);

        if (is_wp_error($response) || $status_code !== 200 || !is_array($body)) {
            $this->log('Error fetching payment profile checkout methods', 'error', array(
                'app_id'      => $app_id,
                'status_code' => $status_code,
                'error'       => is_wp_error($response) ? $response->get_error_message() : '',
            ));

            return array();
        }

        $methods = array();

        foreach ($body as $group) {
            $checkout_method = $group['checkoutMethod'] ?? '';

            if ($checkout_method === 'CreditCard') {
                $methods[] = array(
                    'type'       => 'credit_card',
                    'label'      => 'Credit card',
                    'icon_light' => '',
                    'icon_dark'  => '',
                );
                continue;
            }

            if ($checkout_method !== 'ProviderHostedPage' || empty($group['paymentCheckoutMethodItems']) || !is_array($group['paymentCheckoutMethodItems'])) {
                continue;
            }

            foreach ($group['paymentCheckoutMethodItems'] as $item) {
                $provider      = $item['paymentProfile']['paymentProvider'] ?? array();
                $provider_name = $provider['provider'] ?? '';
                $icon_light    = $provider['iconUri1'] ?? '';
                $icon_dark     = $provider['iconUri2'] ?? '';

                if ($provider_name === '' || ($icon_light === '' && $icon_dark === '')) {
                    continue;
                }

                $methods[] = array(
                    'type'       => 'provider_hosted_page',
                    'label'      => $provider_name,
                    'icon_light' => $icon_light,
                    'icon_dark'  => $icon_dark,
                );
            }
        }

        $methods = $this->deduplicate_checkout_methods($methods);
        set_transient($cache_key, $methods, 15 * MINUTE_IN_SECONDS);
        return $methods;
    }

    private function log(string $message, string $level = 'info', array $context = array()): void
    {
        call_user_func($this->logger, $message, $level, $context);
    }
}
