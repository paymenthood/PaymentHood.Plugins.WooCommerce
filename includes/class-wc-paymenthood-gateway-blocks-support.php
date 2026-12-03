<?php

defined( 'ABSPATH' ) || exit;

use Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType;

final class PaymentHood_Blocks extends AbstractPaymentMethodType
{
    protected $name = 'paymenthood';
    protected $gateway;

    public function initialize()
    {
        $gateways = WC()->payment_gateways()->payment_gateways();
        $this->gateway = $gateways['paymenthood'] ?? null;
    }

    public function needs_shipping_address()
    {
        return false;
    }

    public function is_active()
    {
        $is = $this->gateway && $this->gateway->is_available();

        return $is;
    }

    public function get_payment_method_script_handles()
    {
        wp_enqueue_style(
            'paymenthood-checkout',
            plugins_url('assets/css/paymenthood-checkout.css', PAYMENTHOOD_PLUGIN_FILE),
            [],
            PAYMENTHOOD_VERSION
        );

        wp_enqueue_script(
            'wc-paymenthood-blocks-integration',
            plugins_url('src/index.js', PAYMENTHOOD_PLUGIN_FILE),
            ['wc-blocks-registry', 'wc-settings', 'wp-element', 'wp-i18n'],
            PAYMENTHOOD_VERSION,
            true
        );

        if (function_exists('wp_set_script_translations')) {
            wp_set_script_translations(
                'wc-paymenthood-blocks-integration',
                'paymenthood',
                dirname(__DIR__) . '/languages'
            );
        }

        $settings = get_option('woocommerce_paymenthood_settings', []);
        wp_add_inline_script(
            'wc-paymenthood-blocks-integration',
            'window.wc = window.wc || {}; window.wc.wcSettings = window.wc.wcSettings || {}; window.wc.wcSettings["paymenthood_data"] = ' . wp_json_encode([
                'title' => $settings['title'] ?? __( 'PaymentHood', 'paymenthood' ),
                'description' => $settings['description'] ?? __( 'Pay securely using PaymentHood.', 'paymenthood' ),
                'ariaLabel' => $settings['title'] ?? __( 'PaymentHood', 'paymenthood' ),
                'logoUrl' => $this->get_logo_url(),
                'isSandbox' => $this->is_sandbox($settings),
                'supportedMethods' => $this->gateway ? $this->gateway->get_supported_checkout_methods_for_display() : [],
            ]) . ';',
            'before'
        );
        return ['wc-paymenthood-blocks-integration'];
    }


    public function get_payment_method_data()
    {
        $settings = get_option('woocommerce_paymenthood_settings', []);
        return [
            'title' => $settings['title'] ?? __( 'PaymentHood', 'paymenthood' ),
            'description' => $settings['description'] ?? __( 'Pay securely using PaymentHood.', 'paymenthood' ),
            'ariaLabel' => $settings['title'] ?? __( 'PaymentHood', 'paymenthood' ),
            'logoUrl' => $this->get_logo_url(),
            'isSandbox' => $this->is_sandbox($settings),
            'supportedMethods' => $this->gateway ? $this->gateway->get_supported_checkout_methods_for_display() : [],
            // As the classic checkout offers it (the gateway supports products and refunds): no
            // renewals of WooCommerce Subscriptions, so a subscription's cart is not offered it
            'supports' => ['products', 'default', 'virtual'],

        ];
    }

    public function enqueue_payment_method_script()
    {
        wp_enqueue_script(
            'wc-paymenthood-blocks-integration',
            plugins_url('src/index.js', PAYMENTHOOD_PLUGIN_FILE),
            ['wc-blocks-registry', 'wc-settings', 'wp-element', 'wp-i18n'],
            PAYMENTHOOD_VERSION,
            true
        );
    }

    // The badge as the classic checkout shows it: an order's by the app of its payment, a new order's by the store's mode
    protected function is_sandbox(array $settings): bool
    {
        return $this->gateway ? $this->gateway->is_sandbox_checkout() : ($settings['testmode'] ?? 'yes') === 'yes';
    }

    // the logo drawn for a white ground, as the classic checkout's
    protected function get_logo_url()
    {
        return paymenthood_asset_url('assets/images/paymenthood-blue.png');
    }
}