<?php
if (!defined('ABSPATH')) {
    exit();
}

defined('CBDC_USERMETA_DB_CHUNK') || define('CBDC_USERMETA_DB_CHUNK', 1000);
defined('CBDC_USERMETA_CACHE_TTL') || define('CBDC_USERMETA_CACHE_TTL', 10 * MINUTE_IN_SECONDS);
defined('CBDC_USERMETA_CACHE_MAX_BYTES') || define('CBDC_USERMETA_CACHE_MAX_BYTES', 4194304);
defined('CBDC_USERMETA_DELETE_BATCH') || define('CBDC_USERMETA_DELETE_BATCH', 200);
defined('CBDC_USERMETA_BATCH_DELAY') || define('CBDC_USERMETA_BATCH_DELAY', 0);
defined('CBDC_USERMETA_MAX_IDS_PER_OPERATION') || define('CBDC_USERMETA_MAX_IDS_PER_OPERATION', 10000);
defined('CBDC_USERMETA_ORPHAN_ID_LIMIT') || define('CBDC_USERMETA_ORPHAN_ID_LIMIT', 10000);
defined('CBDC_USERMETA_KEYS_CHUNK') || define('CBDC_USERMETA_KEYS_CHUNK', 500);
defined('CBDC_USERMETA_MAX_KEYS_IN_QUERY') || define('CBDC_USERMETA_MAX_KEYS_IN_QUERY', 2000);
defined('CBDC_ENABLE_DB_OPERATIONS_LOG') || define('CBDC_ENABLE_DB_OPERATIONS_LOG', false);
defined('CBDC_MULTISITE_MAX_SITES') || define('CBDC_MULTISITE_MAX_SITES', 200);
defined('CBDC_USERMETA_CACHE_KEY_PREFIX') || define('CBDC_USERMETA_CACHE_KEY_PREFIX', 'cbdc_usermeta_');
defined('CBDC_USERMETA_CACHE_VERSION_OPTION') || define('CBDC_USERMETA_CACHE_VERSION_OPTION', 'cbdc_usermeta_cache_version');
defined('CBDC_USERMETA_PER_PAGE_DEFAULT') || define('CBDC_USERMETA_PER_PAGE_DEFAULT', 50);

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

function cbdc_usermeta_state($key, $value = null)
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

function cbdc_usermeta_log($message)
{
    if (!CBDC_ENABLE_DB_OPERATIONS_LOG) {
        return;
    }

    error_log('[CBDC Usermeta] ' . (string) $message); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
}

function cbdc_usermeta_cache_version()
{
    $version = (int) get_site_option(CBDC_USERMETA_CACHE_VERSION_OPTION, 1);
    return $version > 0 ? $version : 1;
}

function cbdc_usermeta_bump_cache_version()
{
    update_site_option(CBDC_USERMETA_CACHE_VERSION_OPTION, cbdc_usermeta_cache_version() + 1);
}

function cbdc_usermeta_orphan_exclusion_sql()
{
    $sql = trim((string) apply_filters('cbdc_usermeta_orphan_exclusion_sql', ''));

    return '' === $sql ? '' : ' AND ' . $sql;
}

function cbdc_usermeta_cache_key()
{
    $version = function_exists('cbdc_get_patterns_version') ? (string) cbdc_get_patterns_version() : '0';
    return CBDC_USERMETA_CACHE_KEY_PREFIX . md5($version . '|' . cbdc_usermeta_cache_version() . '|' . (int) get_current_blog_id() . '|' . cbdc_usermeta_orphan_exclusion_sql());
}

function cbdc_usermeta_cache_id($suffix)
{
    return cbdc_usermeta_cache_key() . '_' . sanitize_key((string) $suffix);
}

function cbdc_usermeta_cache_get($suffix)
{
    $key = cbdc_usermeta_cache_id($suffix);

    $data = wp_cache_get($key, 'cbdc');
    if (false !== $data) {
        return $data;
    }

    $data = CBDC_Cache_Bucket::get(CBDC_USERMETA_CACHE_KEY_PREFIX, $key);
    if (false !== $data) {
        wp_cache_set($key, $data, 'cbdc', CBDC_USERMETA_CACHE_TTL);
        return $data;
    }

    return false;
}

function cbdc_usermeta_cache_set($suffix, $data, $ttl = null)
{
    $key = cbdc_usermeta_cache_id($suffix);
    $ttl = null === $ttl ? (int) CBDC_USERMETA_CACHE_TTL : (int) $ttl;

    wp_cache_set($key, $data, 'cbdc', $ttl);

    $max_bytes = (int) apply_filters('cbdc_usermeta_cache_max_bytes', CBDC_USERMETA_CACHE_MAX_BYTES, $suffix);

    if ($max_bytes > 0 && strlen((string) maybe_serialize($data)) > $max_bytes) {
        cbdc_usermeta_log(sprintf('payload "%s" exceeds %d bytes, persistent cache skipped', $suffix, $max_bytes));
        return;
    }

    CBDC_Cache_Bucket::set(CBDC_USERMETA_CACHE_KEY_PREFIX, $key, $data, $ttl);
}

function cbdc_flush_usermeta_cache()
{
    cbdc_usermeta_bump_cache_version();
    CBDC_Cache_Bucket::flush(CBDC_USERMETA_CACHE_KEY_PREFIX);

    if (function_exists('wp_cache_supports') && wp_cache_supports('flush_group')) {
        wp_cache_flush_group('cbdc');
    }

    cbdc_usermeta_attribute_site(null, true);
}

function cbdc_get_usermeta_site_ids()
{
    if (!is_multisite()) {
        return [(int) get_current_blog_id()];
    }

    $cached = cbdc_usermeta_cache_get('site_ids');

    if (false !== $cached && is_array($cached)) {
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

    cbdc_usermeta_cache_set('site_ids', $site_ids, DAY_IN_SECONDS);

    return $site_ids;
}

function cbdc_get_usermeta_site_prefix_map()
{
    $cached = cbdc_usermeta_cache_get('site_prefix_map');

    if (false !== $cached && is_array($cached) && !empty($cached)) {
        return $cached;
    }

    global $wpdb;

    $map = [];

    if (is_multisite()) {
        foreach (cbdc_get_usermeta_site_ids() as $sid) {
            $map[(int) $sid] = (string) $wpdb->get_blog_prefix((int) $sid);
        }
    } else {
        $map[(int) get_current_blog_id()] = (string) $wpdb->prefix;
    }

    uasort($map, static function ($a, $b) {
        return strlen((string) $b) - strlen((string) $a);
    });

    cbdc_usermeta_cache_set('site_prefix_map', $map, DAY_IN_SECONDS);

    return $map;
}

function cbdc_usermeta_attribute_site($meta_key, $reset = false)
{
    static $memo = [];

    if ($reset) {
        $memo = [];
        return 0;
    }

    $meta_key = (string) $meta_key;
    $main_blog_id = function_exists('get_main_site_id') ? (int) get_main_site_id() : 1;

    if (!is_multisite()) {
        return $main_blog_id;
    }

    if (isset($memo[$meta_key])) {
        return $memo[$meta_key];
    }

    $attributed_sid = $main_blog_id;

    foreach (cbdc_get_usermeta_site_prefix_map() as $sid => $pfx) {
        $pfx = (string) $pfx;

        if ('' !== $pfx && 0 === strpos($meta_key, $pfx)) {
            $attributed_sid = (int) $sid;
            break;
        }
    }

    return $memo[$meta_key] = $attributed_sid;
}

function cbdc_usermeta_strip_site_prefix($meta_key)
{
    $meta_key = (string) $meta_key;

    foreach (cbdc_get_usermeta_site_prefix_map() as $pfx) {
        $pfx = (string) $pfx;

        if ('' !== $pfx && 0 === strpos($meta_key, $pfx)) {
            return substr($meta_key, strlen($pfx));
        }
    }

    return $meta_key;
}

function cbdc_get_protected_usermeta_keys()
{
    return (array) apply_filters('cbdc_protected_usermeta_keys', [
        'capabilities',
        'user_level',
        'user-settings',
        'user-settings-time',
        'session_tokens',
        'nickname',
        'first_name',
        'last_name',
        'description',
        'rich_editing',
        'syntax_highlighting',
        'comment_shortcuts',
        'admin_color',
        'use_ssl',
        'show_admin_bar_front',
        'locale',
        'dismissed_wp_pointers',
        'default_password_nag',
        'primary_blog',
        'source_domain',
        'dashboard_quick_press_last_post_id',
        'show_welcome_panel',
        'community-events-location',
        'wp_user-settings',
        'wp_user-settings-time',
    ]);
}

function cbdc_is_protected_usermeta_key($meta_key)
{
    $meta_key = (string) $meta_key;

    if ('' === $meta_key) {
        return true;
    }

    $protected = array_map('strtolower', cbdc_get_protected_usermeta_keys());
    $bare = strtolower(cbdc_usermeta_strip_site_prefix($meta_key));

    if (in_array(strtolower($meta_key), $protected, true) || in_array($bare, $protected, true)) {
        return true;
    }

    return (bool) apply_filters('cbdc_is_protected_usermeta_key', false, $meta_key);
}

function cbdc_usermeta_search_clause($search, $alias = 'um')
{
    global $wpdb;

    $search = sanitize_text_field((string) $search);

    if ('' === $search) {
        return '';
    }

    return $wpdb->prepare(' AND ' . $alias . '.meta_key LIKE %s', '%' . $wpdb->esc_like($search) . '%');
}

function cbdc_usermeta_count_raw()
{
    $cached = cbdc_usermeta_cache_get('count_raw');

    if (false !== $cached) {
        return (int) $cached;
    }

    global $wpdb;

    $count = (int) $wpdb->get_var('SELECT COUNT(*) FROM ' . $wpdb->usermeta);
    cbdc_usermeta_cache_set('count_raw', $count);

    return $count;
}

function cbdc_usermeta_get_distinct_keys($search = '')
{
    $search = sanitize_text_field((string) $search);
    $cache_suffix = 'distinct_keys_' . md5($search);
    $cached = cbdc_usermeta_cache_get($cache_suffix);

    if (false !== $cached && is_array($cached)) {
        return $cached;
    }

    global $wpdb;

    $sql = 'SELECT DISTINCT meta_key FROM ' . $wpdb->usermeta;

    if ('' !== $search) {
        $sql .= $wpdb->prepare(' WHERE meta_key LIKE %s', '%' . $wpdb->esc_like($search) . '%');
    }

    $keys = array_values(array_filter(array_map('strval', (array) $wpdb->get_col($sql))));
    $wpdb->flush();

    cbdc_usermeta_cache_set($cache_suffix, $keys);

    return $keys;
}

function cbdc_usermeta_get_keys_for_site($site_id, $search = '')
{
    $site_id = (int) $site_id;
    $search = sanitize_text_field((string) $search);
    $cache_suffix = 'site_keys_' . $site_id . '_' . md5($search);
    $cached = cbdc_usermeta_cache_get($cache_suffix);

    if (false !== $cached && is_array($cached)) {
        return $cached;
    }

    $keys = [];

    foreach (cbdc_usermeta_get_distinct_keys($search) as $meta_key) {
        if ($site_id === cbdc_usermeta_attribute_site($meta_key)) {
            $keys[] = $meta_key;
        }
    }

    cbdc_usermeta_cache_set($cache_suffix, $keys);

    return $keys;
}

function cbdc_usermeta_count_orphans($search = '')
{
    $search = sanitize_text_field((string) $search);
    $cache_suffix = 'orphan_count_' . md5($search);
    $cached = cbdc_usermeta_cache_get($cache_suffix);

    if (false !== $cached) {
        return (int) $cached;
    }

    global $wpdb;

    $sql =
        'SELECT COUNT(*) FROM ' .
        $wpdb->usermeta .
        ' um LEFT JOIN ' .
        $wpdb->users .
        ' u ON u.ID = um.user_id WHERE u.ID IS NULL' . cbdc_usermeta_orphan_exclusion_sql() .
        cbdc_usermeta_search_clause($search);

    $count = (int) $wpdb->get_var($sql);
    cbdc_usermeta_cache_set($cache_suffix, $count);

    return $count;
}

function cbdc_usermeta_count_orphans_for_site($site_id, $search = '')
{
    $site_id = (int) $site_id;
    $search = sanitize_text_field((string) $search);
    $cache_suffix = 'orphan_count_site_' . $site_id . '_' . md5($search);
    $cached = cbdc_usermeta_cache_get($cache_suffix);

    if (false !== $cached) {
        return (int) $cached;
    }

    $site_keys = cbdc_usermeta_get_keys_for_site($site_id, $search);

    if (empty($site_keys)) {
        cbdc_usermeta_cache_set($cache_suffix, 0);
        return 0;
    }

    global $wpdb;

    $count = 0;

    foreach (array_chunk($site_keys, max(1, (int) CBDC_USERMETA_KEYS_CHUNK)) as $chunk) {
        $placeholders = implode(',', array_fill(0, count($chunk), '%s'));
        $sql = $wpdb->prepare(
            'SELECT COUNT(*) FROM ' . $wpdb->usermeta . ' um LEFT JOIN ' . $wpdb->users . ' u ON u.ID = um.user_id WHERE u.ID IS NULL' . cbdc_usermeta_orphan_exclusion_sql() . ' AND um.meta_key IN (' . $placeholders . ')',
            $chunk
        );

        $count += (int) $wpdb->get_var($sql);
    }

    cbdc_usermeta_cache_set($cache_suffix, $count);

    return $count;
}

function cbdc_usermeta_fetch_orphan_page($limit, $offset, $orderby, $order, $search = '')
{
    global $wpdb;

    list($orderby_sql, $order_sql) = cbdc_usermeta_resolve_orderby($orderby, $order);

    $sql =
        'SELECT um.umeta_id, um.user_id, um.meta_key,
			LENGTH(um.meta_value) AS val_len,
			SUBSTRING(um.meta_value,1,81) AS meta_preview
		 FROM ' .
        $wpdb->usermeta .
        ' um LEFT JOIN ' .
        $wpdb->users .
        ' u ON u.ID = um.user_id
		 WHERE u.ID IS NULL' . cbdc_usermeta_orphan_exclusion_sql() .
        cbdc_usermeta_search_clause($search) .
        ' ORDER BY ' .
        $orderby_sql .
        ' ' .
        $order_sql .
        $wpdb->prepare(' LIMIT %d OFFSET %d', max(1, (int) $limit), max(0, (int) $offset));

    $results = $wpdb->get_results($sql, ARRAY_A);

    return is_array($results) ? $results : [];
}

function cbdc_usermeta_orphan_map_for_ids(array $umeta_ids)
{
    $umeta_ids = array_values(array_unique(array_filter(array_map('intval', $umeta_ids))));

    if (empty($umeta_ids)) {
        return [];
    }

    global $wpdb;

    $map = [];

    foreach (array_chunk($umeta_ids, max(1, (int) CBDC_USERMETA_KEYS_CHUNK)) as $chunk) {
        $placeholders = implode(',', array_fill(0, count($chunk), '%d'));
        $sql = $wpdb->prepare(
            'SELECT um.umeta_id FROM ' . $wpdb->usermeta . ' um LEFT JOIN ' . $wpdb->users . ' u ON u.ID = um.user_id WHERE u.ID IS NULL' . cbdc_usermeta_orphan_exclusion_sql() . ' AND um.umeta_id IN (' . $placeholders . ')',
            $chunk
        );

        foreach ((array) $wpdb->get_col($sql) as $id) {
            $map[(int) $id] = true;
        }
    }

    return $map;
}

function cbdc_usermeta_get_orphaned_meta_ids($search = '')
{
    $search = sanitize_text_field((string) $search);
    $cache_suffix = 'orphaned_ids_' . md5($search);
    $cached = cbdc_usermeta_cache_get($cache_suffix);

    if (false !== $cached && is_array($cached)) {
        return $cached;
    }

    global $wpdb;

    $limit = (int) apply_filters('cbdc_usermeta_orphan_id_limit', CBDC_USERMETA_ORPHAN_ID_LIMIT);

    $sql =
        'SELECT um.umeta_id FROM ' .
        $wpdb->usermeta .
        ' um LEFT JOIN ' .
        $wpdb->users .
        ' u ON u.ID = um.user_id WHERE u.ID IS NULL' . cbdc_usermeta_orphan_exclusion_sql() .
        cbdc_usermeta_search_clause($search) .
        ' ORDER BY um.umeta_id ASC';

    if ($limit > 0) {
        $sql .= $wpdb->prepare(' LIMIT %d', $limit);
    }

    $ids = array_map('intval', (array) $wpdb->get_col($sql));
    $wpdb->flush();

    if ($limit > 0 && count($ids) >= $limit) {
        cbdc_usermeta_log(sprintf('orphan id list truncated at %d, use cbdc_usermeta_count_orphans() for the real total', $limit));
    }

    cbdc_usermeta_cache_set($cache_suffix, $ids);

    return $ids;
}

function cbdc_usermeta_get_orphaned_ids_for_site($site_id, $search = '')
{
    $site_id = (int) $site_id;
    $search = sanitize_text_field((string) $search);
    $cache_suffix = 'orphaned_ids_site_' . $site_id . '_' . md5($search);
    $cached = cbdc_usermeta_cache_get($cache_suffix);

    if (false !== $cached && is_array($cached)) {
        return $cached;
    }

    $site_keys = cbdc_usermeta_get_keys_for_site($site_id, $search);

    if (empty($site_keys)) {
        cbdc_usermeta_cache_set($cache_suffix, []);
        return [];
    }

    global $wpdb;

    $limit = (int) apply_filters('cbdc_usermeta_orphan_id_limit', CBDC_USERMETA_ORPHAN_ID_LIMIT);
    $ids = [];

    foreach (array_chunk($site_keys, max(1, (int) CBDC_USERMETA_KEYS_CHUNK)) as $chunk) {
        $placeholders = implode(',', array_fill(0, count($chunk), '%s'));
        $sql =
            'SELECT um.umeta_id FROM ' .
            $wpdb->usermeta .
            ' um LEFT JOIN ' .
            $wpdb->users .
            ' u ON u.ID = um.user_id WHERE u.ID IS NULL' . cbdc_usermeta_orphan_exclusion_sql() . ' AND um.meta_key IN (' .
            $placeholders .
            ')';

        foreach ((array) $wpdb->get_col($wpdb->prepare($sql, $chunk)) as $id) {
            $ids[] = (int) $id;

            if ($limit > 0 && count($ids) >= $limit) {
                break 2;
            }
        }
    }

    sort($ids);
    cbdc_usermeta_cache_set($cache_suffix, $ids);

    return $ids;
}

function cbdc_usermeta_resolve_origin($meta_key)
{
    static $memo = [];

    if (array_key_exists($meta_key, $memo)) {
        return $memo[$meta_key];
    }

    $needle = cbdc_usermeta_strip_site_prefix($meta_key);
    $det = function_exists('cbdc_guess_origin_details') ? cbdc_guess_origin_details($needle, 'usermeta') : [];
    $origins_matched = isset($det['origins']) ? (array) $det['origins'] : [];
    $patterns_all = isset($det['patterns']) ? (array) $det['patterns'] : [];

    if (function_exists('cbdc_filter_active_origins')) {
        $origins_matched = cbdc_filter_active_origins($origins_matched, ['needle' => $needle, 'type' => 'usermeta']);
    }

    $origins_matched = array_values(array_unique(array_filter($origins_matched)));
    $origin = !empty($origins_matched) ? (string) $origins_matched[0] : 'Unknown';
    $pattern = !empty($patterns_all) ? (string) $patterns_all[0] : '';

    $installed = false;

    if (function_exists('cbdc_is_origin_installed')) {
        foreach ($origins_matched as $o) {
            if (cbdc_is_origin_installed($o, ['needle' => $needle, 'type' => 'usermeta', 'origins_matched' => $origins_matched])) {
                $installed = true;
                break;
            }
        }
    }

    $result = [
        'origin' => $origin,
        'installed' => $installed ? 1 : 0,
        'origins_matched' => $origins_matched,
        'patterns_matched' => $patterns_all,
        'pattern' => $pattern,
    ];

    return $memo[$meta_key] = $result;
}

function cbdc_usermeta_classify_keys($search = '')
{
    $search = sanitize_text_field((string) $search);
    $cache_suffix = 'classified_' . md5($search);
    $cached = cbdc_usermeta_cache_get($cache_suffix);

    if (false !== $cached && is_array($cached) && isset($cached['used'], $cached['not-used'], $cached['unknown'])) {
        return $cached;
    }

    $buckets = [
        'used' => [],
        'not-used' => [],
        'unknown' => [],
        'orphaned' => [],
    ];

    foreach (cbdc_usermeta_get_distinct_keys($search) as $meta_key) {
        if (function_exists('cbdc_is_force_deletable') && cbdc_is_force_deletable($meta_key, 'usermeta')) {
            continue;
        }

        if (cbdc_is_protected_usermeta_key($meta_key)) {
            $buckets['used'][] = $meta_key;
            continue;
        }

        $oc = cbdc_usermeta_resolve_origin($meta_key);
        $origins = !empty($oc['origins_matched']) ? $oc['origins_matched'] : [$oc['origin']];
        $origins = array_values(array_unique(array_filter($origins)));

        if (empty($origins) || (1 === count($origins) && 'Unknown' === (string) $origins[0])) {
            $buckets['unknown'][] = $meta_key;
            continue;
        }

        $buckets[$oc['installed'] ? 'used' : 'not-used'][] = $meta_key;
    }

    cbdc_usermeta_cache_set($cache_suffix, $buckets);

    return $buckets;
}

function cbdc_usermeta_allowed_orderby_map()
{
    return [
        'meta_key' => 'um.meta_key',
        'user_id' => 'um.user_id',
        'umeta_id' => 'um.umeta_id',
        'size_bytes' => 'val_len',
    ];
}

function cbdc_usermeta_resolve_orderby($orderby, $order)
{
    $map = cbdc_usermeta_allowed_orderby_map();
    $orderby_sql = isset($map[$orderby]) ? $map[$orderby] : 'um.meta_key';
    $order_sql = 'DESC' === strtoupper((string) $order) ? 'DESC' : 'ASC';

    return [$orderby_sql, $order_sql];
}

function cbdc_usermeta_count_filtered($search)
{
    $search = sanitize_text_field((string) $search);

    if ('' === $search) {
        return cbdc_usermeta_count_raw();
    }

    $cache_suffix = 'count_filtered_' . md5($search);
    $cached = cbdc_usermeta_cache_get($cache_suffix);

    if (false !== $cached) {
        return (int) $cached;
    }

    global $wpdb;

    $count = (int) $wpdb->get_var('SELECT COUNT(*) FROM ' . $wpdb->usermeta . ' um WHERE 1=1' . cbdc_usermeta_search_clause($search));
    cbdc_usermeta_cache_set($cache_suffix, $count);

    return $count;
}

function cbdc_usermeta_count_enhanced()
{
    $cache_suffix = 'enhanced_count';
    $cached = cbdc_usermeta_cache_get($cache_suffix);

    if (false !== $cached) {
        return (int) $cached;
    }

    global $wpdb;

    $meta_keys = array_values(array_unique(array_map('strval', cbdc_usermeta_classify_keys('')['not-used'])));

    $count = (int) $wpdb->get_var('SELECT COUNT(*) FROM ' . $wpdb->usermeta . ' um LEFT JOIN ' . $wpdb->users . ' u ON u.ID = um.user_id WHERE u.ID IS NULL' . cbdc_usermeta_orphan_exclusion_sql()); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

    foreach (array_chunk($meta_keys, max(1, (int) CBDC_USERMETA_KEYS_CHUNK)) as $chunk) {
        $placeholders = implode(',', array_fill(0, count($chunk), '%s'));
        $count += (int) $wpdb->get_var(
            $wpdb->prepare('SELECT COUNT(*) FROM ' . $wpdb->usermeta . ' um INNER JOIN ' . $wpdb->users . ' u ON u.ID = um.user_id WHERE um.meta_key IN (' . $placeholders . ')', $chunk) // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
        ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
    }

    cbdc_usermeta_cache_set($cache_suffix, $count);

    return $count;
}

function cbdc_usermeta_count_by_keys(array $meta_keys, $search = '')
{
    if (empty($meta_keys)) {
        return 0;
    }

    global $wpdb;

    $meta_keys = array_values(array_unique(array_map('strval', $meta_keys)));
    $search_clause = cbdc_usermeta_search_clause($search);
    $count = 0;

    foreach (array_chunk($meta_keys, max(1, (int) CBDC_USERMETA_KEYS_CHUNK)) as $chunk) {
        $placeholders = implode(',', array_fill(0, count($chunk), '%s'));
        $sql = $wpdb->prepare('SELECT COUNT(*) FROM ' . $wpdb->usermeta . ' um WHERE um.meta_key IN (' . $placeholders . ')', $chunk);
        $count += (int) $wpdb->get_var($sql . $search_clause);
    }

    return $count;
}

function cbdc_usermeta_count_by_ids(array $umeta_ids, $search = '')
{
    if (empty($umeta_ids)) {
        return 0;
    }

    global $wpdb;

    $umeta_ids = array_values(array_unique(array_filter(array_map('intval', $umeta_ids))));
    $search_clause = cbdc_usermeta_search_clause($search);
    $count = 0;

    foreach (array_chunk($umeta_ids, max(1, (int) CBDC_USERMETA_KEYS_CHUNK)) as $chunk) {
        $placeholders = implode(',', array_fill(0, count($chunk), '%d'));
        $sql = $wpdb->prepare('SELECT COUNT(*) FROM ' . $wpdb->usermeta . ' um WHERE um.umeta_id IN (' . $placeholders . ')', $chunk);
        $count += (int) $wpdb->get_var($sql . $search_clause);
    }

    return $count;
}

function cbdc_usermeta_select_columns()
{
    return 'um.umeta_id, um.user_id, um.meta_key,
			LENGTH(um.meta_value) AS val_len,
			SUBSTRING(um.meta_value,1,81) AS meta_preview';
}

function cbdc_usermeta_fetch_page($limit, $offset, $orderby, $order, $search)
{
    global $wpdb;

    list($orderby_sql, $order_sql) = cbdc_usermeta_resolve_orderby($orderby, $order);

    $sql =
        'SELECT ' .
        cbdc_usermeta_select_columns() .
        ' FROM ' .
        $wpdb->usermeta .
        ' um WHERE 1=1' .
        cbdc_usermeta_search_clause($search) .
        ' ORDER BY ' .
        $orderby_sql .
        ' ' .
        $order_sql .
        $wpdb->prepare(' LIMIT %d OFFSET %d', max(1, (int) $limit), max(0, (int) $offset));

    $results = $wpdb->get_results($sql, ARRAY_A);

    return is_array($results) ? $results : [];
}

function cbdc_usermeta_cap_key_list(array $meta_keys)
{
    $max = (int) apply_filters('cbdc_usermeta_max_keys_in_query', CBDC_USERMETA_MAX_KEYS_IN_QUERY);

    if ($max > 0 && count($meta_keys) > $max) {
        cbdc_usermeta_log(sprintf('meta key list capped at %d of %d for a single query', $max, count($meta_keys)));
        return array_slice($meta_keys, 0, $max);
    }

    return $meta_keys;
}

function cbdc_usermeta_fetch_page_by_keys($limit, $offset, $orderby, $order, array $meta_keys, $search = '')
{
    if (empty($meta_keys)) {
        return [];
    }

    global $wpdb;

    $meta_keys = cbdc_usermeta_cap_key_list(array_values(array_unique(array_map('strval', $meta_keys))));
    $placeholders = implode(',', array_fill(0, count($meta_keys), '%s'));

    list($orderby_sql, $order_sql) = cbdc_usermeta_resolve_orderby($orderby, $order);

    $sql =
        $wpdb->prepare('SELECT ' . cbdc_usermeta_select_columns() . ' FROM ' . $wpdb->usermeta . ' um WHERE um.meta_key IN (' . $placeholders . ')', $meta_keys) .
        cbdc_usermeta_search_clause($search) .
        ' ORDER BY ' .
        $orderby_sql .
        ' ' .
        $order_sql .
        $wpdb->prepare(' LIMIT %d OFFSET %d', max(1, (int) $limit), max(0, (int) $offset));

    $results = $wpdb->get_results($sql, ARRAY_A);

    return is_array($results) ? $results : [];
}

function cbdc_usermeta_fetch_page_by_ids($limit, $offset, $orderby, $order, array $umeta_ids, $search = '')
{
    if (empty($umeta_ids)) {
        return [];
    }

    global $wpdb;

    $umeta_ids = array_values(array_unique(array_filter(array_map('intval', $umeta_ids))));
    $umeta_ids = cbdc_usermeta_cap_key_list($umeta_ids);
    $placeholders = implode(',', array_fill(0, count($umeta_ids), '%d'));

    list($orderby_sql, $order_sql) = cbdc_usermeta_resolve_orderby($orderby, $order);

    $sql =
        $wpdb->prepare('SELECT ' . cbdc_usermeta_select_columns() . ' FROM ' . $wpdb->usermeta . ' um WHERE um.umeta_id IN (' . $placeholders . ')', $umeta_ids) .
        cbdc_usermeta_search_clause($search) .
        ' ORDER BY ' .
        $orderby_sql .
        ' ' .
        $order_sql .
        $wpdb->prepare(' LIMIT %d OFFSET %d', max(1, (int) $limit), max(0, (int) $offset));

    $results = $wpdb->get_results($sql, ARRAY_A);

    return is_array($results) ? $results : [];
}

function cbdc_usermeta_enrich_rows(array $raw_rows, $orphaned_id_map = null)
{
    if (empty($raw_rows)) {
        return [];
    }

    if (null === $orphaned_id_map) {
        $orphaned_id_map = cbdc_usermeta_orphan_map_for_ids(
            array_map(static function ($row) {
                return isset($row['umeta_id']) ? (int) $row['umeta_id'] : 0;
            }, $raw_rows)
        );
    }

    $orphaned_id_map = (array) $orphaned_id_map;
    $enriched = [];

    foreach ($raw_rows as $row) {
        $meta_key = isset($row['meta_key']) ? (string) $row['meta_key'] : '';
        $umeta_id = isset($row['umeta_id']) ? (int) $row['umeta_id'] : 0;
        $user_id = isset($row['user_id']) ? (int) $row['user_id'] : 0;
        $val_len = isset($row['val_len']) ? (int) $row['val_len'] : 0;
        $raw_preview = isset($row['meta_preview']) ? (string) $row['meta_preview'] : '';

        if ('' === $meta_key || $umeta_id <= 0) {
            continue;
        }

        $oc = cbdc_usermeta_resolve_origin($meta_key);
        $preview = mb_strlen($raw_preview, 'UTF-8') > 80 ? mb_substr($raw_preview, 0, 80, 'UTF-8') . '…' : $raw_preview;

        $enriched[] = [
            'umeta_id' => $umeta_id,
            'user_id' => $user_id,
            'meta_key' => $meta_key,
            'value' => $preview,
            'size_bytes' => $val_len,
            'origin' => $oc['origin'],
            'pattern' => $oc['pattern'],
            'origins_matched' => $oc['origins_matched'],
            'patterns_matched' => $oc['patterns_matched'],
            'installed' => $oc['installed'],
            'orphaned' => isset($orphaned_id_map[$umeta_id]) ? 1 : 0,
            'protected' => cbdc_is_protected_usermeta_key($meta_key) ? 1 : 0,
            'site_id' => cbdc_usermeta_attribute_site($meta_key),
        ];
    }

    return $enriched;
}

function cbdc_get_usermeta_summary()
{
    $cached = cbdc_usermeta_cache_get('summary');

    if (false !== $cached && is_array($cached) && isset($cached['orphaned'])) {
        return $cached;
    }

    $total = cbdc_usermeta_count_raw();
    $orphaned = cbdc_usermeta_count_orphans('');

    $summary = [
        'total' => $total,
        'count' => $total,
        'orphaned' => $orphaned,
    ];

    cbdc_usermeta_cache_set('summary', $summary);

    return $summary;
}

function cbdc_get_usermeta_count()
{
    $s = cbdc_get_usermeta_summary();
    return isset($s['total']) ? (int) $s['total'] : 0;
}

function cbdc_get_usermeta_info()
{
    $total = cbdc_usermeta_count_raw();
    $offset = 0;
    $all = [];

    while ($offset < $total) {
        $raw = cbdc_usermeta_fetch_page(CBDC_USERMETA_DB_CHUNK, $offset, 'umeta_id', 'asc', '');

        if (empty($raw)) {
            break;
        }

        foreach (cbdc_usermeta_enrich_rows($raw) as $row) {
            $all[] = $row;
        }

        $offset += CBDC_USERMETA_DB_CHUNK;
    }

    return $all;
}

function cbdc_usermeta_collect_user_ids(array $umeta_ids)
{
    if (empty($umeta_ids)) {
        return [];
    }

    global $wpdb;

    $user_ids = [];

    foreach (array_chunk($umeta_ids, max(1, (int) CBDC_USERMETA_KEYS_CHUNK)) as $chunk) {
        $placeholders = implode(',', array_fill(0, count($chunk), '%d'));
        $sql = $wpdb->prepare('SELECT DISTINCT user_id FROM ' . $wpdb->usermeta . ' WHERE umeta_id IN (' . $placeholders . ')', $chunk);

        foreach ((array) $wpdb->get_col($sql) as $uid) {
            $user_ids[(int) $uid] = true;
        }
    }

    return array_keys($user_ids);
}

function cbdc_usermeta_filter_protected_ids(array $umeta_ids)
{
    if (empty($umeta_ids)) {
        return [];
    }

    global $wpdb;

    $allowed = [];
    $blocked = 0;

    foreach (array_chunk($umeta_ids, max(1, (int) CBDC_USERMETA_KEYS_CHUNK)) as $chunk) {
        $placeholders = implode(',', array_fill(0, count($chunk), '%d'));
        $sql = $wpdb->prepare(
            'SELECT um.umeta_id, um.meta_key, u.ID AS owner FROM ' . $wpdb->usermeta . ' um LEFT JOIN ' . $wpdb->users . ' u ON u.ID = um.user_id WHERE um.umeta_id IN (' . $placeholders . ')',
            $chunk
        );

        foreach ((array) $wpdb->get_results($sql, ARRAY_A) as $row) {
            $umeta_id = isset($row['umeta_id']) ? (int) $row['umeta_id'] : 0;

            if ($umeta_id <= 0) {
                continue;
            }

            $is_orphan = !isset($row['owner']) || null === $row['owner'];

            if (!$is_orphan && cbdc_is_protected_usermeta_key(isset($row['meta_key']) ? $row['meta_key'] : '')) {
                $blocked++;
                cbdc_usermeta_log(sprintf('protected usermeta row skipped: %s (umeta_id %d)', isset($row['meta_key']) ? $row['meta_key'] : '', $umeta_id));
                continue;
            }

            $allowed[] = $umeta_id;
        }
    }

    if ($blocked > 0) {
        cbdc_usermeta_state('protected', (int) cbdc_usermeta_state('protected') + $blocked);
    }

    return $allowed;
}

function cbdc_delete_usermeta_by_ids($umeta_ids_or_rows)
{
    if (empty($umeta_ids_or_rows)) {
        return 0;
    }

    $ids = [];

    foreach ((array) $umeta_ids_or_rows as $item) {
        $ids[] = is_array($item) && isset($item['umeta_id']) ? (int) $item['umeta_id'] : (int) $item;
    }

    $ids = array_values(array_unique(array_filter($ids)));

    if (empty($ids)) {
        return 0;
    }

    $ids = cbdc_usermeta_filter_protected_ids($ids);

    if (empty($ids)) {
        return 0;
    }

    $max = (int) apply_filters('cbdc_usermeta_max_ids_per_operation', CBDC_USERMETA_MAX_IDS_PER_OPERATION);

    if ($max > 0 && count($ids) > $max) {
        cbdc_usermeta_state('skipped', count($ids) - $max);
        cbdc_usermeta_log(sprintf('operation capped: %d of %d rows skipped', count($ids) - $max, count($ids)));
        $ids = array_slice($ids, 0, $max);
    } else {
        cbdc_usermeta_state('skipped', 0);
    }

    $user_ids = cbdc_usermeta_collect_user_ids($ids);

    global $wpdb;

    $batch = max(1, (int) apply_filters('cbdc_usermeta_delete_batch', CBDC_USERMETA_DELETE_BATCH));
    $delay = max(0, (int) apply_filters('cbdc_usermeta_batch_delay', CBDC_USERMETA_BATCH_DELAY));
    $chunks = array_chunk($ids, $batch);
    $last = count($chunks) - 1;
    $deleted = 0;

    foreach ($chunks as $position => $chunk) {
        $placeholders = implode(',', array_fill(0, count($chunk), '%d'));
        $res = $wpdb->query($wpdb->prepare('DELETE FROM ' . $wpdb->usermeta . ' WHERE umeta_id IN (' . $placeholders . ')', $chunk));

        if (false !== $res) {
            $deleted += (int) $res;
        }

        if ($delay > 0 && $position < $last) {
            sleep($delay);
        }
    }

    if ($deleted > 0) {
        foreach ($user_ids as $user_id) {
            wp_cache_delete((int) $user_id, 'user_meta');

            if (function_exists('clean_user_cache')) {
                clean_user_cache((int) $user_id);
            }
        }

        cbdc_flush_usermeta_cache();
    }

    return $deleted;
}

function cbdc_usermeta_notice_map()
{
    return [
        'protected_usermeta' => ['notice notice-error', __('That row belongs to a WordPress core user field and cannot be deleted while the user still exists.', 'codingbunny-database-cleaner')],
    ];
}

function cbdc_usermeta_admin_notices()
{
    if (!current_user_can(is_multisite() ? 'manage_network' : 'manage_options')) {
        return;
    }

    $notice = isset($_GET['cbdc_usermeta_notice']) ? sanitize_key(wp_unslash($_GET['cbdc_usermeta_notice'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
    $skipped = isset($_GET['cbdc_usermeta_skipped']) ? absint(wp_unslash($_GET['cbdc_usermeta_skipped'])) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
    $protected = isset($_GET['cbdc_usermeta_protected']) ? absint(wp_unslash($_GET['cbdc_usermeta_protected'])) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended

    $map = cbdc_usermeta_notice_map();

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
            _n('%s row was skipped because it is a protected core user field.', '%s rows were skipped because they are protected core user fields.', $protected, 'codingbunny-database-cleaner'),
            number_format_i18n($protected)
        );
    }

    if (!empty($parts)) {
        echo '<div class="notice notice-warning is-dismissible"><p>' . esc_html(implode(' ', $parts)) . '</p></div>';
    }
}

if (is_admin()) {
    add_action('admin_notices', 'cbdc_usermeta_admin_notices');
}

trait CBDC_Admin_Usermeta
{
    protected function get_usermeta_capability()
    {
        return is_multisite() ? 'manage_network' : 'manage_options';
    }

    protected function require_usermeta_capability()
    {
        if (!current_user_can($this->get_usermeta_capability())) {
            wp_die(esc_html__('Access denied.', 'codingbunny-database-cleaner'));
        }
    }

    protected function get_usermeta_action_url($action, array $extra = [])
    {
        return add_query_arg(array_merge(['action' => $action], $extra), admin_url('admin-post.php'));
    }

    protected function resolve_usermeta_origins(array $row)
    {
        $origins = isset($row['origins_matched']) ? (array) $row['origins_matched'] : [];

        if (empty($origins) && isset($row['origin'])) {
            $origins = [(string) $row['origin']];
        }

        return array_values(array_unique(array_filter($origins)));
    }

    protected function is_any_usermeta_origin_installed(array $origins, array $row)
    {
        if (isset($row['installed'])) {
            return (bool) $row['installed'];
        }

        if (!function_exists('cbdc_is_origin_installed')) {
            return false;
        }

        $key = isset($row['meta_key']) ? (string) $row['meta_key'] : '';

        foreach ($origins as $o) {
            if (cbdc_is_origin_installed($o, ['needle' => $key, 'type' => 'usermeta', 'origins_matched' => $origins])) {
                return true;
            }
        }

        return false;
    }

    protected function is_usermeta_origin_unknown(array $origins)
    {
        return empty($origins) || (1 === count($origins) && 'Unknown' === (string) $origins[0]);
    }

    protected function is_usermeta_row_orphaned(array $row)
    {
        return !empty($row['orphaned']);
    }

    protected function is_usermeta_row_protected(array $row)
    {
        if (isset($row['protected'])) {
            return (bool) $row['protected'];
        }

        return cbdc_is_protected_usermeta_key(isset($row['meta_key']) ? $row['meta_key'] : '');
    }

    protected function is_usermeta_deletable_row(array $origins, array $row)
    {
        if ($this->is_usermeta_row_orphaned($row)) {
            return true;
        }

        $meta_key = isset($row['meta_key']) ? (string) $row['meta_key'] : '';

        if ('' === $meta_key || $this->is_usermeta_row_protected($row)) {
            return false;
        }

        if (function_exists('cbdc_is_force_deletable') && cbdc_is_force_deletable($meta_key, 'usermeta')) {
            return true;
        }

        if ($this->is_any_usermeta_origin_installed($origins, $row)) {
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

    protected function get_usermeta_tab_counts($search = '', $site_id_filter = 'all')
    {
        $search = sanitize_text_field((string) $search);
        $cache_suffix = 'tabcounts_' . (string) $site_id_filter . '_' . md5($search);
        $cached = cbdc_usermeta_cache_get($cache_suffix);

        if (false !== $cached && is_array($cached)) {
            return $cached;
        }

        $buckets = cbdc_usermeta_classify_keys($search);

        if ('all' === (string) $site_id_filter) {
            $counts = [
                'all' => cbdc_usermeta_count_filtered($search),
                'used' => cbdc_usermeta_count_by_keys($buckets['used'], $search),
                'not-used' => cbdc_usermeta_count_by_keys($buckets['not-used'], $search),
                'unknown' => cbdc_usermeta_count_by_keys($buckets['unknown'], $search),
                'orphaned' => cbdc_usermeta_count_orphans($search),
            ];
        } else {
            $site_id = absint($site_id_filter);
            $site_keys = cbdc_usermeta_get_keys_for_site($site_id, $search);

            $counts = [
                'all' => cbdc_usermeta_count_by_keys($site_keys, $search),
                'used' => cbdc_usermeta_count_by_keys(array_values(array_intersect($buckets['used'], $site_keys)), $search),
                'not-used' => cbdc_usermeta_count_by_keys(array_values(array_intersect($buckets['not-used'], $site_keys)), $search),
                'unknown' => cbdc_usermeta_count_by_keys(array_values(array_intersect($buckets['unknown'], $site_keys)), $search),
                'orphaned' => cbdc_usermeta_count_orphans_for_site($site_id, $search),
            ];
        }

        cbdc_usermeta_cache_set($cache_suffix, $counts);

        return $counts;
    }

    protected function get_enhanced_usermeta_count()
    {
        return cbdc_usermeta_count_enhanced();
    }

    protected function get_unused_usermeta_count()
    {
        $counts = $this->get_usermeta_tab_counts('', 'all');
        return isset($counts['not-used']) ? (int) $counts['not-used'] : 0;
    }

    protected function get_orphaned_usermeta_count()
    {
        return cbdc_usermeta_count_orphans('');
    }

    protected function get_usermeta_collect_limit()
    {
        $max = (int) apply_filters('cbdc_usermeta_max_ids_per_operation', CBDC_USERMETA_MAX_IDS_PER_OPERATION);
        return $max > 0 ? $max : PHP_INT_MAX;
    }

    protected function collect_deletable_unused_usermeta()
    {
        $buckets = cbdc_usermeta_classify_keys('');
        $meta_keys = $buckets['not-used'];

        if (empty($meta_keys)) {
            return [];
        }

        $limit = $this->get_usermeta_collect_limit();
        $total = cbdc_usermeta_count_by_keys($meta_keys);
        $result = [];
        $offset = 0;

        while ($offset < $total && count($result) < $limit) {
            $raw = cbdc_usermeta_fetch_page_by_keys(CBDC_USERMETA_DB_CHUNK, $offset, 'umeta_id', 'asc', $meta_keys);

            if (empty($raw)) {
                break;
            }

            foreach (cbdc_usermeta_enrich_rows($raw) as $row) {
                if (count($result) >= $limit) {
                    break;
                }

                if ($this->is_usermeta_deletable_row($this->resolve_usermeta_origins($row), $row)) {
                    $result[] = $row;
                }
            }

            $offset += CBDC_USERMETA_DB_CHUNK;
        }

        return $result;
    }

    protected function collect_deletable_orphaned_usermeta()
    {
        $total = cbdc_usermeta_count_orphans('');

        if ($total <= 0) {
            return [];
        }

        $limit = $this->get_usermeta_collect_limit();
        $result = [];
        $offset = 0;

        while ($offset < $total && count($result) < $limit) {
            $raw = cbdc_usermeta_fetch_orphan_page(CBDC_USERMETA_DB_CHUNK, $offset, 'umeta_id', 'asc', '');

            if (empty($raw)) {
                break;
            }

            $map = [];
            foreach ($raw as $row) {
                $map[(int) $row['umeta_id']] = true;
            }

            foreach (cbdc_usermeta_enrich_rows($raw, $map) as $row) {
                if (count($result) >= $limit) {
                    break;
                }

                $result[] = $row;
            }

            $offset += CBDC_USERMETA_DB_CHUNK;
        }

        return $result;
    }

    protected function filter_deletable_usermeta_ids(array $items)
    {
        if (empty($items)) {
            return [];
        }

        $requested_ids = [];

        foreach ($items as $item) {
            $id = is_array($item) && isset($item['umeta_id']) ? (int) $item['umeta_id'] : (int) $item;

            if ($id > 0) {
                $requested_ids[$id] = true;
            }
        }

        $requested_ids = array_keys($requested_ids);

        if (empty($requested_ids)) {
            return [];
        }

        $allowed = [];

        foreach (array_chunk($requested_ids, CBDC_USERMETA_DB_CHUNK) as $chunk) {
            $raw = cbdc_usermeta_fetch_page_by_ids(count($chunk), 0, 'umeta_id', 'asc', $chunk);

            foreach (cbdc_usermeta_enrich_rows($raw) as $row) {
                if ($this->is_usermeta_deletable_row($this->resolve_usermeta_origins($row), $row)) {
                    $allowed[] = [
                        'umeta_id' => (int) $row['umeta_id'],
                        'site_id' => (int) $row['site_id'],
                    ];
                }
            }
        }

        return $allowed;
    }

    protected function find_usermeta_row($umeta_id, $site_id = null)
    {
        $umeta_id = (int) $umeta_id;

        if ($umeta_id <= 0) {
            return false;
        }

        $raw = cbdc_usermeta_fetch_page_by_ids(1, 0, 'umeta_id', 'asc', [$umeta_id]);

        if (empty($raw)) {
            return false;
        }

        $enriched = cbdc_usermeta_enrich_rows($raw);

        if (empty($enriched)) {
            return false;
        }

        $found = $enriched[0];

        if (null !== $site_id && '' !== (string) $site_id && (int) $found['site_id'] !== (int) $site_id) {
            return false;
        }

        return $found;
    }

    protected function get_site_filter_options_usermeta()
    {
        if (!is_multisite()) {
            return [];
        }

        $allowed = cbdc_get_usermeta_site_ids();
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

    protected function enqueue_usermeta_inline_script()
    {
        if (wp_script_is('cbdc-usermeta-screen', 'enqueued')) {
            return;
        }

        wp_register_script('cbdc-usermeta-screen', false, [], CBDC_PLUGIN_VERSION, true);
        wp_enqueue_script('cbdc-usermeta-screen');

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
        var screen = document.querySelector(".cbdc-usermeta-screen");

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

        var siteFilter = document.getElementById("cbdc-site-filter-usermeta");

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

        wp_add_inline_script('cbdc-usermeta-screen', $script);
    }

    protected function print_usermeta_hidden_forms()
    {
        $post_url = esc_url(admin_url('admin-post.php'));

        echo '<form method="post" action="' . $post_url . '" id="cbdc-form-usermeta-bulk" style="display:none;">'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
        echo '<input type="hidden" name="action" value="cbdc_delete_usermeta_bulk" />';
        wp_nonce_field('cbdc_delete_usermeta_bulk', 'cbdc_nonce_bulk');
        echo '</form>';

        echo '<form method="post" action="' . $post_url . '" id="cbdc-form-usermeta-single" style="display:none;">'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
        wp_nonce_field('cbdc_delete_usermeta_single', 'cbdc_nonce');
        echo '</form>';
    }

    protected function get_usermeta_page_rows($filter, $search, $orderby, $order, $offset, $per_page, $site_keys, $site_id_filter)
    {
        if ('orphaned' === $filter) {
            if (null !== $site_keys) {
                $orphaned_ids = cbdc_usermeta_get_orphaned_ids_for_site(absint($site_id_filter), $search);
                $slice = array_slice($orphaned_ids, max(0, (int) $offset), max(1, (int) $per_page));
                $raw = cbdc_usermeta_fetch_page_by_ids($per_page, 0, $orderby, $order, $slice, $search);
            } else {
                $raw = cbdc_usermeta_fetch_orphan_page($per_page, $offset, $orderby, $order, $search);
            }

            $map = [];
            foreach ($raw as $row) {
                $map[(int) $row['umeta_id']] = true;
            }

            return cbdc_usermeta_enrich_rows($raw, $map);
        }

        if (in_array($filter, ['used', 'not-used', 'unknown'], true)) {
            $buckets = cbdc_usermeta_classify_keys($search);
            $meta_keys = $buckets[$filter];

            if (null !== $site_keys) {
                $meta_keys = array_values(array_intersect($meta_keys, $site_keys));
            }

            $raw = cbdc_usermeta_fetch_page_by_keys($per_page, $offset, $orderby, $order, $meta_keys, $search);
        } elseif (null !== $site_keys) {
            $raw = cbdc_usermeta_fetch_page_by_keys($per_page, $offset, $orderby, $order, $site_keys, $search);
        } else {
            $raw = cbdc_usermeta_fetch_page($per_page, $offset, $orderby, $order, $search);
        }

        return cbdc_usermeta_enrich_rows($raw);
    }

    protected function render_usermeta_page($orderby = '', $order = '', $paged = 0, $filter = '')
    {
        $this->require_usermeta_capability();

        $sortable_cols = ['meta_key', 'user_id', 'size_bytes'];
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
        $per_page = max(1, (int) apply_filters('cbdc_usermeta_per_page', CBDC_USERMETA_PER_PAGE_DEFAULT));

        $site_opts = $this->get_site_filter_options_usermeta();

        if ('all' !== $site_id_filter) {
            $candidate = absint($site_id_filter);
            $site_id_filter = $candidate > 0 && isset($site_opts[$candidate]) ? (string) $candidate : 'all';
        }

        $site_filter_active = is_multisite() && 'all' !== $site_id_filter;
        $site_keys = $site_filter_active ? cbdc_usermeta_get_keys_for_site(absint($site_id_filter), $search) : null;

        $counts = $this->get_usermeta_tab_counts($search, $site_filter_active ? absint($site_id_filter) : 'all');
        $total_rows = isset($counts[$filter]) ? (int) $counts[$filter] : 0;
        $pages = max(1, (int) ceil($total_rows / $per_page));
        $paged = min($paged, $pages);
        $offset = ($paged - 1) * $per_page;

        $page_rows = $this->get_usermeta_page_rows($filter, $search, $orderby, $order, $offset, $per_page, $site_keys, $site_id_filter);

        $count_unused = $this->get_unused_usermeta_count();
        $count_orphaned = $this->get_orphaned_usermeta_count();
        $count_enhanced = $this->get_enhanced_usermeta_count();

        $this->enqueue_usermeta_inline_script();

        echo '<div class="cbdc-usermeta-screen">';

        echo '<details class="cbdc-info">';
        echo '<summary class="cbdc-info__summary">';
        echo esc_html__('About User Meta', 'codingbunny-database-cleaner');
        echo '</summary>';
        echo '<div class="cbdc-info__content">';
        echo '<h4>' . esc_html__('What is User Meta?', 'codingbunny-database-cleaner') . '</h4>';
        echo '<p>' .
            esc_html__(
                'WordPress stores core user profile details in one place, but uses user meta to hold all additional information. Saved in the wp_usermeta table, this includes everything from custom avatar paths and billing addresses for WooCommerce, to specific plugin permissions and dashboard display preferences.',
                'codingbunny-database-cleaner'
            ) .
            '</p>';
        echo '<h4>' . esc_html__('How does it impact your database?', 'codingbunny-database-cleaner') . '</h4>';
        echo '<p>' .
            esc_html__(
                "Whenever you delete users or uninstall membership and e-commerce plugins, their custom metadata fields aren't always purged alongside them. This results in hundreds of orphaned rows in your wp_usermeta table. A cluttered user metadata table slows down user authentication, profile loading, and backend administrative tasks.",
                'codingbunny-database-cleaner'
            ) .
            '</p>';
        echo '</div>';
        echo '</details>';

        $this->render_tab_summary_notice('usermeta');

        $filter_options = [
            'all' => __('All user meta', 'codingbunny-database-cleaner'),
            'not-used' => __('Unused user meta', 'codingbunny-database-cleaner'),
            'orphaned' => __('Orphaned user meta', 'codingbunny-database-cleaner'),
            'unknown' => __('Unknown origin', 'codingbunny-database-cleaner'),
        ];

        $redirect_base = add_query_arg(
            array_filter([
                'page' => 'codingbunny-database-cleaner',
                'tab' => 'usermeta',
                'orderby' => $orderby,
                'order' => $order,
                'paged' => 1,
                'cbdc_search' => '' !== $search ? $search : null,
                'cbdc_site_id' => $site_filter_active ? $site_id_filter : null,
            ]),
            admin_url('admin.php')
        );

        $site_redirect_base = add_query_arg(
            array_filter([
                'page' => 'codingbunny-database-cleaner',
                'tab' => 'usermeta',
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
        echo '<span>' . esc_html__('Filter User Meta', 'codingbunny-database-cleaner') . '</span>';
        echo '<select id="cbdc-as-status-filter" data-redirect-base="' . esc_attr($redirect_base) . '">';
        foreach ($filter_options as $val => $label) {
            $count = isset($counts[$val]) ? (int) $counts[$val] : 0;
            echo '<option value="' . esc_attr($val) . '"' . selected($filter, $val, false) . '>' . esc_html($label) . ' (' . esc_html(number_format_i18n($count)) . ')</option>';
        }
        echo '</select>';
        echo '</label>';

        echo '<label class="cbdc-toolbar-label" style="display:flex;flex-direction:column;gap:4px;">';
        echo '<span>' . esc_html__('Search User Meta', 'codingbunny-database-cleaner') . '</span>';
        echo '<input type="search" id="cbdc-search-input" class="cbdc-search-input" value="' . esc_attr($search) . '" placeholder="' . esc_attr__('Search by meta key…', 'codingbunny-database-cleaner') . '" autocomplete="off" />';
        echo '</label>';

        if (!empty($site_opts)) {
            echo '<label class="cbdc-toolbar-label" style="display:flex;flex-direction:column;gap:4px;">';
            echo '<span>' . esc_html__('Filter by site:', 'codingbunny-database-cleaner') . '</span>';
            echo '<select id="cbdc-site-filter-usermeta" data-cbdc-redirect-base="' . esc_attr($site_redirect_base) . '">';
            echo '<option value="all"' . selected($site_id_filter, 'all', false) . '>' . esc_html__('All sites', 'codingbunny-database-cleaner') . '</option>';
            foreach ($site_opts as $sid => $label) {
                echo '<option value="' . esc_attr((string) $sid) . '"' . selected((string) $site_id_filter, (string) $sid, false) . '>' . esc_html($label) . '</option>';
            }
            echo '</select>';
            echo '</label>';
        }

        echo '<label class="cbdc-toolbar-label" style="display:flex;flex-direction:column;gap:4px;margin-left:auto;">';
        echo '<span>' . esc_html__('Auto Clean', 'codingbunny-database-cleaner') . '</span>';
        cbdc_auto_clean_render_select('usermeta');
        echo '</label>';
        echo '</div>';

        $this->print_usermeta_hidden_forms();

        echo '<div class="cbdc-top-actions-pagination-wrapper" style="display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;margin-bottom:1em;">';
        echo '<div style="display:flex;flex-wrap:wrap;align-items:center;gap:8px;">';

        printf(
            '<button type="submit" id="cbdc-bulk-delete-selected-usermeta" form="cbdc-form-usermeta-bulk" name="cbdc-bulk-action" value="delete_selected" class="button button-small button-link-delete" title="%1$s" disabled data-cbdc-confirm="%2$s"><span class="dashicons dashicons-trash" aria-hidden="true"></span> %3$s <span id="cbdc-bulk-selected-usermeta-count" class="cbdc-bulk-selected-count" style="margin-left:2px;display:none;"></span></button>',
            esc_attr__('Delete selected user meta', 'codingbunny-database-cleaner'),
            esc_attr__('Are you sure you want to delete the selected user meta?', 'codingbunny-database-cleaner'),
            esc_html__('Delete selected user meta', 'codingbunny-database-cleaner')
        );

        printf(
            '<button type="submit" form="cbdc-form-usermeta-bulk" name="cbdc-bulk-action" value="delete_enhanced" class="button button-small button-link-delete"%1$s%2$s><span class="dashicons dashicons-trash" aria-hidden="true"></span> %3$s</button>',
            $count_enhanced > 0 ? '' : ' disabled',
            $count_enhanced > 0 ? ' data-cbdc-confirm="' . esc_attr__('Delete all user meta? This will delete all unused and orphaned user meta. This action cannot be undone.', 'codingbunny-database-cleaner') . '"' : '',
            esc_html(
                sprintf(
                    /* translators: %d: Number of unused and orphaned user meta rows */
                    __('Delete unused & orphaned user meta (%d)', 'codingbunny-database-cleaner'),
                    $count_enhanced
                )
            )
        );

        echo '</div>';
        echo '<div class="cbdc-top-pagination-right" style="margin-left:auto;">';
        $this->print_pagination($paged, $pages, 'usermeta', $orderby, $order, $filter);
        echo '</div>';
        echo '</div>';

        $colspan = is_multisite() ? 8 : 7;

        echo '<table class="widefat cbdc-table" cellspacing="0"><thead><tr>';
        $this->print_bulk_checkbox_column_header('cbdc-bulk-check-all-usermeta');
        $this->print_sortable_header('meta_key', __('Meta key', 'codingbunny-database-cleaner'), $orderby, $order, 'usermeta', $filter);
        $this->print_sortable_header('size_bytes', __('Size', 'codingbunny-database-cleaner'), $orderby, $order, 'usermeta', $filter);
        $this->print_sortable_header('user_id', __('User ID', 'codingbunny-database-cleaner'), $orderby, $order, 'usermeta', $filter);
        echo '<th>' . esc_html__('Origin', 'codingbunny-database-cleaner') . '</th>';
        echo '<th>' . esc_html__('Status', 'codingbunny-database-cleaner') . '</th>';
        if (is_multisite()) {
            echo '<th>' . esc_html__('Site', 'codingbunny-database-cleaner') . '</th>';
        }
        echo '<th>' . esc_html__('Actions', 'codingbunny-database-cleaner') . '</th>';
        echo '</tr></thead><tbody>';

        if (empty($page_rows)) {
            echo '<tr><td colspan="' . esc_attr($colspan) . '">' . esc_html__('No user meta found.', 'codingbunny-database-cleaner') . '</td></tr>';
        } else {
            foreach ($page_rows as $row) {
                $this->render_usermeta_row($row);
            }
        }

        echo '</tbody></table>';

        echo '<div class="cbdc-bottom-pagination" style="margin-top:0.5em;text-align:right;">';
        $this->print_pagination($paged, $pages, 'usermeta', $orderby, $order, $filter);
        echo '</div>';

        echo '</div>';
    }

    protected function render_usermeta_row(array $row)
    {
        $umeta_id = isset($row['umeta_id']) ? (int) $row['umeta_id'] : 0;
        $meta_key = isset($row['meta_key']) ? (string) $row['meta_key'] : '';
        $size_bytes = isset($row['size_bytes']) ? (int) $row['size_bytes'] : 0;
        $user_id = isset($row['user_id']) ? (int) $row['user_id'] : 0;
        $site_id = isset($row['site_id']) ? (int) $row['site_id'] : (function_exists('get_main_site_id') ? (int) get_main_site_id() : 1);
        $is_orphaned = $this->is_usermeta_row_orphaned($row);
        $origins = $this->resolve_usermeta_origins($row);
        $is_deletable = $this->is_usermeta_deletable_row($origins, $row);

        $allowed_kses = [
            'span' => ['class' => []],
            'br' => [],
        ];

        echo '<tr>';

        if ($is_deletable) {
            echo '<td style="text-align:center;"><input type="checkbox" class="cbdc-bulk-check-item-usermeta" name="items[]" value="' . esc_attr($site_id . '|' . $umeta_id) . '" form="cbdc-form-usermeta-bulk" /></td>';
        } else {
            echo '<td style="text-align:center;"></td>';
        }

        echo '<td class="cbdc-mono"><a href="#" class="cbdc-preview-trigger" data-entity="usermeta" data-key="' .
            esc_attr($meta_key) .
            '" data-id="' .
            esc_attr((string) $user_id) .
            '" data-site-id="' .
            esc_attr((string) $site_id) .
            '">' .
            esc_html($meta_key) .
            '</a></td>';

        echo '<td>' . esc_html(cbdc_format_size($size_bytes)) . '</td>';
        echo '<td>' . esc_html(number_format_i18n($user_id)) . '</td>';

        $origin_html_arr = [];

        if (empty($origins)) {
            $oclass = method_exists($this, 'get_origin_class') ? $this->get_origin_class('Unknown', false) : '';
            $origin_html_arr[] = '<span class="' . esc_attr($oclass) . '">' . esc_html__('Unknown', 'codingbunny-database-cleaner') . '</span>';
        } else {
            $any_installed = $this->is_any_usermeta_origin_installed($origins, $row);

            foreach ($origins as $o) {
                $o_label = (string) $o;
                $o_installed = $any_installed && function_exists('cbdc_is_origin_installed') ? cbdc_is_origin_installed($o, ['needle' => $meta_key, 'type' => 'usermeta', 'origins_matched' => $origins]) : false;
                $oclass = method_exists($this, 'get_origin_class') ? $this->get_origin_class($o_label, $o_installed) : '';
                $badge = $o_installed ? '<span class="cbdc-origin-badge-installed"></span>' : '<span class="cbdc-origin-badge-not-installed"></span>';
                $origin_html_arr[] = '<span class="' . esc_attr($oclass) . '">' . $badge . ' ' . esc_html($o_label) . '</span>';
            }
        }

        echo '<td>' . wp_kses(implode('<br/>', $origin_html_arr), $allowed_kses) . '</td>';

        echo '<td>';
        if ($is_orphaned) {
            echo '<span class="cbdc-status-badge cbdc-status-orphaned">' . esc_html__('Orphaned', 'codingbunny-database-cleaner') . '</span>';
        } elseif ($this->is_usermeta_row_protected($row)) {
            echo '<span class="cbdc-status-badge cbdc-status-used">' . esc_html__('Core field', 'codingbunny-database-cleaner') . '</span>';
        } elseif (!empty($row['installed'])) {
            echo '<span class="cbdc-status-badge cbdc-status-used">' . esc_html__('In use', 'codingbunny-database-cleaner') . '</span>';
        } elseif ($this->is_usermeta_origin_unknown($origins)) {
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
                '<button type="submit" form="cbdc-form-usermeta-single" formaction="%1$s" class="button button-small button-link-delete" data-cbdc-confirm="%2$s"><span class="dashicons dashicons-trash" aria-hidden="true"></span> %3$s</button>',
                esc_url($this->get_usermeta_action_url('cbdc_delete_usermeta_single', ['umeta_id' => $umeta_id, 'site_id' => $site_id])),
                esc_attr__('Delete this meta row?', 'codingbunny-database-cleaner'),
                esc_html__('Delete', 'codingbunny-database-cleaner')
            );
        } else {
            echo '<button type="button" class="button button-small button-link-delete" disabled><span class="dashicons dashicons-trash" aria-hidden="true"></span> ' . esc_html__('Delete', 'codingbunny-database-cleaner') . '</button>';
        }

        echo '</div></td>';
        echo '</tr>';
    }

    protected function redirect_usermeta_result($notice, $usermeta_notice = '')
    {
        $args = ['page' => 'codingbunny-database-cleaner', 'tab' => 'usermeta'];

        if ('' !== $notice) {
            $args['cbdc_notice'] = $notice;
        }

        if ('' !== $usermeta_notice) {
            $args['cbdc_usermeta_notice'] = $usermeta_notice;
        }

        $skipped = (int) cbdc_usermeta_state('skipped');
        $protected = (int) cbdc_usermeta_state('protected');

        if ($skipped > 0) {
            $args['cbdc_usermeta_skipped'] = $skipped;
        }

        if ($protected > 0) {
            $args['cbdc_usermeta_protected'] = $protected;
        }

        wp_safe_redirect(add_query_arg($args, admin_url('admin.php')));
        exit();
    }

    protected function redirect_usermeta_invalid()
    {
        wp_safe_redirect($this->get_admin_redirect_url('usermeta', 'invalid_request'));
        exit();
    }

    protected function parse_posted_usermeta_items()
    {
        $items_raw = isset($_POST['items']) ? array_map('sanitize_text_field', array_map('wp_unslash', (array) $_POST['items'])) : []; // phpcs:ignore WordPress.Security.NonceVerification.Missing
        $items = [];

        foreach ($items_raw as $value) {
            $value = (string) $value;
            $separator = strpos($value, '|');

            if (false === $separator) {
                continue;
            }

            $umeta_id = absint(substr($value, $separator + 1));

            if ($umeta_id <= 0) {
                continue;
            }

            $items[] = [
                'umeta_id' => $umeta_id,
                'site_id' => absint(substr($value, 0, $separator)),
            ];
        }

        return $items;
    }

    public function handle_delete_usermeta_bulk()
    {
        $this->require_usermeta_capability();

        check_admin_referer('cbdc_delete_usermeta_bulk', 'cbdc_nonce_bulk');

        $allowed = ['delete_selected', 'delete_enhanced'];
        $bulk_action = isset($_POST['cbdc-bulk-action']) ? sanitize_text_field(wp_unslash($_POST['cbdc-bulk-action'])) : '';

        if (!in_array($bulk_action, $allowed, true)) {
            $this->redirect_usermeta_invalid();
        }

        if ('delete_enhanced' === $bulk_action) {
            $combined = array_merge($this->collect_deletable_unused_usermeta(), $this->collect_deletable_orphaned_usermeta());
            $seen = [];
            $to_delete = [];

            foreach ($combined as $row) {
                $id = (int) $row['umeta_id'];

                if ($id > 0 && !isset($seen[$id])) {
                    $seen[$id] = true;
                    $to_delete[] = ['umeta_id' => $id, 'site_id' => (int) $row['site_id']];
                }
            }
        } else {
            $to_delete = $this->filter_deletable_usermeta_ids($this->parse_posted_usermeta_items());
        }

        if (empty($to_delete)) {
            $this->redirect_usermeta_invalid();
        }

        cbdc_delete_usermeta_by_ids($to_delete);
        $this->flush_all_caches();

        $this->redirect_usermeta_result('usermeta_deleted');
    }

    public function handle_delete_usermeta_single()
    {
        $this->require_usermeta_capability();

        check_admin_referer('cbdc_delete_usermeta_single', 'cbdc_nonce');

        // phpcs:disable WordPress.Security.NonceVerification.Recommended
        $umeta_id = isset($_REQUEST['umeta_id']) ? absint(wp_unslash($_REQUEST['umeta_id'])) : 0;
        $site_id = isset($_REQUEST['site_id']) ? absint(wp_unslash($_REQUEST['site_id'])) : 0;
        // phpcs:enable WordPress.Security.NonceVerification.Recommended

        if ($umeta_id <= 0) {
            $this->redirect_usermeta_invalid();
        }

        $row = $this->find_usermeta_row($umeta_id, $site_id > 0 ? $site_id : null);

        if (!$row) {
            $this->redirect_usermeta_invalid();
        }

        if (!$this->is_usermeta_deletable_row($this->resolve_usermeta_origins($row), $row)) {
            $this->redirect_usermeta_result('', 'protected_usermeta');
        }

        cbdc_delete_usermeta_by_ids([['umeta_id' => $umeta_id, 'site_id' => $site_id]]);
        $this->flush_all_caches();

        $this->redirect_usermeta_result('usermeta_deleted');
    }
}
