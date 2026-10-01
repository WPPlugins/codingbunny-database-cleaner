<?php
if (!defined('ABSPATH')) {
    exit();
}

defined('CBDC_REL_DB_CHUNK') || define('CBDC_REL_DB_CHUNK', 1000);
defined('CBDC_REL_CACHE_TTL') || define('CBDC_REL_CACHE_TTL', 10 * MINUTE_IN_SECONDS);
defined('CBDC_REL_CACHE_MAX_BYTES') || define('CBDC_REL_CACHE_MAX_BYTES', 4194304);
defined('CBDC_REL_DELETE_BATCH') || define('CBDC_REL_DELETE_BATCH', 200);
defined('CBDC_REL_BATCH_DELAY') || define('CBDC_REL_BATCH_DELAY', 0);
defined('CBDC_REL_MAX_IDS_PER_OPERATION') || define('CBDC_REL_MAX_IDS_PER_OPERATION', 10000);
defined('CBDC_REL_ORPHAN_PAIR_LIMIT') || define('CBDC_REL_ORPHAN_PAIR_LIMIT', 10000);
defined('CBDC_REL_TAX_CHUNK') || define('CBDC_REL_TAX_CHUNK', 500);
defined('CBDC_REL_MAX_TAX_IN_QUERY') || define('CBDC_REL_MAX_TAX_IN_QUERY', 2000);
defined('CBDC_REL_ROW_BYTES') || define('CBDC_REL_ROW_BYTES', 20);
defined('CBDC_ENABLE_DB_OPERATIONS_LOG') || define('CBDC_ENABLE_DB_OPERATIONS_LOG', false);
defined('CBDC_MULTISITE_MAX_SITES') || define('CBDC_MULTISITE_MAX_SITES', 200);
defined('CBDC_REL_CACHE_KEY_PREFIX') || define('CBDC_REL_CACHE_KEY_PREFIX', 'cbdc_termrel_');
defined('CBDC_REL_CACHE_VERSION_OPTION') || define('CBDC_REL_CACHE_VERSION_OPTION', 'cbdc_termrel_cache_version');
defined('CBDC_REL_PER_PAGE_DEFAULT') || define('CBDC_REL_PER_PAGE_DEFAULT', 50);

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

function cbdc_term_relationships_state($key, $value = null)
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

function cbdc_term_relationships_log($message)
{
    if (!CBDC_ENABLE_DB_OPERATIONS_LOG) {
        return;
    }

    error_log('[CBDC TermRel] ' . (string) $message); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
}

function cbdc_term_relationships_cache_version()
{
    $version = (int) get_site_option(CBDC_REL_CACHE_VERSION_OPTION, 1);
    return $version > 0 ? $version : 1;
}

function cbdc_term_relationships_bump_cache_version()
{
    update_site_option(CBDC_REL_CACHE_VERSION_OPTION, cbdc_term_relationships_cache_version() + 1);
}

function cbdc_term_relationships_cache_key()
{
    $version = function_exists('cbdc_get_patterns_version') ? (string) cbdc_get_patterns_version() : '0';
    return CBDC_REL_CACHE_KEY_PREFIX . md5($version . '|' . cbdc_term_relationships_cache_version() . '|' . implode(',', cbdc_term_relationships_excluded_taxonomies()) . '|' . implode(',', cbdc_term_relationships_excluded_prefixes()));
}

function cbdc_term_relationships_clean_list($values)
{
    $clean = [];

    foreach ((array) $values as $value) {
        $value = preg_replace('/[^A-Za-z0-9_\-]/', '', (string) $value);

        if ('' !== $value) {
            $clean[] = $value;
        }
    }

    $clean = array_values(array_unique($clean));
    sort($clean);

    return $clean;
}

function cbdc_term_relationships_excluded_taxonomies()
{
    return cbdc_term_relationships_clean_list(apply_filters('cbdc_term_relationships_excluded_taxonomies', []));
}

function cbdc_term_relationships_excluded_prefixes()
{
    return cbdc_term_relationships_clean_list(apply_filters('cbdc_term_relationships_excluded_taxonomy_prefixes', []));
}

function cbdc_term_relationships_taxonomy_excluded($taxonomy)
{
    $taxonomy = (string) $taxonomy;

    if ('' === $taxonomy) {
        return false;
    }

    if (in_array($taxonomy, cbdc_term_relationships_excluded_taxonomies(), true)) {
        return true;
    }

    foreach (cbdc_term_relationships_excluded_prefixes() as $prefix) {
        if (0 === strpos($taxonomy, $prefix)) {
            return true;
        }
    }

    return false;
}

function cbdc_term_relationships_exclusion()
{
    global $wpdb;

    $taxonomies = cbdc_term_relationships_excluded_taxonomies();
    $prefixes = cbdc_term_relationships_excluded_prefixes();

    if (empty($taxonomies) && empty($prefixes)) {
        return ['sql' => '', 'params' => []];
    }

    $parts = [];
    $params = [];

    if (!empty($taxonomies)) {
        $parts[] = 'tt.taxonomy NOT IN (' . implode(',', array_fill(0, count($taxonomies), '%s')) . ')';
        $params = array_merge($params, $taxonomies);
    }

    foreach ($prefixes as $prefix) {
        $parts[] = 'tt.taxonomy NOT LIKE %s';
        $params[] = $wpdb->esc_like($prefix) . '%';
    }

    return ['sql' => '( tt.taxonomy IS NULL OR ( ' . implode(' AND ', $parts) . ' ) )', 'params' => $params];
}

function cbdc_term_relationships_cache_id($suffix)
{
    return cbdc_term_relationships_cache_key() . '_' . sanitize_key((string) $suffix);
}

function cbdc_term_relationships_cache_get($suffix)
{
    $key = cbdc_term_relationships_cache_id($suffix);

    $data = wp_cache_get($key, 'cbdc');
    if (false !== $data) {
        return $data;
    }

    $data = CBDC_Cache_Bucket::get(CBDC_REL_CACHE_KEY_PREFIX, $key);
    if (false !== $data) {
        wp_cache_set($key, $data, 'cbdc', CBDC_REL_CACHE_TTL);
        return $data;
    }

    return false;
}

function cbdc_term_relationships_cache_set($suffix, $data, $ttl = null)
{
    $key = cbdc_term_relationships_cache_id($suffix);
    $ttl = null === $ttl ? (int) CBDC_REL_CACHE_TTL : (int) $ttl;

    wp_cache_set($key, $data, 'cbdc', $ttl);

    $max_bytes = (int) apply_filters('cbdc_rel_cache_max_bytes', CBDC_REL_CACHE_MAX_BYTES, $suffix);

    if ($max_bytes > 0 && strlen((string) maybe_serialize($data)) > $max_bytes) {
        cbdc_term_relationships_log(sprintf('payload "%s" exceeds %d bytes, persistent cache skipped', $suffix, $max_bytes));
        return;
    }

    CBDC_Cache_Bucket::set(CBDC_REL_CACHE_KEY_PREFIX, $key, $data, $ttl);
}

function cbdc_flush_term_relationships_cache()
{
    cbdc_term_relationships_bump_cache_version();
    CBDC_Cache_Bucket::flush(CBDC_REL_CACHE_KEY_PREFIX);

    if (function_exists('wp_cache_supports') && wp_cache_supports('flush_group')) {
        wp_cache_flush_group('cbdc');
    }
}

function cbdc_term_relationships_user_can_read_network()
{
    if (!is_multisite()) {
        return true;
    }

    if (!function_exists('is_user_logged_in') || !is_user_logged_in()) {
        return true;
    }

    return current_user_can('manage_network');
}

function cbdc_get_term_relationships_site_ids()
{
    if (!is_multisite()) {
        return [(int) get_current_blog_id()];
    }

    if (!cbdc_term_relationships_user_can_read_network()) {
        return [(int) get_current_blog_id()];
    }

    $cached = cbdc_term_relationships_cache_get('site_ids');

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

    cbdc_term_relationships_cache_set('site_ids', $site_ids, DAY_IN_SECONDS);

    return $site_ids;
}

function cbdc_term_relationships_resolve_site_id($site_id)
{
    $site_id = absint($site_id);

    if ($site_id <= 0) {
        return (int) get_current_blog_id();
    }

    if ($site_id === (int) get_current_blog_id()) {
        return $site_id;
    }

    return in_array($site_id, cbdc_get_term_relationships_site_ids(), true) ? $site_id : 0;
}

function cbdc_term_relationships_switch($site_id)
{
    if (!is_multisite()) {
        return false;
    }

    $site_id = absint($site_id);

    if ($site_id <= 0 || $site_id === (int) get_current_blog_id()) {
        return false;
    }

    switch_to_blog($site_id);

    return true;
}

function cbdc_term_relationships_restore($switched = true)
{
    if (is_multisite() && $switched) {
        restore_current_blog();
    }
}

function cbdc_term_relationships_site_is_verifiable($site_id)
{
    return (int) $site_id === (int) get_current_blog_id() || is_array(apply_filters('cbdc_term_relationships_registered_taxonomies', null, (int) $site_id));
}

function cbdc_term_relationships_registered_taxonomies($site_id)
{
    $site_id = (int) $site_id;
    $supplied = apply_filters('cbdc_term_relationships_registered_taxonomies', null, $site_id);

    if (is_array($supplied)) {
        return array_map('strval', $supplied);
    }

    if ($site_id !== (int) get_current_blog_id()) {
        return [];
    }

    return array_map('strval', array_keys((array) get_taxonomies([], 'names')));
}

function cbdc_term_relationships_post_backed_taxonomies($site_id)
{
    $site_id = (int) $site_id;
    $cache_suffix = 'postbacked_' . $site_id;
    $cached = cbdc_term_relationships_cache_get($cache_suffix);

    if (false !== $cached && is_array($cached)) {
        return $cached;
    }

    $taxonomies = [];

    if (cbdc_term_relationships_site_is_verifiable($site_id)) {
        foreach (cbdc_term_relationships_registered_taxonomies($site_id) as $taxonomy) {
            $tax_obj = function_exists('get_taxonomy') ? get_taxonomy($taxonomy) : false;

            if (!$tax_obj || empty($tax_obj->object_type)) {
                continue;
            }

            $all_posts = true;

            foreach ((array) $tax_obj->object_type as $object_type) {
                if (!function_exists('get_post_type_object') || !get_post_type_object($object_type)) {
                    $all_posts = false;
                    break;
                }
            }

            if ($all_posts) {
                $taxonomies[] = (string) $taxonomy;
            }
        }
    }

    $taxonomies = array_values(array_unique(array_filter($taxonomies)));

    cbdc_term_relationships_cache_set($cache_suffix, $taxonomies, HOUR_IN_SECONDS);

    return $taxonomies;
}

function cbdc_term_relationships_cap_list(array $items)
{
    $max = (int) apply_filters('cbdc_rel_max_tax_in_query', CBDC_REL_MAX_TAX_IN_QUERY);

    if ($max > 0 && count($items) > $max) {
        cbdc_term_relationships_log(sprintf('taxonomy list capped at %d of %d entries', $max, count($items)));
        return array_slice(array_values($items), 0, $max);
    }

    return array_values($items);
}

function cbdc_term_relationships_orphan_where($site_id)
{
    $parts = ['tt.term_taxonomy_id IS NULL'];
    $params = [];

    $post_backed = cbdc_term_relationships_cap_list(cbdc_term_relationships_post_backed_taxonomies($site_id));

    if (!empty($post_backed)) {
        $placeholders = implode(',', array_fill(0, count($post_backed), '%s'));
        $parts[] = '( tt.taxonomy IN (' . $placeholders . ') AND p.ID IS NULL )';
        $params = array_merge($params, array_map('strval', $post_backed));
    }

    $post_backed_where = '( ' . implode(' OR ', $parts) . ' )';
    $exclusion = cbdc_term_relationships_exclusion();

    if ('' !== $exclusion['sql']) {
        return ['sql' => '( ' . $post_backed_where . ' AND ' . $exclusion['sql'] . ' )', 'params' => array_merge($params, $exclusion['params'])];
    }

    return ['sql' => $post_backed_where, 'params' => $params];
}

function cbdc_resolve_taxonomy_origin($taxonomy)
{
    static $origin_cache = [];

    $taxonomy = (string) $taxonomy;
    $cache_key = '' !== $taxonomy ? $taxonomy : '__empty__';

    if (isset($origin_cache[$cache_key])) {
        return $origin_cache[$cache_key];
    }

    $tax_obj = '' !== $taxonomy && function_exists('get_taxonomy') ? get_taxonomy($taxonomy) : false;

    if (false === $tax_obj) {
        $origin = 'Unknown';
        $origins_matched = [];
        $patterns_matched = [];

        if ('' !== $taxonomy && function_exists('cbdc_guess_origin_details')) {
            $det = cbdc_guess_origin_details($taxonomy, 'term_relationship');
            $origins_matched = isset($det['origins']) ? (array) $det['origins'] : [];
            $patterns_matched = isset($det['patterns']) ? (array) $det['patterns'] : [];

            if (function_exists('cbdc_filter_active_origins')) {
                $origins_matched = cbdc_filter_active_origins($origins_matched, ['needle' => $taxonomy, 'type' => 'term_relationship']);
            }

            $origins_matched = array_values(array_unique(array_filter($origins_matched)));

            if (!empty($origins_matched)) {
                $origin = (string) $origins_matched[0];
            }
        }

        $installed = 0;

        if (function_exists('cbdc_is_origin_installed')) {
            foreach ($origins_matched as $om) {
                if (cbdc_is_origin_installed($om, ['needle' => $taxonomy, 'type' => 'term_relationship', 'origins_matched' => $origins_matched])) {
                    $installed = 1;
                    break;
                }
            }
        }

        $origin_cache[$cache_key] = [
            'origin' => $origin,
            'installed' => $installed,
            'origins_matched' => $origins_matched,
            'patterns_matched' => $patterns_matched,
            'registered' => 0,
        ];

        return $origin_cache[$cache_key];
    }

    if (!empty($tax_obj->_builtin)) {
        $origin_cache[$cache_key] = [
            'origin' => 'WordPress core',
            'installed' => 1,
            'origins_matched' => ['WordPress core'],
            'patterns_matched' => [],
            'registered' => 1,
        ];

        return $origin_cache[$cache_key];
    }

    $origin = 'Unknown';
    $origins_matched = [];
    $patterns_matched = [];

    if (function_exists('cbdc_guess_origin_details')) {
        $det = cbdc_guess_origin_details($taxonomy, 'term_relationship');
        $origins_matched = isset($det['origins']) ? (array) $det['origins'] : [];
        $patterns_matched = isset($det['patterns']) ? (array) $det['patterns'] : [];

        if (!empty($origins_matched)) {
            $origin = (string) $origins_matched[0];
        }
    }

    if ('Unknown' === $origin && !empty($tax_obj->object_type) && function_exists('cbdc_guess_origin_details')) {
        foreach ((array) $tax_obj->object_type as $post_type) {
            $pt_obj = function_exists('get_post_type_object') ? get_post_type_object($post_type) : false;

            if ($pt_obj && !empty($pt_obj->_builtin)) {
                $origin = 'WordPress core';
                $origins_matched = ['WordPress core'];
                $patterns_matched = [];
                break;
            }

            $pt_det = cbdc_guess_origin_details($post_type, 'post_type');
            $pt_origins = isset($pt_det['origins']) ? (array) $pt_det['origins'] : [];
            $pt_patterns = isset($pt_det['patterns']) ? (array) $pt_det['patterns'] : [];

            if (!empty($pt_origins)) {
                $origin = (string) $pt_origins[0];
                $origins_matched = $pt_origins;
                $patterns_matched = $pt_patterns;
                break;
            }
        }
    }

    $origin_cache[$cache_key] = [
        'origin' => $origin,
        'installed' => 1,
        'origins_matched' => $origins_matched,
        'patterns_matched' => $patterns_matched,
        'registered' => 1,
    ];

    return $origin_cache[$cache_key];
}

function cbdc_term_relationships_count_raw($site_id)
{
    $site_id = (int) $site_id;
    $cache_suffix = 'count_raw_' . $site_id;
    $cached = cbdc_term_relationships_cache_get($cache_suffix);

    if (false !== $cached) {
        return (int) $cached;
    }

    global $wpdb;

    $switched = cbdc_term_relationships_switch($site_id);
    $exclusion = cbdc_term_relationships_exclusion();

    if ('' === $exclusion['sql']) {
        $count = (int) $wpdb->get_var('SELECT COUNT(*) FROM ' . $wpdb->term_relationships); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
    } else {
        $count = (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM ' . $wpdb->term_relationships . ' tr LEFT JOIN ' . $wpdb->term_taxonomy . ' tt ON tr.term_taxonomy_id = tt.term_taxonomy_id WHERE ' . $exclusion['sql'], $exclusion['params'])); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
    }

    cbdc_term_relationships_restore($switched);

    cbdc_term_relationships_cache_set($cache_suffix, $count);

    return $count;
}

function cbdc_term_relationships_get_distinct_taxonomies($site_id, $search = '')
{
    $site_id = (int) $site_id;
    $search = sanitize_text_field((string) $search);
    $cache_suffix = 'distinct_tax_' . $site_id . '_' . md5($search);
    $cached = cbdc_term_relationships_cache_get($cache_suffix);

    if (false !== $cached && is_array($cached)) {
        return $cached;
    }

    global $wpdb;

    $switched = cbdc_term_relationships_switch($site_id);

    if ('' !== $search) {
        $like = '%' . $wpdb->esc_like($search) . '%';
        $taxonomies = $wpdb->get_col(
            $wpdb->prepare(
                'SELECT DISTINCT tt.taxonomy FROM ' .
                    $wpdb->term_relationships .
                    ' tr LEFT JOIN ' .
                    $wpdb->term_taxonomy .
                    ' tt ON tr.term_taxonomy_id = tt.term_taxonomy_id LEFT JOIN ' .
                    $wpdb->terms .
                    ' t ON tt.term_id = t.term_id WHERE tt.taxonomy LIKE %s OR t.name LIKE %s OR t.slug LIKE %s', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
                $like,
                $like,
                $like
            )
        );
    } else {
        $taxonomies = $wpdb->get_col(
            'SELECT DISTINCT tt.taxonomy FROM ' . $wpdb->term_relationships . ' tr LEFT JOIN ' . $wpdb->term_taxonomy . ' tt ON tr.term_taxonomy_id = tt.term_taxonomy_id' // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
        );
    }

    $wpdb->flush();
    cbdc_term_relationships_restore($switched);

    $taxonomies = array_values(array_filter(array_map('strval', (array) $taxonomies), static function ($taxonomy) {
        return '' !== $taxonomy && !cbdc_term_relationships_taxonomy_excluded($taxonomy);
    }));

    cbdc_term_relationships_cache_set($cache_suffix, $taxonomies);

    return $taxonomies;
}

function cbdc_term_relationships_count_orphans($site_id, $search = '')
{
    $site_id = (int) $site_id;
    $search = sanitize_text_field((string) $search);
    $cache_suffix = 'orphan_count_' . $site_id . '_' . md5($search);
    $cached = cbdc_term_relationships_cache_get($cache_suffix);

    if (false !== $cached) {
        return (int) $cached;
    }

    global $wpdb;

    $switched = cbdc_term_relationships_switch($site_id);

    $orphan = cbdc_term_relationships_orphan_where($site_id);
    $parts = [$orphan['sql']];
    $params = $orphan['params'];

    if ('' !== $search) {
        $like = '%' . $wpdb->esc_like($search) . '%';
        $parts[] = '(tt.taxonomy LIKE %s OR t.name LIKE %s OR t.slug LIKE %s)';
        $params = array_merge($params, [$like, $like, $like]);
    }

    $sql =
        'SELECT COUNT(*) FROM ' .
        $wpdb->term_relationships .
        ' tr LEFT JOIN ' .
        $wpdb->term_taxonomy .
        ' tt ON tr.term_taxonomy_id = tt.term_taxonomy_id LEFT JOIN ' .
        $wpdb->terms .
        ' t ON tt.term_id = t.term_id LEFT JOIN ' .
        $wpdb->posts .
        ' p ON tr.object_id = p.ID WHERE ' .
        implode(' AND ', $parts);

    $count = empty($params) ? (int) $wpdb->get_var($sql) : (int) $wpdb->get_var($wpdb->prepare($sql, $params)); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared

    cbdc_term_relationships_restore($switched);

    cbdc_term_relationships_cache_set($cache_suffix, $count);

    return $count;
}

function cbdc_term_relationships_fetch_orphan_page($site_id, $limit, $offset, $orderby, $order, $search = '')
{
    global $wpdb;

    $site_id = (int) $site_id;
    $switched = cbdc_term_relationships_switch($site_id);

    $orphan = cbdc_term_relationships_orphan_where($site_id);
    $parts = [$orphan['sql']];
    $params = $orphan['params'];

    $search = sanitize_text_field((string) $search);

    if ('' !== $search) {
        $like = '%' . $wpdb->esc_like($search) . '%';
        $parts[] = '(tt.taxonomy LIKE %s OR t.name LIKE %s OR t.slug LIKE %s)';
        $params = array_merge($params, [$like, $like, $like]);
    }

    $params[] = max(1, (int) $limit);
    $params[] = max(0, (int) $offset);

    $sql =
        cbdc_tr_select_fragment() .
        ' WHERE ' .
        implode(' AND ', $parts) .
        ' ORDER BY ' .
        cbdc_term_relationships_resolve_order($orderby, $order) .
        ', tr.object_id ASC, tr.term_taxonomy_id ASC LIMIT %d OFFSET %d';

    $rows = (array) $wpdb->get_results($wpdb->prepare($sql, $params), ARRAY_A); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared

    $wpdb->flush();
    cbdc_term_relationships_restore($switched);

    return $rows;
}

function cbdc_term_relationships_get_orphaned_pairs($site_id, $search = '')
{
    $site_id = (int) $site_id;
    $search = sanitize_text_field((string) $search);
    $cache_suffix = 'orphaned_pairs_' . $site_id . '_' . md5($search);
    $cached = cbdc_term_relationships_cache_get($cache_suffix);

    if (false !== $cached && is_array($cached)) {
        return $cached;
    }

    $limit = (int) apply_filters('cbdc_rel_orphan_pair_limit', CBDC_REL_ORPHAN_PAIR_LIMIT);
    $limit = $limit > 0 ? $limit : CBDC_REL_ORPHAN_PAIR_LIMIT;

    $pairs = [];

    foreach (cbdc_term_relationships_fetch_orphan_page($site_id, $limit, 0, 'object_id', 'asc', $search) as $row) {
        $pairs[] = [
            'object_id' => isset($row['object_id']) ? (int) $row['object_id'] : 0,
            'term_taxonomy_id' => isset($row['term_taxonomy_id']) ? (int) $row['term_taxonomy_id'] : 0,
        ];
    }

    cbdc_term_relationships_cache_set($cache_suffix, $pairs);

    return $pairs;
}

function cbdc_term_relationships_orphaned_pair_map($pairs)
{
    $map = [];

    foreach ((array) $pairs as $pair) {
        if (!isset($pair['object_id'], $pair['term_taxonomy_id'])) {
            continue;
        }

        $map[(int) $pair['object_id'] . '_' . (int) $pair['term_taxonomy_id']] = true;
    }

    return $map;
}

function cbdc_term_relationships_classify_taxonomies($site_id, $search = '')
{
    $site_id = (int) $site_id;
    $search = sanitize_text_field((string) $search);
    $cache_suffix = 'classified_' . $site_id . '_' . md5($search);
    $cached = cbdc_term_relationships_cache_get($cache_suffix);

    if (false !== $cached && is_array($cached)) {
        return $cached;
    }

    $buckets = ['used' => [], 'unknown' => [], 'uninstalled' => []];
    $verifiable = cbdc_term_relationships_site_is_verifiable($site_id);

    foreach (cbdc_term_relationships_get_distinct_taxonomies($site_id, $search) as $taxonomy) {
        if (!$verifiable) {
            $buckets['used'][] = $taxonomy;
            continue;
        }

        $od = cbdc_resolve_taxonomy_origin($taxonomy);

        if (!empty($od['registered'])) {
            $buckets['used'][] = $taxonomy;
        } elseif ('Unknown' === $od['origin'] && empty($od['origins_matched'])) {
            $buckets['unknown'][] = $taxonomy;
        } elseif (empty($od['installed'])) {
            $buckets['uninstalled'][] = $taxonomy;
        } else {
            $buckets['used'][] = $taxonomy;
        }
    }

    cbdc_term_relationships_cache_set($cache_suffix, $buckets);

    return $buckets;
}

function cbdc_term_relationships_get_unused_taxonomies($site_id, $search = '')
{
    $buckets = cbdc_term_relationships_classify_taxonomies($site_id, $search);

    return array_values(array_merge($buckets['unknown'], $buckets['uninstalled']));
}

function cbdc_term_relationships_build_where($search)
{
    global $wpdb;

    $parts = ['1=1'];
    $params = [];

    $exclusion = cbdc_term_relationships_exclusion();

    if ('' !== $exclusion['sql']) {
        $parts[] = $exclusion['sql'];
        $params = array_merge($params, $exclusion['params']);
    }

    $search = sanitize_text_field((string) $search);

    if ('' !== $search) {
        $like = '%' . $wpdb->esc_like($search) . '%';
        $parts[] = '(tt.taxonomy LIKE %s OR t.name LIKE %s OR t.slug LIKE %s)';
        $params = array_merge($params, [$like, $like, $like]);
    }

    return ['sql' => implode(' AND ', $parts), 'params' => $params];
}

function cbdc_term_relationships_build_where_with_taxonomies($search, array $taxonomies)
{
    global $wpdb;

    $parts = ['1=1'];
    $params = [];

    $exclusion = cbdc_term_relationships_exclusion();

    if ('' !== $exclusion['sql']) {
        $parts[] = $exclusion['sql'];
        $params = array_merge($params, $exclusion['params']);
    }

    $search = sanitize_text_field((string) $search);

    if ('' !== $search) {
        $like = '%' . $wpdb->esc_like($search) . '%';
        $parts[] = '(tt.taxonomy LIKE %s OR t.name LIKE %s OR t.slug LIKE %s)';
        $params = array_merge($params, [$like, $like, $like]);
    }

    $taxonomies = cbdc_term_relationships_cap_list($taxonomies);

    if (!empty($taxonomies)) {
        $placeholders = implode(',', array_fill(0, count($taxonomies), '%s'));
        $parts[] = 'tt.taxonomy IN (' . $placeholders . ')';
        $params = array_merge($params, array_map('strval', $taxonomies));
    } else {
        $parts[] = '1=0';
    }

    return ['sql' => implode(' AND ', $parts), 'params' => $params];
}

function cbdc_term_relationships_build_where_with_pairs($search, array $pairs)
{
    global $wpdb;

    $parts = ['1=1'];
    $params = [];

    $exclusion = cbdc_term_relationships_exclusion();

    if ('' !== $exclusion['sql']) {
        $parts[] = $exclusion['sql'];
        $params = array_merge($params, $exclusion['params']);
    }

    $search = sanitize_text_field((string) $search);

    if ('' !== $search) {
        $like = '%' . $wpdb->esc_like($search) . '%';
        $parts[] = '(tt.taxonomy LIKE %s OR t.name LIKE %s OR t.slug LIKE %s)';
        $params = array_merge($params, [$like, $like, $like]);
    }

    if (!empty($pairs)) {
        $tuples = [];

        foreach ($pairs as $pair) {
            $tuples[] = '(%d,%d)';
            $params[] = isset($pair['object_id']) ? (int) $pair['object_id'] : 0;
            $params[] = isset($pair['term_taxonomy_id']) ? (int) $pair['term_taxonomy_id'] : 0;
        }

        $parts[] = '(tr.object_id, tr.term_taxonomy_id) IN (' . implode(',', $tuples) . ')';
    } else {
        $parts[] = '1=0';
    }

    return ['sql' => implode(' AND ', $parts), 'params' => $params];
}

function cbdc_term_relationships_count_filtered($site_id, $search)
{
    $site_id = (int) $site_id;
    $search = sanitize_text_field((string) $search);

    if ('' === $search) {
        return cbdc_term_relationships_count_raw($site_id);
    }

    $cache_suffix = 'count_filtered_' . $site_id . '_' . md5($search);
    $cached = cbdc_term_relationships_cache_get($cache_suffix);

    if (false !== $cached) {
        return (int) $cached;
    }

    global $wpdb;

    $switched = cbdc_term_relationships_switch($site_id);

    $w = cbdc_term_relationships_build_where($search);
    $sql =
        'SELECT COUNT(*) FROM ' .
        $wpdb->term_relationships .
        ' tr LEFT JOIN ' .
        $wpdb->term_taxonomy .
        ' tt ON tr.term_taxonomy_id = tt.term_taxonomy_id LEFT JOIN ' .
        $wpdb->terms .
        ' t ON tt.term_id = t.term_id WHERE ' .
        $w['sql'];

    $count = empty($w['params']) ? (int) $wpdb->get_var($sql) : (int) $wpdb->get_var($wpdb->prepare($sql, $w['params'])); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared

    cbdc_term_relationships_restore($switched);

    cbdc_term_relationships_cache_set($cache_suffix, $count);

    return $count;
}

function cbdc_term_relationships_count_by_taxonomies($site_id, array $taxonomies, $search = '')
{
    if (empty($taxonomies)) {
        return 0;
    }

    $site_id = (int) $site_id;
    $search = sanitize_text_field((string) $search);
    $cache_suffix = 'count_tax_' . $site_id . '_' . md5($search . '|' . implode(',', $taxonomies));
    $cached = cbdc_term_relationships_cache_get($cache_suffix);

    if (false !== $cached) {
        return (int) $cached;
    }

    global $wpdb;

    $switched = cbdc_term_relationships_switch($site_id);

    $chunk_size = max(1, (int) apply_filters('cbdc_rel_tax_chunk', CBDC_REL_TAX_CHUNK));
    $count = 0;

    foreach (array_chunk(array_values($taxonomies), $chunk_size) as $chunk) {
        $w = cbdc_term_relationships_build_where_with_taxonomies($search, $chunk);
        $sql =
            'SELECT COUNT(*) FROM ' .
            $wpdb->term_relationships .
            ' tr LEFT JOIN ' .
            $wpdb->term_taxonomy .
            ' tt ON tr.term_taxonomy_id = tt.term_taxonomy_id LEFT JOIN ' .
            $wpdb->terms .
            ' t ON tt.term_id = t.term_id WHERE ' .
            $w['sql'];

        $count += empty($w['params']) ? (int) $wpdb->get_var($sql) : (int) $wpdb->get_var($wpdb->prepare($sql, $w['params'])); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
    }

    cbdc_term_relationships_restore($switched);

    cbdc_term_relationships_cache_set($cache_suffix, $count);

    return $count;
}

function cbdc_term_relationships_count_unused_by_taxonomy($site_id, $search = '')
{
    return cbdc_term_relationships_count_by_taxonomies($site_id, cbdc_term_relationships_get_unused_taxonomies($site_id, $search), $search);
}

function cbdc_term_relationships_unused_where($site_id, $search = '')
{
    global $wpdb;

    $site_id = (int) $site_id;
    $orphan = cbdc_term_relationships_orphan_where($site_id);
    $branches = [$orphan['sql']];
    $params = $orphan['params'];

    $taxonomies = cbdc_term_relationships_cap_list(cbdc_term_relationships_get_unused_taxonomies($site_id, $search));

    if (!empty($taxonomies)) {
        $placeholders = implode(',', array_fill(0, count($taxonomies), '%s'));
        $branch = 'tt.taxonomy IN (' . $placeholders . ')';
        $branch_params = array_map('strval', $taxonomies);
        $exclusion = cbdc_term_relationships_exclusion();

        if ('' !== $exclusion['sql']) {
            $branch = '( ' . $branch . ' AND ' . $exclusion['sql'] . ' )';
            $branch_params = array_merge($branch_params, $exclusion['params']);
        }

        $branches[] = $branch;
        $params = array_merge($params, $branch_params);
    }

    $parts = ['( ' . implode(' OR ', $branches) . ' )'];
    $search = sanitize_text_field((string) $search);

    if ('' !== $search) {
        $like = '%' . $wpdb->esc_like($search) . '%';
        $parts[] = '(tt.taxonomy LIKE %s OR t.name LIKE %s OR t.slug LIKE %s)';
        $params = array_merge($params, [$like, $like, $like]);
    }

    return ['sql' => implode(' AND ', $parts), 'params' => $params];
}

function cbdc_term_relationships_count_unused($site_id, $search = '')
{
    $site_id = (int) $site_id;
    $search = sanitize_text_field((string) $search);
    $cache_suffix = 'unused_all_count_' . $site_id . '_' . md5($search);
    $cached = cbdc_term_relationships_cache_get($cache_suffix);

    if (false !== $cached) {
        return (int) $cached;
    }

    global $wpdb;

    $switched = cbdc_term_relationships_switch($site_id);

    $where = cbdc_term_relationships_unused_where($site_id, $search);

    $sql =
        'SELECT COUNT(*) FROM ' .
        $wpdb->term_relationships .
        ' tr LEFT JOIN ' .
        $wpdb->term_taxonomy .
        ' tt ON tr.term_taxonomy_id = tt.term_taxonomy_id LEFT JOIN ' .
        $wpdb->terms .
        ' t ON tt.term_id = t.term_id LEFT JOIN ' .
        $wpdb->posts .
        ' p ON tr.object_id = p.ID WHERE ' .
        $where['sql'];

    $count = empty($where['params']) ? (int) $wpdb->get_var($sql) : (int) $wpdb->get_var($wpdb->prepare($sql, $where['params'])); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared

    cbdc_term_relationships_restore($switched);

    cbdc_term_relationships_cache_set($cache_suffix, $count);

    return $count;
}

function cbdc_term_relationships_fetch_unused_page($site_id, $limit, $offset, $orderby, $order, $search = '')
{
    global $wpdb;

    $site_id = (int) $site_id;
    $switched = cbdc_term_relationships_switch($site_id);

    $where = cbdc_term_relationships_unused_where($site_id, $search);
    $params = array_merge($where['params'], [max(1, (int) $limit), max(0, (int) $offset)]);

    $sql =
        cbdc_tr_select_fragment() .
        ' WHERE ' .
        $where['sql'] .
        ' ORDER BY ' .
        cbdc_term_relationships_resolve_order($orderby, $order) .
        ', tr.object_id ASC, tr.term_taxonomy_id ASC LIMIT %d OFFSET %d';

    $rows = (array) $wpdb->get_results($wpdb->prepare($sql, $params), ARRAY_A); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared

    $wpdb->flush();
    cbdc_term_relationships_restore($switched);

    return $rows;
}

function cbdc_term_relationships_resolve_order($orderby, $order)
{
    $map = [
        'term_name' => 't.name',
        'taxonomy' => 'tt.taxonomy',
        'object_id' => 'tr.object_id',
        'term_taxonomy_id' => 'tr.term_taxonomy_id',
        'size_bytes' => 'tr.object_id',
    ];

    $orderby_sql = isset($map[$orderby]) ? $map[$orderby] : 't.name';
    $order_sql = 'desc' === strtolower((string) $order) ? 'DESC' : 'ASC';

    return $orderby_sql . ' ' . $order_sql;
}

function cbdc_tr_select_fragment()
{
    global $wpdb;

    return 'SELECT tr.object_id, tr.term_taxonomy_id, tt.taxonomy, t.name AS term_name, t.slug AS term_slug, p.ID AS post_exists, tt.term_taxonomy_id AS tt_exists FROM ' .
        $wpdb->term_relationships .
        ' tr LEFT JOIN ' .
        $wpdb->term_taxonomy .
        ' tt ON tr.term_taxonomy_id = tt.term_taxonomy_id LEFT JOIN ' .
        $wpdb->terms .
        ' t ON tt.term_id = t.term_id LEFT JOIN ' .
        $wpdb->posts .
        ' p ON tr.object_id = p.ID';
}

function cbdc_term_relationships_fetch_page($site_id, $limit, $offset, $orderby, $order, $search)
{
    global $wpdb;

    $site_id = (int) $site_id;
    $switched = cbdc_term_relationships_switch($site_id);

    $w = cbdc_term_relationships_build_where($search);
    $params = array_merge($w['params'], [max(1, (int) $limit), max(0, (int) $offset)]);

    $sql =
        cbdc_tr_select_fragment() .
        ' WHERE ' .
        $w['sql'] .
        ' ORDER BY ' .
        cbdc_term_relationships_resolve_order($orderby, $order) .
        ', tr.object_id ASC, tr.term_taxonomy_id ASC LIMIT %d OFFSET %d';

    $rows = (array) $wpdb->get_results($wpdb->prepare($sql, $params), ARRAY_A); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared

    $wpdb->flush();
    cbdc_term_relationships_restore($switched);

    return $rows;
}

function cbdc_term_relationships_fetch_page_by_taxonomies($site_id, $limit, $offset, $orderby, $order, array $taxonomies, $search = '')
{
    if (empty($taxonomies)) {
        return [];
    }

    global $wpdb;

    $site_id = (int) $site_id;
    $switched = cbdc_term_relationships_switch($site_id);

    $w = cbdc_term_relationships_build_where_with_taxonomies($search, $taxonomies);
    $params = array_merge($w['params'], [max(1, (int) $limit), max(0, (int) $offset)]);

    $sql =
        cbdc_tr_select_fragment() .
        ' WHERE ' .
        $w['sql'] .
        ' ORDER BY ' .
        cbdc_term_relationships_resolve_order($orderby, $order) .
        ', tr.object_id ASC, tr.term_taxonomy_id ASC LIMIT %d OFFSET %d';

    $rows = (array) $wpdb->get_results($wpdb->prepare($sql, $params), ARRAY_A); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared

    $wpdb->flush();
    cbdc_term_relationships_restore($switched);

    return $rows;
}

function cbdc_term_relationships_fetch_page_by_pairs($site_id, $limit, $offset, $orderby, $order, array $pairs, $search = '')
{
    if (empty($pairs)) {
        return [];
    }

    global $wpdb;

    $site_id = (int) $site_id;
    $chunk = array_slice(array_values($pairs), max(0, (int) $offset), max(1, (int) $limit));

    if (empty($chunk)) {
        return [];
    }

    $switched = cbdc_term_relationships_switch($site_id);

    $w = cbdc_term_relationships_build_where_with_pairs($search, $chunk);

    $sql =
        cbdc_tr_select_fragment() .
        ' WHERE ' .
        $w['sql'] .
        ' ORDER BY ' .
        cbdc_term_relationships_resolve_order($orderby, $order) .
        ', tr.object_id ASC, tr.term_taxonomy_id ASC';

    $rows = (array) $wpdb->get_results($wpdb->prepare($sql, $w['params']), ARRAY_A); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared

    $wpdb->flush();
    cbdc_term_relationships_restore($switched);

    return $rows;
}

function cbdc_term_relationships_fetch_unused_by_taxonomy_page($site_id, $limit, $offset, $orderby, $order, $search = '')
{
    return cbdc_term_relationships_fetch_page_by_taxonomies($site_id, $limit, $offset, $orderby, $order, cbdc_term_relationships_get_unused_taxonomies($site_id, $search), $search);
}

function cbdc_term_relationships_orphan_map_for_rows(array $raw_rows, $site_id)
{
    $pairs = [];

    foreach ($raw_rows as $row) {
        $pairs[] = [
            'object_id' => isset($row['object_id']) ? (int) $row['object_id'] : 0,
            'term_taxonomy_id' => isset($row['term_taxonomy_id']) ? (int) $row['term_taxonomy_id'] : 0,
        ];
    }

    if (empty($pairs)) {
        return [];
    }

    global $wpdb;

    $site_id = (int) $site_id;
    $switched = cbdc_term_relationships_switch($site_id);

    $orphan = cbdc_term_relationships_orphan_where($site_id);
    $w = cbdc_term_relationships_build_where_with_pairs('', $pairs);

    $sql =
        'SELECT tr.object_id, tr.term_taxonomy_id FROM ' .
        $wpdb->term_relationships .
        ' tr LEFT JOIN ' .
        $wpdb->term_taxonomy .
        ' tt ON tr.term_taxonomy_id = tt.term_taxonomy_id LEFT JOIN ' .
        $wpdb->posts .
        ' p ON tr.object_id = p.ID WHERE ' .
        $orphan['sql'] .
        ' AND ' .
        $w['sql'];

    $rows = (array) $wpdb->get_results($wpdb->prepare($sql, array_merge($orphan['params'], $w['params'])), ARRAY_A); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared

    $wpdb->flush();
    cbdc_term_relationships_restore($switched);

    return cbdc_term_relationships_orphaned_pair_map($rows);
}

function cbdc_term_relationships_enrich_rows(array $raw_rows, $site_id, $orphaned_pair_map = null)
{
    if (empty($raw_rows)) {
        return [];
    }

    $site_id = (int) $site_id;

    if (null === $orphaned_pair_map) {
        $orphaned_pair_map = cbdc_term_relationships_orphan_map_for_rows($raw_rows, $site_id);
    }

    $orphaned_pair_map = (array) $orphaned_pair_map;
    $verifiable = cbdc_term_relationships_site_is_verifiable($site_id);
    $enriched = [];

    foreach ($raw_rows as $row) {
        $object_id = isset($row['object_id']) ? (int) $row['object_id'] : 0;
        $term_taxonomy_id = isset($row['term_taxonomy_id']) ? (int) $row['term_taxonomy_id'] : 0;
        $taxonomy = isset($row['taxonomy']) ? (string) $row['taxonomy'] : '';
        $term_name = isset($row['term_name']) ? (string) $row['term_name'] : '';
        $term_slug = isset($row['term_slug']) ? (string) $row['term_slug'] : '';
        $post_exists = !empty($row['post_exists']);
        $tt_exists = !empty($row['tt_exists']);

        $orphaned = isset($orphaned_pair_map[$object_id . '_' . $term_taxonomy_id]) || !$tt_exists ? 1 : 0;

        $od = cbdc_resolve_taxonomy_origin($taxonomy);

        $origin_uninstalled = !$orphaned && $verifiable && empty($od['registered']) && empty($od['installed']) && 'WordPress core' !== $od['origin'] ? 1 : 0;
        $unused = $orphaned || $origin_uninstalled ? 1 : 0;

        $enriched[] = [
            'object_id' => $object_id,
            'term_taxonomy_id' => $term_taxonomy_id,
            'taxonomy' => $taxonomy,
            'term_name' => $term_name,
            'term_slug' => $term_slug,
            'post_exists' => $post_exists ? 1 : 0,
            'tt_exists' => $tt_exists ? 1 : 0,
            'orphaned' => $orphaned,
            'origin_uninstalled' => $origin_uninstalled,
            'unused' => $unused,
            'verified' => $verifiable ? 1 : 0,
            'size_bytes' => CBDC_REL_ROW_BYTES,
            'origin' => $od['origin'],
            'installed' => $od['installed'],
            'registered' => isset($od['registered']) ? (int) $od['registered'] : 0,
            'origins_matched' => $od['origins_matched'],
            'patterns_matched' => $od['patterns_matched'],
            'site_id' => $site_id,
        ];
    }

    return $enriched;
}

function cbdc_get_term_relationships_summary()
{
    $cached = cbdc_term_relationships_cache_get('summary');

    if (false !== $cached && is_array($cached) && isset($cached['orphaned'])) {
        return $cached;
    }

    $total = 0;
    $orphaned = 0;

    foreach (cbdc_get_term_relationships_site_ids() as $site_id) {
        $total += cbdc_term_relationships_count_raw($site_id);
        $orphaned += cbdc_term_relationships_count_orphans($site_id, '');
    }

    $summary = [
        'total' => $total,
        'count' => $total,
        'orphaned' => $orphaned,
    ];

    cbdc_term_relationships_cache_set('summary', $summary);

    return $summary;
}

function cbdc_get_term_relationships_count()
{
    $s = cbdc_get_term_relationships_summary();
    return isset($s['total']) ? (int) $s['total'] : 0;
}

function cbdc_get_term_relationships_info()
{
    $all = [];

    foreach (cbdc_get_term_relationships_site_ids() as $site_id) {
        $total = cbdc_term_relationships_count_raw($site_id);
        $offset = 0;

        while ($offset < $total) {
            $raw = cbdc_term_relationships_fetch_page($site_id, CBDC_REL_DB_CHUNK, $offset, 'object_id', 'asc', '');

            if (empty($raw)) {
                break;
            }

            foreach (cbdc_term_relationships_enrich_rows($raw, $site_id) as $row) {
                $all[] = $row;
            }

            $offset += CBDC_REL_DB_CHUNK;
        }
    }

    return $all;
}

function cbdc_term_relationships_collect_taxonomy_terms($pairs)
{
    if (empty($pairs)) {
        return [];
    }

    global $wpdb;

    $tt_ids = array_values(array_unique(array_map(static function ($pair) {
        return isset($pair['term_taxonomy_id']) ? (int) $pair['term_taxonomy_id'] : 0;
    }, (array) $pairs)));

    $tt_ids = array_values(array_filter($tt_ids));

    if (empty($tt_ids)) {
        return [];
    }

    $out = [];

    foreach (array_chunk($tt_ids, max(1, (int) CBDC_REL_TAX_CHUNK)) as $chunk) {
        $placeholders = implode(',', array_fill(0, count($chunk), '%d'));
        $rows = $wpdb->get_results(
            $wpdb->prepare('SELECT term_taxonomy_id, term_id, taxonomy FROM ' . $wpdb->term_taxonomy . ' WHERE term_taxonomy_id IN (' . $placeholders . ')', $chunk), // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
            ARRAY_A
        );

        foreach ((array) $rows as $row) {
            $out[(int) $row['term_taxonomy_id']] = [
                'term_id' => (int) $row['term_id'],
                'taxonomy' => (string) $row['taxonomy'],
            ];
        }
    }

    $wpdb->flush();

    return $out;
}

function cbdc_term_relationships_purge_object_cache(array $pairs, array $taxonomy_terms)
{
    $taxonomies = [];
    $term_ids = [];

    foreach ($pairs as $pair) {
        $object_id = isset($pair['object_id']) ? (int) $pair['object_id'] : 0;
        $tt_id = isset($pair['term_taxonomy_id']) ? (int) $pair['term_taxonomy_id'] : 0;

        if (!isset($taxonomy_terms[$tt_id])) {
            continue;
        }

        $taxonomy = $taxonomy_terms[$tt_id]['taxonomy'];
        $taxonomies[$taxonomy] = true;
        $term_ids[$taxonomy][] = $taxonomy_terms[$tt_id]['term_id'];

        if ($object_id > 0) {
            wp_cache_delete($object_id, $taxonomy . '_relationships');
        }
    }

    foreach (array_keys($taxonomies) as $taxonomy) {
        $ids = array_values(array_unique($term_ids[$taxonomy]));

        if (function_exists('clean_term_cache')) {
            clean_term_cache($ids, $taxonomy, false);
        }

        if (function_exists('wp_update_term_count_now')) {
            wp_update_term_count_now($ids, $taxonomy);
        }
    }

    wp_cache_set('last_changed', microtime(), 'terms');
}

function cbdc_term_relationships_drop_excluded_pairs(array $pairs)
{
    if ('' === cbdc_term_relationships_exclusion()['sql'] || empty($pairs)) {
        return $pairs;
    }

    global $wpdb;

    $tt_ids = array_values(array_unique(array_map(static function ($pair) {
        return (int) $pair['term_taxonomy_id'];
    }, $pairs)));

    $rows = (array) $wpdb->get_results(
        $wpdb->prepare('SELECT term_taxonomy_id, taxonomy FROM ' . $wpdb->term_taxonomy . ' WHERE term_taxonomy_id IN (' . implode(',', array_fill(0, count($tt_ids), '%d')) . ')', $tt_ids), // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
        ARRAY_A
    ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

    $blocked = [];

    foreach ($rows as $row) {
        if (cbdc_term_relationships_taxonomy_excluded(isset($row['taxonomy']) ? $row['taxonomy'] : '')) {
            $blocked[(int) $row['term_taxonomy_id']] = true;
        }
    }

    if (empty($blocked)) {
        return $pairs;
    }

    return array_values(array_filter($pairs, static function ($pair) use ($blocked) {
        return !isset($blocked[(int) $pair['term_taxonomy_id']]);
    }));
}

function cbdc_delete_term_relationships_by_ids($pairs)
{
    if (empty($pairs)) {
        return 0;
    }

    $by_site = [];

    foreach ((array) $pairs as $pair) {
        $site = isset($pair['site_id']) ? cbdc_term_relationships_resolve_site_id($pair['site_id']) : (int) get_current_blog_id();
        $object_id = isset($pair['object_id']) ? (int) $pair['object_id'] : 0;
        $term_taxonomy_id = isset($pair['term_taxonomy_id']) ? (int) $pair['term_taxonomy_id'] : 0;

        if ($site <= 0 || $object_id <= 0 || $term_taxonomy_id <= 0) {
            continue;
        }

        $by_site[$site][$object_id . '_' . $term_taxonomy_id] = ['object_id' => $object_id, 'term_taxonomy_id' => $term_taxonomy_id];
    }

    if (empty($by_site)) {
        return 0;
    }

    $max = (int) apply_filters('cbdc_rel_max_ids_per_operation', CBDC_REL_MAX_IDS_PER_OPERATION);
    $budget = $max > 0 ? $max : PHP_INT_MAX;
    $requested = 0;

    foreach ($by_site as $site_pairs) {
        $requested += count($site_pairs);
    }

    global $wpdb;

    $batch = max(1, (int) apply_filters('cbdc_rel_delete_batch', CBDC_REL_DELETE_BATCH));
    $delay = max(0, (int) apply_filters('cbdc_rel_batch_delay', CBDC_REL_BATCH_DELAY));
    $deleted = 0;
    $processed = 0;

    foreach ($by_site as $site_id => $site_pairs) {
        if ($budget <= 0) {
            break;
        }

        $unique = array_slice(array_values($site_pairs), 0, $budget);

        $switched = cbdc_term_relationships_switch($site_id);

        $unique = cbdc_term_relationships_drop_excluded_pairs($unique);

        if (empty($unique)) {
            cbdc_term_relationships_restore($switched);
            continue;
        }

        $budget -= count($unique);
        $processed += count($unique);

        $taxonomy_terms = cbdc_term_relationships_collect_taxonomy_terms($unique);

        $chunks = array_chunk($unique, $batch);
        $last = count($chunks) - 1;

        foreach ($chunks as $position => $chunk) {
            $tuples = [];
            $params = [];

            foreach ($chunk as $item) {
                $tuples[] = '(%d,%d)';
                $params[] = (int) $item['object_id'];
                $params[] = (int) $item['term_taxonomy_id'];
            }

            $res = $wpdb->query(
                $wpdb->prepare('DELETE FROM ' . $wpdb->term_relationships . ' WHERE (object_id, term_taxonomy_id) IN (' . implode(',', $tuples) . ')', $params) // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
            );

            if (false !== $res) {
                $deleted += (int) $res;
            }

            if ($delay > 0 && $position < $last) {
                sleep($delay); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.prevent_path_disclosure_sleep
            }
        }

        cbdc_term_relationships_purge_object_cache($unique, $taxonomy_terms);

        cbdc_term_relationships_restore($switched);
    }

    $skipped = $requested - $processed;
    cbdc_term_relationships_state('skipped', $skipped > 0 ? $skipped : 0);

    if ($skipped > 0) {
        cbdc_term_relationships_log(sprintf('operation capped: %d of %d rows skipped', $skipped, $requested));
    }

    if ($deleted > 0) {
        cbdc_flush_term_relationships_cache();
    }

    return $deleted;
}

function cbdc_term_relationships_notice_map()
{
    return [
        'unverified_site' => ['notice notice-error', __('Relationships on other sites of the network cannot be verified from here, so they cannot be deleted.', 'codingbunny-database-cleaner')],
        'site_denied' => ['notice notice-error', __('You do not have permission to manage term relationships for that site.', 'codingbunny-database-cleaner')],
        'not_deletable' => ['notice notice-error', __('That relationship is still tied to an existing object and term, so it was not deleted.', 'codingbunny-database-cleaner')],
    ];
}

function cbdc_term_relationships_admin_notices()
{
    if (!current_user_can('manage_options')) {
        return;
    }

    $notice = isset($_GET['cbdc_tr_notice']) ? sanitize_key(wp_unslash($_GET['cbdc_tr_notice'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
    $skipped = isset($_GET['cbdc_tr_skipped']) ? absint(wp_unslash($_GET['cbdc_tr_skipped'])) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended

    $map = cbdc_term_relationships_notice_map();

    if ('' !== $notice && isset($map[$notice])) {
        echo '<div class="notice ' . esc_attr($map[$notice][0]) . ' is-dismissible"><p>' . esc_html($map[$notice][1]) . '</p></div>';
    }

    if ($skipped > 0) {
        echo '<div class="notice notice-warning is-dismissible"><p>' .
            esc_html(
                sprintf(
                    /* translators: %s: Number of rows that were not processed */
                    _n('%s relationship was skipped because of the per-operation limit.', '%s relationships were skipped because of the per-operation limit.', $skipped, 'codingbunny-database-cleaner'),
                    number_format_i18n($skipped)
                )
            ) .
            '</p></div>';
    }
}

if (is_admin()) {
    add_action('admin_notices', 'cbdc_term_relationships_admin_notices');
}

trait CBDC_Admin_Term_Relationships
{
    protected function get_term_relationships_action_url($action, array $extra = [])
    {
        return add_query_arg(array_merge(['action' => $action], $extra), admin_url('admin-post.php'));
    }

    protected function resolve_term_relationships_origins(array $row)
    {
        $origins = isset($row['origins_matched']) ? (array) $row['origins_matched'] : [];

        if (empty($origins) && isset($row['origin'])) {
            $origins = [(string) $row['origin']];
        }

        return array_values(array_unique(array_filter($origins)));
    }

    protected function is_term_relationships_origin_unknown(array $origins)
    {
        return empty($origins) || (1 === count($origins) && 'Unknown' === (string) $origins[0]);
    }

    protected function is_term_relationship_row_orphaned(array $row)
    {
        return !empty($row['orphaned']);
    }

    protected function is_term_relationship_row_deletable(array $row)
    {
        if (isset($row['verified']) && !$row['verified']) {
            return false;
        }

        return !empty($row['unused']);
    }

    protected function resolve_term_relationships_site_ids($site_id_filter = 'all')
    {
        $site_ids = cbdc_get_term_relationships_site_ids();

        if ('all' === (string) $site_id_filter) {
            return $site_ids;
        }

        $sid = cbdc_term_relationships_resolve_site_id($site_id_filter);

        return $sid > 0 && in_array($sid, $site_ids, true) ? [$sid] : $site_ids;
    }

    protected function get_term_relationships_site_count($site_id, $filter, $search = '')
    {
        $site_id = (int) $site_id;
        $cache_suffix = 'sitecount_' . $site_id . '_' . sanitize_key((string) $filter) . '_' . md5((string) $search);
        $cached = cbdc_term_relationships_cache_get($cache_suffix);

        if (false !== $cached) {
            return (int) $cached;
        }

        switch ($filter) {
            case 'orphaned':
                $count = cbdc_term_relationships_count_orphans($site_id, $search);
                break;
            case 'not-used':
                $count = cbdc_term_relationships_count_unused($site_id, $search);
                break;
            case 'unknown':
                $buckets = cbdc_term_relationships_classify_taxonomies($site_id, $search);
                $count = cbdc_term_relationships_count_by_taxonomies($site_id, $buckets['unknown'], $search);
                break;
            case 'used':
                $buckets = cbdc_term_relationships_classify_taxonomies($site_id, $search);
                $count = max(0, cbdc_term_relationships_count_by_taxonomies($site_id, $buckets['used'], $search) - cbdc_term_relationships_count_orphans($site_id, $search));
                break;
            default:
                $count = cbdc_term_relationships_count_filtered($site_id, $search);
                break;
        }

        cbdc_term_relationships_cache_set($cache_suffix, $count);

        return $count;
    }

    protected function get_term_relationships_tab_counts($site_id_filter = 'all', $search = '')
    {
        $search = sanitize_text_field((string) $search);
        $cache_suffix = 'tabcounts_' . md5((string) $site_id_filter . '|' . $search);
        $cached = cbdc_term_relationships_cache_get($cache_suffix);

        if (false !== $cached && is_array($cached)) {
            return $cached;
        }

        $counts = ['all' => 0, 'used' => 0, 'not-used' => 0, 'unknown' => 0, 'orphaned' => 0];

        foreach ($this->resolve_term_relationships_site_ids($site_id_filter) as $site_id) {
            foreach (array_keys($counts) as $key) {
                $counts[$key] += $this->get_term_relationships_site_count($site_id, $key, $search);
            }
        }

        cbdc_term_relationships_cache_set($cache_suffix, $counts);

        return $counts;
    }

    protected function get_unused_term_relationships_count()
    {
        $cached = cbdc_term_relationships_cache_get('unused_count');

        if (false !== $cached) {
            return (int) $cached;
        }

        $count = 0;

        foreach (cbdc_get_term_relationships_site_ids() as $site_id) {
            $count += cbdc_term_relationships_count_unused_by_taxonomy($site_id, '');
        }

        cbdc_term_relationships_cache_set('unused_count', $count);

        return $count;
    }

    protected function get_orphaned_term_relationships_count()
    {
        $cached = cbdc_term_relationships_cache_get('orphaned_count');

        if (false !== $cached) {
            return (int) $cached;
        }

        $count = 0;

        foreach (cbdc_get_term_relationships_site_ids() as $site_id) {
            $count += cbdc_term_relationships_count_orphans($site_id, '');
        }

        cbdc_term_relationships_cache_set('orphaned_count', $count);

        return $count;
    }

    protected function get_term_relationships_collect_limit()
    {
        $max = (int) apply_filters('cbdc_rel_max_ids_per_operation', CBDC_REL_MAX_IDS_PER_OPERATION);
        return $max > 0 ? $max : PHP_INT_MAX;
    }

    protected function collect_deletable_unused_term_relationships()
    {
        $result = [];
        $limit = $this->get_term_relationships_collect_limit();

        foreach (cbdc_get_term_relationships_site_ids() as $site_id) {
            if (count($result) >= $limit) {
                break;
            }

            $site_id = (int) $site_id;

            if (!cbdc_term_relationships_site_is_verifiable($site_id)) {
                continue;
            }

            $taxonomies = cbdc_term_relationships_get_unused_taxonomies($site_id, '');

            if (empty($taxonomies)) {
                continue;
            }

            $total = cbdc_term_relationships_count_by_taxonomies($site_id, $taxonomies, '');
            $offset = 0;

            while ($offset < $total && count($result) < $limit) {
                $raw = cbdc_term_relationships_fetch_page_by_taxonomies($site_id, CBDC_REL_DB_CHUNK, $offset, 'object_id', 'asc', $taxonomies, '');

                if (empty($raw)) {
                    break;
                }

                foreach (cbdc_term_relationships_enrich_rows($raw, $site_id) as $row) {
                    if (count($result) >= $limit) {
                        break;
                    }

                    if ($this->is_term_relationship_row_deletable($row)) {
                        $result[] = $row;
                    }
                }

                $offset += CBDC_REL_DB_CHUNK;
            }
        }

        return $result;
    }

    protected function collect_deletable_orphaned_term_relationships()
    {
        $result = [];
        $limit = $this->get_term_relationships_collect_limit();

        foreach (cbdc_get_term_relationships_site_ids() as $site_id) {
            if (count($result) >= $limit) {
                break;
            }

            $site_id = (int) $site_id;
            $total = cbdc_term_relationships_count_orphans($site_id, '');

            if ($total <= 0) {
                continue;
            }

            $offset = 0;

            while ($offset < $total && count($result) < $limit) {
                $raw = cbdc_term_relationships_fetch_orphan_page($site_id, CBDC_REL_DB_CHUNK, $offset, 'object_id', 'asc', '');

                if (empty($raw)) {
                    break;
                }

                $map = [];

                foreach ($raw as $r) {
                    $map[(int) $r['object_id'] . '_' . (int) $r['term_taxonomy_id']] = true;
                }

                foreach (cbdc_term_relationships_enrich_rows($raw, $site_id, $map) as $row) {
                    if (count($result) >= $limit) {
                        break;
                    }

                    $result[] = $row;
                }

                $offset += CBDC_REL_DB_CHUNK;
            }
        }

        return $result;
    }

    protected function filter_deletable_term_relationship_pairs(array $items)
    {
        if (empty($items)) {
            return [];
        }

        $by_site = [];

        foreach ($items as $item) {
            $sid = isset($item['site_id']) ? cbdc_term_relationships_resolve_site_id($item['site_id']) : 0;
            $object_id = isset($item['object_id']) ? (int) $item['object_id'] : 0;
            $tt_id = isset($item['term_taxonomy_id']) ? (int) $item['term_taxonomy_id'] : 0;

            if ($sid > 0 && $object_id > 0 && $tt_id > 0) {
                $by_site[$sid][$object_id . '_' . $tt_id] = ['object_id' => $object_id, 'term_taxonomy_id' => $tt_id];
            }
        }

        $allowed_sites = cbdc_get_term_relationships_site_ids();
        $allowed = [];

        foreach ($by_site as $site_id => $pairs) {
            if (!in_array((int) $site_id, $allowed_sites, true)) {
                continue;
            }

            foreach (array_chunk(array_values($pairs), CBDC_REL_DB_CHUNK) as $chunk) {
                $raw = cbdc_term_relationships_fetch_page_by_pairs((int) $site_id, count($chunk), 0, 'object_id', 'asc', $chunk, '');

                foreach (cbdc_term_relationships_enrich_rows($raw, (int) $site_id) as $row) {
                    if ($this->is_term_relationship_row_deletable($row)) {
                        $allowed[] = [
                            'object_id' => (int) $row['object_id'],
                            'term_taxonomy_id' => (int) $row['term_taxonomy_id'],
                            'site_id' => (int) $row['site_id'],
                        ];
                    }
                }
            }
        }

        return $allowed;
    }

    protected function find_term_relationship_row($object_id, $term_taxonomy_id, $site_id = null)
    {
        $object_id = (int) $object_id;
        $term_taxonomy_id = (int) $term_taxonomy_id;

        if ($object_id <= 0 || $term_taxonomy_id <= 0) {
            return false;
        }

        if (null === $site_id) {
            $target_sites = cbdc_get_term_relationships_site_ids();
        } else {
            $resolved = cbdc_term_relationships_resolve_site_id($site_id);
            $target_sites = $resolved > 0 ? [$resolved] : [];
        }

        $pair = [['object_id' => $object_id, 'term_taxonomy_id' => $term_taxonomy_id]];

        foreach ($target_sites as $sid) {
            $raw = cbdc_term_relationships_fetch_page_by_pairs((int) $sid, 1, 0, 'object_id', 'asc', $pair, '');

            if (empty($raw)) {
                continue;
            }

            $enriched = cbdc_term_relationships_enrich_rows($raw, (int) $sid);

            if (!empty($enriched)) {
                return $enriched[0];
            }
        }

        return false;
    }

    protected function get_site_filter_options_term_relationships()
    {
        if (!is_multisite()) {
            return [];
        }

        $allowed = cbdc_get_term_relationships_site_ids();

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

    protected function fetch_term_relationships_raw_page($site_id, $filter, $search, $orderby, $order, $offset, $limit)
    {
        if ('orphaned' === $filter) {
            return cbdc_term_relationships_fetch_orphan_page($site_id, $limit, $offset, $orderby, $order, $search);
        }

        if ('not-used' === $filter) {
            return cbdc_term_relationships_fetch_unused_page($site_id, $limit, $offset, $orderby, $order, $search);
        }

        if ('unknown' === $filter || 'used' === $filter) {
            $buckets = cbdc_term_relationships_classify_taxonomies($site_id, $search);
            return cbdc_term_relationships_fetch_page_by_taxonomies($site_id, $limit, $offset, $orderby, $order, $buckets[$filter], $search);
        }

        return cbdc_term_relationships_fetch_page($site_id, $limit, $offset, $orderby, $order, $search);
    }

    protected function get_term_relationships_page_rows(array $site_ids, $filter, $search, $orderby, $order, $offset, $per_page)
    {
        $rows = [];
        $remaining_offset = max(0, (int) $offset);
        $needed = max(1, (int) $per_page);

        foreach ($site_ids as $site_id) {
            if ($needed <= 0) {
                break;
            }

            $site_id = (int) $site_id;
            $site_total = $this->get_term_relationships_site_count($site_id, $filter, $search);

            if ($site_total <= 0) {
                continue;
            }

            if ($remaining_offset >= $site_total) {
                $remaining_offset -= $site_total;
                continue;
            }

            $take = min($needed, $site_total - $remaining_offset);
            $raw = $this->fetch_term_relationships_raw_page($site_id, $filter, $search, $orderby, $order, $remaining_offset, $take);

            if (empty($raw)) {
                $remaining_offset = 0;
                continue;
            }

            $map = null;

            if ('orphaned' === $filter) {
                $map = [];

                foreach ($raw as $r) {
                    $map[(int) $r['object_id'] . '_' . (int) $r['term_taxonomy_id']] = true;
                }
            }

            foreach (cbdc_term_relationships_enrich_rows($raw, $site_id, $map) as $row) {
                $rows[] = $row;
            }

            $needed -= count($raw);
            $remaining_offset = 0;
        }

        return $rows;
    }

    protected function enqueue_term_relationships_inline_script()
    {
        if (wp_script_is('cbdc-termrel-screen', 'enqueued')) {
            return;
        }

        wp_register_script('cbdc-termrel-screen', false, [], CBDC_PLUGIN_VERSION, true);
        wp_enqueue_script('cbdc-termrel-screen');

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
        var screen = document.querySelector(".cbdc-termrel-screen");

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

        var siteFilter = document.getElementById("cbdc-site-filter-tr");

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

        wp_add_inline_script('cbdc-termrel-screen', $script);
    }

    protected function print_term_relationships_hidden_forms()
    {
        $post_url = esc_url(admin_url('admin-post.php'));

        echo '<form method="post" action="' . $post_url . '" id="cbdc-form-term-relationships-bulk" style="display:none;">'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
        echo '<input type="hidden" name="action" value="cbdc_delete_term_relationships_bulk" />';
        wp_nonce_field('cbdc_delete_term_relationships_bulk', 'cbdc_nonce_bulk');
        echo '</form>';

        echo '<form method="post" action="' . $post_url . '" id="cbdc-form-term-relationships-single" style="display:none;">'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
        wp_nonce_field('cbdc_delete_tr_single', 'cbdc_nonce');
        echo '</form>';
    }

    protected function render_term_relationships_page($orderby = '', $order = '', $paged = 0, $filter = '')
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Access denied.', 'codingbunny-database-cleaner'));
        }

        $sortable_cols = ['term_name', 'taxonomy', 'size_bytes', 'object_id', 'term_taxonomy_id'];
        $allowed_filters = ['all', 'used', 'not-used', 'unknown', 'orphaned'];

        // phpcs:disable WordPress.Security.NonceVerification.Recommended
        $orderby = isset($_GET['orderby']) ? sanitize_text_field(wp_unslash($_GET['orderby'])) : ($orderby ?: 'term_name');
        $order = isset($_GET['order']) ? sanitize_text_field(wp_unslash($_GET['order'])) : ($order ?: 'asc');
        $filter = isset($_GET['status']) ? sanitize_text_field(wp_unslash($_GET['status'])) : ($filter ?: 'all');
        $paged = isset($_GET['paged']) ? absint(wp_unslash($_GET['paged'])) : ((int) $paged ?: 1);
        $search = isset($_GET['cbdc_search']) ? sanitize_text_field(wp_unslash($_GET['cbdc_search'])) : '';
        $site_id_filter = isset($_GET['cbdc_site_id']) ? sanitize_text_field(wp_unslash($_GET['cbdc_site_id'])) : 'all';
        // phpcs:enable WordPress.Security.NonceVerification.Recommended

        $orderby = in_array($orderby, $sortable_cols, true) ? $orderby : 'term_name';
        $order = 'desc' === strtolower($order) ? 'desc' : 'asc';
        $filter = in_array($filter, $allowed_filters, true) ? $filter : 'all';
        $paged = max(1, $paged);
        $per_page = max(1, (int) apply_filters('cbdc_rel_per_page', CBDC_REL_PER_PAGE_DEFAULT));

        if ('all' !== $site_id_filter) {
            $resolved = cbdc_term_relationships_resolve_site_id($site_id_filter);
            $site_id_filter = $resolved > 0 ? (string) $resolved : 'all';
        }

        $site_ids = $this->resolve_term_relationships_site_ids($site_id_filter);

        $counts = $this->get_term_relationships_tab_counts($site_id_filter, $search);
        $total_rows = isset($counts[$filter]) ? (int) $counts[$filter] : 0;
        $pages = max(1, (int) ceil($total_rows / $per_page));
        $paged = min($paged, $pages);
        $offset = ($paged - 1) * $per_page;

        $page_rows = $this->get_term_relationships_page_rows($site_ids, $filter, $search, $orderby, $order, $offset, $per_page);

        $count_unused = $this->get_unused_term_relationships_count();
        $count_orphaned = $this->get_orphaned_term_relationships_count();
        $count_enhanced = $count_unused + $count_orphaned;
        $site_opts = $this->get_site_filter_options_term_relationships();

        $this->enqueue_term_relationships_inline_script();

        echo '<div class="cbdc-termrel-screen">';

        echo '<details class="cbdc-info">';
        echo '<summary class="cbdc-info__summary">';
        echo esc_html__('About Term Relationships', 'codingbunny-database-cleaner');
        echo '</summary>';
        echo '<div class="cbdc-info__content">';
        echo '<h4>' . esc_html__('What are Term Relationships?', 'codingbunny-database-cleaner') . '</h4>';
        echo '<p>' .
            esc_html__(
                'In WordPress, term relationships act as the bridge between your content and its organization. Every time you assign a post to a specific category, link a product to a tag, or group custom post types by a taxonomy, WordPress logs these connections inside the wp_term_relationships table.',
                'codingbunny-database-cleaner'
            ) .
            '</p>';
        echo '<h4>' . esc_html__('How do they impact your database?', 'codingbunny-database-cleaner') . '</h4>';
        echo '<p>' .
            esc_html__(
                'When you delete posts, revisions, or products, the rows linking them to their categories and tags aren\'t always completely wiped out. This leaves behind orphaned relationship entries pointing to IDs that no longer exist. Over time, thousands of these dead links can pile up, forcing your database to scan through useless rows during catalog lookups and slowing down your archive pages.',
                'codingbunny-database-cleaner'
            ) .
            '</p>';
        echo '</div>';
        echo '</details>';

        $this->render_tab_summary_notice('term-relationships');

        $filter_options = [
            'all' => __('All relationships', 'codingbunny-database-cleaner'),
            'not-used' => __('Unused relationships', 'codingbunny-database-cleaner'),
            'orphaned' => __('Orphaned relationships', 'codingbunny-database-cleaner'),
            'unknown' => __('Unknown origin', 'codingbunny-database-cleaner'),
        ];

        $redirect_base = add_query_arg(
            array_filter([
                'page' => 'codingbunny-database-cleaner',
                'tab' => 'term-relationships',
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
                'tab' => 'term-relationships',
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
        echo '<span>' . esc_html__('Filter Term Relationships', 'codingbunny-database-cleaner') . '</span>';
        echo '<select id="cbdc-as-status-filter" data-redirect-base="' . esc_attr($redirect_base) . '">';
        foreach ($filter_options as $val => $label) {
            $count = isset($counts[$val]) ? (int) $counts[$val] : 0;
            echo '<option value="' . esc_attr($val) . '"' . selected($filter, $val, false) . '>' . esc_html($label) . ' (' . esc_html(number_format_i18n($count)) . ')</option>';
        }
        echo '</select>';
        echo '</label>';

        echo '<label class="cbdc-toolbar-label" style="display:flex;flex-direction:column;gap:4px;">';
        echo '<span>' . esc_html__('Search Term Relationships', 'codingbunny-database-cleaner') . '</span>';
        echo '<input type="search" id="cbdc-search-input" class="cbdc-search-input" value="' . esc_attr($search) . '" placeholder="' . esc_attr__('Search by term or taxonomy…', 'codingbunny-database-cleaner') . '" autocomplete="off" />';
        echo '</label>';

        if (!empty($site_opts)) {
            echo '<label class="cbdc-toolbar-label" style="display:flex;flex-direction:column;gap:4px;">';
            echo '<span>' . esc_html__('Filter by site:', 'codingbunny-database-cleaner') . '</span>';
            echo '<select id="cbdc-site-filter-tr" data-cbdc-redirect-base="' . esc_attr($site_redirect_base) . '">';
            echo '<option value="all"' . selected($site_id_filter, 'all', false) . '>' . esc_html__('All sites', 'codingbunny-database-cleaner') . '</option>';
            foreach ($site_opts as $sid => $label) {
                echo '<option value="' . esc_attr((string) $sid) . '"' . selected((string) $site_id_filter, (string) $sid, false) . '>' . esc_html($label) . '</option>';
            }
            echo '</select>';
            echo '</label>';
        }

        echo '<label class="cbdc-toolbar-label" style="display:flex;flex-direction:column;gap:4px;margin-left:auto;">';
        echo '<span>' . esc_html__('Auto Clean', 'codingbunny-database-cleaner') . '</span>';
        cbdc_auto_clean_render_select('term-relationships');
        echo '</label>';
        echo '</div>';

        $this->print_term_relationships_hidden_forms();

        echo '<div class="cbdc-top-actions-pagination-wrapper" style="display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;margin-bottom:1em;">';
        echo '<div style="display:flex;flex-wrap:wrap;align-items:center;gap:8px;">';

        printf(
            '<button type="submit" id="cbdc-bulk-delete-selected-term-relationships" form="cbdc-form-term-relationships-bulk" name="cbdc-bulk-action" value="delete_selected" class="button button-small button-link-delete" title="%1$s" disabled data-cbdc-confirm="%2$s"><span class="dashicons dashicons-trash" aria-hidden="true"></span> %3$s <span id="cbdc-bulk-selected-term-relationships-count" class="cbdc-bulk-selected-count" style="margin-left:2px;display:none;"></span></button>',
            esc_attr__('Delete selected relationships', 'codingbunny-database-cleaner'),
            esc_attr__('Are you sure you want to delete the selected term relationships?', 'codingbunny-database-cleaner'),
            esc_html__('Delete selected term relationships', 'codingbunny-database-cleaner')
        );

        printf(
            '<button type="submit" form="cbdc-form-term-relationships-bulk" name="cbdc-bulk-action" value="delete_enhanced" class="button button-small button-link-delete"%1$s%2$s><span class="dashicons dashicons-trash" aria-hidden="true"></span> %3$s</button>',
            $count_enhanced > 0 ? '' : ' disabled',
            $count_enhanced > 0 ? ' data-cbdc-confirm="' . esc_attr__('Delete all relationships? This will delete all unused and orphaned term relationships. This action cannot be undone.', 'codingbunny-database-cleaner') . '"' : '',
            esc_html(
                sprintf(
                    /* translators: %d: total number of unused and orphaned term relationships */
                    __('Delete unused & orphaned term relationships (%d)', 'codingbunny-database-cleaner'),
                    $count_enhanced
                )
            )
        );

        echo '</div>';
        echo '<div class="cbdc-top-pagination-right" style="margin-left:auto;">';
        $this->print_pagination($paged, $pages, 'term-relationships', $orderby, $order, $filter);
        echo '</div>';
        echo '</div>';

        $col_count = is_multisite() ? 9 : 8;

        echo '<table class="widefat cbdc-table" cellspacing="0"><thead><tr>';
        $this->print_bulk_checkbox_column_header('cbdc-bulk-check-all-term-relationships');
        $this->print_sortable_header('term_name', __('Term', 'codingbunny-database-cleaner'), $orderby, $order, 'term-relationships', $filter);
        $this->print_sortable_header('taxonomy', __('Taxonomy', 'codingbunny-database-cleaner'), $orderby, $order, 'term-relationships', $filter);
        $this->print_sortable_header('size_bytes', __('Size', 'codingbunny-database-cleaner'), $orderby, $order, 'term-relationships', $filter);
        $this->print_sortable_header('object_id', __('Post ID', 'codingbunny-database-cleaner'), $orderby, $order, 'term-relationships', $filter);
        echo '<th>' . esc_html__('Origin', 'codingbunny-database-cleaner') . '</th>';
        echo '<th>' . esc_html__('Status', 'codingbunny-database-cleaner') . '</th>';
        if (is_multisite()) {
            echo '<th>' . esc_html__('Site', 'codingbunny-database-cleaner') . '</th>';
        }
        echo '<th>' . esc_html__('Actions', 'codingbunny-database-cleaner') . '</th>';
        echo '</tr></thead><tbody>';

        if (empty($page_rows)) {
            echo '<tr><td colspan="' . esc_attr($col_count) . '">' . esc_html__('No term relationships found.', 'codingbunny-database-cleaner') . '</td></tr>';
        } else {
            foreach ($page_rows as $row) {
                $this->render_term_relationships_row($row);
            }
        }

        echo '</tbody></table>';

        echo '<div class="cbdc-bottom-pagination" style="margin-top:0.5em;text-align:right;">';
        $this->print_pagination($paged, $pages, 'term-relationships', $orderby, $order, $filter);
        echo '</div>';

        echo '</div>';
    }

    protected function render_term_relationships_row(array $row)
    {
        $allowed_kses = ['span' => ['class' => []], 'br' => []];

        $object_id = isset($row['object_id']) ? (int) $row['object_id'] : 0;
        $term_taxonomy_id = isset($row['term_taxonomy_id']) ? (int) $row['term_taxonomy_id'] : 0;
        $taxonomy = isset($row['taxonomy']) ? (string) $row['taxonomy'] : '';
        $term_name = isset($row['term_name']) ? (string) $row['term_name'] : '';
        $size_bytes = isset($row['size_bytes']) ? (int) $row['size_bytes'] : CBDC_REL_ROW_BYTES;
        $site_id = isset($row['site_id']) ? (int) $row['site_id'] : (int) get_current_blog_id();
        $verified = !isset($row['verified']) || !empty($row['verified']);
        $is_orphaned = $this->is_term_relationship_row_orphaned($row);
        $origin_uninstalled = !empty($row['origin_uninstalled']);
        $installed = !empty($row['installed']);
        $is_deletable = $this->is_term_relationship_row_deletable($row);
        $origins = $this->resolve_term_relationships_origins($row);

        $row_class = '';

        if ($is_orphaned) {
            $row_class = 'cbdc-row-orphaned';
        } elseif ($origin_uninstalled) {
            $row_class = 'cbdc-row-uninstalled';
        }

        echo '' !== $row_class ? '<tr class="' . esc_attr($row_class) . '">' : '<tr>';

        if ($is_deletable) {
            echo '<td style="text-align:center;"><input type="checkbox" class="cbdc-bulk-check-item-term-relationships" name="items[]" value="' . esc_attr($site_id . '|' . $object_id . '|' . $term_taxonomy_id) . '" form="cbdc-form-term-relationships-bulk" /></td>';
        } else {
            echo '<td style="text-align:center;"></td>';
        }

        echo '<td class="cbdc-mono">';
        if ('' !== $term_name) {
            echo esc_html($term_name);
        } else {
            echo '<em>' . esc_html__('Deleted term', 'codingbunny-database-cleaner') . '</em>';
        }
        echo '</td>';

        echo '<td class="cbdc-mono">';
        if ('' !== $taxonomy) {
            echo esc_html($taxonomy);
        } else {
            echo '<em>' . esc_html__('n/a', 'codingbunny-database-cleaner') . '</em>';
        }
        echo '</td>';

        echo '<td>' . esc_html(function_exists('cbdc_format_size') ? cbdc_format_size($size_bytes) : (string) $size_bytes) . '</td>';
        echo '<td>' . esc_html(number_format_i18n($object_id)) . '</td>';

        $origin_html_arr = [];

        if (empty($origins)) {
            $oclass = method_exists($this, 'get_origin_class') ? $this->get_origin_class('Unknown', false) : '';
            $origin_html_arr[] = '<span class="' . esc_attr($oclass) . '"><span class="cbdc-origin-badge-not-installed"></span> ' . esc_html__('Unknown', 'codingbunny-database-cleaner') . '</span>';
        } else {
            foreach ($origins as $o) {
                $o_label = (string) $o;
                $oclass = method_exists($this, 'get_origin_class') ? $this->get_origin_class($o_label, $installed) : '';
                $badge = $installed ? '<span class="cbdc-origin-badge-installed"></span>' : '<span class="cbdc-origin-badge-not-installed"></span>';
                $origin_html_arr[] = '<span class="' . esc_attr($oclass) . '">' . $badge . ' ' . esc_html($o_label) . '</span>';
            }
        }

        echo '<td>' . wp_kses(implode('<br/>', $origin_html_arr), $allowed_kses) . '</td>';

        echo '<td>';
        if ($is_orphaned) {
            echo '<span class="cbdc-status-badge cbdc-status-orphaned">' . esc_html__('Orphaned', 'codingbunny-database-cleaner') . '</span>';
        } elseif (!$verified) {
            echo '<span class="cbdc-status-badge cbdc-status-unknown">' . esc_html__('Not verifiable', 'codingbunny-database-cleaner') . '</span>';
        } elseif ($origin_uninstalled) {
            echo '<span class="cbdc-status-badge cbdc-status-unused">' . esc_html__('Unused', 'codingbunny-database-cleaner') . '</span>';
        } elseif ($installed) {
            echo '<span class="cbdc-status-badge cbdc-status-used">' . esc_html__('In use', 'codingbunny-database-cleaner') . '</span>';
        } elseif ($this->is_term_relationships_origin_unknown($origins)) {
            echo '<span class="cbdc-status-badge cbdc-status-unknown">' . esc_html__('Unknown', 'codingbunny-database-cleaner') . '</span>';
        } else {
            echo '<span class="cbdc-status-badge cbdc-status-used">' . esc_html__('In use', 'codingbunny-database-cleaner') . '</span>';
        }
        echo '</td>';

        if (is_multisite()) {
            echo '<td>' . esc_html(number_format_i18n($site_id)) . '</td>';
        }

        echo '<td><div class="cbdc-actions-group">';

        if ($is_deletable) {
            printf(
                '<button type="submit" form="cbdc-form-term-relationships-single" formaction="%1$s" class="button button-small button-link-delete" data-cbdc-confirm="%2$s"><span class="dashicons dashicons-trash" aria-hidden="true"></span> %3$s</button>',
                esc_url(
                    $this->get_term_relationships_action_url('cbdc_delete_term_relationship_single', [
                        'object_id' => $object_id,
                        'term_taxonomy_id' => $term_taxonomy_id,
                        'site_id' => $site_id,
                    ])
                ),
                esc_attr__('Confirm deletion of this term relationship?', 'codingbunny-database-cleaner'),
                esc_html__('Delete', 'codingbunny-database-cleaner')
            );
        } else {
            echo '<button type="button" class="button button-small button-link-delete" disabled><span class="dashicons dashicons-trash" aria-hidden="true"></span> ' . esc_html__('Delete', 'codingbunny-database-cleaner') . '</button>';
        }

        echo '</div></td>';
        echo '</tr>';
    }

    protected function redirect_term_relationships_result($notice, $tr_notice = '')
    {
        $args = ['page' => 'codingbunny-database-cleaner', 'tab' => 'term-relationships'];

        if ('' !== $notice) {
            $args['cbdc_notice'] = $notice;
        }

        if ('' !== $tr_notice) {
            $args['cbdc_tr_notice'] = $tr_notice;
        }

        $skipped = (int) cbdc_term_relationships_state('skipped');

        if ($skipped > 0) {
            $args['cbdc_tr_skipped'] = $skipped;
        }

        wp_safe_redirect(add_query_arg($args, admin_url('admin.php')));
        exit();
    }

    protected function redirect_term_relationships_invalid()
    {
        wp_safe_redirect($this->get_admin_redirect_url('term-relationships', 'invalid_request'));
        exit();
    }

    protected function parse_posted_term_relationship_items()
    {
        $items_raw = isset($_POST['items']) ? array_map('sanitize_text_field', array_map('wp_unslash', (array) $_POST['items'])) : []; // phpcs:ignore WordPress.Security.NonceVerification.Missing
        $items = [];

        foreach ($items_raw as $value) {
            $parts = explode('|', (string) $value);

            if (3 !== count($parts)) {
                continue;
            }

            $object_id = absint($parts[1]);
            $term_taxonomy_id = absint($parts[2]);

            if ($object_id <= 0 || $term_taxonomy_id <= 0) {
                continue;
            }

            $items[] = [
                'site_id' => absint($parts[0]),
                'object_id' => $object_id,
                'term_taxonomy_id' => $term_taxonomy_id,
            ];
        }

        return $items;
    }

    public function handle_delete_term_relationships_bulk()
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Access denied.', 'codingbunny-database-cleaner'));
        }

        check_admin_referer('cbdc_delete_term_relationships_bulk', 'cbdc_nonce_bulk');

        $allowed = ['delete_selected', 'delete_enhanced'];
        $bulk_action = isset($_POST['cbdc-bulk-action']) ? sanitize_text_field(wp_unslash($_POST['cbdc-bulk-action'])) : '';

        if (!in_array($bulk_action, $allowed, true)) {
            $this->redirect_term_relationships_invalid();
        }

        if ('delete_enhanced' === $bulk_action) {
            $combined = array_merge($this->collect_deletable_unused_term_relationships(), $this->collect_deletable_orphaned_term_relationships());
            $seen = [];
            $to_delete = [];

            foreach ($combined as $row) {
                $key = (int) $row['site_id'] . '_' . (int) $row['object_id'] . '_' . (int) $row['term_taxonomy_id'];

                if (!isset($seen[$key])) {
                    $seen[$key] = true;
                    $to_delete[] = [
                        'object_id' => (int) $row['object_id'],
                        'term_taxonomy_id' => (int) $row['term_taxonomy_id'],
                        'site_id' => (int) $row['site_id'],
                    ];
                }
            }
        } else {
            $to_delete = $this->filter_deletable_term_relationship_pairs($this->parse_posted_term_relationship_items());
        }

        if (empty($to_delete)) {
            $this->redirect_term_relationships_invalid();
        }

        cbdc_delete_term_relationships_by_ids($to_delete);
        $this->flush_all_caches();

        $this->redirect_term_relationships_result('tr_deleted');
    }

    public function handle_delete_term_relationship_single()
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Access denied.', 'codingbunny-database-cleaner'));
        }

        check_admin_referer('cbdc_delete_tr_single', 'cbdc_nonce');

        // phpcs:disable WordPress.Security.NonceVerification.Recommended
        $object_id = isset($_REQUEST['object_id']) ? absint(wp_unslash($_REQUEST['object_id'])) : 0;
        $term_taxonomy_id = isset($_REQUEST['term_taxonomy_id']) ? absint(wp_unslash($_REQUEST['term_taxonomy_id'])) : 0;
        $site_id = isset($_REQUEST['site_id']) ? absint(wp_unslash($_REQUEST['site_id'])) : 0;
        // phpcs:enable WordPress.Security.NonceVerification.Recommended

        if ($object_id <= 0 || $term_taxonomy_id <= 0) {
            $this->redirect_term_relationships_invalid();
        }

        if ($site_id > 0 && cbdc_term_relationships_resolve_site_id($site_id) <= 0) {
            $this->redirect_term_relationships_result('', 'site_denied');
        }

        $row = $this->find_term_relationship_row($object_id, $term_taxonomy_id, $site_id > 0 ? $site_id : null);

        if (!$row) {
            $this->redirect_term_relationships_invalid();
        }

        if (isset($row['verified']) && !$row['verified']) {
            $this->redirect_term_relationships_result('', 'unverified_site');
        }

        if (!$this->is_term_relationship_row_deletable($row)) {
            $this->redirect_term_relationships_result('', 'not_deletable');
        }

        cbdc_delete_term_relationships_by_ids([
            [
                'object_id' => $object_id,
                'term_taxonomy_id' => $term_taxonomy_id,
                'site_id' => (int) $row['site_id'],
            ],
        ]);

        $this->flush_all_caches();

        $this->redirect_term_relationships_result('tr_deleted');
    }
}
