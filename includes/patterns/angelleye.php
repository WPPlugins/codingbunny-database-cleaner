<?php

defined('CBDC_ANGELLEYE_SUITE') || define('CBDC_ANGELLEYE_SUITE', [
    ['name' => 'PayPal for WooCommerce', 'slug' => 'paypal-for-woocommerce'],
    ['name' => 'Angell EYE Updater', 'slug' => 'angelleye-updater'],
]);

return [
    /** ================= Common prefixes ================= */
    'angelleye_' => CBDC_ANGELLEYE_SUITE,
    'displayed_angelleye_' => CBDC_ANGELLEYE_SUITE,
    'is_angelleye_' => CBDC_ANGELLEYE_SUITE,

    /** ================= Angell EYE Updater ================= */
    'angelleye_updater_' => ['name' => 'Angell EYE Updater', 'slug' => 'angelleye-updater'],

    /** ================= PayPal for WooCommerce ================= */
    '_angelleye_' => ['name' => 'PayPal for WooCommerce', 'slug' => 'paypal-for-woocommerce'],
    'ae_apple_pay_' => ['name' => 'PayPal for WooCommerce', 'slug' => 'paypal-for-woocommerce'],
    'ae_ppcp_' => ['name' => 'PayPal for WooCommerce', 'slug' => 'paypal-for-woocommerce'],
    'ae_seller_' => ['name' => 'PayPal for WooCommerce', 'slug' => 'paypal-for-woocommerce'],
    'pfw_' => ['name' => 'PayPal for WooCommerce', 'slug' => 'paypal-for-woocommerce'],
    'pp_button_type_' => ['name' => 'PayPal for WooCommerce', 'slug' => 'paypal-for-woocommerce'],
    'woocommerce_angelleye_ppcp_' => ['name' => 'PayPal for WooCommerce', 'slug' => 'paypal-for-woocommerce'],
    '_multi_account_api_' => ['name' => 'PayPal for WooCommerce', 'slug' => 'paypal-for-woocommerce'],
    '=_enable_ec_button' => ['name' => 'PayPal for WooCommerce', 'slug' => 'paypal-for-woocommerce'],
    '=_enable_sandbox_mode' => ['name' => 'PayPal for WooCommerce', 'slug' => 'paypal-for-woocommerce'],
    '=license_key_status_check' => ['name' => 'PayPal for WooCommerce', 'slug' => 'paypal-for-woocommerce'],
    '=ppcp_migration_report' => ['name' => 'PayPal for WooCommerce', 'slug' => 'paypal-for-woocommerce'],
    '=_paymentaction' => ['name' => 'PayPal for WooCommerce', 'slug' => 'paypal-for-woocommerce'],
    '=paypal_transaction' => ['name' => 'PayPal for WooCommerce', 'slug' => 'paypal-for-woocommerce'],
    '^woo_product_payment_action' => ['name' => 'PayPal for WooCommerce', 'slug' => 'paypal-for-woocommerce'],
    'paypal_' => ['name' => 'PayPal for WooCommerce', 'slug' => 'paypal-for-woocommerce'],
    '_paypal_' => ['name' => 'PayPal for WooCommerce', 'slug' => 'paypal-for-woocommerce'],
    '_ppcp_' => ['name' => 'PayPal for WooCommerce', 'slug' => 'paypal-for-woocommerce'],
    'woocommerce_paypal_' => ['name' => 'PayPal for WooCommerce', 'slug' => 'paypal-for-woocommerce'],
    '=woocommerce_paypal_settings' => ['name' => 'PayPal for WooCommerce', 'slug' => 'paypal-for-woocommerce'],
    'woocommerce_ppec_paypal_' => ['name' => 'PayPal for WooCommerce', 'slug' => 'paypal-for-woocommerce'],
    'wfocu_ppcp_' => ['name' => 'PayPal for WooCommerce', 'slug' => 'paypal-for-woocommerce'],
    'cartflows_paypal_order_id_' => ['name' => 'PayPal for WooCommerce', 'slug' => 'paypal-for-woocommerce'],

    /** ================= WooCommerce PayPal Payments ================= */
    'paypal_' => ['name' => 'WooCommerce PayPal Payments', 'slug' => 'woocommerce-paypal-payments'],
    '_ppcp_' => ['name' => 'WooCommerce PayPal Payments', 'slug' => 'woocommerce-paypal-payments'],

    /** ================= WooCommerce ================= */
    '_paypal_' => ['name' => 'WooCommerce', 'slug' => 'woocommerce'],
    'woocommerce_paypal_' => ['name' => 'WooCommerce', 'slug' => 'woocommerce'],
    '=woocommerce_paypal_settings' => ['name' => 'WooCommerce', 'slug' => 'woocommerce'],

    /** ================= WooCommerce PayPal Checkout Gateway ================= */
    'woocommerce_ppec_paypal_' => ['name' => 'WooCommerce PayPal Checkout Gateway', 'slug' => 'woocommerce-gateway-paypal-express-checkout'],

    /** ================= FunnelKit One Click Upsells ================= */
    'wfocu_ppcp_' => 'FunnelKit One Click Upsells',

    /** ================= CartFlows ================= */
    'cartflows_paypal_order_id_' => ['name' => 'CartFlows', 'slug' => 'cartflows'],
];
