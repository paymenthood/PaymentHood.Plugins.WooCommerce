<?php
// Stand-ins for the parts of WordPress and WooCommerce that the plugin touches when it is loaded and when its webhook
// handler runs, for the plain-PHP checks in tests/webhook-signature-check.php: hooks, settings, the order, the HTTP
// client, the log and the response status. No WordPress, no WooCommerce, no database and no network.
//
// They do what the real ones do only as far as the plugin uses them. What WordPress and WooCommerce themselves do with
// a request (routing ?wc-api=, the order key checks of their own pages) is not checked by them.

namespace PaymentHoodChecks {

    // For the checks alone: these carry WordPress's names and must never meet the real ones.
    if (PHP_SAPI !== 'cli' && PHP_SAPI !== 'cli-server') {
        exit;
    }

    /** Everything the stand-ins read and record during one request. */
    final class World
    {
        /** The line after which the built-in server's answer carries what the plugin did. */
        public const REPORT_MARKER = '--- what the plugin did ---';

        /** WordPress's options: name => value. */
        public static array $options = array();

        /** The store's orders: id => \WC_Order. */
        public static array $orders = array();

        /** The ids the plugin asked wc_get_order() for, in order. */
        public static array $ordersRead = array();

        /** What the plugin did to an order, one line each ("42 payment_complete"). */
        public static array $orderChanges = array();

        /** Every call to PaymentHood's API, "METHOD url". */
        public static array $httpCalls = array();

        /** What PaymentHood's API answers every call with: status code and body. */
        public static array $api = array(200, '{}');

        /** Every log line: level, message and context. */
        public static array $logs = array();

        /** Every hook the plugin added an action or a filter to, in order. */
        public static array $hooks = array();

        public static function report(): array
        {
            return array(
                'status'       => http_response_code(),
                'ordersRead'   => self::$ordersRead,
                'orderChanges' => self::$orderChanges,
                'httpCalls'    => self::$httpCalls,
                'logs'         => self::$logs,
            );
        }
    }

    final class FakeLogger
    {
        public function log($level, $message, $context = array()): void
        {
            World::$logs[] = array('level' => $level, 'message' => $message, 'context' => $context);
        }
    }
}

namespace {

    use PaymentHoodChecks\FakeLogger;
    use PaymentHoodChecks\World;

    const MINUTE_IN_SECONDS = 60;

    function add_action($hook, $callback, $priority = 10, $accepted_args = 1)
    {
        World::$hooks[] = $hook;

        return true;
    }

    function add_filter($hook, $callback, $priority = 10, $accepted_args = 1)
    {
        World::$hooks[] = $hook;

        return true;
    }

    function trailingslashit($value)
    {
        return rtrim($value, '/\\') . '/';
    }

    function plugin_dir_path($file)
    {
        return trailingslashit(dirname($file));
    }

    function plugins_url($path = '', $plugin = '')
    {
        return 'https://shop.example/wp-content/plugins/paymenthood/' . ltrim($path, '/');
    }

    // WordPress's, in the form the plugin calls it: one key and its value, added to an address or put in place of its own
    function add_query_arg($key, $value, $url)
    {
        [$address, $query] = array_pad(explode('?', $url, 2), 2, '');
        parse_str($query, $args);
        $args[$key] = $value;

        return $address . '?' . http_build_query($args);
    }

    function __($text, $domain = 'default')
    {
        return $text;
    }

    function esc_html($text)
    {
        return htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8');
    }

    function get_option($name, $default = false)
    {
        return array_key_exists($name, World::$options) ? World::$options[$name] : $default;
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

    function status_header($code)
    {
        http_response_code((int) $code);
    }

    function wp_json_encode($data)
    {
        return json_encode($data);
    }

    function wc_get_logger()
    {
        return new FakeLogger();
    }

    function wc_get_order($id)
    {
        World::$ordersRead[] = $id;

        return World::$orders[$id] ?? false;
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
        World::$httpCalls[] = ($args['method'] ?? 'GET') . ' ' . $url;

        return array('response' => array('code' => World::$api[0]), 'body' => World::$api[1]);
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

        public function __construct($code = '', $message = '')
        {
            $this->code    = $code;
            $this->message = $message;
        }

        public function get_error_code()
        {
            return $this->code;
        }

        public function get_error_message()
        {
            return $this->message;
        }
    }

    /** The settings of a WooCommerce gateway, as far as the plugin's constructor reads them. */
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
    }

    /** An order of the store. Every change the plugin makes to it is recorded in the world. */
    class WC_Order
    {
        private $id;
        private $status;
        private $payment_method;
        private $meta = array();

        public function __construct(int $id, string $status, string $payment_method = 'paymenthood')
        {
            $this->id             = $id;
            $this->status         = $status;
            $this->payment_method = $payment_method;
        }

        public function get_id()
        {
            return $this->id;
        }

        public function get_status()
        {
            return $this->status;
        }

        public function get_payment_method()
        {
            return $this->payment_method;
        }

        public function get_meta($key)
        {
            return $this->meta[$key] ?? '';
        }

        public function update_meta_data($key, $value)
        {
            $this->meta[$key] = $value;
            $this->changed('update_meta_data ' . $key);
        }

        public function save_meta_data()
        {
            $this->changed('save_meta_data');
        }

        public function save()
        {
            $this->changed('save');

            return $this->id;
        }

        public function payment_complete($transaction_id = '')
        {
            $this->status = 'processing';
            $this->changed('payment_complete');

            return true;
        }

        public function update_status($new_status, $note = '')
        {
            $this->status = $new_status;
            $this->changed('update_status ' . $new_status);

            return true;
        }

        public function add_order_note($note, $is_customer_note = 0, $added_by_user = false)
        {
            $this->changed('add_order_note');

            return 1;
        }

        private function changed(string $what): void
        {
            World::$orderChanges[] = $this->id . ' ' . $what;
        }
    }
}
