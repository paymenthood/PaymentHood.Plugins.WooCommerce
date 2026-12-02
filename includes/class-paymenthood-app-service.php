<?php

defined( 'ABSPATH' ) || exit;

class PaymentHood_App_Service
{
    private string $base_url;
    private $logger;

    public function __construct(string $base_url, callable $logger)
    {
        $this->base_url = rtrim($base_url, '/');
        $this->logger = $logger;
    }

    /**
     * Completes a connect the store's admin started: trades the console's connection
     * code, together with the secret behind this store's challenge, for the project
     * and a key of each of its two apps.
     *
     * Neither the code nor the secret nor anything of the answer's body is logged or
     * put in an error message: the body holds the apps' keys. Every error message
     * below is one of this plugin's own sentences.
     *
     * @return array|WP_Error What a connect stores, keyed as the settings are:
     *                        project_id, project_name, and for sandbox_ and live_
     *                        each app_id, token and webhook_signing_secret.
     */
    public function connect_project(string $project_id, string $authorization_code, string $code_verifier)
    {
        $this->log('Start connecting to project. ProjectId: ' . $project_id, 'info');

        $response = wp_remote_post(
            $this->base_url . '/api/projects/' . rawurlencode($project_id) . '/connections',
            array(
                'timeout' => 20,
                // The request carries a connection code and the answer carries keys:
                // neither follows a redirect to wherever it points.
                'redirection' => 0,
                'headers' => array(
                    'Authorization' => 'Bearer ' . $authorization_code,
                    'Content-Type' => 'application/json',
                    'Accept' => 'application/json',
                ),
                'body' => wp_json_encode(array('codeVerifier' => $code_verifier)),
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

            $this->log('PaymentHood refused the connect', 'error', array(
                'project_id' => $project_id,
                'status_code' => $status_code,
                'error_type' => $error_type,
            ));

            if ($status_code === 400 && str_ends_with($error_type, 'ProjectClosedException')) {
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
     * Reads the answer of a connect, whole or not at all: the project that was asked
     * for, and exactly one sandbox app and one live app, each with an id and a key.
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
            $token = $this->read_connection_value($app['authorizationCode'] ?? null);
            $signing_secret = $app['webhookSigningSecret'] ?? '';

            if ($app_id === '' || $token === '') {
                return null;
            }

            // An app may come without a signing secret, but not with a broken one.
            if ($signing_secret !== '' && $this->read_connection_value($signing_secret) === '') {
                return null;
            }

            $environments[$environment] = true;
            $connection[$environment . '_app_id'] = $app_id;
            $connection[$environment . '_token'] = $token;
            $connection[$environment . '_webhook_signing_secret'] = $signing_secret;
        }

        if (count($environments) !== 2) {
            return null;
        }

        return $connection;
    }

    /**
     * A value of a connect's answer as it will be stored: a string that WordPress's
     * text sanitiser leaves untouched. Anything else reads as empty, so a key is
     * never stored in another form than the one PaymentHood gave.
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
     * The exception name in one of PaymentHood's error answers, where there is one.
     * It is the only part of an answer's body that is logged, and only when it
     * reads as a name.
     *
     * @param mixed $body The decoded answer.
     */
    private function get_error_type_name($body): string
    {
        $type_name = is_array($body) && isset($body['typeName']) && is_string($body['typeName'])
            ? $body['typeName']
            : '';

        return preg_match('/^[A-Za-z0-9_.]{1,200}$/D', $type_name) ? $type_name : '';
    }

    public function set_payment_webhook(string $webhook_url, string $webhook_token, string $app_id, string $token)
    {
        $this->log('Start setting payment webhook in payment service. AppId: ' . $app_id, 'info');

        $payload = array(
            'paymentWebhookUrl' => array(
                'value' => $webhook_url,
            ),
            'webhookAuthorizationHeaderScheme' => array(
                'value' => 'Bearer',
            ),
            'webhookAuthorizationHeaderParameter' => array(
                'value' => $webhook_token,
            ),
        );

        $response = wp_remote_request(
            $this->base_url . '/api/apps/' . rawurlencode($app_id),
            array(
                'method' => 'PATCH',
                'headers' => array(
                    'Content-Type' => 'application/json',
                    'Authorization' => 'Bearer ' . $token,
                ),
                'body' => wp_json_encode($payload),
                'timeout' => 20,
            )
        );

        $status_code = wp_remote_retrieve_response_code($response);
        $body = wp_remote_retrieve_body($response);

        if (is_wp_error($response) || $status_code !== 200) {
            // The answer's body stays out of the log and out of the error. This request
            // carried the app's key and its webhook token, and what an error answer
            // repeats of them is not this plugin's to know.
            $this->log('Error in setting webhook URL', 'error', array(
                'app_id' => $app_id,
                'status_code' => $status_code,
                'error_type' => $this->get_error_type_name(json_decode((string) $body, true)),
                'error' => is_wp_error($response) ? $response->get_error_message() : '',
            ));

            if (is_wp_error($response)) {
                return $response;
            }

            return new WP_Error(
                'error_setting_webhook_url',
                sprintf(
                    /* translators: %d: HTTP status code. */
                    __( 'PaymentHood did not save the webhook address (HTTP %d).', 'paymenthood' ),
                    (int) $status_code
                )
            );
        }

        $this->log('Webhook token set in payment service. AppId: ' . $app_id, 'info');

        return true;
    }

    public function get_supported_checkout_methods(string $app_id, string $token, string $hosted_page_id, bool $is_sandbox)
    {
        $environment = $is_sandbox ? 'sandbox' : 'live';

        if ($app_id === '' || $token === '' || $hosted_page_id === '') {
            return array();
        }

        $cache_key = 'paymenthood_checkout_methods_' . md5($app_id . '|' . $hosted_page_id . '|' . ($is_sandbox ? 'sandbox' : 'live'));
        $cached = get_transient($cache_key);

        if (is_array($cached)) {
            $this->log('Returning cached checkout methods', 'info', array(
                'environment' => $environment,
                'hosted_page_id' => $hosted_page_id,
                'methods_count' => count($cached),
                'cache_key' => $cache_key,
            ));

            return $cached;
        }

        $request_url = $this->base_url . '/api/apps/' . rawurlencode($app_id) . '/hosted-page/' . rawurlencode($hosted_page_id) . '/payment-checkout-methods';

        $this->log('Requesting checkout methods from PaymentHood API', 'info', array(
            'environment' => $environment,
            'app_id' => $app_id,
            'hosted_page_id' => $hosted_page_id,
            'request_url' => $request_url,
        ));

        $response = wp_remote_get(
            $request_url,
            array(
                'timeout' => 20,
                'headers' => array(
                    'Authorization' => 'Bearer ' . $token,
                ),
            )
        );

        $status_code = wp_remote_retrieve_response_code($response);
        $raw_body = wp_remote_retrieve_body($response);
        $body = json_decode($raw_body, true);

        $this->log('Checkout methods API response received', 'info', array(
            'environment' => $environment,
            'app_id' => $app_id,
            'hosted_page_id' => $hosted_page_id,
            'status_code' => $status_code,
            'body' => $raw_body,
        ));

        if (is_wp_error($response) || $status_code !== 200 || !is_array($body)) {
            $this->log('Error fetching checkout methods', 'error', array(
                'environment' => $environment,
                'app_id' => $app_id,
                'hosted_page_id' => $hosted_page_id,
                'status_code' => $status_code,
                'body' => $body,
            ));

            return array();
        }

        $methods = array();

        foreach ($body as $group) {
            $checkout_method = $group['checkoutMethod'] ?? '';

            if ($checkout_method === 'CreditCard') {
                $methods[] = array(
                    'type' => 'credit_card',
                    'label' => 'Credit card',
                    'icon_light' => '',
                    'icon_dark' => '',
                );
                continue;
            }

            if ($checkout_method !== 'ProviderHostedPage' || empty($group['paymentCheckoutMethodItems']) || !is_array($group['paymentCheckoutMethodItems'])) {
                continue;
            }

            foreach ($group['paymentCheckoutMethodItems'] as $item) {
                $provider = $item['paymentProfile']['paymentProvider'] ?? array();
                $provider_name = $provider['provider'] ?? '';
                $icon_light = $provider['iconUri1'] ?? '';
                $icon_dark = $provider['iconUri2'] ?? '';

                if ($provider_name === '' || ($icon_light === '' && $icon_dark === '')) {
                    continue;
                }

                $methods[] = array(
                    'type' => 'provider_hosted_page',
                    'label' => $provider_name,
                    'icon_light' => $icon_light,
                    'icon_dark' => $icon_dark,
                );
            }
        }

        $methods = $this->deduplicate_checkout_methods($methods);
        set_transient($cache_key, $methods, 15 * MINUTE_IN_SECONDS);

        $this->log('Checkout methods normalized', 'info', array(
            'environment' => $environment,
            'hosted_page_id' => $hosted_page_id,
            'methods_count' => count($methods),
            'methods' => $methods,
        ));

        $this->log('Checkout methods loaded successfully', 'info', array(
            'environment' => $environment,
            'hosted_page_id' => $hosted_page_id,
            'methods_count' => count($methods),
            'cache_key' => $cache_key,
        ));

        return $methods;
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

        $response = wp_remote_get(
            $request_url,
            array(
                'timeout' => 15,
            )
        );

        $status_code = wp_remote_retrieve_response_code($response);
        $raw_body = wp_remote_retrieve_body($response);
        $body = json_decode($raw_body, true);

        if (is_wp_error($response) || $status_code !== 200 || !is_array($body)) {
            $this->log('Error fetching providers list', 'error', array(
                'status_code' => $status_code,
                'body' => $raw_body,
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
     * @param string $app_id App ID.
     * @param string $token  Bearer token for this app.
     * @return array Normalized method entries.
     */
    public function get_payment_profiles_checkout_methods(string $app_id, string $token): array
    {
        if ($app_id === '' || $token === '') {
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
                'timeout' => 20,
                'headers' => array(
                    'Authorization' => 'Bearer ' . $token,
                ),
            )
        );

        $status_code = wp_remote_retrieve_response_code($response);
        $raw_body    = wp_remote_retrieve_body($response);
        $body        = json_decode($raw_body, true);
        $error_code  = is_wp_error($response) ? $response->get_error_code() : '';
        $error_message = is_wp_error($response) ? $response->get_error_message() : '';
        $error_data = is_wp_error($response) ? $response->get_error_data() : null;

        if (is_wp_error($response) || $status_code !== 200 || !is_array($body)) {
            $this->log('Error fetching payment profile checkout methods', 'error', array(
                'app_id'      => $app_id,
                'status_code' => $status_code,
                'body'        => $raw_body,
                'wp_error_code' => $error_code,
                'wp_error_message' => $error_message,
                'wp_error_data' => $error_data,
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

    /**
     * Fetch details for a single app from GET /api/apps/{appId}.
     * Cached for 5 minutes. Returns an empty array on failure.
     *
     * @param string $app_id App ID.
     * @param string $token  Bearer token for this app.
     * @return array
     */
    public function get_app_details(string $app_id, string $token): array
    {
        if ($app_id === '' || $token === '') {
            return array();
        }

        $request_url = $this->base_url . '/api/apps/' . rawurlencode($app_id);

        $this->log('Requesting app details from PaymentHood API', 'info', array(
            'app_id'      => $app_id,
            'request_url' => $request_url,
        ));

        $response    = wp_remote_get(
            $request_url,
            array(
                'timeout' => 15,
                'headers' => array(
                    'Authorization' => 'Bearer ' . $token,
                ),
            )
        );

        $status_code = wp_remote_retrieve_response_code($response);
        $raw_body    = wp_remote_retrieve_body($response);
        $body        = json_decode($raw_body, true);

        if (is_wp_error($response) || $status_code !== 200 || !is_array($body)) {
            $this->log('Error fetching app details', 'error', array(
                'app_id'      => $app_id,
                'status_code' => $status_code,
                'body'        => $raw_body,
            ));
            return array();
        }

        $this->log('App details fetched successfully', 'info', array(
            'app_id'             => $app_id,
            'is_setup_completed' => $body['isSetupCompleted'] ?? null,
        ));

        return $body;
    }

    public function mark_as_refund(string $app_id, string $token, string $payment_id, string $description)
    {
        $url = $this->base_url . '/api/apps/' . rawurlencode($app_id) . '/payments/' . rawurlencode($payment_id) . '/mark-as-refund'
            . '?description=' . rawurlencode($description);

        $this->log('Mark-as-refund API request', 'info', array(
            'url'         => $url,
            'payment_id'  => $payment_id,
            'app_id'      => $app_id,
            'description' => $description,
        ));

        $response = wp_remote_post(
            $url,
            array(
                'timeout' => 30,
                'headers' => array(
                    'Authorization' => 'Bearer ' . $token,
                    'Content-Type'  => 'application/json',
                ),
            )
        );

        $status_code = wp_remote_retrieve_response_code($response);
        $body        = json_decode(wp_remote_retrieve_body($response), true);

        if (is_wp_error($response) || $status_code !== 200) {
            $this->log('Mark-as-refund API error', 'error', array(
                'payment_id'  => $payment_id,
                'status_code' => $status_code,
                'body'        => $body,
            ));

            if (is_wp_error($response)) {
                return $response;
            }

            return new WP_Error('mark_as_refund_failed', is_array($body) ? wp_json_encode($body) : (string) $body);
        }

        return $body;
    }

    private function log(string $message, string $level = 'info', array $context = array()): void
    {
        call_user_func($this->logger, $message, $level, $context);
    }
}
