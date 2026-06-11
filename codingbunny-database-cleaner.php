<?php
/**
 * Plugin Name: CodingBunny Database Cleaner
 * Description: User-friendly tool to inspect, clean and optimize your WordPress database.
 * Version:     1.1.1
 * Requires at least: 6.2
 * Requires PHP: 8.2
 * Author:      CodingBunny
 * Author URI:  https://coding-bunny.com
 * Text Domain: codingbunny-database-cleaner
 * License: GPLv2 or later
 */
if (!defined('ABSPATH')) {
    exit();
}
define('CBDC_PLUGIN_DIR', plugin_dir_path(__FILE__));
define('CBDC_PLUGIN_URL', plugin_dir_url(__FILE__));
define('CBDC_PLUGIN_VERSION', '1.1.1');
define('CBDC_UPDATE_URL', 'https://coding-bunny.com/plugins-updates/db-check-version.php');

$cbdc_includes = [
    'includes/functions-generic.php',
    'includes/functions-autoclean.php',
    'includes/class-cbdc-helpers.php',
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
    'includes/class-cbdc-admin.php',
];
foreach ($cbdc_includes as $cbdc_file) {
    $cbdc_path = CBDC_PLUGIN_DIR . $cbdc_file;
    if (file_exists($cbdc_path)) {
        require_once $cbdc_path;
    }
}

function cbdc_boot(): void
{
    if (class_exists('CBDC_Updater')) {
        $updater = new CBDC_Updater(__FILE__, CBDC_PLUGIN_VERSION, CBDC_UPDATE_URL);
        $updater->run();
    }

    if (!is_admin()) {
        return;
    }
    if (!current_user_can('manage_options')) {
        return;
    }
    if (class_exists('CBDC_Admin')) {
        $admin = new CBDC_Admin();
        $admin->run();
    }
}
add_action('plugins_loaded', 'cbdc_boot');