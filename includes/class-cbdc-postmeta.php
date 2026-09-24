<?php
if (!defined('ABSPATH')) {
    exit();
}

defined('CBDC_PM_DB_CHUNK') || define('CBDC_PM_DB_CHUNK', 1000);
defined('CBDC_PM_CACHE_TTL') || define('CBDC_PM_CACHE_TTL', 10 * MINUTE_IN_SECONDS);
defined('CBDC_PM_CACHE_MAX_BYTES') || define('CBDC_PM_CACHE_MAX_BYTES', 4194304);
defined('CBDC_PM_DELETE_BATCH') || define('CBDC_PM_DELETE_BATCH', 200);
defined('CBDC_PM_BATCH_DELAY') || define('CBDC_PM_BATCH_DELAY', 0);
defined('CBDC_PM_MAX_IDS_PER_OPERATION') || define('CBDC_PM_MAX_IDS_PER_OPERATION', 10000);
defined('CBDC_PM_ORPHAN_ID_LIMIT') || define('CBDC_PM_ORPHAN_ID_LIMIT', 10000);
defined('CBDC_PM_KEYS_CHUNK') || define('CBDC_PM_KEYS_CHUNK', 500);
defined('CBDC_PM_MAX_KEYS_IN_QUERY') || define('CBDC_PM_MAX_KEYS_IN_QUERY', 2000);
defined('CBDC_ENABLE_DB_OPERATIONS_LOG') || define('CBDC_ENABLE_DB_OPERATIONS_LOG', false);
defined('CBDC_MULTISITE_MAX_SITES') || define('CBDC_MULTISITE_MAX_SITES', 200);
defined('CBDC_PM_CACHE_KEY_PREFIX') || define('CBDC_PM_CACHE_KEY_PREFIX', 'cbdc_postmeta_');
defined('CBDC_PM_CACHE_VERSION_OPTION') || define('CBDC_PM_CACHE_VERSION_OPTION', 'cbdc_postmeta_cache_version');
defined('CBDC_PM_PER_PAGE_DEFAULT') || define('CBDC_PM_PER_PAGE_DEFAULT', 50);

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

function cbdc_postmeta_state($key, $value = null)
{
    static $state = [
        'skipped' => 0,
        'protected' => 0,
    ];

    if (null !== $value) {
        $state[$key] = $value;
    }

    return isset($state[$key]) ? $state[$key] : null;
}

function cbdc_postmeta_log($message)
{
    if (!CBDC_ENABLE_DB_OPERATIONS_LOG) {
        return;
    }

    error_log('[CBDC Postmeta] ' . (string) $message); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
}

function cbdc_postmeta_cache_version()
{
    $version = (int) get_site_option(CBDC_PM_CACHE_VERSION_OPTION, 1);
    return $version > 0 ? $version : 1;
}

function cbdc_postmeta_bump_cache_version()
{
    update_site_option(CBDC_PM_CACHE_VERSION_OPTION, cbdc_postmeta_cache_version() + 1);
}

function cbdc_postmeta_orphan_exclusion_sql()
{
    $sql = trim((string) apply_filters('cbdc_postmeta_orphan_exclusion_sql', ''));

    return '' === $sql ? '' : ' AND ' . $sql;
}

function cbdc_postmeta_cache_key()
{
    $version = function_exists('cbdc_get_patterns_version') ? (string) cbdc_get_patterns_version() : '0';
    return CBDC_PM_CACHE_KEY_PREFIX . md5($version . '|' . cbdc_postmeta_cache_version() . '|' . cbdc_postmeta_orphan_exclusion_sql());
}

function cbdc_postmeta_cache_id($suffix)
{
    return cbdc_postmeta_cache_key() . '_' . sanitize_key((string) $suffix);
}

function cbdc_postmeta_cache_get($suffix)
{
    $key = cbdc_postmeta_cache_id($suffix);

    $data = wp_cache_get($key, 'cbdc');
    if (false !== $data) {
        return $data;
    }

    $data = CBDC_Cache_Bucket::get(CBDC_PM_CACHE_KEY_PREFIX, $key);
    if (false !== $data) {
        wp_cache_set($key, $data, 'cbdc', CBDC_PM_CACHE_TTL);
        return $data;
    }

    return false;
}

function cbdc_postmeta_cache_set($suffix, $data, $ttl = null)
{
    $key = cbdc_postmeta_cache_id($suffix);
    $ttl = null === $ttl ? (int) CBDC_PM_CACHE_TTL : (int) $ttl;

    wp_cache_set($key, $data, 'cbdc', $ttl);

    $max_bytes = (int) apply_filters('cbdc_pm_cache_max_bytes', CBDC_PM_CACHE_MAX_BYTES, $suffix);

    if ($max_bytes > 0 && strlen((string) maybe_serialize($data)) > $max_bytes) {
        cbdc_postmeta_log(sprintf('payload "%s" exceeds %d bytes, persistent cache skipped', $suffix, $max_bytes));
        return;
    }

    CBDC_Cache_Bucket::set(CBDC_PM_CACHE_KEY_PREFIX, $key, $data, $ttl);
}

function cbdc_flush_postmeta_cache()
{
    cbdc_postmeta_bump_cache_version();
    CBDC_Cache_Bucket::flush(CBDC_PM_CACHE_KEY_PREFIX);

    if (function_exists('wp_cache_supports') && wp_cache_supports('flush_group')) {
        wp_cache_flush_group('cbdc');
    }
}

function cbdc_postmeta_user_can_read_network()
{
    if (!is_multisite()) {
        return true;
    }

    if (!function_exists('is_user_logged_in') || !is_user_logged_in()) {
        return true;
    }

    return current_user_can('manage_network');
}

function cbdc_get_postmeta_site_ids()
{
    if (!is_multisite()) {
        return [(int) get_current_blog_id()];
    }

    if (!cbdc_postmeta_user_can_read_network()) {
        return [(int) get_current_blog_id()];
    }

    $cached = cbdc_postmeta_cache_get('site_ids');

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

    cbdc_postmeta_cache_set('site_ids', $site_ids, DAY_IN_SECONDS);

    return $site_ids;
}

function cbdc_postmeta_resolve_site_id($site_id)
{
    $site_id = absint($site_id);

    if ($site_id <= 0) {
        return (int) get_current_blog_id();
    }

    if ($site_id === (int) get_current_blog_id()) {
        return $site_id;
    }

    return in_array($site_id, cbdc_get_postmeta_site_ids(), true) ? $site_id : 0;
}

function cbdc_postmeta_switch($site_id)
{
    if (is_multisite()) {
        switch_to_blog((int) $site_id);
    }
}

function cbdc_postmeta_restore()
{
    if (is_multisite()) {
        restore_current_blog();
    }
}

function cbdc_get_protected_postmeta_keys()
{
    return (array) apply_filters('cbdc_protected_postmeta_keys', [
        '_edit_lock',
        '_edit_last',
        '_wp_page_template',
        '_thumbnail_id',
        '_wp_attached_file',
        '_wp_attachment_metadata',
        '_wp_attachment_backup_sizes',
        '_wp_attachment_image_alt',
        '_wp_attachment_context',
        '_wp_attachment_is_custom_background',
        '_wp_attachment_is_custom_header',
        '_wp_old_slug',
        '_wp_old_date',
        '_wp_desired_post_slug',
        '_wp_trash_meta_status',
        '_wp_trash_meta_time',
        '_wp_trash_meta_comments_status',
        '_pingme',
        '_encloseme',
        '_customize_changeset_uuid',
        '_customize_restore_dismissed',
        '_wp_suggested_privacy_policy_content',
        '_menu_item_type',
        '_menu_item_menu_item_parent',
        '_menu_item_object_id',
        '_menu_item_object',
        '_menu_item_target',
        '_menu_item_classes',
        '_menu_item_xfn',
        '_menu_item_url',
        '_menu_item_orphaned',
    ]);
}

function cbdc_get_protected_postmeta_prefixes()
{
    return (array) apply_filters('cbdc_protected_postmeta_prefixes', ['_menu_item_', '_wp_attachment']);
}

function cbdc_is_protected_postmeta_key($meta_key)
{
    $meta_key = (string) $meta_key;

    if ('' === $meta_key) {
        return true;
    }

    $lower = strtolower($meta_key);

    if (in_array($lower, array_map('strtolower', cbdc_get_protected_postmeta_keys()), true)) {
        return true;
    }

    foreach (cbdc_get_protected_postmeta_prefixes() as $prefix) {
        $prefix = strtolower((string) $prefix);

        if ('' !== $prefix && 0 === strpos($lower, $prefix)) {
            return true;
        }
    }

    return (bool) apply_filters('cbdc_is_protected_postmeta_key', false, $meta_key);
}

function cbdc_postmeta_allowed_orderby_map()
{
    return [
        'meta_key' => 'pm.meta_key',
        'post_id' => 'pm.post_id',
        'meta_id' => 'pm.meta_id',
        'size_bytes' => 'val_len',
    ];
}

function cbdc_postmeta_resolve_orderby($orderby, $order)
{
    $map = cbdc_postmeta_allowed_orderby_map();
    $orderby_sql = isset($map[$orderby]) ? $map[$orderby] : 'pm.meta_key';
    $order_sql = 'DESC' === strtoupper((string) $order) ? 'DESC' : 'ASC';

    return [$orderby_sql, $order_sql];
}

function cbdc_postmeta_search_clause($search, $alias = 'pm')
{
    global $wpdb;

    $search = sanitize_text_field((string) $search);

    if ('' === $search) {
        return '';
    }

    return $wpdb->prepare(' AND ' . $alias . '.meta_key LIKE %s', '%' . $wpdb->esc_like($search) . '%');
}

function cbdc_postmeta_select_columns()
{
    return 'pm.meta_id, pm.post_id, pm.meta_key,
			LENGTH(pm.meta_value) AS val_len,
			SUBSTRING(pm.meta_value,1,81) AS meta_preview';
}

function cbdc_postmeta_count_raw($site_id)
{
    $site_id = (int) $site_id;
    $cache_suffix = 'count_raw_' . $site_id;
    $cached = cbdc_postmeta_cache_get($cache_suffix);

    if (false !== $cached) {
        return (int) $cached;
    }

    global $wpdb;

    cbdc_postmeta_switch($site_id);
    $count = (int) $wpdb->get_var('SELECT COUNT(*) FROM ' . $wpdb->postmeta);
    cbdc_postmeta_restore();

    cbdc_postmeta_cache_set($cache_suffix, $count);

    return $count;
}

function cbdc_postmeta_count_filtered($site_id, $search)
{
    $search = sanitize_text_field((string) $search);

    if ('' === $search) {
        return cbdc_postmeta_count_raw($site_id);
    }

    $site_id = (int) $site_id;
    $cache_suffix = 'count_filtered_' . $site_id . '_' . md5($search);
    $cached = cbdc_postmeta_cache_get($cache_suffix);

    if (false !== $cached) {
        return (int) $cached;
    }

    global $wpdb;

    cbdc_postmeta_switch($site_id);
    $count = (int) $wpdb->get_var('SELECT COUNT(*) FROM ' . $wpdb->postmeta . ' pm WHERE 1=1' . cbdc_postmeta_search_clause($search));
    cbdc_postmeta_restore();

    cbdc_postmeta_cache_set($cache_suffix, $count);

    return $count;
}

function cbdc_postmeta_get_distinct_keys($site_id, $search = '')
{
    $site_id = (int) $site_id;
    $search = sanitize_text_field((string) $search);
    $cache_suffix = 'distinct_keys_' . $site_id . '_' . md5($search);
    $cached = cbdc_postmeta_cache_get($cache_suffix);

    if (false !== $cached && is_array($cached)) {
        return $cached;
    }

    global $wpdb;

    cbdc_postmeta_switch($site_id);

    $sql = 'SELECT DISTINCT meta_key FROM ' . $wpdb->postmeta;

    if ('' !== $search) {
        $sql .= $wpdb->prepare(' WHERE meta_key LIKE %s', '%' . $wpdb->esc_like($search) . '%');
    }

    $keys = array_values(array_filter(array_map('strval', (array) $wpdb->get_col($sql))));
    $wpdb->flush();

    cbdc_postmeta_restore();

    cbdc_postmeta_cache_set($cache_suffix, $keys);

    return $keys;
}

function cbdc_postmeta_count_orphans($site_id, $search = '')
{
    $site_id = (int) $site_id;
    $search = sanitize_text_field((string) $search);
    $cache_suffix = 'orphan_count_' . $site_id . '_' . md5($search);
    $cached = cbdc_postmeta_cache_get($cache_suffix);

    if (false !== $cached) {
        return (int) $cached;
    }

    global $wpdb;

    cbdc_postmeta_switch($site_id);

    $count = (int) $wpdb->get_var(
        'SELECT COUNT(*) FROM ' . $wpdb->postmeta . ' pm LEFT JOIN ' . $wpdb->posts . ' p ON p.ID = pm.post_id WHERE p.ID IS NULL' . cbdc_postmeta_orphan_exclusion_sql() . cbdc_postmeta_search_clause($search)
    );

    cbdc_postmeta_restore();

    cbdc_postmeta_cache_set($cache_suffix, $count);

    return $count;
}

function cbdc_postmeta_fetch_orphan_page($site_id, $limit, $offset, $orderby, $order, $search = '')
{
    global $wpdb;

    list($orderby_sql, $order_sql) = cbdc_postmeta_resolve_orderby($orderby, $order);

    cbdc_postmeta_switch($site_id);

    $sql =
        'SELECT ' .
        cbdc_postmeta_select_columns() .
        ' FROM ' .
        $wpdb->postmeta .
        ' pm LEFT JOIN ' .
        $wpdb->posts .
        ' p ON p.ID = pm.post_id WHERE p.ID IS NULL' .
        cbdc_postmeta_orphan_exclusion_sql() .
        cbdc_postmeta_search_clause($search) .
        ' ORDER BY ' .
        $orderby_sql .
        ' ' .
        $order_sql .
        $wpdb->prepare(' LIMIT %d OFFSET %d', max(1, (int) $limit), max(0, (int) $offset));

    $rows = (array) $wpdb->get_results($sql, ARRAY_A);

    cbdc_postmeta_restore();

    return $rows;
}

function cbdc_postmeta_orphan_map_for_ids($site_id, array $meta_ids)
{
    $meta_ids = array_values(array_unique(array_filter(array_map('intval', $meta_ids))));

    if (empty($meta_ids)) {
        return [];
    }

    global $wpdb;

    cbdc_postmeta_switch($site_id);

    $map = [];

    foreach (array_chunk($meta_ids, max(1, (int) CBDC_PM_KEYS_CHUNK)) as $chunk) {
        $placeholders = implode(',', array_fill(0, count($chunk), '%d'));
        $sql = $wpdb->prepare(
            'SELECT pm.meta_id FROM ' . $wpdb->postmeta . ' pm LEFT JOIN ' . $wpdb->posts . ' p ON p.ID = pm.post_id WHERE p.ID IS NULL AND pm.meta_id IN (' . $placeholders . ')',
            $chunk
        ) . cbdc_postmeta_orphan_exclusion_sql();

        foreach ((array) $wpdb->get_col($sql) as $id) {
            $map[(int) $id] = true;
        }
    }

    cbdc_postmeta_restore();

    return $map;
}

function cbdc_postmeta_get_orphaned_meta_ids($site_id, $search = '')
{
    $site_id = (int) $site_id;
    $search = sanitize_text_field((string) $search);
    $cache_suffix = 'orphaned_ids_' . $site_id . '_' . md5($search);
    $cached = cbdc_postmeta_cache_get($cache_suffix);

    if (false !== $cached && is_array($cached)) {
        return $cached;
    }

    global $wpdb;

    $limit = (int) apply_filters('cbdc_pm_orphan_id_limit', CBDC_PM_ORPHAN_ID_LIMIT);

    cbdc_postmeta_switch($site_id);

    $sql =
        'SELECT pm.meta_id FROM ' .
        $wpdb->postmeta .
        ' pm LEFT JOIN ' .
        $wpdb->posts .
        ' p ON p.ID = pm.post_id WHERE p.ID IS NULL' .
        cbdc_postmeta_orphan_exclusion_sql() .
        cbdc_postmeta_search_clause($search) .
        ' ORDER BY pm.meta_id ASC';

    if ($limit > 0) {
        $sql .= $wpdb->prepare(' LIMIT %d', $limit);
    }

    $ids = array_map('intval', (array) $wpdb->get_col($sql));
    $wpdb->flush();

    cbdc_postmeta_restore();

    if ($limit > 0 && count($ids) >= $limit) {
        cbdc_postmeta_log(sprintf('orphan id list truncated at %d for site %d, use cbdc_postmeta_count_orphans() for the real total', $limit, $site_id));
    }

    cbdc_postmeta_cache_set($cache_suffix, $ids);

    return $ids;
}

function cbdc_postmeta_resolve_origin($meta_key)
{
    static $memo = [];

    $meta_key = (string) $meta_key;

    if (array_key_exists($meta_key, $memo)) {
        return $memo[$meta_key];
    }

    $det = function_exists('cbdc_guess_origin_details') ? cbdc_guess_origin_details($meta_key, 'postmeta') : [];
    $origins_matched = isset($det['origins']) ? (array) $det['origins'] : [];
    $patterns_all = isset($det['patterns']) ? (array) $det['patterns'] : [];

    if (function_exists('cbdc_filter_active_origins')) {
        $origins_matched = cbdc_filter_active_origins($origins_matched, ['needle' => $meta_key, 'type' => 'postmeta']);
    }

    $origins_matched = array_values(array_unique(array_filter($origins_matched)));
    $origin = !empty($origins_matched) ? (string) $origins_matched[0] : 'Unknown';
    $pattern = !empty($patterns_all) ? (string) $patterns_all[0] : '';

    $installed = false;

    if (function_exists('cbdc_is_origin_installed')) {
        foreach ($origins_matched as $o) {
            if (cbdc_is_origin_installed($o, ['needle' => $meta_key, 'type' => 'postmeta', 'origins_matched' => $origins_matched])) {
                $installed = true;
                break;
            }
        }
    }

    return $memo[$meta_key] = [
        'origin' => $origin,
        'installed' => $installed ? 1 : 0,
        'origins_matched' => $origins_matched,
        'patterns_matched' => $patterns_all,
        'pattern' => $pattern,
    ];
}

function cbdc_postmeta_classify_keys($site_id, $search = '')
{
    $site_id = (int) $site_id;
    $search = sanitize_text_field((string) $search);
    $cache_suffix = 'classified_' . $site_id . '_' . md5($search);
    $cached = cbdc_postmeta_cache_get($cache_suffix);

    if (false !== $cached && is_array($cached) && isset($cached['used'], $cached['not-used'], $cached['unknown'])) {
        return $cached;
    }

    $buckets = [
        'used' => [],
        'not-used' => [],
        'unknown' => [],
        'orphaned' => [],
    ];

    foreach (cbdc_postmeta_get_distinct_keys($site_id, $search) as $meta_key) {
        if (function_exists('cbdc_is_force_deletable') && cbdc_is_force_deletable($meta_key, 'postmeta')) {
            continue;
        }

        if (cbdc_is_protected_postmeta_key($meta_key)) {
            $buckets['used'][] = $meta_key;
            continue;
        }

        $oc = cbdc_postmeta_resolve_origin($meta_key);
        $origins = !empty($oc['origins_matched']) ? $oc['origins_matched'] : [$oc['origin']];
        $origins = array_values(array_unique(array_filter($origins)));

        if (empty($origins) || (1 === count($origins) && 'Unknown' === (string) $origins[0])) {
            $buckets['unknown'][] = $meta_key;
            continue;
        }

        $buckets[$oc['installed'] ? 'used' : 'not-used'][] = $meta_key;
    }

    cbdc_postmeta_cache_set($cache_suffix, $buckets);

    return $buckets;
}

function cbdc_postmeta_cap_key_list(array $items)
{
    $max = (int) apply_filters('cbdc_pm_max_keys_in_query', CBDC_PM_MAX_KEYS_IN_QUERY);

    if ($max > 0 && count($items) > $max) {
        cbdc_postmeta_log(sprintf('key list capped at %d of %d for a single query', $max, count($items)));
        return array_slice($items, 0, $max);
    }

    return $items;
}

function cbdc_postmeta_count_enhanced($site_id)
{
    $site_id = (int) $site_id;
    $cache_suffix = 'enhanced_count_' . $site_id;
    $cached = cbdc_postmeta_cache_get($cache_suffix);

    if (false !== $cached) {
        return (int) $cached;
    }

    global $wpdb;

    $meta_keys = array_values(array_unique(array_map('strval', cbdc_postmeta_classify_keys($site_id, '')['not-used'])));

    cbdc_postmeta_switch($site_id);

    $count = (int) $wpdb->get_var('SELECT COUNT(*) FROM ' . $wpdb->postmeta . ' pm LEFT JOIN ' . $wpdb->posts . ' p ON p.ID = pm.post_id WHERE p.ID IS NULL' . cbdc_postmeta_orphan_exclusion_sql()); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

    foreach (array_chunk($meta_keys, max(1, (int) CBDC_PM_KEYS_CHUNK)) as $chunk) {
        $placeholders = implode(',', array_fill(0, count($chunk), '%s'));
        $count += (int) $wpdb->get_var(
            $wpdb->prepare('SELECT COUNT(*) FROM ' . $wpdb->postmeta . ' pm INNER JOIN ' . $wpdb->posts . ' p ON p.ID = pm.post_id WHERE pm.meta_key IN (' . $placeholders . ')', $chunk) // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
        ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
    }

    cbdc_postmeta_restore();

    cbdc_postmeta_cache_set($cache_suffix, $count);

    return $count;
}

function cbdc_postmeta_count_by_keys($site_id, array $meta_keys, $search = '')
{
    if (empty($meta_keys)) {
        return 0;
    }

    global $wpdb;

    $meta_keys = array_values(array_unique(array_map('strval', $meta_keys)));
    $search_clause = cbdc_postmeta_search_clause($search);

    cbdc_postmeta_switch($site_id);

    $count = 0;

    foreach (array_chunk($meta_keys, max(1, (int) CBDC_PM_KEYS_CHUNK)) as $chunk) {
        $placeholders = implode(',', array_fill(0, count($chunk), '%s'));
        $sql = $wpdb->prepare('SELECT COUNT(*) FROM ' . $wpdb->postmeta . ' pm WHERE pm.meta_key IN (' . $placeholders . ')', $chunk);
        $count += (int) $wpdb->get_var($sql . $search_clause);
    }

    cbdc_postmeta_restore();

    return $count;
}

function cbdc_postmeta_count_by_ids($site_id, array $meta_ids, $search = '')
{
    if (empty($meta_ids)) {
        return 0;
    }

    global $wpdb;

    $meta_ids = array_values(array_unique(array_filter(array_map('intval', $meta_ids))));
    $search_clause = cbdc_postmeta_search_clause($search);

    cbdc_postmeta_switch($site_id);

    $count = 0;

    foreach (array_chunk($meta_ids, max(1, (int) CBDC_PM_KEYS_CHUNK)) as $chunk) {
        $placeholders = implode(',', array_fill(0, count($chunk), '%d'));
        $sql = $wpdb->prepare('SELECT COUNT(*) FROM ' . $wpdb->postmeta . ' pm WHERE pm.meta_id IN (' . $placeholders . ')', $chunk);
        $count += (int) $wpdb->get_var($sql . $search_clause);
    }

    cbdc_postmeta_restore();

    return $count;
}

function cbdc_postmeta_fetch_page($site_id, $limit, $offset, $orderby, $order, $search)
{
    global $wpdb;

    list($orderby_sql, $order_sql) = cbdc_postmeta_resolve_orderby($orderby, $order);

    cbdc_postmeta_switch($site_id);

    $sql =
        'SELECT ' .
        cbdc_postmeta_select_columns() .
        ' FROM ' .
        $wpdb->postmeta .
        ' pm WHERE 1=1' .
        cbdc_postmeta_search_clause($search) .
        ' ORDER BY ' .
        $orderby_sql .
        ' ' .
        $order_sql .
        $wpdb->prepare(' LIMIT %d OFFSET %d', max(1, (int) $limit), max(0, (int) $offset));

    $rows = (array) $wpdb->get_results($sql, ARRAY_A);

    cbdc_postmeta_restore();

    return $rows;
}

function cbdc_postmeta_fetch_page_by_keys($site_id, $limit, $offset, $orderby, $order, array $meta_keys, $search = '')
{
    if (empty($meta_keys)) {
        return [];
    }

    global $wpdb;

    $meta_keys = cbdc_postmeta_cap_key_list(array_values(array_unique(array_map('strval', $meta_keys))));
    $placeholders = implode(',', array_fill(0, count($meta_keys), '%s'));

    list($orderby_sql, $order_sql) = cbdc_postmeta_resolve_orderby($orderby, $order);

    cbdc_postmeta_switch($site_id);

    $sql =
        $wpdb->prepare('SELECT ' . cbdc_postmeta_select_columns() . ' FROM ' . $wpdb->postmeta . ' pm WHERE pm.meta_key IN (' . $placeholders . ')', $meta_keys) .
        cbdc_postmeta_search_clause($search) .
        ' ORDER BY ' .
        $orderby_sql .
        ' ' .
        $order_sql .
        $wpdb->prepare(' LIMIT %d OFFSET %d', max(1, (int) $limit), max(0, (int) $offset));

    $rows = (array) $wpdb->get_results($sql, ARRAY_A);

    cbdc_postmeta_restore();

    return $rows;
}

function cbdc_postmeta_fetch_page_by_ids($site_id, $limit, $offset, $orderby, $order, array $meta_ids, $search = '')
{
    if (empty($meta_ids)) {
        return [];
    }

    global $wpdb;

    $meta_ids = cbdc_postmeta_cap_key_list(array_values(array_unique(array_filter(array_map('intval', $meta_ids)))));
    $placeholders = implode(',', array_fill(0, count($meta_ids), '%d'));

    list($orderby_sql, $order_sql) = cbdc_postmeta_resolve_orderby($orderby, $order);

    cbdc_postmeta_switch($site_id);

    $sql =
        $wpdb->prepare('SELECT ' . cbdc_postmeta_select_columns() . ' FROM ' . $wpdb->postmeta . ' pm WHERE pm.meta_id IN (' . $placeholders . ')', $meta_ids) .
        cbdc_postmeta_search_clause($search) .
        ' ORDER BY ' .
        $orderby_sql .
        ' ' .
        $order_sql .
        $wpdb->prepare(' LIMIT %d OFFSET %d', max(1, (int) $limit), max(0, (int) $offset));

    $rows = (array) $wpdb->get_results($sql, ARRAY_A);

    cbdc_postmeta_restore();

    return $rows;
}

function cbdc_postmeta_enrich_rows(array $raw_rows, $site_id, array $dup_map = [], $orphaned_id_map = null)
{
    if (empty($raw_rows)) {
        return [];
    }

    if (null === $orphaned_id_map) {
        $orphaned_id_map = cbdc_postmeta_orphan_map_for_ids(
            $site_id,
            array_map(static function ($row) {
                return isset($row['meta_id']) ? (int) $row['meta_id'] : 0;
            }, $raw_rows)
        );
    }

    $orphaned_id_map = (array) $orphaned_id_map;
    $enriched = [];

    foreach ($raw_rows as $row) {
        $meta_key = isset($row['meta_key']) ? (string) $row['meta_key'] : '';
        $meta_id = isset($row['meta_id']) ? (int) $row['meta_id'] : 0;
        $post_id = isset($row['post_id']) ? (int) $row['post_id'] : 0;
        $val_len = isset($row['val_len']) ? (int) $row['val_len'] : 0;
        $raw_preview = isset($row['meta_preview']) ? (string) $row['meta_preview'] : '';

        if ('' === $meta_key || $meta_id <= 0) {
            continue;
        }

        $oc = cbdc_postmeta_resolve_origin($meta_key);
        $preview = mb_strlen($raw_preview, 'UTF-8') > 80 ? mb_substr($raw_preview, 0, 80, 'UTF-8') . '…' : $raw_preview;

        $enriched[] = [
            'meta_id' => $meta_id,
            'post_id' => $post_id,
            'meta_key' => $meta_key,
            'value' => $preview,
            'size_bytes' => $val_len,
            'origin' => $oc['origin'],
            'pattern' => $oc['pattern'],
            'origins_matched' => $oc['origins_matched'],
            'patterns_matched' => $oc['patterns_matched'],
            'installed' => $oc['installed'],
            'duplicate' => isset($dup_map[$post_id . '|' . $meta_key]) ? 1 : 0,
            'orphaned' => isset($orphaned_id_map[$meta_id]) ? 1 : 0,
            'protected' => cbdc_is_protected_postmeta_key($meta_key) ? 1 : 0,
            'site_id' => (int) $site_id,
        ];
    }

    return $enriched;
}

function cbdc_get_postmeta_summary()
{
    $cached = cbdc_postmeta_cache_get('summary');

    if (false !== $cached && is_array($cached) && isset($cached['orphaned'])) {
        return $cached;
    }

    $total = 0;
    $orphaned = 0;

    foreach (cbdc_get_postmeta_site_ids() as $site_id) {
        $total += cbdc_postmeta_count_raw($site_id);
        $orphaned += cbdc_postmeta_count_orphans($site_id, '');
    }

    $summary = [
        'total' => $total,
        'count' => $total,
        'orphaned' => $orphaned,
    ];

    cbdc_postmeta_cache_set('summary', $summary);

    return $summary;
}

function cbdc_get_postmeta_count()
{
    $s = cbdc_get_postmeta_summary();
    return isset($s['total']) ? (int) $s['total'] : 0;
}

function cbdc_get_postmeta_info()
{
    $all = [];

    foreach (cbdc_get_postmeta_site_ids() as $site_id) {
        $total = cbdc_postmeta_count_raw($site_id);
        $offset = 0;

        while ($offset < $total) {
            $raw = cbdc_postmeta_fetch_page($site_id, CBDC_PM_DB_CHUNK, $offset, 'meta_id', 'asc', '');

            if (empty($raw)) {
                break;
            }

            foreach (cbdc_postmeta_enrich_rows($raw, $site_id) as $row) {
                $all[] = $row;
            }

            $offset += CBDC_PM_DB_CHUNK;
        }
    }

    return $all;
}

function cbdc_postmeta_collect_post_ids($site_id, array $meta_ids)
{
    if (empty($meta_ids)) {
        return [];
    }

    global $wpdb;

    $post_ids = [];

    foreach (array_chunk($meta_ids, max(1, (int) CBDC_PM_KEYS_CHUNK)) as $chunk) {
        $placeholders = implode(',', array_fill(0, count($chunk), '%d'));
        $sql = $wpdb->prepare('SELECT DISTINCT post_id FROM ' . $wpdb->postmeta . ' WHERE meta_id IN (' . $placeholders . ')', $chunk);

        foreach ((array) $wpdb->get_col($sql) as $pid) {
            $post_ids[(int) $pid] = true;
        }
    }

    return array_keys($post_ids);
}

function cbdc_postmeta_filter_protected_ids($site_id, array $meta_ids)
{
    if (empty($meta_ids)) {
        return [];
    }

    global $wpdb;

    $allowed = [];
    $blocked = 0;

    foreach (array_chunk($meta_ids, max(1, (int) CBDC_PM_KEYS_CHUNK)) as $chunk) {
        $placeholders = implode(',', array_fill(0, count($chunk), '%d'));
        $sql = $wpdb->prepare(
            'SELECT pm.meta_id, pm.meta_key, p.ID AS owner FROM ' . $wpdb->postmeta . ' pm LEFT JOIN ' . $wpdb->posts . ' p ON p.ID = pm.post_id WHERE pm.meta_id IN (' . $placeholders . ')',
            $chunk
        );

        foreach ((array) $wpdb->get_results($sql, ARRAY_A) as $row) {
            $meta_id = isset($row['meta_id']) ? (int) $row['meta_id'] : 0;

            if ($meta_id <= 0) {
                continue;
            }

            $is_orphan = !isset($row['owner']) || null === $row['owner'];

            if (!$is_orphan && cbdc_is_protected_postmeta_key(isset($row['meta_key']) ? $row['meta_key'] : '')) {
                $blocked++;
                cbdc_postmeta_log(sprintf('protected postmeta row skipped: %s (meta_id %d)', isset($row['meta_key']) ? $row['meta_key'] : '', $meta_id));
                continue;
            }

            $allowed[] = $meta_id;
        }
    }

    if ($blocked > 0) {
        cbdc_postmeta_state('protected', (int) cbdc_postmeta_state('protected') + $blocked);
    }

    return $allowed;
}

function cbdc_delete_postmeta_by_ids($meta_ids_with_site)
{
    if (empty($meta_ids_with_site)) {
        return 0;
    }

    $by_site = [];

    foreach ((array) $meta_ids_with_site as $row) {
        $site = isset($row['site_id']) ? cbdc_postmeta_resolve_site_id($row['site_id']) : (int) get_current_blog_id();
        $mid = isset($row['meta_id']) ? (int) $row['meta_id'] : 0;

        if ($site > 0 && $mid > 0) {
            $by_site[$site][$mid] = true;
        }
    }

    if (empty($by_site)) {
        return 0;
    }

    $max = (int) apply_filters('cbdc_pm_max_ids_per_operation', CBDC_PM_MAX_IDS_PER_OPERATION);
    $budget = $max > 0 ? $max : PHP_INT_MAX;
    $requested = 0;

    foreach ($by_site as $names) {
        $requested += count($names);
    }

    global $wpdb;

    $batch = max(1, (int) apply_filters('cbdc_pm_delete_batch', CBDC_PM_DELETE_BATCH));
    $delay = max(0, (int) apply_filters('cbdc_pm_batch_delay', CBDC_PM_BATCH_DELAY));
    $deleted = 0;
    $processed = 0;

    foreach ($by_site as $site_id => $id_map) {
        if ($budget <= 0) {
            break;
        }

        $ids = array_slice(array_keys($id_map), 0, $budget);

        cbdc_postmeta_switch($site_id);

        $ids = cbdc_postmeta_filter_protected_ids($site_id, $ids);

        if (empty($ids)) {
            cbdc_postmeta_restore();
            continue;
        }

        $budget -= count($ids);
        $processed += count($ids);
        $post_ids = cbdc_postmeta_collect_post_ids($site_id, $ids);

        $chunks = array_chunk($ids, $batch);
        $last = count($chunks) - 1;

        foreach ($chunks as $position => $chunk) {
            $placeholders = implode(',', array_fill(0, count($chunk), '%d'));
            $res = $wpdb->query($wpdb->prepare('DELETE FROM ' . $wpdb->postmeta . ' WHERE meta_id IN (' . $placeholders . ')', $chunk));

            if (false !== $res) {
                $deleted += (int) $res;
            }

            if ($delay > 0 && $position < $last) {
                sleep($delay);
            }
        }

        foreach ($post_ids as $post_id) {
            wp_cache_delete((int) $post_id, 'post_meta');
        }

        cbdc_postmeta_restore();
    }

    $skipped = $requested - $processed - (int) cbdc_postmeta_state('protected');
    cbdc_postmeta_state('skipped', $skipped > 0 ? $skipped : 0);

    if ($skipped > 0) {
        cbdc_postmeta_log(sprintf('operation capped: %d of %d rows skipped', $skipped, $requested));
    }

    if ($deleted > 0) {
        cbdc_flush_postmeta_cache();
    }

    return $deleted;
}

function cbdc_postmeta_notice_map()
{
    return [
        'protected_postmeta' => ['notice notice-error', __('That row belongs to a WordPress core post field and cannot be deleted while the post still exists.', 'codingbunny-database-cleaner')],
        'site_denied' => ['notice notice-error', __('You do not have permission to manage post meta for that site.', 'codingbunny-database-cleaner')],
    ];
}

function cbdc_postmeta_admin_notices()
{
    if (!current_user_can('manage_options')) {
        return;
    }

    $notice = isset($_GET['cbdc_postmeta_notice']) ? sanitize_key(wp_unslash($_GET['cbdc_postmeta_notice'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
    $skipped = isset($_GET['cbdc_postmeta_skipped']) ? absint(wp_unslash($_GET['cbdc_postmeta_skipped'])) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
    $protected = isset($_GET['cbdc_postmeta_protected']) ? absint(wp_unslash($_GET['cbdc_postmeta_protected'])) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended

    $map = cbdc_postmeta_notice_map();

    if ('' !== $notice && isset($map[$notice])) {
        echo '<div class="notice ' . esc_attr($map[$notice][0]) . ' is-dismissible"><p>' . esc_html($map[$notice][1]) . '</p></div>';
    }

    $parts = [];

    if ($skipped > 0) {
        $parts[] = sprintf(
            /* translators: %s: Number of rows that were not processed */
            _n('%s row was skipped because of the per-operation limit.', '%s rows were skipped because of the per-operation limit.', $skipped, 'codingbunny-database-cleaner'),
            number_format_i18n($skipped)
        );
    }

    if ($protected > 0) {
        $parts[] = sprintf(
            /* translators: %s: Number of protected rows */
            _n('%s row was skipped because it is a protected core post field.', '%s rows were skipped because they are protected core post fields.', $protected, 'codingbunny-database-cleaner'),
            number_format_i18n($protected)
        );
    }

    if (!empty($parts)) {
        echo '<div class="notice notice-warning is-dismissible"><p>' . esc_html(implode(' ', $parts)) . '</p></div>';
    }
}

if (is_admin()) {
    add_action('admin_notices', 'cbdc_postmeta_admin_notices');
}

trait CBDC_Admin_Postmeta
{
    protected function get_postmeta_action_url($action, array $extra = [])
    {
        return add_query_arg(array_merge(['action' => $action], $extra), admin_url('admin-post.php'));
    }

    protected function resolve_postmeta_origins(array $row)
    {
        $origins = isset($row['origins_matched']) ? (array) $row['origins_matched'] : [];

        if (empty($origins) && isset($row['origin'])) {
            $origins = [(string) $row['origin']];
        }

        return array_values(array_unique(array_filter($origins)));
    }

    protected function is_any_postmeta_origin_installed(array $origins, array $row)
    {
        if (isset($row['installed'])) {
            return (bool) $row['installed'];
        }

        if (!function_exists('cbdc_is_origin_installed')) {
            return false;
        }

        $key = isset($row['meta_key']) ? (string) $row['meta_key'] : '';

        foreach ($origins as $o) {
            if (cbdc_is_origin_installed($o, ['needle' => $key, 'type' => 'postmeta', 'origins_matched' => $origins])) {
                return true;
            }
        }

        return false;
    }

    protected function is_postmeta_origin_unknown(array $origins)
    {
        return empty($origins) || (1 === count($origins) && 'Unknown' === (string) $origins[0]);
    }

    protected function is_postmeta_row_orphaned(array $row)
    {
        return !empty($row['orphaned']);
    }

    protected function is_postmeta_row_protected(array $row)
    {
        if (isset($row['protected'])) {
            return (bool) $row['protected'];
        }

        return cbdc_is_protected_postmeta_key(isset($row['meta_key']) ? $row['meta_key'] : '');
    }

    protected function is_postmeta_row_deletable(array $origins, array $row)
    {
        if ($this->is_postmeta_row_orphaned($row)) {
            return true;
        }

        $meta_key = isset($row['meta_key']) ? (string) $row['meta_key'] : '';

        if ('' === $meta_key || $this->is_postmeta_row_protected($row)) {
            return false;
        }

        if (function_exists('cbdc_is_force_deletable') && cbdc_is_force_deletable($meta_key, 'postmeta')) {
            return true;
        }

        if ($this->is_any_postmeta_origin_installed($origins, $row)) {
            return false;
        }

        foreach ($origins as $o) {
            foreach (['core', 'wordpress', 'wordpress core'] as $reserved) {
                if (0 === strcasecmp(trim((string) $o), $reserved)) {
                    return false;
                }
            }
        }

        return true;
    }

    protected function get_postmeta_site_count($site_id, $filter, $search = '')
    {
        $site_id = (int) $site_id;
        $cache_suffix = 'sitecount_' . $site_id . '_' . sanitize_key((string) $filter) . '_' . md5((string) $search);
        $cached = cbdc_postmeta_cache_get($cache_suffix);

        if (false !== $cached) {
            return (int) $cached;
        }

        switch ($filter) {
            case 'orphaned':
                $count = cbdc_postmeta_count_orphans($site_id, $search);
                break;
            case 'used':
            case 'not-used':
            case 'unknown':
                $buckets = cbdc_postmeta_classify_keys($site_id, $search);
                $count = cbdc_postmeta_count_by_keys($site_id, $buckets[$filter], $search);
                break;
            default:
                $count = cbdc_postmeta_count_filtered($site_id, $search);
                break;
        }

        cbdc_postmeta_cache_set($cache_suffix, $count);

        return $count;
    }

    protected function resolve_postmeta_site_ids($site_id_filter = 'all')
    {
        $site_ids = cbdc_get_postmeta_site_ids();

        if ('all' === (string) $site_id_filter) {
            return $site_ids;
        }

        $sid = cbdc_postmeta_resolve_site_id($site_id_filter);

        return $sid > 0 && in_array($sid, $site_ids, true) ? [$sid] : $site_ids;
    }

    protected function get_postmeta_tab_counts($site_id_filter = 'all', $search = '')
    {
        $search = sanitize_text_field((string) $search);
        $cache_suffix = 'tabcounts_' . md5((string) $site_id_filter . '|' . $search);
        $cached = cbdc_postmeta_cache_get($cache_suffix);

        if (false !== $cached && is_array($cached)) {
            return $cached;
        }

        $counts = ['all' => 0, 'used' => 0, 'not-used' => 0, 'unknown' => 0, 'orphaned' => 0];

        foreach ($this->resolve_postmeta_site_ids($site_id_filter) as $site_id) {
            foreach (array_keys($counts) as $key) {
                $counts[$key] += $this->get_postmeta_site_count($site_id, $key, $search);
            }
        }

        cbdc_postmeta_cache_set($cache_suffix, $counts);

        return $counts;
    }

    protected function get_enhanced_postmeta_count()
    {
        $total = 0;

        foreach (cbdc_get_postmeta_site_ids() as $site_id) {
            $total += cbdc_postmeta_count_enhanced($site_id);
        }

        return $total;
    }

    protected function get_unused_postmeta_count()
    {
        $counts = $this->get_postmeta_tab_counts('all', '');
        return isset($counts['not-used']) ? (int) $counts['not-used'] : 0;
    }

    protected function get_orphaned_postmeta_count()
    {
        $counts = $this->get_postmeta_tab_counts('all', '');
        return isset($counts['orphaned']) ? (int) $counts['orphaned'] : 0;
    }

    protected function get_postmeta_collect_limit()
    {
        $max = (int) apply_filters('cbdc_pm_max_ids_per_operation', CBDC_PM_MAX_IDS_PER_OPERATION);
        return $max > 0 ? $max : PHP_INT_MAX;
    }

    protected function fetch_postmeta_raw_page($site_id, $filter, $search, $orderby, $order, $offset, $limit)
    {
        if ('orphaned' === $filter) {
            return cbdc_postmeta_fetch_orphan_page($site_id, $limit, $offset, $orderby, $order, $search);
        }

        if (in_array($filter, ['used', 'not-used', 'unknown'], true)) {
            $buckets = cbdc_postmeta_classify_keys($site_id, $search);
            return cbdc_postmeta_fetch_page_by_keys($site_id, $limit, $offset, $orderby, $order, $buckets[$filter], $search);
        }

        return cbdc_postmeta_fetch_page($site_id, $limit, $offset, $orderby, $order, $search);
    }

    protected function get_postmeta_page_rows(array $site_ids, $filter, $search, $orderby, $order, $offset, $per_page)
    {
        $rows = [];
        $remaining_offset = max(0, (int) $offset);
        $needed = max(1, (int) $per_page);

        foreach ($site_ids as $site_id) {
            if ($needed <= 0) {
                break;
            }

            $site_id = (int) $site_id;
            $site_total = $this->get_postmeta_site_count($site_id, $filter, $search);

            if ($site_total <= 0) {
                continue;
            }

            if ($remaining_offset >= $site_total) {
                $remaining_offset -= $site_total;
                continue;
            }

            $take = min($needed, $site_total - $remaining_offset);
            $raw = $this->fetch_postmeta_raw_page($site_id, $filter, $search, $orderby, $order, $remaining_offset, $take);

            if (empty($raw)) {
                $remaining_offset = 0;
                continue;
            }

            $map = null;

            if ('orphaned' === $filter) {
                $map = [];
                foreach ($raw as $r) {
                    $map[(int) $r['meta_id']] = true;
                }
            }

            foreach (cbdc_postmeta_enrich_rows($raw, $site_id, [], $map) as $row) {
                $rows[] = $row;
            }

            $needed -= count($raw);
            $remaining_offset = 0;
        }

        return $rows;
    }

    protected function collect_deletable_unused_postmeta()
    {
        $result = [];
        $limit = $this->get_postmeta_collect_limit();

        foreach (cbdc_get_postmeta_site_ids() as $site_id) {
            if (count($result) >= $limit) {
                break;
            }

            $buckets = cbdc_postmeta_classify_keys($site_id, '');
            $meta_keys = $buckets['not-used'];

            if (empty($meta_keys)) {
                continue;
            }

            $total = cbdc_postmeta_count_by_keys($site_id, $meta_keys);
            $offset = 0;

            while ($offset < $total && count($result) < $limit) {
                $raw = cbdc_postmeta_fetch_page_by_keys($site_id, CBDC_PM_DB_CHUNK, $offset, 'meta_id', 'asc', $meta_keys);

                if (empty($raw)) {
                    break;
                }

                foreach (cbdc_postmeta_enrich_rows($raw, $site_id) as $row) {
                    if (count($result) >= $limit) {
                        break;
                    }

                    if ($this->is_postmeta_row_deletable($this->resolve_postmeta_origins($row), $row)) {
                        $result[] = $row;
                    }
                }

                $offset += CBDC_PM_DB_CHUNK;
            }
        }

        return $result;
    }

    protected function collect_deletable_orphaned_postmeta()
    {
        $result = [];
        $limit = $this->get_postmeta_collect_limit();

        foreach (cbdc_get_postmeta_site_ids() as $site_id) {
            if (count($result) >= $limit) {
                break;
            }

            $total = cbdc_postmeta_count_orphans($site_id, '');

            if ($total <= 0) {
                continue;
            }

            $offset = 0;

            while ($offset < $total && count($result) < $limit) {
                $raw = cbdc_postmeta_fetch_orphan_page($site_id, CBDC_PM_DB_CHUNK, $offset, 'meta_id', 'asc', '');

                if (empty($raw)) {
                    break;
                }

                $map = [];
                foreach ($raw as $r) {
                    $map[(int) $r['meta_id']] = true;
                }

                foreach (cbdc_postmeta_enrich_rows($raw, $site_id, [], $map) as $row) {
                    if (count($result) >= $limit) {
                        break;
                    }

                    $result[] = $row;
                }

                $offset += CBDC_PM_DB_CHUNK;
            }
        }

        return $result;
    }

    protected function filter_deletable_postmeta_ids(array $items)
    {
        if (empty($items)) {
            return [];
        }

        $by_site = [];

        foreach ($items as $item) {
            $sid = cbdc_postmeta_resolve_site_id(isset($item['site_id']) ? $item['site_id'] : 0);
            $mid = isset($item['meta_id']) ? (int) $item['meta_id'] : 0;

            if ($sid > 0 && $mid > 0) {
                $by_site[$sid][$mid] = true;
            }
        }

        $allowed_sites = cbdc_get_postmeta_site_ids();
        $allowed = [];

        foreach ($by_site as $site_id => $id_map) {
            if (!in_array((int) $site_id, $allowed_sites, true)) {
                continue;
            }

            foreach (array_chunk(array_keys($id_map), CBDC_PM_DB_CHUNK) as $chunk) {
                $raw = cbdc_postmeta_fetch_page_by_ids($site_id, count($chunk), 0, 'meta_id', 'asc', $chunk);

                foreach (cbdc_postmeta_enrich_rows($raw, $site_id) as $row) {
                    if ($this->is_postmeta_row_deletable($this->resolve_postmeta_origins($row), $row)) {
                        $allowed[] = [
                            'meta_id' => (int) $row['meta_id'],
                            'site_id' => (int) $row['site_id'],
                        ];
                    }
                }
            }
        }

        return $allowed;
    }

    protected function find_postmeta_row($meta_id, $site_id = null)
    {
        $meta_id = (int) $meta_id;

        if ($meta_id <= 0) {
            return false;
        }

        if (null === $site_id) {
            $target_sites = cbdc_get_postmeta_site_ids();
        } else {
            $resolved = cbdc_postmeta_resolve_site_id($site_id);
            $target_sites = $resolved > 0 ? [$resolved] : [];
        }

        foreach ($target_sites as $sid) {
            $raw = cbdc_postmeta_fetch_page_by_ids((int) $sid, 1, 0, 'meta_id', 'asc', [$meta_id]);

            if (empty($raw)) {
                continue;
            }

            $enriched = cbdc_postmeta_enrich_rows($raw, (int) $sid);

            if (!empty($enriched)) {
                return $enriched[0];
            }
        }

        return false;
    }

    protected function get_site_filter_options_postmeta()
    {
        if (!is_multisite()) {
            return [];
        }

        $allowed = cbdc_get_postmeta_site_ids();

        if (count($allowed) < 2) {
            return [];
        }

        $limit = (int) apply_filters('cbdc_multisite_max_sites', CBDC_MULTISITE_MAX_SITES);

        $sites = get_sites([
            'number' => $limit > 0 ? $limit : 0,
            'orderby' => 'id',
            'order' => 'ASC',
            'no_found_rows' => true,
        ]);

        $options = [];

        foreach ((array) $sites as $site) {
            $site_id = (int) $site->blog_id;

            if (!in_array($site_id, $allowed, true)) {
                continue;
            }

            $options[$site_id] = sprintf(
                /* translators: 1: Site ID, 2: Site domain and path */
                __('Site %1$d — %2$s', 'codingbunny-database-cleaner'),
                $site_id,
                untrailingslashit((string) $site->domain . (string) $site->path)
            );
        }

        return $options;
    }

    protected function enqueue_postmeta_inline_script()
    {
        if (wp_script_is('cbdc-postmeta-screen', 'enqueued')) {
            return;
        }

        wp_register_script('cbdc-postmeta-screen', false, [], CBDC_PLUGIN_VERSION, true);
        wp_enqueue_script('cbdc-postmeta-screen');

        $script = '(function () {
    "use strict";

    function onReady(fn) {
        if (document.readyState !== "loading") {
            fn();
        } else {
            document.addEventListener("DOMContentLoaded", fn);
        }
    }

    onReady(function () {
        var screen = document.querySelector(".cbdc-postmeta-screen");

        if (!screen) {
            return;
        }

        document.addEventListener("click", function (event) {
            var target = event.target;

            if (!target || !target.closest) {
                return;
            }

            var trigger = target.closest("[data-cbdc-confirm]");

            if (!trigger) {
                return;
            }

            if (!window.confirm(trigger.getAttribute("data-cbdc-confirm"))) {
                event.preventDefault();
                event.stopPropagation();
            }
        });

        var siteFilter = document.getElementById("cbdc-site-filter");

        if (siteFilter) {
            siteFilter.addEventListener("change", function () {
                var base = siteFilter.getAttribute("data-cbdc-redirect-base");

                if (!base) {
                    return;
                }

                var separator = base.indexOf("?") !== -1 ? "&" : "?";
                window.location.href = base + separator + "cbdc_site_id=" + encodeURIComponent(siteFilter.value);
            });
        }
    });
})();';

        wp_add_inline_script('cbdc-postmeta-screen', $script);
    }

    protected function print_postmeta_hidden_forms()
    {
        $post_url = esc_url(admin_url('admin-post.php'));

        echo '<form method="post" action="' . $post_url . '" id="cbdc-form-postmeta-bulk" style="display:none;">'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
        echo '<input type="hidden" name="action" value="cbdc_delete_postmeta_bulk" />';
        wp_nonce_field('cbdc_delete_postmeta_bulk', 'cbdc_nonce_bulk');
        echo '</form>';

        echo '<form method="post" action="' . $post_url . '" id="cbdc-form-postmeta-single" style="display:none;">'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
        wp_nonce_field('cbdc_delete_postmeta_single', 'cbdc_nonce');
        echo '</form>';
    }

    protected function render_postmeta_page($orderby = '', $order = '', $paged = 0, $filter = '')
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Access denied.', 'codingbunny-database-cleaner'));
        }

        $sortable_cols = ['meta_key', 'post_id', 'size_bytes'];
        $allowed_filters = ['all', 'used', 'not-used', 'unknown', 'orphaned'];

        // phpcs:disable WordPress.Security.NonceVerification.Recommended
        $orderby = isset($_GET['orderby']) ? sanitize_text_field(wp_unslash($_GET['orderby'])) : ($orderby ?: 'meta_key');
        $order = isset($_GET['order']) ? sanitize_text_field(wp_unslash($_GET['order'])) : ($order ?: 'asc');
        $filter = isset($_GET['status']) ? sanitize_text_field(wp_unslash($_GET['status'])) : ($filter ?: 'all');
        $paged = isset($_GET['paged']) ? absint(wp_unslash($_GET['paged'])) : ((int) $paged ?: 1);
        $search = isset($_GET['cbdc_search']) ? sanitize_text_field(wp_unslash($_GET['cbdc_search'])) : '';
        $site_id_filter = isset($_GET['cbdc_site_id']) ? sanitize_text_field(wp_unslash($_GET['cbdc_site_id'])) : 'all';
        // phpcs:enable WordPress.Security.NonceVerification.Recommended

        $orderby = in_array($orderby, $sortable_cols, true) ? $orderby : 'meta_key';
        $order = 'desc' === strtolower($order) ? 'desc' : 'asc';
        $filter = in_array($filter, $allowed_filters, true) ? $filter : 'all';
        $paged = max(1, $paged);
        $per_page = max(1, (int) apply_filters('cbdc_pm_per_page', CBDC_PM_PER_PAGE_DEFAULT));

        if ('all' !== $site_id_filter) {
            $resolved_filter = cbdc_postmeta_resolve_site_id($site_id_filter);
            $site_id_filter = $resolved_filter > 0 ? (string) $resolved_filter : 'all';
        }

        $site_ids = $this->resolve_postmeta_site_ids($site_id_filter);

        $counts = $this->get_postmeta_tab_counts($site_id_filter, $search);
        $total_rows = isset($counts[$filter]) ? (int) $counts[$filter] : 0;
        $pages = max(1, (int) ceil($total_rows / $per_page));
        $paged = min($paged, $pages);
        $offset = ($paged - 1) * $per_page;

        $page_rows = $this->get_postmeta_page_rows($site_ids, $filter, $search, $orderby, $order, $offset, $per_page);

        $count_unused = $this->get_unused_postmeta_count();
        $count_orphaned = $this->get_orphaned_postmeta_count();
        $count_enhanced = $this->get_enhanced_postmeta_count();
        $site_opts = $this->get_site_filter_options_postmeta();

        $this->enqueue_postmeta_inline_script();

        echo '<div class="cbdc-postmeta-screen">';

        echo '<details class="cbdc-info">';
        echo '<summary class="cbdc-info__summary">';
        echo esc_html__('About Post Meta', 'codingbunny-database-cleaner');
        echo '</summary>';
        echo '<div class="cbdc-info__content">';
        echo '<h4>' . esc_html__('What is Post Meta?', 'codingbunny-database-cleaner') . '</h4>';
        echo '<p>' .
            esc_html__(
                'The wp_postmeta table acts as an extension to your main content. While titles and text are saved in the posts table, WordPress uses post meta to store any extra information, such as SEO titles, page builder layouts, product prices, download links, or custom fields added by themes and plugins.',
                'codingbunny-database-cleaner'
            ) .
            '</p>';
        echo '<h4>' . esc_html__('How does it impact your database?', 'codingbunny-database-cleaner') . '</h4>';
        echo '<p>' .
            esc_html__(
                'Post meta is usually the largest and heaviest table in a WordPress database. When you delete a post, a product, or an old plugin, its corresponding metadata rows often remain trapped behind as orphaned data. Millions of these useless rows can pile up over time, forcing your database to execute massive, sluggish queries just to load a single page.',
                'codingbunny-database-cleaner'
            ) .
            '</p>';
        echo '</div>';
        echo '</details>';

        $this->render_tab_summary_notice('postmeta');

        $filter_options = [
            'all' => __('All post meta', 'codingbunny-database-cleaner'),
            'not-used' => __('Unused post meta', 'codingbunny-database-cleaner'),
            'orphaned' => __('Orphaned post meta', 'codingbunny-database-cleaner'),
            'unknown' => __('Unknown origin', 'codingbunny-database-cleaner'),
        ];

        $redirect_base = add_query_arg(
            array_filter([
                'page' => 'codingbunny-database-cleaner',
                'tab' => 'postmeta',
                'orderby' => $orderby,
                'order' => $order,
                'paged' => 1,
                'cbdc_search' => '' !== $search ? $search : null,
                'cbdc_site_id' => is_multisite() && 'all' !== $site_id_filter ? $site_id_filter : null,
            ]),
            admin_url('admin.php')
        );

        $site_redirect_base = add_query_arg(
            array_filter([
                'page' => 'codingbunny-database-cleaner',
                'tab' => 'postmeta',
                'orderby' => $orderby,
                'order' => $order,
                'paged' => 1,
                'status' => $filter,
                'cbdc_search' => '' !== $search ? $search : null,
            ]),
            admin_url('admin.php')
        );

        echo '<div class="cbdc-filters-search" style="display:flex;align-items:flex-end;gap:16px;flex-wrap:wrap;">';

        echo '<label class="cbdc-toolbar-label" style="display:flex;flex-direction:column;gap:4px;">';
        echo '<span>' . esc_html__('Filter Post Meta', 'codingbunny-database-cleaner') . '</span>';
        echo '<select id="cbdc-as-status-filter" data-redirect-base="' . esc_attr($redirect_base) . '">';
        foreach ($filter_options as $val => $label) {
            $count = isset($counts[$val]) ? (int) $counts[$val] : 0;
            echo '<option value="' . esc_attr($val) . '"' . selected($filter, $val, false) . '>' . esc_html($label) . ' (' . esc_html(number_format_i18n($count)) . ')</option>';
        }
        echo '</select>';
        echo '</label>';

        echo '<label class="cbdc-toolbar-label" style="display:flex;flex-direction:column;gap:4px;">';
        echo '<span>' . esc_html__('Search Post Meta', 'codingbunny-database-cleaner') . '</span>';
        echo '<input type="search" id="cbdc-search-input" class="cbdc-search-input" value="' . esc_attr($search) . '" placeholder="' . esc_attr__('Search by meta key…', 'codingbunny-database-cleaner') . '" autocomplete="off" />';
        echo '</label>';

        if (!empty($site_opts)) {
            echo '<label class="cbdc-toolbar-label" style="display:flex;flex-direction:column;gap:4px;">';
            echo '<span>' . esc_html__('Filter by site:', 'codingbunny-database-cleaner') . '</span>';
            echo '<select id="cbdc-site-filter" data-cbdc-redirect-base="' . esc_attr($site_redirect_base) . '">';
            echo '<option value="all"' . selected($site_id_filter, 'all', false) . '>' . esc_html__('All sites', 'codingbunny-database-cleaner') . '</option>';
            foreach ($site_opts as $sid => $label) {
                echo '<option value="' . esc_attr((string) $sid) . '"' . selected((string) $site_id_filter, (string) $sid, false) . '>' . esc_html($label) . '</option>';
            }
            echo '</select>';
            echo '</label>';
        }

        echo '<label class="cbdc-toolbar-label" style="display:flex;flex-direction:column;gap:4px;margin-left:auto;">';
        echo '<span>' . esc_html__('Auto Clean', 'codingbunny-database-cleaner') . '</span>';
        cbdc_auto_clean_render_select('postmeta');
        echo '</label>';
        echo '</div>';

        $this->print_postmeta_hidden_forms();

        echo '<div class="cbdc-top-actions-pagination-wrapper" style="display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;margin-bottom:1em;">';
        echo '<div style="display:flex;flex-wrap:wrap;align-items:center;gap:8px;">';

        printf(
            '<button type="submit" id="cbdc-bulk-delete-selected-postmeta" form="cbdc-form-postmeta-bulk" name="cbdc-bulk-action" value="delete_selected" class="button button-small button-link-delete" title="%1$s" disabled data-cbdc-confirm="%2$s"><span class="dashicons dashicons-trash" aria-hidden="true"></span> %3$s <span id="cbdc-bulk-selected-postmeta-count" class="cbdc-bulk-selected-count" style="margin-left:2px;display:none;"></span></button>',
            esc_attr__('Delete selected post meta', 'codingbunny-database-cleaner'),
            esc_attr__('Are you sure you want to delete the selected post meta?', 'codingbunny-database-cleaner'),
            esc_html__('Delete selected post meta', 'codingbunny-database-cleaner')
        );

        printf(
            '<button type="submit" form="cbdc-form-postmeta-bulk" name="cbdc-bulk-action" value="delete_enhanced" class="button button-small button-link-delete"%1$s%2$s><span class="dashicons dashicons-trash" aria-hidden="true"></span> %3$s</button>',
            $count_enhanced > 0 ? '' : ' disabled',
            $count_enhanced > 0 ? ' data-cbdc-confirm="' . esc_attr__('Delete all post meta? This will delete all unused and orphaned post meta. This action cannot be undone.', 'codingbunny-database-cleaner') . '"' : '',
            esc_html(
                sprintf(
                    /* translators: %d: total number of unused and orphaned post meta entries */
                    __('Delete unused & orphaned post meta (%d)', 'codingbunny-database-cleaner'),
                    $count_enhanced
                )
            )
        );

        echo '</div>';
        echo '<div class="cbdc-top-pagination-right" style="margin-left:auto;">';
        $this->print_pagination($paged, $pages, 'postmeta', $orderby, $order, $filter);
        echo '</div>';
        echo '</div>';

        $colspan = is_multisite() ? 8 : 7;

        echo '<table class="widefat cbdc-table" cellspacing="0"><thead><tr>';
        $this->print_bulk_checkbox_column_header('cbdc-bulk-check-all-postmeta');
        $this->print_sortable_header('meta_key', __('Meta key', 'codingbunny-database-cleaner'), $orderby, $order, 'postmeta', $filter);
        $this->print_sortable_header('size_bytes', __('Size', 'codingbunny-database-cleaner'), $orderby, $order, 'postmeta', $filter);
        $this->print_sortable_header('post_id', __('Post ID', 'codingbunny-database-cleaner'), $orderby, $order, 'postmeta', $filter);
        echo '<th>' . esc_html__('Origin', 'codingbunny-database-cleaner') . '</th>';
        echo '<th>' . esc_html__('Status', 'codingbunny-database-cleaner') . '</th>';
        if (is_multisite()) {
            echo '<th>' . esc_html__('Site', 'codingbunny-database-cleaner') . '</th>';
        }
        echo '<th>' . esc_html__('Actions', 'codingbunny-database-cleaner') . '</th>';
        echo '</tr></thead><tbody>';

        if (empty($page_rows)) {
            echo '<tr><td colspan="' . esc_attr($colspan) . '">' . esc_html__('No post meta found.', 'codingbunny-database-cleaner') . '</td></tr>';
        } else {
            foreach ($page_rows as $row) {
                $this->render_postmeta_row($row);
            }
        }

        echo '</tbody></table>';

        echo '<div class="cbdc-bottom-pagination" style="margin-top:0.5em;text-align:right;">';
        $this->print_pagination($paged, $pages, 'postmeta', $orderby, $order, $filter);
        echo '</div>';

        echo '</div>';
    }

    protected function render_postmeta_row(array $row)
    {
        $meta_id = isset($row['meta_id']) ? (int) $row['meta_id'] : 0;
        $meta_key = isset($row['meta_key']) ? (string) $row['meta_key'] : '';
        $size_bytes = isset($row['size_bytes']) ? (int) $row['size_bytes'] : 0;
        $post_id = isset($row['post_id']) ? (int) $row['post_id'] : 0;
        $site_id = isset($row['site_id']) ? (int) $row['site_id'] : (int) get_current_blog_id();
        $is_orphaned = $this->is_postmeta_row_orphaned($row);
        $origins = $this->resolve_postmeta_origins($row);
        $is_deletable = $this->is_postmeta_row_deletable($origins, $row);

        $allowed_kses = ['span' => ['class' => []], 'br' => []];

        echo '<tr>';

        if ($is_deletable) {
            echo '<td style="text-align:center;"><input type="checkbox" class="cbdc-bulk-check-item-postmeta" name="items[]" value="' . esc_attr($site_id . '|' . $meta_id) . '" form="cbdc-form-postmeta-bulk" /></td>';
        } else {
            echo '<td style="text-align:center;"></td>';
        }

        echo '<td class="cbdc-mono"><a href="#" class="cbdc-preview-trigger" data-entity="postmeta" data-key="' .
            esc_attr($meta_key) .
            '" data-id="' .
            esc_attr((string) $post_id) .
            '" data-site-id="' .
            esc_attr((string) $site_id) .
            '">' .
            esc_html($meta_key) .
            '</a></td>';

        echo '<td>' . esc_html(cbdc_format_size($size_bytes)) . '</td>';
        echo '<td>' . esc_html(number_format_i18n($post_id)) . '</td>';

        $origin_html_arr = [];

        if (empty($origins)) {
            $oclass = method_exists($this, 'get_origin_class') ? $this->get_origin_class('Unknown', false) : '';
            $origin_html_arr[] = '<span class="' . esc_attr($oclass) . '">' . esc_html__('Unknown', 'codingbunny-database-cleaner') . '</span>';
        } else {
            $any_installed = $this->is_any_postmeta_origin_installed($origins, $row);

            foreach ($origins as $o) {
                $o_label = (string) $o;
                $o_installed = $any_installed && function_exists('cbdc_is_origin_installed') ? cbdc_is_origin_installed($o, ['needle' => $meta_key, 'type' => 'postmeta', 'origins_matched' => $origins]) : false;
                $oclass = method_exists($this, 'get_origin_class') ? $this->get_origin_class($o_label, $o_installed) : '';
                $badge = $o_installed ? '<span class="cbdc-origin-badge-installed"></span>' : '<span class="cbdc-origin-badge-not-installed"></span>';
                $origin_html_arr[] = '<span class="' . esc_attr($oclass) . '">' . $badge . ' ' . esc_html($o_label) . '</span>';
            }
        }

        echo '<td>' . wp_kses(implode('<br/>', $origin_html_arr), $allowed_kses) . '</td>';

        echo '<td>';
        if ($is_orphaned) {
            echo '<span class="cbdc-status-badge cbdc-status-orphaned">' . esc_html__('Orphaned', 'codingbunny-database-cleaner') . '</span>';
        } elseif ($this->is_postmeta_row_protected($row)) {
            echo '<span class="cbdc-status-badge cbdc-status-used">' . esc_html__('Core field', 'codingbunny-database-cleaner') . '</span>';
        } elseif (!empty($row['installed'])) {
            echo '<span class="cbdc-status-badge cbdc-status-used">' . esc_html__('In use', 'codingbunny-database-cleaner') . '</span>';
        } elseif ($this->is_postmeta_origin_unknown($origins)) {
            echo '<span class="cbdc-status-badge cbdc-status-unknown">' . esc_html__('Unknown', 'codingbunny-database-cleaner') . '</span>';
        } else {
            echo '<span class="cbdc-status-badge cbdc-status-unused">' . esc_html__('Unused', 'codingbunny-database-cleaner') . '</span>';
        }
        echo '</td>';

        if (is_multisite()) {
            echo '<td>' . esc_html(number_format_i18n($site_id)) . '</td>';
        }

        echo '<td><div class="cbdc-actions-group">';

        if ($is_deletable) {
            printf(
                '<button type="submit" form="cbdc-form-postmeta-single" formaction="%1$s" class="button button-small button-link-delete" data-cbdc-confirm="%2$s"><span class="dashicons dashicons-trash" aria-hidden="true"></span> %3$s</button>',
                esc_url($this->get_postmeta_action_url('cbdc_delete_postmeta_single', ['meta_id' => $meta_id, 'site_id' => $site_id])),
                esc_attr__('Confirm deletion of this meta row?', 'codingbunny-database-cleaner'),
                esc_html__('Delete', 'codingbunny-database-cleaner')
            );
        } else {
            echo '<button type="button" class="button button-small button-link-delete" disabled><span class="dashicons dashicons-trash" aria-hidden="true"></span> ' . esc_html__('Delete', 'codingbunny-database-cleaner') . '</button>';
        }

        echo '</div></td>';
        echo '</tr>';
    }

    protected function redirect_postmeta_result($notice, $postmeta_notice = '')
    {
        $args = ['page' => 'codingbunny-database-cleaner', 'tab' => 'postmeta'];

        if ('' !== $notice) {
            $args['cbdc_notice'] = $notice;
        }

        if ('' !== $postmeta_notice) {
            $args['cbdc_postmeta_notice'] = $postmeta_notice;
        }

        $skipped = (int) cbdc_postmeta_state('skipped');
        $protected = (int) cbdc_postmeta_state('protected');

        if ($skipped > 0) {
            $args['cbdc_postmeta_skipped'] = $skipped;
        }

        if ($protected > 0) {
            $args['cbdc_postmeta_protected'] = $protected;
        }

        wp_safe_redirect(add_query_arg($args, admin_url('admin.php')));
        exit();
    }

    protected function redirect_postmeta_invalid()
    {
        wp_safe_redirect($this->get_admin_redirect_url('postmeta', 'invalid_request'));
        exit();
    }

    protected function parse_posted_postmeta_items()
    {
        $items_raw = isset($_POST['items']) ? array_map('sanitize_text_field', array_map('wp_unslash', (array) $_POST['items'])) : []; // phpcs:ignore WordPress.Security.NonceVerification.Missing
        $items = [];

        foreach ($items_raw as $value) {
            $value = (string) $value;
            $separator = strpos($value, '|');

            if (false === $separator) {
                continue;
            }

            $meta_id = absint(substr($value, $separator + 1));

            if ($meta_id <= 0) {
                continue;
            }

            $items[] = [
                'meta_id' => $meta_id,
                'site_id' => absint(substr($value, 0, $separator)),
            ];
        }

        return $items;
    }

    public function handle_delete_postmeta_bulk()
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Access denied.', 'codingbunny-database-cleaner'));
        }

        check_admin_referer('cbdc_delete_postmeta_bulk', 'cbdc_nonce_bulk');

        $allowed = ['delete_selected', 'delete_enhanced'];
        $bulk_action = isset($_POST['cbdc-bulk-action']) ? sanitize_text_field(wp_unslash($_POST['cbdc-bulk-action'])) : '';

        if (!in_array($bulk_action, $allowed, true)) {
            $this->redirect_postmeta_invalid();
        }

        if ('delete_enhanced' === $bulk_action) {
            $combined = array_merge($this->collect_deletable_unused_postmeta(), $this->collect_deletable_orphaned_postmeta());
            $seen = [];
            $to_delete = [];

            foreach ($combined as $row) {
                $meta_id = (int) $row['meta_id'];
                $site_id = (int) $row['site_id'];
                $key = $site_id . '_' . $meta_id;

                if ($meta_id > 0 && !isset($seen[$key])) {
                    $seen[$key] = true;
                    $to_delete[] = ['meta_id' => $meta_id, 'site_id' => $site_id];
                }
            }
        } else {
            $to_delete = $this->filter_deletable_postmeta_ids($this->parse_posted_postmeta_items());
        }

        if (empty($to_delete)) {
            $this->redirect_postmeta_invalid();
        }

        cbdc_delete_postmeta_by_ids($to_delete);
        $this->flush_all_caches();

        $this->redirect_postmeta_result('postmeta_deleted');
    }

    public function handle_delete_postmeta_single()
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Access denied.', 'codingbunny-database-cleaner'));
        }

        check_admin_referer('cbdc_delete_postmeta_single', 'cbdc_nonce');

        // phpcs:disable WordPress.Security.NonceVerification.Recommended
        $meta_id = isset($_REQUEST['meta_id']) ? absint(wp_unslash($_REQUEST['meta_id'])) : 0;
        $site_id = isset($_REQUEST['site_id']) ? absint(wp_unslash($_REQUEST['site_id'])) : 0;
        // phpcs:enable WordPress.Security.NonceVerification.Recommended

        if ($meta_id <= 0) {
            $this->redirect_postmeta_invalid();
        }

        if ($site_id > 0 && cbdc_postmeta_resolve_site_id($site_id) <= 0) {
            $this->redirect_postmeta_result('', 'site_denied');
        }

        $row = $this->find_postmeta_row($meta_id, $site_id > 0 ? $site_id : null);

        if (!$row) {
            $this->redirect_postmeta_invalid();
        }

        if (!$this->is_postmeta_row_deletable($this->resolve_postmeta_origins($row), $row)) {
            $this->redirect_postmeta_result('', 'protected_postmeta');
        }

        cbdc_delete_postmeta_by_ids([['meta_id' => $meta_id, 'site_id' => (int) $row['site_id']]]);
        $this->flush_all_caches();

        $this->redirect_postmeta_result('postmeta_deleted');
    }
}
