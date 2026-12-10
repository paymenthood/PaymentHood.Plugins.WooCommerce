<?php
// Stand-ins for the parts of WordPress and WooCommerce that the plugin touches, for the plain-PHP checks in tests/:
// hooks, options and transients, the signed-in user, nonces, the order, the HTTP client, the log, notices, mails,
// redirects and the response status. No WordPress, no WooCommerce, no database and no network.
//
// They do what the real ones do only as far as the plugin uses them. In WordPress, wp_die() and a redirect followed by
// exit end the request; here wp_die(), wp_redirect() and wp_safe_redirect() throw Halt, which the check catches, so a
// whole request runs in the check's own process: PHP's built-in web server would need proc_open(), which the dev box's
// PHP has not. What WordPress and WooCommerce themselves do with a request (routing ?wc-api=, the order key checks of
// their own pages) is not checked by them.

namespace PaymentHoodChecks {

    // For the checks alone: these carry WordPress's names and must never meet the real ones.
    if (PHP_SAPI !== 'cli') {
        exit;
    }

    /** Everything the stand-ins read and record. */
    final class World
    {
        /** WordPress's options: name => value. */
        public static array $options = array();

        /** WordPress's transients: name => value; and how long each was kept for, in seconds. */
        public static array $transients = array();
        public static array $transientLifetimes = array();

        /** The store's orders: id => \WC_Order. */
        public static array $orders = array();

        /** The ids the plugin asked wc_get_order() for, in order. */
        public static array $ordersRead = array();

        /** What the plugin did to an order, one line each ("42 payment_complete 06ABQ3Z1M8K2XRWD"). */
        public static array $orderChanges = array();

        /** Every HTTP call, "METHOD url". */
        public static array $httpCalls = array();

        /** Every HTTP call whole: method, url, headers, body (decoded), rawBody, timeout and redirection. */
        public static array $requests = array();

        /** The answers to HTTP calls by "METHOD url", each a list taken in turn, its last one kept; status 0: unreachable. */
        public static array $answers = array();

        /** Every log line: level, message and context. */
        public static array $logs = array();

        /** Every hook the plugin added an action or a filter to, in order. */
        public static array $hooks = array();

        /** The notices the checkout showed: type and message. */
        public static array $notices = array();

        /** The mails sent: to, subject and message. */
        public static array $mails = array();

        /** What getallheaders() answers. */
        public static array $allHeaders = array();

        /** The signed-in user: 0 for none. */
        public static int $userId = 0;

        /** Whether the signed-in user may manage WooCommerce. */
        public static bool $userCanManage = false;

        /** The order statuses WooCommerce counts as paid (wc_get_is_paid_statuses()). */
        public static array $paidStatuses = array('processing', 'completed');

        /** The store's currency (get_woocommerce_currency()). */
        public static string $storeCurrency = 'USD';

        /** What GET_LOCK answers: '1' had, '0' busy, null with an error a database without named locks. */
        public static ?string $lockAnswer = '1';

        /** Runs once as the next lock is had: another request's write meanwhile. */
        public static $onLock = null;

        /** The named locks taken and given back, in order ("GET name", "RELEASE name"). */
        public static array $locks = array();

        /** Whether WooCommerce fails to save an order's status (payment_complete(), update_status()). */
        public static bool $failWrites = false;

        /** The status payment_complete() leaves an order in, as WooCommerce's filters and hooks may have it. */
        public static string $completeTo = 'processing';

        /** What payment_complete() answers once it saved the status: false where a hook after the save threw. */
        public static bool $completeAnswer = true;

        /** The database's error where GET_LOCK answers null. */
        public static string $lockError = 'FUNCTION wordpress.GET_LOCK does not exist';

        /** Whether an order's note fails to be added, and whether wp_mail() fails. */
        public static bool $failNotes = false;
        public static bool $failMail = false;

        /** What a filter answers, by its hook: none, the value it is given. */
        public static array $filters = array();

        /** The order on the pay page of this request: 0 for none. */
        public static int $payPageOrderId = 0;

        /** The orders whose caches were emptied (clean_post_cache()), in order. */
        public static array $cacheCleans = array();

        /** Whether emptying WooCommerce's order cache (HPOS) throws, as an unreachable object cache would. */
        public static bool $failCacheEviction = false;

        /** The scheme of WordPress's home address: WooCommerce forces its checkout's pages to https all the same. */
        public static string $homeScheme = 'https';

        /** The update_option() call, counted from 1, that does not go through: 0 for none. */
        public static int $failOptionWriteAt = 0;
        public static int $optionWrites = 0;

        /** Runs as an HTTP call is made, by "METHOD url": a list taken in turn, null for a call that runs nothing. */
        public static array $onCall = array();

        /** Runs once as the next order note is added: another request's write meanwhile. */
        public static $onNote = null;

        /** Runs as an order is read (wc_get_order()), a list taken in turn, null for a read that runs nothing: a person's change meanwhile. */
        public static array $onOrderRead = array();

        /** The callbacks this request's code added to a filter, by its hook, as WooCommerce would run them. */
        public static array $filterCallbacks = array();

        /** How many times each action ran in this request (do_action(), did_action()). */
        public static array $actionsDone = array();

        /** A new request, the hooks already added kept. */
        public static function reset(): void
        {
            self::$paidStatuses = array('processing', 'completed');
            self::$storeCurrency = 'USD';
            self::$lockAnswer = '1';
            self::$onLock = null;
            self::$locks = array();
            self::$failWrites = false;
            self::$completeTo = 'processing';
            self::$completeAnswer = true;
            self::$lockError = 'FUNCTION wordpress.GET_LOCK does not exist';
            self::$failNotes = false;
            self::$failMail = false;
            self::$filters = array();
            self::$payPageOrderId = 0;
            self::$cacheCleans = array();
            self::$failCacheEviction = false;
            self::$homeScheme = 'https';
            self::$failOptionWriteAt = 0;
            self::$optionWrites = 0;
            self::$onCall = array();
            self::$onNote = null;
            self::$onOrderRead = array();
            self::$filterCallbacks = array();
            self::$actionsDone = array();
            self::$options = array();
            self::$transients = array();
            self::$transientLifetimes = array();
            self::$orders = array();
            self::$ordersRead = array();
            self::$orderChanges = array();
            self::$httpCalls = array();
            self::$requests = array();
            self::$answers = array();
            self::$logs = array();
            self::$notices = array();
            self::$mails = array();
            self::$allHeaders = array();
            self::$userId = 0;
            self::$userCanManage = false;
            $_GET = array();
            $_POST = array();
            $_SERVER = array('REQUEST_METHOD' => 'GET');
        }

        /** An answer to the calls of a method and address: a status and a body, an array sent as JSON. */
        public static function answer(string $method, string $url, int $status, $body = ''): void
        {
            self::$answers[$method . ' ' . $url][] = array($status, is_string($body) ? $body : (string) json_encode($body));
        }

        public static function report(): array
        {
            return array(
                'ordersRead'   => self::$ordersRead,
                'orderChanges' => self::$orderChanges,
                'httpCalls'    => self::$httpCalls,
                'logs'         => self::$logs,
            );
        }
    }

    /** Where WordPress ends a request: wp_die() ('die', its message) or a redirect ('redirect', its address). */
    final class Halt extends \RuntimeException
    {
        public string $kind;
        public string $target;
        public int $status;

        public function __construct(string $kind, string $target, int $status)
        {
            parent::__construct($kind . ' ' . $target);
            $this->kind = $kind;
            $this->target = $target;
            $this->status = $status;
        }
    }

    final class FakeLogger
    {
        public function log($level, $message, $context = array()): void
        {
            World::$logs[] = array('level' => $level, 'message' => $message, 'context' => $context);
        }
    }

    /** WordPress's database, as far as the plugin's named locks use it. */
    final class FakeWpdb
    {
        public $dbname = 'wordpress';
        public $prefix = 'wp_';
        public $last_error = '';

        public function prepare($query, ...$args)
        {
            return vsprintf(str_replace(array('%s', '%d'), array("'%s'", '%d'), $query), $args);
        }

        public function get_var($query)
        {
            if (preg_match("/^SELECT GET_LOCK\\('([^']+)'/", $query, $match) !== 1) {
                return null;
            }

            World::$locks[] = 'GET ' . $match[1];
            $this->last_error = World::$lockAnswer === null ? World::$lockError : '';

            if (World::$lockAnswer === '1' && is_callable(World::$onLock)) {
                $meanwhile = World::$onLock;
                World::$onLock = null;
                $meanwhile();
            }

            return World::$lockAnswer;
        }

        public function query($query)
        {
            if (preg_match("/^SELECT RELEASE_LOCK\\('([^']+)'/", $query, $match) === 1) {
                World::$locks[] = 'RELEASE ' . $match[1];
            }

            return 1;
        }
    }
}

namespace {

    use PaymentHoodChecks\FakeLogger;
    use PaymentHoodChecks\FakeWpdb;
    use PaymentHoodChecks\Halt;
    use PaymentHoodChecks\World;

    const MINUTE_IN_SECONDS = 60;
    const HOUR_IN_SECONDS = 3600;

    $GLOBALS['wpdb'] = new FakeWpdb();

    function wc_get_is_paid_statuses()
    {
        return World::$paidStatuses;
    }

    function get_woocommerce_currency()
    {
        // a check's way to make a filter of it throw
        if (World::$storeCurrency === 'THROW') {
            throw new \RuntimeException('a currency filter failed');
        }

        return World::$storeCurrency;
    }

    function add_action($hook, $callback, $priority = 10, $accepted_args = 1)
    {
        World::$hooks[] = $hook;

        return true;
    }

    function add_filter($hook, $callback, $priority = 10, $accepted_args = 1)
    {
        World::$hooks[] = $hook;
        World::$filterCallbacks[$hook][] = $callback;

        return true;
    }

    // Records that an action ran; no callback runs (the checks call the plugin's own)
    function do_action($hook, ...$args)
    {
        World::$actionsDone[$hook] = (World::$actionsDone[$hook] ?? 0) + 1;
    }

    function did_action($hook)
    {
        return World::$actionsDone[$hook] ?? 0;
    }

    function apply_filters($hook, $value, ...$args)
    {
        return array_key_exists($hook, World::$filters) ? World::$filters[$hook] : $value;
    }

    function clean_post_cache($post)
    {
        World::$cacheCleans[] = $post;
    }

    function is_checkout_pay_page()
    {
        return World::$payPageOrderId > 0;
    }

    function get_query_var($name, $default = '')
    {
        return $name === 'order-pay' && World::$payPageOrderId > 0 ? World::$payPageOrderId : $default;
    }

    function is_admin()
    {
        return false;
    }

    function wp_doing_ajax()
    {
        return false;
    }

    function trailingslashit($value)
    {
        return rtrim($value, '/\\') . '/';
    }

    function untrailingslashit($value)
    {
        return rtrim($value, '/\\');
    }

    function plugin_dir_path($file)
    {
        return trailingslashit(dirname($file));
    }

    function plugins_url($path = '', $plugin = '')
    {
        return 'https://shop.example/wp-content/plugins/paymenthood/' . ltrim($path, '/');
    }

    function home_url($path = '')
    {
        return World::$homeScheme . '://shop.example' . ($path === '' ? '' : '/' . ltrim($path, '/'));
    }

    function admin_url($path = '')
    {
        return 'https://shop.example/wp-admin/' . ltrim($path, '/');
    }

    // WordPress's, in both forms the plugin calls it: one key and its value, or an array of them, added to an address
    // or put in place of its own
    function add_query_arg(...$args)
    {
        if (is_array($args[0])) {
            [$pairs, $url] = array($args[0], $args[1]);
        } else {
            [$pairs, $url] = array(array($args[0] => $args[1]), $args[2]);
        }

        [$address, $query] = array_pad(explode('?', $url, 2), 2, '');
        parse_str($query, $current);

        return $address . '?' . http_build_query(array_merge($current, $pairs));
    }

    function __($text, $domain = 'default')
    {
        return $text;
    }

    function esc_html($text)
    {
        return htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8');
    }

    function esc_html__($text, $domain = 'default')
    {
        return esc_html($text);
    }

    function esc_html_e($text, $domain = 'default')
    {
        echo esc_html($text);
    }

    function esc_attr($text)
    {
        return esc_html($text);
    }

    function esc_attr__($text, $domain = 'default')
    {
        return esc_html($text);
    }

    function esc_attr_e($text, $domain = 'default')
    {
        echo esc_html($text);
    }

    function esc_url($url)
    {
        return esc_html($url);
    }

    function esc_url_raw($url)
    {
        return (string) $url;
    }

    function esc_js($text)
    {
        return addslashes((string) $text);
    }

    function wp_kses($text, $allowed)
    {
        return (string) $text;
    }

    function wp_parse_args($args, $defaults = array())
    {
        return array_merge($defaults, (array) $args);
    }

    // No object cache here: the options are read as stored
    function wp_cache_delete($key, $group = '')
    {
        return true;
    }

    function get_option($name, $default = false)
    {
        return array_key_exists($name, World::$options) ? World::$options[$name] : $default;
    }

    function update_option($name, $value, $autoload = null)
    {
        World::$optionWrites++;

        if (World::$optionWrites === World::$failOptionWriteAt) {
            return false;
        }

        World::$options[$name] = $value;

        return true;
    }

    function get_transient($name)
    {
        return World::$transients[$name] ?? false;
    }

    function set_transient($name, $value, $expiration = 0)
    {
        World::$transients[$name] = $value;
        World::$transientLifetimes[$name] = (int) $expiration;

        return true;
    }

    function delete_transient($name)
    {
        $existed = array_key_exists($name, World::$transients);
        unset(World::$transients[$name]);

        return $existed;
    }

    /** What WordPress does to $_GET, $_POST, $_COOKIE and $_SERVER on every request (wp_magic_quotes()). */
    function add_magic_quotes($value)
    {
        return is_array($value) ? array_map('add_magic_quotes', $value) : (is_string($value) ? addslashes($value) : $value);
    }

    function wp_unslash($value)
    {
        return is_array($value) ? array_map('wp_unslash', $value) : (is_string($value) ? stripslashes($value) : $value);
    }

    function sanitize_text_field($value)
    {
        $value = strip_tags((string) $value);
        $value = (string) preg_replace('/%[a-f0-9]{2}/i', '', $value);

        return trim((string) preg_replace('/[\r\n\t ]+/', ' ', $value));
    }

    function sanitize_key($key)
    {
        return (string) preg_replace('/[^a-z0-9_\-]/', '', strtolower((string) $key));
    }

    function absint($value)
    {
        return abs((int) $value);
    }

    function wp_parse_url($url, $component = -1)
    {
        return parse_url((string) $url, $component);
    }

    function wp_json_encode($data)
    {
        return json_encode($data);
    }

    function wp_generate_uuid4()
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }

    function get_bloginfo($show = '')
    {
        return 'Bob &amp; Co';
    }

    function wp_specialchars_decode($text, $quote_style = ENT_NOQUOTES)
    {
        return htmlspecialchars_decode((string) $text, $quote_style);
    }

    function wp_strip_all_tags($text)
    {
        return trim(strip_tags((string) $text));
    }

    /** An amount with its currency's symbol, as WooCommerce writes it (an entity), and the shop's two decimals unless asked. */
    function wc_price($amount, $args = array())
    {
        $currency = ($args['currency'] ?? '') !== '' ? $args['currency'] : World::$storeCurrency;
        $symbol = array('USD' => '&#36;', 'EUR' => '&euro;', 'JPY' => '&yen;', 'KWD' => '&#x62f;.&#x643;')[$currency] ?? $currency;

        return '<span class="amount">' . $symbol . number_format((float) $amount, (int) ($args['decimals'] ?? 2)) . '</span>';
    }

    function current_time($type)
    {
        return gmdate('Y-m-d H:i:s');
    }

    function status_header($code)
    {
        http_response_code((int) $code);
    }

    function wc_get_logger()
    {
        return new FakeLogger();
    }

    function wc_get_order($id)
    {
        World::$ordersRead[] = $id;

        // A person's change, saved just before this read
        if (!empty(World::$onOrderRead)) {
            $meanwhile = array_shift(World::$onOrderRead);

            if (is_callable($meanwhile)) {
                $meanwhile();
            }
        }

        // A copy of the order as stored, as WooCommerce reads one: a change made on another copy and not saved is not on it
        $stored = World::$orders[$id] ?? false;

        return $stored instanceof WC_Order ? clone $stored : $stored;
    }

    // WooCommerce's container, as far as the plugin asks it for the order cache
    function wc_get_container()
    {
        return new class {
            public function get($id)
            {
                return new $id();
            }
        };
    }

    function wc_add_notice($message, $type = 'success')
    {
        World::$notices[] = array('type' => $type, 'message' => $message);
    }

    function wp_mail($to, $subject, $message)
    {
        if (World::$failMail) {
            return false;
        }

        World::$mails[] = array('to' => $to, 'subject' => $subject, 'message' => $message);

        return true;
    }

    function get_current_user_id()
    {
        return World::$userId;
    }

    function is_user_logged_in()
    {
        return World::$userId > 0;
    }

    function current_user_can($capability)
    {
        return World::$userId > 0 && World::$userCanManage && $capability === 'manage_woocommerce';
    }

    // A nonce of this stand-in is "nonce-" and its action
    function wp_verify_nonce($nonce, $action)
    {
        return $nonce === 'nonce-' . $action ? 1 : false;
    }

    function wp_die($message = '', $title = '', $args = array())
    {
        throw new Halt('die', strip_tags((string) $message), (int) ($args['response'] ?? 500));
    }

    function wp_redirect($location, $status = 302)
    {
        throw new Halt('redirect', (string) $location, (int) $status);
    }

    function wp_safe_redirect($location, $status = 302)
    {
        throw new Halt('redirect', (string) $location, (int) $status);
    }

    // PHP has it under Apache alone; a check says what it answers
    function getallheaders()
    {
        return World::$allHeaders;
    }

    function wp_remote_get($url, $args = array())
    {
        return wp_remote_request($url, array('method' => 'GET') + $args);
    }

    function wp_remote_post($url, $args = array())
    {
        return wp_remote_request($url, array('method' => 'POST') + $args);
    }

    function wp_remote_request($url, $args = array())
    {
        $method = $args['method'] ?? 'GET';
        $key = $method . ' ' . $url;
        World::$httpCalls[] = $key;
        World::$requests[] = array(
            'method'      => $method,
            'url'         => $url,
            'headers'     => $args['headers'] ?? array(),
            'body'        => isset($args['body']) ? json_decode((string) $args['body'], true) : null,
            'rawBody'     => $args['body'] ?? null,
            'timeout'     => $args['timeout'] ?? null,
            'redirection' => $args['redirection'] ?? null,
        );

        // Another request's write while this call is on its way
        if (!empty(World::$onCall[$key])) {
            $meanwhile = array_shift(World::$onCall[$key]);

            if (is_callable($meanwhile)) {
                $meanwhile();
            }
        }

        if (!isset(World::$answers[$key])) {
            $answer = array(500, '{"status":500,"code":"internalError","detail":"No answer was scripted for this call."}');
        } elseif (count(World::$answers[$key]) > 1) {
            $answer = array_shift(World::$answers[$key]);
        } else {
            $answer = World::$answers[$key][0];
        }

        if ($answer[0] === 0) {
            return new WP_Error('http_request_failed', 'cURL error 28: Operation timed out');
        }

        return array('response' => array('code' => $answer[0]), 'body' => $answer[1]);
    }

    function wp_remote_retrieve_response_code($response)
    {
        return is_array($response) ? $response['response']['code'] : '';
    }

    function wp_remote_retrieve_body($response)
    {
        return is_array($response) ? $response['body'] : '';
    }

    function is_wp_error($thing)
    {
        return $thing instanceof WP_Error;
    }

    class WP_Error
    {
        private $code;
        private $message;
        private $data;

        public function __construct($code = '', $message = '', $data = '')
        {
            $this->code    = $code;
            $this->message = $message;
            $this->data    = $data;
        }

        public function get_error_code()
        {
            return $this->code;
        }

        public function get_error_message()
        {
            return $this->message;
        }

        public function get_error_data()
        {
            return $this->data;
        }
    }

    /** A WooCommerce gateway's settings and pages, as far as the plugin reads them. */
    #[\AllowDynamicProperties]
    abstract class WC_Payment_Gateway
    {
        public $id = '';
        public $has_fields = false;
        public $method_title = '';
        public $method_description = '';
        public $icon = '';
        public $supports = array();
        public $title = '';
        public $description = '';
        public $enabled = 'no';
        public $form_fields = array();
        public $settings = array();

        public function init_settings()
        {
            $settings       = get_option('woocommerce_' . $this->id . '_settings', null);
            $this->settings = is_array($settings) ? $settings : array();
        }

        public function get_option($key, $empty_value = null)
        {
            if (!isset($this->settings[$key])) {
                $this->settings[$key] = $this->form_fields[$key]['default'] ?? '';
            }

            if ($empty_value !== null && $this->settings[$key] === '') {
                $this->settings[$key] = $empty_value;
            }

            return $this->settings[$key];
        }

        public function get_field_key($key)
        {
            return 'woocommerce_' . $this->id . '_' . $key;
        }

        public function is_available()
        {
            return $this->enabled === 'yes';
        }

        public function get_return_url($order = null)
        {
            return 'https://shop.example/checkout/order-received/' . $order->get_id() . '/?key=' . $order->get_order_key();
        }
    }

    /**
     * An order of the store. Every change the plugin makes to it is recorded in the world. World::$orders holds each order
     * as the database does; wc_get_order() answers a copy of it, as WooCommerce reads one, and a copy's changes reach the
     * stored order only as they are saved (save(), save_meta_data(), update_status(), payment_complete()), each change
     * alone, as WooCommerce writes them.
     */
    class WC_Order
    {
        private $id;
        private $status;
        private $payment_method;
        private $data;
        private $meta;
        private $transaction_id = '';

        /** The meta keys and the fields (status, transaction_id, date_paid) changed on this copy and not saved yet. */
        private $changed_meta = array();
        private $changed_props = array();

        /**
         * @param array $data total, currency, customer_id, billing_first_name, billing_last_name, billing_email,
         *                    billing_phone, order_key, date_paid (none: never paid); and meta, the order's meta data.
         */
        public function __construct(int $id, string $status, string $payment_method = 'paymenthood', array $data = array())
        {
            $this->id             = $id;
            $this->status         = $status;
            $this->payment_method = $payment_method;
            $this->meta           = $data['meta'] ?? array();
            $this->transaction_id = (string) ($data['transaction_id'] ?? '');
            $this->data           = $data + array(
                'total'              => '25.50',
                'currency'           => 'USD',
                'customer_id'        => 7,
                'billing_first_name' => 'Ada',
                'billing_last_name'  => 'Lovelace',
                'billing_email'      => 'ada@example.com',
                'billing_phone'      => '+1 (415) 555-0123',
                'order_key'          => 'wc_order_k3y',
            );
        }

        public function get_id()
        {
            return $this->id;
        }

        public function get_status()
        {
            return $this->status;
        }

        public function has_status($status)
        {
            return in_array($this->status, (array) $status, true);
        }

        public function is_paid()
        {
            return in_array($this->status, wc_get_is_paid_statuses(), true);
        }

        // WooCommerce's: pending or failed, with a total, as the woocommerce_order_needs_payment filters answer
        public function needs_payment()
        {
            $valid_statuses = array('pending', 'failed');
            $needs_payment = in_array($this->status, $valid_statuses, true) && (float) $this->get_total() > 0;

            foreach (World::$filterCallbacks['woocommerce_order_needs_payment'] ?? array() as $callback) {
                $needs_payment = $callback($needs_payment, $this, $valid_statuses);
            }

            return $needs_payment;
        }

        public function get_payment_method()
        {
            return $this->payment_method;
        }

        public function get_total()
        {
            return $this->data['total'];
        }

        public function get_currency()
        {
            return $this->data['currency'];
        }

        public function get_customer_id()
        {
            return $this->data['customer_id'];
        }

        public function get_billing_first_name()
        {
            return $this->data['billing_first_name'];
        }

        public function get_billing_last_name()
        {
            return $this->data['billing_last_name'];
        }

        public function get_billing_email()
        {
            return $this->data['billing_email'];
        }

        public function get_billing_phone()
        {
            return $this->data['billing_phone'];
        }

        public function get_order_key()
        {
            return $this->data['order_key'];
        }

        public function get_view_order_url()
        {
            return 'https://shop.example/my-account/view-order/' . $this->id . '/';
        }

        public function get_transaction_id()
        {
            return $this->transaction_id;
        }

        // WooCommerce's: when the order was paid, kept once it is, whatever its status later; null where it never was
        public function get_date_paid()
        {
            return $this->data['date_paid'] ?? null;
        }

        public function set_transaction_id($transaction_id)
        {
            $this->transaction_id = (string) $transaction_id;
            $this->changed_props['transaction_id'] = true;
            $this->changed('set_transaction_id ' . $transaction_id);
        }

        public function get_meta($key)
        {
            return $this->meta[$key] ?? '';
        }

        public function update_meta_data($key, $value)
        {
            $this->meta[$key] = $value;
            $this->changed_meta[$key] = true;
            $this->changed('update_meta_data ' . $key);
        }

        public function delete_meta_data($key)
        {
            unset($this->meta[$key]);
            $this->changed_meta[$key] = true;
            $this->changed('delete_meta_data ' . $key);
        }

        public function save_meta_data()
        {
            $this->persist(false);
            $this->changed('save_meta_data');
        }

        public function save()
        {
            $this->persist(true);
            $this->changed('save');

            return $this->id;
        }

        // WooCommerce's: completes an order of a status that takes it, and answers false where saving failed
        public function payment_complete($transaction_id = '')
        {
            if (World::$failWrites) {
                $this->changed('payment_complete failed');

                return false;
            }

            if (in_array($this->status, array('on-hold', 'pending', 'failed', 'cancelled'), true)) {
                $this->status = World::$completeTo;
                $this->transaction_id = (string) $transaction_id;
                $this->data['date_paid'] = $this->data['date_paid'] ?? time();
                $this->changed_props += array('status' => true, 'transaction_id' => true, 'date_paid' => true);
            }

            $this->persist(true);
            $this->changed('payment_complete ' . $transaction_id);

            return World::$completeAnswer;
        }

        public function update_status($new_status, $note = '')
        {
            if (World::$failWrites) {
                $this->changed('update_status failed');

                return false;
            }

            $old_status = $this->status;
            $this->status = $new_status;
            $this->changed_props['status'] = true;
            $this->persist(true);
            $this->changed('update_status ' . $new_status);
            // WooCommerce notes each change of status, the note it was given first
            $this->changed('add_order_note ' . ltrim($note . ' Order status changed from ' . $old_status . ' to ' . $new_status . '.'));

            return true;
        }

        // A copy as wc_get_order() answers it: nothing changed on it yet
        public function __clone()
        {
            $this->changed_meta = array();
            $this->changed_props = array();
        }

        // Writes this copy's changes not saved yet to the order as stored, each alone; with $props false, its meta alone
        private function persist(bool $props): void
        {
            $stored = World::$orders[$this->id] ?? null;

            if ($stored instanceof self && $stored !== $this) {
                foreach (array_keys($this->changed_meta) as $key) {
                    if (array_key_exists($key, $this->meta)) {
                        $stored->meta[$key] = $this->meta[$key];
                    } else {
                        unset($stored->meta[$key]);
                    }
                }

                foreach ($props ? array_keys($this->changed_props) : array() as $prop) {
                    if ($prop === 'date_paid') {
                        $stored->data['date_paid'] = $this->data['date_paid'];
                    } else {
                        $stored->$prop = $this->$prop;
                    }
                }
            }

            $this->changed_meta = array();

            if ($props) {
                $this->changed_props = array();
            }
        }

        public function add_order_note($note, $is_customer_note = 0, $added_by_user = false)
        {
            if (World::$failNotes) {
                $this->changed('add_order_note failed');

                return 0;
            }

            $this->changed('add_order_note ' . $note);

            if (is_callable(World::$onNote)) {
                $meanwhile = World::$onNote;
                World::$onNote = null;
                $meanwhile();
            }

            return 1;
        }

        private function changed(string $what): void
        {
            World::$orderChanges[] = $this->id . ' ' . $what;
        }
    }
}

namespace Automattic\WooCommerce\Caches {

    use PaymentHoodChecks\World;

    // WooCommerce's cache of its own order tables' orders (HPOS), as far as the plugin empties it
    class OrderCache
    {
        public function remove($id)
        {
            if (World::$failCacheEviction) {
                throw new \RuntimeException('The object cache could not be reached.');
            }

            return true;
        }
    }
}
