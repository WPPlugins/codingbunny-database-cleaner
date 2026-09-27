<?php
if (!defined('ABSPATH')) {
    exit();
}

defined('CBDC_WC_CACHE_TTL') || define('CBDC_WC_CACHE_TTL', 2 * MINUTE_IN_SECONDS);
defined('CBDC_WC_COUNTS_CACHE_TTL') || define('CBDC_WC_COUNTS_CACHE_TTL', 5 * MINUTE_IN_SECONDS);
defined('CBDC_WC_CACHE_KEY_PREFIX') || define('CBDC_WC_CACHE_KEY_PREFIX', 'cbdc_wc_');
defined('CBDC_WC_CACHE_VERSION_OPTION') || define('CBDC_WC_CACHE_VERSION_OPTION', 'cbdc_wc_cache_version');
defined('CBDC_WC_DELETE_BATCH') || define('CBDC_WC_DELETE_BATCH', 50);
defined('CBDC_WC_ROW_DELETE_BATCH') || define('CBDC_WC_ROW_DELETE_BATCH', 500);
defined('CBDC_WC_MAX_DELETES_PER_OPERATION') || define('CBDC_WC_MAX_DELETES_PER_OPERATION', 5000);
defined('CBDC_WC_BATCH_BUDGET') || define('CBDC_WC_BATCH_BUDGET', 20);
defined('CBDC_WC_LOOKUP_CHUNK') || define('CBDC_WC_LOOKUP_CHUNK', 500);
defined('CBDC_WC_PER_PAGE_DEFAULT') || define('CBDC_WC_PER_PAGE_DEFAULT', 50);
defined('CBDC_WC_MIN_ORDER_AGE_DAYS') || define('CBDC_WC_MIN_ORDER_AGE_DAYS', 30);
defined('CBDC_WC_INACTIVE_CUSTOMER_DAYS') || define('CBDC_WC_INACTIVE_CUSTOMER_DAYS', 730);
defined('CBDC_ENABLE_DB_OPERATIONS_LOG') || define('CBDC_ENABLE_DB_OPERATIONS_LOG', false);
defined('CBDC_MULTISITE_MAX_SITES') || define('CBDC_MULTISITE_MAX_SITES', 200);

if (!class_exists('CBDC_Cache_Bucket')) {
    final class CBDC_Cache_Bucket
    {
        const MAX_ENTRIES = 250;
        const MAX_BYTES = 1048576;
        const GC_INTERVAL = 43200;
        const GC_OPTION = 'cbdc_cache_bucket_gc';

        private static $data = [];
        private static $dirty = [];
        private static $hooked = false;

        private static function transient_key($namespace)
        {
            return (string) $namespace . 'bucket';
        }

        private static function load($namespace)
        {
            if (isset(self::$data[$namespace])) {
                return;
            }

            $stored = get_site_transient(self::transient_key($namespace));
            self::$data[$namespace] = is_array($stored) ? $stored : [];
        }

        public static function get($namespace, $key)
        {
            self::load($namespace);

            if (!isset(self::$data[$namespace][$key])) {
                return false;
            }

            $entry = self::$data[$namespace][$key];

            if (!is_array($entry) || !array_key_exists('d', $entry)) {
                return false;
            }

            if (!empty($entry['e']) && (int) $entry['e'] < time()) {
                unset(self::$data[$namespace][$key]);
                self::mark($namespace);

                return false;
            }

            return $entry['d'];
        }

        public static function set($namespace, $key, $data, $ttl)
        {
            self::load($namespace);

            $ttl = (int) $ttl;

            unset(self::$data[$namespace][$key]);

            self::$data[$namespace][$key] = [
                'd' => $data,
                'e' => $ttl > 0 ? time() + $ttl : 0,
            ];

            self::prune($namespace);
            self::mark($namespace);
        }

        public static function reset($namespace = null)
        {
            if (null === $namespace) {
                self::$data = [];
                self::$dirty = [];
                return;
            }

            unset(self::$data[$namespace], self::$dirty[$namespace]);
        }

        public static function flush($namespace)
        {
            self::$data[$namespace] = [];
            unset(self::$dirty[$namespace]);

            delete_site_transient(self::transient_key($namespace));

            self::gc($namespace);
        }

        private static function prune($namespace)
        {
            $now = time();
            $bucket = self::$data[$namespace];

            foreach ($bucket as $key => $entry) {
                if (is_array($entry) && !empty($entry['e']) && (int) $entry['e'] < $now) {
                    unset($bucket[$key]);
                }
            }

            $max = (int) apply_filters('cbdc_cache_bucket_max_entries', self::MAX_ENTRIES, $namespace);

            if ($max > 0 && count($bucket) > $max) {
                $bucket = array_slice($bucket, -$max, null, true);
            }

            self::$data[$namespace] = $bucket;
        }

        private static function mark($namespace)
        {
            self::$dirty[$namespace] = true;

            if (!self::$hooked && function_exists('add_action')) {
                self::$hooked = true;
                add_action('shutdown', ['CBDC_Cache_Bucket', 'persist'], 0);
            }
        }

        public static function persist()
        {
            foreach (array_keys(self::$dirty) as $namespace) {
                $bucket = isset(self::$data[$namespace]) ? self::$data[$namespace] : [];

                if (empty($bucket)) {
                    delete_site_transient(self::transient_key($namespace));
                    continue;
                }

                $max_bytes = (int) apply_filters('cbdc_cache_bucket_max_bytes', self::MAX_BYTES, $namespace);

                while ($max_bytes > 0 && count($bucket) > 1 && strlen((string) maybe_serialize($bucket)) > $max_bytes) {
                    array_shift($bucket);
                }

                $now = time();
                $ttl = 0;

                foreach ($bucket as $entry) {
                    if (is_array($entry) && !empty($entry['e'])) {
                        $ttl = max($ttl, (int) $entry['e'] - $now);
                    } else {
                        $ttl = max($ttl, DAY_IN_SECONDS);
                    }
                }

                set_site_transient(self::transient_key($namespace), $bucket, max(300, $ttl));
            }

            self::$dirty = [];
        }

        public static function gc($namespace)
        {
            $namespace = (string) $namespace;

            if ('' === $namespace) {
                return;
            }

            if (!function_exists('apply_filters') || !apply_filters('cbdc_cache_bucket_gc_enabled', true, $namespace)) {
                return;
            }

            $marks = get_site_option(self::GC_OPTION, []);
            $marks = is_array($marks) ? $marks : [];
            $last = isset($marks[$namespace]) ? (int) $marks[$namespace] : 0;
            $interval = (int) apply_filters('cbdc_cache_bucket_gc_interval', self::GC_INTERVAL, $namespace);

            if ($last > 0 && $interval > 0 && time() - $last < $interval) {
                return;
            }

            $marks[$namespace] = time();
            update_site_option(self::GC_OPTION, $marks);

            global $wpdb;

            if (!isset($wpdb) || !is_object($wpdb)) {
                return;
            }

            $keep = self::transient_key($namespace);
            $like = $wpdb->esc_like($namespace) . '%';

            $wpdb->query(
                $wpdb->prepare(
                    'DELETE FROM ' .
                        $wpdb->options .
                        " WHERE ( option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s )
					   AND option_name NOT IN ( %s, %s )",
                    '_site_transient_' . $like,
                    '_site_transient_timeout_' . $like,
                    '_transient_' . $like,
                    '_transient_timeout_' . $like,
                    '_site_transient_' . $keep,
                    '_site_transient_timeout_' . $keep
                )
            );

            if (is_multisite() && !empty($wpdb->sitemeta)) {
                $wpdb->query(
                    $wpdb->prepare(
                        'DELETE FROM ' .
                            $wpdb->sitemeta .
                            " WHERE ( meta_key LIKE %s OR meta_key LIKE %s )
						   AND meta_key NOT IN ( %s, %s )",
                        '_site_transient_' . $like,
                        '_site_transient_timeout_' . $like,
                        '_site_transient_' . $keep,
                        '_site_transient_timeout_' . $keep
                    )
                );
            }

            wp_cache_delete('alloptions', 'options');
        }
    }
}

function cbdc_wc_log($message)
{
    if (!CBDC_ENABLE_DB_OPERATIONS_LOG || !function_exists('error_log')) {
        return;
    }

    error_log('[CBDC WooCommerce] ' . (string) $message); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
}

function cbdc_wc_state($key, $value = null)
{
    static $state = [];

    $key = (string) $key;

    if (null === $value) {
        return isset($state[$key]) ? $state[$key] : 0;
    }

    $state[$key] = $value;

    return $value;
}

function cbdc_wc_reset_state()
{
    foreach (['skipped', 'locked', 'protected', 'deleted', 'failed'] as $key) {
        cbdc_wc_state($key, 0);
    }
}

function cbdc_wc_post_types()
{
    return (array) apply_filters('cbdc_wc_post_types', ['product', 'product_variation', 'shop_order', 'shop_order_refund', 'shop_order_placehold', 'shop_coupon']);
}

function cbdc_wc_installed($refresh = false)
{
    static $installed = null;

    if (!$refresh && null !== $installed) {
        return $installed;
    }

    if (cbdc_wc_active()) {
        return $installed = true;
    }

    $cached = cbdc_wc_cache_get('installed');

    if (!$refresh && false !== $cached) {
        return $installed = (bool) $cached;
    }

    $found = false;

    if (!function_exists('get_plugins') && defined('ABSPATH') && file_exists(ABSPATH . 'wp-admin/includes/plugin.php')) {
        require_once ABSPATH . 'wp-admin/includes/plugin.php';
    }

    if (function_exists('get_plugins')) {
        foreach ((array) get_plugins() as $file => $data) {
            $file = (string) $file;
            $name = is_array($data) && isset($data['Name']) ? (string) $data['Name'] : '';

            if ('woocommerce.php' === basename($file) && ('woocommerce' === dirname($file) || 'WooCommerce' === $name)) {
                $found = true;
                break;
            }
        }
    } elseif (defined('WP_PLUGIN_DIR')) {
        $found = file_exists(WP_PLUGIN_DIR . '/woocommerce/woocommerce.php');
    }

    $installed = (bool) apply_filters('cbdc_wc_installed', $found);

    cbdc_wc_cache_set('installed', $installed ? 1 : 0, HOUR_IN_SECONDS);

    return $installed;
}

function cbdc_wc_site_has_residue($site_id)
{
    $site_id = (int) $site_id;
    $suffix = 'residue_' . $site_id;
    $cached = cbdc_wc_cache_get($suffix);

    if (false !== $cached) {
        return (bool) $cached;
    }

    global $wpdb;

    $switched = cbdc_wc_switch($site_id);
    $found = false;

    foreach (['orders', 'order_items', 'sessions', 'customer_lookup', 'order_stats', 'product_meta_lookup'] as $table_key) {
        if (cbdc_wc_table_exists($table_key)) {
            $found = true;
            break;
        }
    }

    if (!$found) {
        $types = cbdc_wc_post_types();
        $found = !empty($types) && null !== $wpdb->get_var(
            $wpdb->prepare('SELECT ID FROM ' . $wpdb->posts . ' WHERE post_type IN (' . implode(', ', array_fill(0, count($types), '%s')) . ') LIMIT 1', $types) // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
        ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
    }

    if (!$found) {
        $found = false !== get_option('woocommerce_version', false) || false !== get_option('woocommerce_db_version', false);
    }

    cbdc_wc_restore($switched);

    $found = (bool) apply_filters('cbdc_wc_site_has_residue', $found, $site_id);

    cbdc_wc_cache_set($suffix, $found ? 1 : 0, HOUR_IN_SECONDS);

    return $found;
}

function cbdc_wc_residue_mode()
{
    return !cbdc_wc_active() && !cbdc_wc_installed();
}

function cbdc_wc_section_available($refresh = false)
{
    static $memo = null;

    if (!$refresh && null !== $memo) {
        return $memo;
    }

    if (cbdc_wc_active()) {
        return $memo = true;
    }

    foreach (cbdc_wc_target_site_ids('all') as $site_id) {
        if (cbdc_wc_site_has_residue($site_id)) {
            return $memo = true;
        }
    }

    return $memo = false;
}

function cbdc_wc_button_label($label)
{
    $label = (string) $label;

    if ('' === $label || !function_exists('mb_substr')) {
        return $label;
    }

    $first_word = (string) strtok($label, ' ');

    if (mb_strlen($first_word) > 1 && mb_substr($first_word, 1) !== mb_strtolower(mb_substr($first_word, 1))) {
        return $label;
    }

    return mb_strtolower(mb_substr($label, 0, 1)) . mb_substr($label, 1);
}

function cbdc_wc_render_residue_notice()
{
    if (cbdc_wc_active()) {
        return;
    }

    $text = cbdc_wc_installed()
        ? __('WooCommerce is installed but not active. Its data is still listed here, but nothing is treated as a leftover until WooCommerce is uninstalled.', 'codingbunny-database-cleaner')
        : __('WooCommerce is no longer installed. Everything listed here was left behind in the database and can be removed. Orders and customer accounts are kept until you delete them yourself.', 'codingbunny-database-cleaner');

    echo '<div class="cbdc-ai-insight cbdc-ai-insight--info cbdc-wc-residue-notice">';
    echo '<span class="cbdc-ai-insight__icon dashicons dashicons-info" aria-hidden="true"></span>';
    echo '<p class="cbdc-ai-insight__text">' . esc_html($text) . '</p>';
    echo '</div>';
}

function cbdc_wc_active($refresh = false)
{
    static $active = null;

    if (!$refresh && null !== $active) {
        return $active;
    }

    $detected = class_exists('WooCommerce') || function_exists('WC') || defined('WC_VERSION');
    $active = (bool) apply_filters('cbdc_wc_active', $detected);

    return $active;
}

function cbdc_wc_version()
{
    if (defined('WC_VERSION')) {
        return (string) WC_VERSION;
    }

    return '';
}

function cbdc_wc_hpos_enabled()
{
    if (!cbdc_wc_active()) {
        return false;
    }

    if (class_exists('\Automattic\WooCommerce\Utilities\OrderUtil') && method_exists('\Automattic\WooCommerce\Utilities\OrderUtil', 'custom_orders_table_usage_is_enabled')) {
        return (bool) \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
    }

    return 'yes' === get_option('woocommerce_custom_orders_table_enabled', 'no');
}

function cbdc_wc_sync_enabled()
{
    if (!cbdc_wc_active()) {
        return false;
    }

    return 'yes' === get_option('woocommerce_custom_orders_table_data_sync_enabled', 'no');
}

function cbdc_wc_order_storage()
{
    return cbdc_wc_hpos_enabled() ? 'hpos' : 'posts';
}

function cbdc_wc_table_map()
{
    return [
        'orders' => 'wc_orders',
        'order_addresses' => 'wc_order_addresses',
        'order_operational_data' => 'wc_order_operational_data',
        'orders_meta' => 'wc_orders_meta',
        'order_items' => 'woocommerce_order_items',
        'order_itemmeta' => 'woocommerce_order_itemmeta',
        'sessions' => 'woocommerce_sessions',
        'attribute_taxonomies' => 'woocommerce_attribute_taxonomies',
        'api_keys' => 'woocommerce_api_keys',
        'customer_lookup' => 'wc_customer_lookup',
        'order_stats' => 'wc_order_stats',
        'order_product_lookup' => 'wc_order_product_lookup',
        'order_tax_lookup' => 'wc_order_tax_lookup',
        'order_coupon_lookup' => 'wc_order_coupon_lookup',
        'product_meta_lookup' => 'wc_product_meta_lookup',
        'download_log' => 'wc_download_log',
        'downloadable_product_permissions' => 'woocommerce_downloadable_product_permissions',
        'reserved_stock' => 'wc_reserved_stock',
        'rate_limits' => 'wc_rate_limits',
        'admin_notes' => 'wc_admin_notes',
        'admin_note_actions' => 'wc_admin_note_actions',
        'webhooks' => 'wc_webhooks',
    ];
}

function cbdc_wc_table($key)
{
    global $wpdb;

    $map = cbdc_wc_table_map();
    $key = (string) $key;

    if (!isset($map[$key])) {
        return '';
    }

    return $wpdb->prefix . $map[$key];
}

function cbdc_wc_table_exists($key)
{
    $table = cbdc_wc_table($key);

    if ('' === $table) {
        return false;
    }

    $suffix = 'table_exists_' . sanitize_key($key) . '_' . (int) get_current_blog_id();
    $cached = cbdc_wc_cache_get($suffix);

    if (false !== $cached) {
        return (bool) $cached;
    }

    global $wpdb;

    $found = (string) $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table))); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
    $exists = $found === $table;

    cbdc_wc_cache_set($suffix, $exists ? 1 : 0, HOUR_IN_SECONDS);

    return $exists;
}

function cbdc_wc_quote_table($table)
{
    return '`' . str_replace('`', '``', (string) $table) . '`';
}

function cbdc_wc_cache_version()
{
    $version = (int) get_site_option(CBDC_WC_CACHE_VERSION_OPTION, 1);

    return $version > 0 ? $version : 1;
}

function cbdc_wc_bump_cache_version()
{
    update_site_option(CBDC_WC_CACHE_VERSION_OPTION, cbdc_wc_cache_version() + 1);
}

function cbdc_wc_cache_key()
{
    return CBDC_WC_CACHE_KEY_PREFIX . cbdc_wc_cache_version();
}

function cbdc_wc_cache_id($suffix)
{
    return cbdc_wc_cache_key() . '_' . sanitize_key((string) $suffix);
}

function cbdc_wc_cache_get($suffix)
{
    $key = cbdc_wc_cache_id($suffix);

    $data = wp_cache_get($key, 'cbdc');

    if (false !== $data) {
        return $data;
    }

    $data = CBDC_Cache_Bucket::get(CBDC_WC_CACHE_KEY_PREFIX, $key);

    if (false !== $data) {
        wp_cache_set($key, $data, 'cbdc', CBDC_WC_CACHE_TTL);

        return $data;
    }

    return false;
}

function cbdc_wc_cache_set($suffix, $data, $ttl = null)
{
    $key = cbdc_wc_cache_id($suffix);
    $ttl = null === $ttl ? CBDC_WC_CACHE_TTL : (int) $ttl;

    wp_cache_set($key, $data, 'cbdc', $ttl);
    CBDC_Cache_Bucket::set(CBDC_WC_CACHE_KEY_PREFIX, $key, $data, $ttl);
    cbdc_wc_cache_writes(true);
}

function cbdc_flush_wc_cache()
{
    cbdc_wc_bump_cache_version();
    CBDC_Cache_Bucket::flush(CBDC_WC_CACHE_KEY_PREFIX);

    if (function_exists('wp_cache_supports') && wp_cache_supports('flush_group')) {
        wp_cache_flush_group('cbdc');
    }
}

function cbdc_wc_user_can_read_network()
{
    if (!is_multisite()) {
        return true;
    }

    if (!is_user_logged_in()) {
        return true;
    }

    return current_user_can('manage_network');
}

function cbdc_wc_capability()
{
    return is_multisite() ? 'manage_network' : 'manage_options';
}

function cbdc_get_wc_site_ids()
{
    if (!is_multisite()) {
        return [(int) get_current_blog_id()];
    }

    if (!cbdc_wc_user_can_read_network()) {
        return [(int) get_current_blog_id()];
    }

    $cached = cbdc_wc_cache_get('site_ids');

    if (false !== $cached && is_array($cached) && !empty($cached)) {
        return $cached;
    }

    $limit = (int) apply_filters('cbdc_multisite_max_sites', CBDC_MULTISITE_MAX_SITES);

    $site_ids = get_sites([
        'fields' => 'ids',
        'number' => $limit > 0 ? $limit : 0,
        'no_found_rows' => true,
        'orderby' => 'id',
        'order' => 'ASC',
    ]);

    $site_ids = array_values(
        array_filter(array_map('intval', (array) $site_ids), static function ($id) {
            return $id > 0;
        })
    );

    if (empty($site_ids)) {
        $site_ids = [(int) get_current_blog_id()];
    }

    cbdc_wc_cache_set('site_ids', $site_ids, DAY_IN_SECONDS);

    return $site_ids;
}

function cbdc_wc_resolve_site_id($site_id)
{
    $site_id = absint($site_id);

    if ($site_id <= 0) {
        return (int) get_current_blog_id();
    }

    if ($site_id === (int) get_current_blog_id()) {
        return $site_id;
    }

    return in_array($site_id, cbdc_get_wc_site_ids(), true) ? $site_id : 0;
}

function cbdc_wc_target_site_ids($site_id_filter = 'all')
{
    $site_id_filter = (string) $site_id_filter;

    if ('all' === $site_id_filter || '' === $site_id_filter) {
        return cbdc_get_wc_site_ids();
    }

    $site_id = cbdc_wc_resolve_site_id($site_id_filter);

    return $site_id > 0 ? [$site_id] : [];
}

function cbdc_wc_switch($site_id)
{
    if (!is_multisite()) {
        return false;
    }

    $site_id = (int) $site_id;

    if ($site_id <= 0 || $site_id === (int) get_current_blog_id()) {
        return false;
    }

    switch_to_blog($site_id);

    return true;
}

function cbdc_wc_restore($switched = true)
{
    if ($switched && is_multisite()) {
        restore_current_blog();
    }
}

function cbdc_wc_site_has_store($site_id)
{
    $switched = cbdc_wc_switch($site_id);
    $has_store = cbdc_wc_active() && cbdc_wc_table_exists('order_items');
    cbdc_wc_restore($switched);

    if (!$has_store && !cbdc_wc_active()) {
        $has_store = cbdc_wc_site_has_residue($site_id);
    }

    return $has_store;
}

function cbdc_wc_store_site_ids($site_id_filter = 'all')
{
    $sites = [];

    foreach (cbdc_wc_target_site_ids($site_id_filter) as $site_id) {
        if (cbdc_wc_site_has_store($site_id)) {
            $sites[] = (int) $site_id;
        }
    }

    return $sites;
}

function cbdc_wc_delete_budget()
{
    $max = (int) apply_filters('cbdc_wc_max_deletes_per_operation', CBDC_WC_MAX_DELETES_PER_OPERATION);

    return $max > 0 ? $max : PHP_INT_MAX;
}

function cbdc_wc_run_batched(callable $fetch, callable $delete, $batch_size, $budget)
{
    $batch = max(1, (int) $batch_size);
    $budget = $budget > 0 ? (int) $budget : PHP_INT_MAX;
    $deadline = microtime(true) + (float) apply_filters('cbdc_wc_batch_budget', CBDC_WC_BATCH_BUDGET);
    $done = 0;

    while ($done < $budget) {
        if (microtime(true) >= $deadline) {
            break;
        }

        $take = (int) min($batch, $budget - $done);
        $items = (array) $fetch($take);

        if (empty($items)) {
            break;
        }

        $deleted = (int) $delete($items);

        if ($deleted <= 0) {
            break;
        }

        $done += $deleted;

        if ($deleted < count($items)) {
            break;
        }
    }

    return $done;
}

function cbdc_wc_delete_rows_by_ids($table_key, $column, array $ids)
{
    if (empty($ids) || !cbdc_wc_table_exists($table_key)) {
        return 0;
    }

    global $wpdb;

    $table = cbdc_wc_quote_table(cbdc_wc_table($table_key));
    $column = (string) $column;

    if ('' === $column || $column !== preg_replace('/[^A-Za-z0-9_]/', '', $column)) {
        cbdc_wc_log(sprintf('refused an unsafe column name for %s', $table_key));

        return 0;
    }

    $ids = array_values(array_unique(array_map('intval', $ids)));
    $deleted = 0;

    foreach (array_chunk($ids, max(1, (int) CBDC_WC_LOOKUP_CHUNK)) as $chunk) {
        $placeholders = implode(',', array_fill(0, count($chunk), '%d'));
        $affected = $wpdb->query(
            $wpdb->prepare('DELETE FROM ' . $table . ' WHERE `' . $column . '` IN (' . $placeholders . ')', $chunk) // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
        ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

        if (is_numeric($affected)) {
            $deleted += (int) $affected;
        }
    }

    if ($deleted > 0) {
        cbdc_wc_log(sprintf('deleted %d rows from %s', $deleted, $table_key));
    }

    return $deleted;
}

function cbdc_wc_order_is_protected($order)
{
    if (!$order) {
        return true;
    }

    $status = method_exists($order, 'get_status') ? (string) $order->get_status() : '';
    $protected = (array) apply_filters('cbdc_wc_protected_order_statuses', ['processing', 'on-hold', 'completed', 'refunded']);

    return in_array($status, $protected, true);
}

function cbdc_wc_delete_orders(array $order_ids, $force = true)
{
    if (empty($order_ids) || !function_exists('wc_get_order')) {
        return 0;
    }

    $deleted = 0;
    $skipped = 0;

    foreach (array_values(array_unique(array_map('intval', $order_ids))) as $order_id) {
        if ($order_id <= 0) {
            continue;
        }

        $order = wc_get_order($order_id);

        if (!$order) {
            $skipped++;
            continue;
        }

        if (cbdc_wc_order_is_protected($order)) {
            $skipped++;
            continue;
        }

        if (!method_exists($order, 'delete')) {
            $skipped++;
            continue;
        }

        $order->delete((bool) $force);
        $deleted++;
    }

    if ($skipped > 0) {
        cbdc_wc_state('protected', (int) cbdc_wc_state('protected') + $skipped);
    }

    return $deleted;
}

function cbdc_wc_delete_posts(array $post_ids, array $allowed_types = [])
{
    if (empty($post_ids) || !function_exists('wp_delete_post')) {
        return 0;
    }

    $deleted = 0;
    $skipped = 0;

    foreach (array_values(array_unique(array_map('intval', $post_ids))) as $post_id) {
        if ($post_id <= 0) {
            continue;
        }

        $post = get_post($post_id);

        if (!$post) {
            $skipped++;
            continue;
        }

        if (!empty($allowed_types) && !in_array((string) $post->post_type, $allowed_types, true)) {
            $skipped++;
            continue;
        }

        if (wp_delete_post($post_id, true)) {
            $deleted++;
            continue;
        }

        $skipped++;
    }

    if ($skipped > 0) {
        cbdc_wc_state('skipped', (int) cbdc_wc_state('skipped') + $skipped);
    }

    return $deleted;
}

function cbdc_wc_delete_users(array $user_ids)
{
    if (empty($user_ids)) {
        return 0;
    }

    if (!function_exists('wp_delete_user')) {
        require_once ABSPATH . 'wp-admin/includes/user.php';
    }

    if (!function_exists('wp_delete_user')) {
        return 0;
    }

    $current = (int) get_current_user_id();
    $deleted = 0;
    $skipped = 0;

    foreach (array_values(array_unique(array_map('intval', $user_ids))) as $user_id) {
        if ($user_id <= 0 || $user_id === $current) {
            $skipped++;
            continue;
        }

        if (!cbdc_wc_user_is_deletable($user_id)) {
            $skipped++;
            continue;
        }

        if (is_multisite() && function_exists('remove_user_from_blog')) {
            remove_user_from_blog($user_id, (int) get_current_blog_id());
            $deleted++;
            continue;
        }

        if (wp_delete_user($user_id)) {
            $deleted++;
            continue;
        }

        $skipped++;
    }

    if ($skipped > 0) {
        cbdc_wc_state('protected', (int) cbdc_wc_state('protected') + $skipped);
    }

    return $deleted;
}

function cbdc_wc_user_is_deletable($user_id)
{
    $user_id = (int) $user_id;

    if ($user_id <= 0) {
        return false;
    }

    $user = get_userdata($user_id);

    if (!$user) {
        return false;
    }

    $protected_roles = (array) apply_filters('cbdc_wc_protected_roles', ['administrator', 'editor', 'shop_manager']);

    foreach ((array) $user->roles as $role) {
        if (in_array((string) $role, $protected_roles, true)) {
            return false;
        }
    }

    if (user_can($user_id, 'manage_options') || user_can($user_id, 'manage_woocommerce')) {
        return false;
    }

    return (bool) apply_filters('cbdc_wc_user_is_deletable', true, $user_id);
}

function cbdc_wc_order_statuses()
{
    if (function_exists('wc_get_order_statuses')) {
        $statuses = [];

        foreach ((array) wc_get_order_statuses() as $key => $label) {
            $statuses[preg_replace('/^wc-/', '', (string) $key)] = (string) $label;
        }

        if (!empty($statuses)) {
            return $statuses;
        }
    }

    return [
        'pending' => __('Pending payment', 'codingbunny-database-cleaner'),
        'processing' => __('Processing', 'codingbunny-database-cleaner'),
        'on-hold' => __('On hold', 'codingbunny-database-cleaner'),
        'completed' => __('Completed', 'codingbunny-database-cleaner'),
        'cancelled' => __('Cancelled', 'codingbunny-database-cleaner'),
        'refunded' => __('Refunded', 'codingbunny-database-cleaner'),
        'failed' => __('Failed', 'codingbunny-database-cleaner'),
        'checkout-draft' => __('Draft', 'codingbunny-database-cleaner'),
    ];
}

function cbdc_wc_min_order_age_days()
{
    $days = (int) apply_filters('cbdc_wc_min_order_age_days', CBDC_WC_MIN_ORDER_AGE_DAYS);

    return max(0, $days);
}

function cbdc_wc_retention_cutoff($days = null)
{
    $days = null === $days ? cbdc_wc_min_order_age_days() : max(0, (int) $days);

    return gmdate('Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS);
}

function cbdc_wc_format_date($value)
{
    $value = (string) $value;

    if ('' === $value || '0000-00-00 00:00:00' === $value) {
        return '—';
    }

    $timestamp = strtotime($value);

    if (!$timestamp) {
        return $value;
    }

    return date_i18n(get_option('date_format') . ' ' . get_option('time_format'), $timestamp);
}

function cbdc_wc_summary()
{
    if (!cbdc_wc_active()) {
        return ['active' => false, 'version' => '', 'storage' => '', 'sync' => false, 'stores' => 0];
    }

    return [
        'active' => true,
        'version' => cbdc_wc_version(),
        'storage' => cbdc_wc_order_storage(),
        'sync' => cbdc_wc_sync_enabled(),
        'stores' => count(cbdc_wc_store_site_ids('all')),
    ];
}

function cbdc_wc_tracked_post_types()
{
    return (array) apply_filters('cbdc_wc_tracked_post_types', ['shop_order', 'shop_order_placehold', 'shop_order_refund', 'shop_coupon', 'product', 'product_variation', 'shop_subscription']);
}

function cbdc_wc_cache_writes($increment = false)
{
    static $writes = 0;

    if ($increment) {
        $writes++;
    }

    return $writes;
}

function cbdc_wc_invalidate_cache()
{
    static $flushed_at = null;

    $writes = cbdc_wc_cache_writes();

    if (null !== $flushed_at && $flushed_at === $writes) {
        return;
    }

    $flushed_at = $writes;
    cbdc_flush_wc_cache();
}

function cbdc_wc_invalidate_for_post($post_id)
{
    $type = function_exists('get_post_type') ? get_post_type((int) $post_id) : false;

    if (false !== $type && in_array((string) $type, cbdc_wc_tracked_post_types(), true)) {
        cbdc_wc_invalidate_cache();
    }
}

function cbdc_wc_invalidate_on_transition($new_status, $old_status, $post)
{
    if ((string) $new_status === (string) $old_status || !is_object($post) || !isset($post->post_type)) {
        return;
    }

    if (in_array((string) $post->post_type, cbdc_wc_tracked_post_types(), true)) {
        cbdc_wc_invalidate_cache();
    }
}

function cbdc_wc_invalidate_on_coupon_meta($meta_id, $object_id, $meta_key)
{
    if (in_array((string) $meta_key, ['date_expires', 'usage_count', 'usage_limit'], true)) {
        cbdc_wc_invalidate_for_post($object_id);
    }
}

function cbdc_wc_invalidate_for_comment($comment_id, $comment = null)
{
    if (!is_object($comment) || !isset($comment->comment_post_ID)) {
        $comment = function_exists('get_comment') ? get_comment((int) $comment_id) : null;
    }

    if (!is_object($comment) || !isset($comment->comment_post_ID)) {
        return;
    }

    if (isset($comment->comment_type) && in_array((string) $comment->comment_type, ['review', 'order_note'], true)) {
        cbdc_wc_invalidate_cache();

        return;
    }

    cbdc_wc_invalidate_for_post((int) $comment->comment_post_ID);
}

function cbdc_wc_register_invalidation_hooks()
{
    $events = [
        'woocommerce_new_order',
        'woocommerce_order_status_changed',
        'woocommerce_trash_order',
        'woocommerce_untrash_order',
        'woocommerce_delete_order',
        'woocommerce_new_coupon',
        'woocommerce_update_coupon',
        'woocommerce_delete_coupon',
        'woocommerce_trash_coupon',
        'woocommerce_increase_coupon_usage_count',
        'woocommerce_decrease_coupon_usage_count',
        'woocommerce_delete_product',
        'woocommerce_trash_product',
        'woocommerce_created_customer',
        'deleted_user',
        'remove_user_from_blog',
        'set_user_role',
    ];

    foreach ($events as $event) {
        add_action($event, 'cbdc_wc_invalidate_cache', 20, 0);
    }

    add_action('trashed_post', 'cbdc_wc_invalidate_for_post', 20, 1);
    add_action('untrashed_post', 'cbdc_wc_invalidate_for_post', 20, 1);
    add_action('delete_post', 'cbdc_wc_invalidate_for_post', 20, 1);
    add_action('transition_post_status', 'cbdc_wc_invalidate_on_transition', 20, 3);
    add_action('updated_post_meta', 'cbdc_wc_invalidate_on_coupon_meta', 20, 3);
    add_action('added_post_meta', 'cbdc_wc_invalidate_on_coupon_meta', 20, 3);

    foreach (['wp_insert_comment', 'wp_set_comment_status', 'trashed_comment', 'untrashed_comment', 'spammed_comment', 'unspammed_comment', 'deleted_comment'] as $event) {
        add_action($event, 'cbdc_wc_invalidate_for_comment', 20, 2);
    }
}
cbdc_wc_register_invalidation_hooks();
