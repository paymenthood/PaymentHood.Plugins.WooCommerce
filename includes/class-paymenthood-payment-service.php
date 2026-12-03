<?php

defined( 'ABSPATH' ) || exit;

/**
 * PaymentHood's merchant API v2 (https://merchant-api.paymenthood.com/v2/apps/{appId}/...), called with a shop's key
 * (ph_live_... or ph_sandbox_...) as its bearer token.
 *
 * A refusal is a problem (RFC 9457): it comes back as a WP_Error whose data holds its HTTP status, its code and its
 * trace id, which the gateway branches on (0 and no code where PaymentHood could not be reached; a 2xx status where its
 * answer could not be read). Neither a key nor an answer's body is ever logged, nor a problem's detail: its code and
 * trace id are, which find it in PaymentHood's log.
 */
class PaymentHood_Payment_Service
{
    /**
     * The whole request's limit, in seconds. WordPress's HTTP API takes no connect timeout of its own: its Requests
     * library connects within 10 seconds.
     */
    public const TIMEOUT_SECONDS = 30;

    private const KEY_PREFIX = 'ph_';

    private string $base_url;
    private $logger;

    public function __construct(string $base_url, callable $logger)
    {
        $this->base_url = rtrim($base_url, '/');
        $this->logger = $logger;
    }

    /**
     * Whether a stored key is one of the merchant API v2's. An earlier version of the plugin stored v1 tokens, which v2
     * refuses: a store holding one is not connected, and nothing is ever sent with it.
     *
     * @param mixed $key
     */
    public static function is_v2_key($key): bool
    {
        return is_string($key) && str_starts_with($key, self::KEY_PREFIX);
    }

    /**
     * The app as its key sees it: isActive, isSetupCompleted, projectEndTime, and the key's shop and scopes.
     *
     * @return array|WP_Error
     */
    public function get_app(string $app_id, string $key)
    {
        $answer = $this->request('GET', $app_id, $key, '');

        return is_wp_error($answer) ? $answer : $answer['body'];
    }

    /**
     * A payment, made once by its reference: 201 for a new one, 200 for the same input sent again. Other input under
     * a used reference is refused (409, referenceConflict).
     *
     * @return array{status: int, payment: array}|WP_Error
     */
    public function create_payment(string $app_id, string $key, array $request)
    {
        $answer = $this->request('POST', $app_id, $key, '/payments', $request);

        return is_wp_error($answer) ? $answer : array('status' => $answer['status'], 'payment' => $answer['body']);
    }

    /**
     * A new checkout session of an open payment: its url, the payer's link to pay, a secret of theirs, and its
     * expireTime, a day from now.
     *
     * @return array|WP_Error
     */
    public function create_checkout_session(string $app_id, string $key, string $payment_id)
    {
        $answer = $this->request('POST', $app_id, $key, '/payments/' . rawurlencode($payment_id) . '/checkout-sessions', (object) array());

        return is_wp_error($answer) ? $answer : $answer['body'];
    }

    /**
     * A payment as PaymentHood holds it: no provider is called.
     *
     * @return array|WP_Error
     */
    public function get_payment(string $app_id, string $key, string $payment_id)
    {
        $answer = $this->request('GET', $app_id, $key, '/payments/' . rawurlencode($payment_id));

        return is_wp_error($answer) ? $answer : $answer['body'];
    }

    /**
     * The shop's payment of a reference, or null where it has none.
     *
     * @return array|null|WP_Error
     */
    public function find_payment_by_reference(string $app_id, string $key, string $reference_id)
    {
        $answer = $this->request('GET', $app_id, $key, '/payments?' . http_build_query(
            array(
                'referenceId' => $reference_id,
                'pageSize' => 1,
            ),
            '',
            '&',
            PHP_QUERY_RFC3986
        ));

        if (is_wp_error($answer)) {
            return $answer;
        }

        $payments = $answer['body']['payments'] ?? null;

        return is_array($payments) && isset($payments[0]) && is_array($payments[0]) ? $payments[0] : null;
    }

    /**
     * A refund of a payment's whole captured amount, made once by its reference: 201 for a new one, 202 for one that
     * waits for a person's approval (above the shop's daily limits), 200 for the same one sent again.
     *
     * @return array{status: int, refund: array}|WP_Error
     */
    public function create_refund(string $app_id, string $key, string $payment_id, array $request)
    {
        $answer = $this->request('POST', $app_id, $key, '/payments/' . rawurlencode($payment_id) . '/refunds', $request);

        return is_wp_error($answer) ? $answer : array('status' => $answer['status'], 'refund' => $answer['body']);
    }

    /**
     * A payment's refunds, each with its status and amount.
     *
     * @return array|WP_Error
     */
    public function list_refunds(string $app_id, string $key, string $payment_id)
    {
        $answer = $this->request('GET', $app_id, $key, '/payments/' . rawurlencode($payment_id) . '/refunds');

        return is_wp_error($answer) ? $answer : $answer['body'];
    }

    /**
     * The app's active gateways that take a payment in the currency (ISO 4217).
     *
     * @return array|WP_Error
     */
    public function list_payment_profiles(string $app_id, string $key, string $currency)
    {
        $answer = $this->request('GET', $app_id, $key, '/payment-profiles?currency=' . rawurlencode($currency));

        return is_wp_error($answer) ? $answer : $answer['body'];
    }

    /**
     * One call to the app's API. A key that is not a v2 key, or no app, is refused here, before anything is sent.
     *
     * @param array|object|null $body Sent as JSON; every field one PaymentHood knows, as it refuses an unknown one (400).
     * @return array{status: int, body: array}|WP_Error
     */
    private function request(string $method, string $app_id, string $key, string $path, $body = null)
    {
        if ($app_id === '' || !self::is_v2_key($key)) {
            return new WP_Error(
                'paymenthood_not_connected',
                __( 'This store is not connected to PaymentHood.', 'paymenthood' ),
                array('status' => 0, 'code' => '', 'trace_id' => '')
            );
        }

        $route = '/v2/apps/' . rawurlencode($app_id) . $path;
        $args = array(
            'method' => $method,
            'timeout' => self::TIMEOUT_SECONDS,
            // The request carries the key: it follows no redirect to wherever one points.
            'redirection' => 0,
            'headers' => array(
                'Authorization' => 'Bearer ' . $key,
                'Accept' => 'application/json',
            ),
        );

        if ($body !== null) {
            $args['headers']['Content-Type'] = 'application/json';
            $args['body'] = wp_json_encode($body);
        }

        $response = wp_remote_request($this->base_url . $route, $args);

        if (is_wp_error($response)) {
            $this->log('PaymentHood could not be reached', 'error', array(
                'request' => $method . ' ' . $route,
                'error' => $response->get_error_message(),
            ));

            return new WP_Error(
                'paymenthood_unreachable',
                __( 'PaymentHood could not be reached.', 'paymenthood' ),
                array('status' => 0, 'code' => '', 'trace_id' => '')
            );
        }

        $status = (int) wp_remote_retrieve_response_code($response);
        $decoded = json_decode((string) wp_remote_retrieve_body($response), true);

        if ($status >= 200 && $status < 300) {
            if (is_array($decoded)) {
                return array('status' => $status, 'body' => $decoded);
            }

            $this->log('PaymentHood answered with something that is no JSON object', 'error', array(
                'request' => $method . ' ' . $route,
                'status' => $status,
            ));

            return new WP_Error(
                'paymenthood_unusable_answer',
                __( 'PaymentHood\'s answer could not be read.', 'paymenthood' ),
                array('status' => $status, 'code' => '', 'trace_id' => '')
            );
        }

        // A problem's code and trace id alone. Its detail stays out of the log and out of
        // the error: it is PaymentHood's text, which may repeat what the request held.
        $code = is_array($decoded) && is_string($decoded['code'] ?? null) && preg_match('/^[A-Za-z0-9]{1,64}$/D', $decoded['code'])
            ? $decoded['code']
            : '';
        $trace_id = is_array($decoded) && is_string($decoded['traceId'] ?? null) && preg_match('/^[A-Za-z0-9.:_-]{1,128}$/D', $decoded['traceId'])
            ? $decoded['traceId']
            : '';

        $this->log('PaymentHood refused a request', 'error', array(
            'request' => $method . ' ' . $route,
            'status' => $status,
            'code' => $code,
            'trace_id' => $trace_id,
        ));

        return new WP_Error(
            'paymenthood_problem',
            sprintf(
                /* translators: %d: HTTP status code. */
                __( 'PaymentHood refused the request (HTTP %d).', 'paymenthood' ),
                $status
            ),
            array('status' => $status, 'code' => $code, 'trace_id' => $trace_id)
        );
    }

    private function log(string $message, string $level = 'info', array $context = array()): void
    {
        call_user_func($this->logger, $message, $level, $context);
    }
}
