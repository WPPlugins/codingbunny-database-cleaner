<?php
/**
 * Plugin Name: CodingBunny Database Cleaner
 * Description: User-friendly tool to inspect, clean and optimize your WordPress database.
 * Version:     1.5.2
 * Requires at least: 6.2
 * Requires PHP: 8.2
 * Author:      CodingBunny
 * Text Domain: codingbunny-database-cleaner
 * Domain Path: /languages
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 */

if (!defined('ABSPATH')) {
    exit();
}

define('CBDC_PLUGIN_FILE', __FILE__);
define('CBDC_PLUGIN_DIR', plugin_dir_path(__FILE__));
define('CBDC_PLUGIN_URL', plugin_dir_url(__FILE__));
define('CBDC_PLUGIN_BASENAME', plugin_basename(__FILE__));
define('CBDC_PLUGIN_VERSION', '1.5.2');
define('CBDC_MIN_PHP', '8.2');
define('CBDC_MIN_WP', '6.2');

function cbdc_get_include_files(): array
{
    return [
        'includes/functions-generic.php',
        'includes/functions-autoclean.php',
        'includes/functions-woocommerce.php',
        'includes/class-cbdc-helpers.php',
        'includes/class-cbdc-info.php',
        'includes/class-cbdc-tables.php',
        'includes/class-cbdc-options.php',
        'includes/class-cbdc-postmeta.php',
        'includes/class-cbdc-usermeta.php',
        'includes/class-cbdc-transients.php',
        'includes/class-cbdc-cron.php',
        'includes/class-cbdc-posttypes.php',
        'includes/class-cbdc-comments.php',
        'includes/class-cbdc-termmeta.php',
        'includes/class-cbdc-commentmeta.php',
        'includes/class-cbdc-relationship.php',
        'includes/class-cbdc-posts.php',
        'includes/class-cbdc-oembed.php',
        'includes/class-cbdc-actionscheduler.php',
        'includes/class-cbdc-actionscheduler-logs.php',
        'includes/value-preview.php',
        'includes/value-preview-modal.php',
        'includes/value-preview-table.php',
        'includes/value-preview-modal-table.php',
        'includes/class-cbdc-report.php',
        'includes/class-cbdc-prefix-finder.php',
        'includes/class-cbdc-wc-products.php',
        'includes/class-cbdc-wc-orders.php',
        'includes/class-cbdc-wc-coupons.php',
        'includes/class-cbdc-wc-customers.php',
        'includes/class-cbdc-admin.php',
    ];
}

function cbdc_unmet_requirements(): array
{
    global $wp_version;

    $unmet = [];

    if (version_compare(PHP_VERSION, CBDC_MIN_PHP, '<')) {
        $unmet['php'] = PHP_VERSION;
    }

    $current_wp = isset($wp_version) ? (string) $wp_version : '';

    if ('' !== $current_wp && version_compare($current_wp, CBDC_MIN_WP, '<')) {
        $unmet['wp'] = $current_wp;
    }

    return $unmet;
}

function cbdc_render_requirements_notice(): void
{
    if (!current_user_can('activate_plugins')) {
        return;
    }

    $unmet = cbdc_unmet_requirements();

    if (empty($unmet)) {
        return;
    }

    $messages = [];

    if (isset($unmet['php'])) {
        $messages[] = sprintf(
            /* translators: 1: required PHP version, 2: PHP version currently running. */
            __('PHP %1$s or later is required; this server runs PHP %2$s.', 'codingbunny-database-cleaner'),
            CBDC_MIN_PHP,
            $unmet['php']
        );
    }

    if (isset($unmet['wp'])) {
        $messages[] = sprintf(
            /* translators: 1: required WordPress version, 2: WordPress version currently installed. */
            __('WordPress %1$s or later is required; this site runs WordPress %2$s.', 'codingbunny-database-cleaner'),
            CBDC_MIN_WP,
            $unmet['wp']
        );
    }

    echo '<div class="notice notice-error"><p><strong>' . esc_html__('CodingBunny Database Cleaner', 'codingbunny-database-cleaner') . '</strong> — ' . esc_html__('the plugin has not been loaded.', 'codingbunny-database-cleaner') . '</p><p>' . esc_html(implode(' ', $messages)) . '</p></div>';
}

function cbdc_render_missing_files_notice(): void
{
    if (!current_user_can('activate_plugins')) {
        return;
    }

    $missing = (array) get_site_option('cbdc_missing_includes', []);

    if (empty($missing)) {
        return;
    }

    echo '<div class="notice notice-error"><p><strong>' . esc_html__('CodingBunny Database Cleaner', 'codingbunny-database-cleaner') . '</strong> — ' . esc_html__('some plugin files are missing, so the plugin cannot run. Please reinstall it.', 'codingbunny-database-cleaner') . '</p><p><code>' . esc_html(implode(', ', array_map('strval', $missing))) . '</code></p></div>';
}

function cbdc_load_textdomain(): void
{
    load_plugin_textdomain('codingbunny-database-cleaner', false, dirname(CBDC_PLUGIN_BASENAME) . '/languages');
}

function cbdc_on_activation(): void
{
    delete_site_option('cbdc_missing_includes');
    cbdc_purge_plugin_caches();
}

function cbdc_purge_plugin_caches(): void
{
    $transients = ['cbdc_cleanup_summary_v2', 'cbdc_insight_cache_v2', 'cbdc_db_info_v2'];

    foreach ($transients as $transient) {
        delete_site_transient($transient);
        delete_transient($transient);
    }

    delete_transient('cbdc_dbsize_single');
    delete_transient('cbdc_db_server_info');
    delete_transient('cbdc_plugins_info');
    delete_transient('cbdc_origin_memo');
    delete_site_transient('cbdc_pf_remote');

    if (function_exists('cbdc_cleanup_legacy_transients')) {
        cbdc_cleanup_legacy_transients(true);
    }
}

function cbdc_on_deactivation(): void
{
    if (function_exists('cbdc_auto_clean_unschedule_all')) {
        cbdc_auto_clean_unschedule_all();
    }

    cbdc_purge_plugin_caches();
}

register_activation_hook(__FILE__, 'cbdc_on_activation');
register_deactivation_hook(__FILE__, 'cbdc_on_deactivation');

if (!empty(cbdc_unmet_requirements())) {
    add_action('admin_notices', 'cbdc_render_requirements_notice');
    add_action('network_admin_notices', 'cbdc_render_requirements_notice');

    return;
}

$cbdc_missing = [];

foreach (cbdc_get_include_files() as $cbdc_file) {
    $cbdc_path = CBDC_PLUGIN_DIR . $cbdc_file;

    if (file_exists($cbdc_path)) {
        require_once $cbdc_path;
        continue;
    }

    $cbdc_missing[] = $cbdc_file;
}

unset($cbdc_file, $cbdc_path);

if (!empty($cbdc_missing)) {
    update_site_option('cbdc_missing_includes', $cbdc_missing);

    add_action('admin_notices', 'cbdc_render_missing_files_notice');
    add_action('network_admin_notices', 'cbdc_render_missing_files_notice');
} else {
    delete_site_option('cbdc_missing_includes');
}

define('CBDC_LOADED', empty($cbdc_missing));

unset($cbdc_missing);

function cbdc_boot(): void
{
    if (!defined('CBDC_LOADED') || !CBDC_LOADED) {
        return;
    }

    if (!is_admin()) {
        return;
    }

    if (!class_exists('CBDC_Admin')) {
        return;
    }

    $admin = new CBDC_Admin();
    $admin->run();
}

function cbdc_sponsor_url(): string
{
    return (string) apply_filters('cbdc_sponsor_url', 'https://github.com/sponsors/CodingBunnyDev');
}

function cbdc_plugin_row_meta(array $links, string $file): array
{
    if (CBDC_PLUGIN_BASENAME !== $file) {
        return $links;
    }

    $url = cbdc_sponsor_url();

    if ('' === $url) {
        return $links;
    }

    $links[] = '<a href="' . esc_url($url) . '" target="_blank" rel="noopener">' . esc_html__('Sponsor this plugin', 'codingbunny-database-cleaner') . '</a>';

    return $links;
}

add_filter('plugin_row_meta', 'cbdc_plugin_row_meta', 10, 2);
add_action('init', 'cbdc_load_textdomain');
add_action('plugins_loaded', 'cbdc_boot');
