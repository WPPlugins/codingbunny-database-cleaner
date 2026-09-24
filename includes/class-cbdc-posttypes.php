<?php
if (!defined('ABSPATH')) {
    exit();
}

defined('CBDC_PT_CACHE_TTL') || define('CBDC_PT_CACHE_TTL', 10 * MINUTE_IN_SECONDS);
defined('CBDC_PT_CACHE_MAX_BYTES') || define('CBDC_PT_CACHE_MAX_BYTES', 4194304);
defined('CBDC_PT_DELETE_BATCH') || define('CBDC_PT_DELETE_BATCH', 200);
defined('CBDC_PT_BATCH_DELAY') || define('CBDC_PT_BATCH_DELAY', 0);
defined('CBDC_PT_MAX_DELETES_PER_OPERATION') || define('CBDC_PT_MAX_DELETES_PER_OPERATION', 10000);
defined('CBDC_ENABLE_DB_OPERATIONS_LOG') || define('CBDC_ENABLE_DB_OPERATIONS_LOG', false);
defined('CBDC_MULTISITE_MAX_SITES') || define('CBDC_MULTISITE_MAX_SITES', 200);
defined('CBDC_PT_CACHE_KEY_PREFIX') || define('CBDC_PT_CACHE_KEY_PREFIX', 'cbdc_posttypes_');
defined('CBDC_PT_CACHE_VERSION_OPTION') || define('CBDC_PT_CACHE_VERSION_OPTION', 'cbdc_posttypes_cache_version');
defined('CBDC_PT_PER_PAGE_DEFAULT') || define('CBDC_PT_PER_PAGE_DEFAULT', 50);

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

function cbdc_posttypes_state($key, $value = null)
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

function cbdc_posttypes_log($message)
{
    if (!CBDC_ENABLE_DB_OPERATIONS_LOG) {
        return;
    }

    error_log('[CBDC PostTypes] ' . (string) $message); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
}

function cbdc_posttypes_cache_version()
{
    $version = (int) get_site_option(CBDC_PT_CACHE_VERSION_OPTION, 1);
    return $version > 0 ? $version : 1;
}

function cbdc_posttypes_bump_cache_version()
{
    update_site_option(CBDC_PT_CACHE_VERSION_OPTION, cbdc_posttypes_cache_version() + 1);
}

function cbdc_posttypes_cache_key()
{
    $version = function_exists('cbdc_get_patterns_version') ? (string) cbdc_get_patterns_version() : '0';
    return CBDC_PT_CACHE_KEY_PREFIX . md5($version . '|' . cbdc_posttypes_cache_version() . '|' . implode(',', cbdc_posttypes_excluded_types()));
}

function cbdc_posttypes_excluded_types()
{
    if (function_exists('cbdc_posts_excluded_types')) {
        return cbdc_posts_excluded_types();
    }

    $types = [];

    foreach ((array) apply_filters('cbdc_posts_excluded_post_types', []) as $type) {
        $type = sanitize_key((string) $type);

        if ('' !== $type && 'revision' !== $type && 'attachment' !== $type) {
            $types[] = $type;
        }
    }

    $types = array_values(array_unique($types));
    sort($types);

    return $types;
}

function cbdc_posttypes_exclusion_sql()
{
    if (function_exists('cbdc_posts_type_exclusion')) {
        return cbdc_posts_type_exclusion('post_type');
    }

    $types = cbdc_posttypes_excluded_types();

    if (empty($types)) {
        return ['sql' => '', 'params' => []];
    }

    return ['sql' => 'post_type NOT IN ( ' . implode(', ', array_fill(0, count($types), '%s')) . ' )', 'params' => $types];
}

function cbdc_posttypes_is_excluded($slug)
{
    return in_array((string) $slug, cbdc_posttypes_excluded_types(), true);
}

function cbdc_posttypes_cache_id($suffix)
{
    return cbdc_posttypes_cache_key() . '_' . sanitize_key((string) $suffix);
}

function cbdc_posttypes_cache_get($suffix)
{
    $key = cbdc_posttypes_cache_id($suffix);

    $data = wp_cache_get($key, 'cbdc');
    if (false !== $data) {
        return $data;
    }

    $data = CBDC_Cache_Bucket::get(CBDC_PT_CACHE_KEY_PREFIX, $key);
    if (false !== $data) {
        wp_cache_set($key, $data, 'cbdc', CBDC_PT_CACHE_TTL);
        return $data;
    }

    return false;
}

function cbdc_posttypes_cache_set($suffix, $data, $ttl = null)
{
    $key = cbdc_posttypes_cache_id($suffix);
    $ttl = null === $ttl ? (int) CBDC_PT_CACHE_TTL : (int) $ttl;

    wp_cache_set($key, $data, 'cbdc', $ttl);

    $max_bytes = (int) apply_filters('cbdc_pt_cache_max_bytes', CBDC_PT_CACHE_MAX_BYTES, $suffix);

    if ($max_bytes > 0 && strlen((string) maybe_serialize($data)) > $max_bytes) {
        cbdc_posttypes_log(sprintf('payload "%s" exceeds %d bytes, persistent cache skipped', $suffix, $max_bytes));
        return;
    }

    CBDC_Cache_Bucket::set(CBDC_PT_CACHE_KEY_PREFIX, $key, $data, $ttl);
}

function cbdc_flush_posttypes_cache()
{
    cbdc_posttypes_bump_cache_version();
    CBDC_Cache_Bucket::flush(CBDC_PT_CACHE_KEY_PREFIX);

    if (function_exists('wp_cache_supports') && wp_cache_supports('flush_group')) {
        wp_cache_flush_group('cbdc');
    }
}

function cbdc_posttypes_user_can_read_network()
{
    if (!is_multisite()) {
        return true;
    }

    if (!function_exists('is_user_logged_in') || !is_user_logged_in()) {
        return true;
    }

    return current_user_can('manage_network');
}

function cbdc_get_posttypes_site_ids()
{
    if (!is_multisite()) {
        return [(int) get_current_blog_id()];
    }

    if (!cbdc_posttypes_user_can_read_network()) {
        return [(int) get_current_blog_id()];
    }

    $cached = cbdc_posttypes_cache_get('site_ids');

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

    cbdc_posttypes_cache_set('site_ids', $site_ids, DAY_IN_SECONDS);

    return $site_ids;
}

function cbdc_posttypes_resolve_site_id($site_id)
{
    $site_id = absint($site_id);

    if ($site_id <= 0) {
        return (int) get_current_blog_id();
    }

    if ($site_id === (int) get_current_blog_id()) {
        return $site_id;
    }

    return in_array($site_id, cbdc_get_posttypes_site_ids(), true) ? $site_id : 0;
}

function cbdc_posttypes_switch($site_id)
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

function cbdc_posttypes_restore($switched = true)
{
    if (is_multisite() && $switched) {
        restore_current_blog();
    }
}

function cbdc_get_protected_post_types()
{
    $defaults = [
        'post',
        'page',
        'attachment',
        'revision',
        'nav_menu_item',
        'custom_css',
        'customize_changeset',
        'oembed_cache',
        'user_request',
        'wp_block',
        'wp_template',
        'wp_template_part',
        'wp_global_styles',
        'wp_navigation',
        'wp_font_family',
        'wp_font_face',
    ];

    return array_map('strval', (array) apply_filters('cbdc_protected_post_types', $defaults));
}

function cbdc_is_protected_post_type($slug)
{
    $slug = (string) $slug;

    if ('' === $slug) {
        return true;
    }

    if (in_array(strtolower($slug), array_map('strtolower', cbdc_get_protected_post_types()), true)) {
        return true;
    }

    return (bool) apply_filters('cbdc_is_protected_post_type', false, $slug);
}

function cbdc_posttypes_excluded_statuses($slug = '')
{
    return 'attachment' === (string) $slug ? ['auto-draft'] : ['auto-draft', 'inherit'];
}

function cbdc_posttypes_scan_site($site_id)
{
    $site_id = (int) $site_id;
    $cache_suffix = 'scan_' . $site_id;
    $cached = cbdc_posttypes_cache_get($cache_suffix);

    if (false !== $cached && is_array($cached)) {
        return $cached;
    }

    global $wpdb;

    $exclusion = cbdc_posttypes_exclusion_sql();
    $scan_sql = 'SELECT post_type, post_status, COUNT(*) AS cnt, COALESCE(SUM(LENGTH(post_content) + LENGTH(post_title) + LENGTH(post_excerpt)), 0) AS sz FROM ' . $wpdb->posts . ('' === $exclusion['sql'] ? '' : ' WHERE ' . $exclusion['sql']) . ' GROUP BY post_type, post_status';

    $rows = $wpdb->get_results(
        empty($exclusion['params']) ? $scan_sql : $wpdb->prepare($scan_sql, $exclusion['params']), // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
        ARRAY_A
    ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

    $scan = [
        'types' => [],
        'revisions' => 0,
        'revisions_size' => 0,
        'auto_drafts' => 0,
        'auto_drafts_size' => 0,
        'trashed' => 0,
        'trashed_size' => 0,
    ];

    foreach ((array) $rows as $row) {
        $type = isset($row['post_type']) ? (string) $row['post_type'] : '';
        $status = isset($row['post_status']) ? (string) $row['post_status'] : '';
        $cnt = isset($row['cnt']) ? (int) $row['cnt'] : 0;
        $size = isset($row['sz']) ? (int) $row['sz'] : 0;

        if ('' === $type || cbdc_posttypes_is_excluded($type)) {
            continue;
        }

        if (!isset($scan['types'][$type])) {
            $scan['types'][$type] = ['total' => 0, 'size' => 0, 'statuses' => []];
        }

        $scan['types'][$type]['statuses'][$status] = $cnt;

        if (!in_array($status, cbdc_posttypes_excluded_statuses($type), true)) {
            $scan['types'][$type]['total'] += $cnt;
            $scan['types'][$type]['size'] += $size;
        }

        if ('revision' === $type) {
            $scan['revisions'] += $cnt;
            $scan['revisions_size'] += $size;
        }

        if ('auto-draft' === $status) {
            $scan['auto_drafts'] += $cnt;
            $scan['auto_drafts_size'] += $size;
        }

        if ('trash' === $status) {
            $scan['trashed'] += $cnt;
            $scan['trashed_size'] += $size;
        }
    }

    $wpdb->flush();

    cbdc_posttypes_cache_set($cache_suffix, $scan);

    return $scan;
}

function cbdc_posttypes_registered_for_site($site_id)
{
    $site_id = (int) $site_id;

    if ($site_id !== (int) get_current_blog_id()) {
        $supplied = apply_filters('cbdc_posttypes_registered_slugs', null, $site_id);

        return is_array($supplied) ? ['slugs' => array_map('strval', $supplied), 'objects' => [], 'verified' => true] : ['slugs' => [], 'objects' => [], 'verified' => false];
    }

    $objects = get_post_types([], 'objects');

    return [
        'slugs' => array_map('strval', array_keys((array) $objects)),
        'objects' => (array) $objects,
        'verified' => true,
    ];
}

function cbdc_posttypes_resolve_origin($slug, $built_in = false)
{
    static $memo = [];

    $slug = (string) $slug;
    $memo_key = ($built_in ? '1|' : '0|') . $slug;

    if (array_key_exists($memo_key, $memo)) {
        return $memo[$memo_key];
    }

    if ($built_in) {
        return $memo[$memo_key] = [
            'origin' => 'WordPress core',
            'origins_matched' => ['WordPress core'],
            'installed' => 1,
        ];
    }

    $det = function_exists('cbdc_guess_origin_details') ? cbdc_guess_origin_details($slug, 'posttype') : [];
    $origins_matched = isset($det['origins']) ? (array) $det['origins'] : [];

    if (function_exists('cbdc_filter_active_origins')) {
        $origins_matched = cbdc_filter_active_origins($origins_matched, ['needle' => $slug, 'type' => 'posttype']);
    }

    $origins_matched = array_values(array_unique(array_filter($origins_matched)));
    $installed = false;

    if (function_exists('cbdc_is_origin_installed')) {
        foreach ($origins_matched as $om) {
            if (cbdc_is_origin_installed($om, ['needle' => $slug, 'type' => 'posttype', 'origins_matched' => $origins_matched])) {
                $installed = true;
                break;
            }
        }
    }

    return $memo[$memo_key] = [
        'origin' => !empty($origins_matched) ? (string) $origins_matched[0] : 'Unknown',
        'origins_matched' => $origins_matched,
        'installed' => $installed ? 1 : 0,
    ];
}

function cbdc_build_posttypes_data($search = '')
{
    $search = sanitize_text_field((string) $search);

    $info = [];
    $totals = [
        'revisions' => 0,
        'revisions_size' => 0,
        'auto_drafts' => 0,
        'auto_drafts_size' => 0,
        'trashed' => 0,
        'trashed_size' => 0,
    ];

    foreach (cbdc_get_posttypes_site_ids() as $site_id) {
        $site_id = (int) $site_id;

        $registry = cbdc_posttypes_registered_for_site($site_id);

        $switched = cbdc_posttypes_switch($site_id);
        $scan = cbdc_posttypes_scan_site($site_id);
        cbdc_posttypes_restore($switched);

        foreach ($totals as $key => $unused_value) {
            $totals[$key] += isset($scan[$key]) ? (int) $scan[$key] : 0;
        }

        $seen = [];

        foreach ($registry['objects'] as $slug => $obj) {
            $slug = (string) $slug;
            $seen[$slug] = true;

            if (cbdc_posttypes_is_excluded($slug)) {
                continue;
            }

            if ('' !== $search && false === mb_stripos($slug, $search, 0, 'UTF-8')) {
                continue;
            }

            $built_in = (bool) $obj->_builtin;
            $oc = cbdc_posttypes_resolve_origin($slug, $built_in);
            $stats = isset($scan['types'][$slug]) ? $scan['types'][$slug] : ['total' => 0, 'size' => 0];

            $info[] = [
                'slug' => $slug,
                'label' => (string) $obj->label,
                'public' => (bool) $obj->public,
                'show_ui' => (bool) $obj->show_ui,
                'built_in' => $built_in,
                'registered' => true,
                'verified' => true,
                'orphan' => false,
                'protected' => cbdc_is_protected_post_type($slug) ? 1 : 0,
                'total' => (int) $stats['total'],
                'size_bytes' => (int) $stats['size'],
                'origin' => $oc['origin'],
                'origins_matched' => $oc['origins_matched'],
                'installed' => $oc['installed'],
                'site_id' => $site_id,
            ];
        }

        foreach (array_keys($scan['types']) as $db_slug) {
            $db_slug = (string) $db_slug;

            if (isset($seen[$db_slug]) || in_array($db_slug, $registry['slugs'], true)) {
                continue;
            }

            if ('' !== $search && false === mb_stripos($db_slug, $search, 0, 'UTF-8')) {
                continue;
            }

            $stats = $scan['types'][$db_slug];

            if ((int) $stats['total'] <= 0) {
                continue;
            }

            $oc = cbdc_posttypes_resolve_origin($db_slug, false);

            $info[] = [
                'slug' => $db_slug,
                'label' => $db_slug,
                'public' => false,
                'show_ui' => false,
                'built_in' => false,
                'registered' => false,
                'verified' => (bool) $registry['verified'],
                'orphan' => (bool) $registry['verified'],
                'protected' => cbdc_is_protected_post_type($db_slug) ? 1 : 0,
                'total' => (int) $stats['total'],
                'size_bytes' => (int) $stats['size'],
                'origin' => $oc['origin'],
                'origins_matched' => $oc['origins_matched'],
                'installed' => $oc['installed'],
                'site_id' => $site_id,
            ];
        }
    }

    $posts = 0;

    foreach ($info as $row) {
        if (isset($row['slug']) && 'revision' === $row['slug']) {
            continue;
        }

        $posts += isset($row['total']) ? (int) $row['total'] : 0;
    }

    return [
        'rows' => $info,
        'total' => count($info),
        'summary' => array_merge(
            [
                'types' => count($info),
                'posts' => $posts,
            ],
            $totals
        ),
    ];
}

function cbdc_get_posttypes_payload($search = '')
{
    $search = sanitize_text_field((string) $search);
    $suffix = '' === $search ? 'rows' : 'rows_' . md5($search);

    $cached = cbdc_posttypes_cache_get($suffix);

    if (false !== $cached && is_array($cached) && isset($cached['rows'])) {
        return $cached;
    }

    $data = cbdc_build_posttypes_data($search);
    cbdc_posttypes_cache_set($suffix, $data);

    return $data;
}

function cbdc_get_posttypes_info($search = '')
{
    $payload = cbdc_get_posttypes_payload($search);

    return isset($payload['rows']) && is_array($payload['rows']) ? $payload['rows'] : [];
}

function cbdc_get_posttypes_count()
{
    return (int) cbdc_get_posttypes_payload('')['total'];
}

function cbdc_get_posttypes_summary()
{
    return cbdc_get_posttypes_payload('')['summary'];
}

function cbdc_posttypes_delete_batches($where_sql, array $where_params, $site_id, $batch_size, $budget)
{
    global $wpdb;

    $batch = max(1, (int) apply_filters('cbdc_pt_delete_batch', $batch_size ?: CBDC_PT_DELETE_BATCH));
    $delay = max(0, (int) apply_filters('cbdc_pt_batch_delay', CBDC_PT_BATCH_DELAY));
    $budget = $budget > 0 ? (int) $budget : PHP_INT_MAX;

    $deleted = 0;
    $attempted = [];
    $exclusion = cbdc_posttypes_exclusion_sql();

    if ('' !== $exclusion['sql']) {
        $where_sql = '( ' . $where_sql . ' ) AND ' . $exclusion['sql'];
        $where_params = array_merge($where_params, $exclusion['params']);
    }

    while ($deleted < $budget) {
        $take = (int) min($batch, $budget - $deleted);
        $params = $where_params;
        $params[] = $take;

        $ids = $wpdb->get_col($wpdb->prepare('SELECT ID FROM ' . $wpdb->posts . ' WHERE ' . $where_sql . ' ORDER BY ID ASC LIMIT %d', $params)); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
        $ids = array_map('intval', (array) $ids);

        if (empty($ids)) {
            break;
        }

        $fresh = 0;
        $removed_this_pass = 0;

        foreach ($ids as $id) {
            if (isset($attempted[$id])) {
                continue;
            }

            $attempted[$id] = true;
            $fresh++;

            if (wp_delete_post($id, true)) {
                $deleted++;
                $removed_this_pass++;
            }

            if ($deleted >= $budget) {
                break;
            }
        }

        if (0 === $fresh || 0 === $removed_this_pass) {
            if ($fresh > 0) {
                cbdc_posttypes_log(sprintf('%d posts refused deletion on site %d, batch loop stopped', $fresh, (int) $site_id));
            }
            break;
        }

        if ($delay > 0 && $deleted < $budget) {
            sleep($delay); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.prevent_path_disclosure_sleep
        }
    }

    return $deleted;
}

function cbdc_delete_posts_by_type_and_status($post_type, $status, $batch_size = 200, $site_id = null)
{
    $post_type = sanitize_key($post_type);
    $status = sanitize_key($status);

    if ('' === $post_type || '' === $status) {
        return 0;
    }

    if (cbdc_is_protected_post_type($post_type) || cbdc_posttypes_is_excluded($post_type)) {
        cbdc_posttypes_state('protected', (int) cbdc_posttypes_state('protected') + 1);
        cbdc_posttypes_log(sprintf('protected post type refused: %s', $post_type));

        return 0;
    }

    $target = null === $site_id ? (int) get_current_blog_id() : cbdc_posttypes_resolve_site_id($site_id);

    if ($target <= 0) {
        return 0;
    }

    $switched = cbdc_posttypes_switch($target);

    $max = (int) apply_filters('cbdc_pt_max_deletes_per_operation', CBDC_PT_MAX_DELETES_PER_OPERATION);
    $deleted = cbdc_posttypes_delete_batches('post_type = %s AND post_status = %s', [$post_type, $status], $target, $batch_size, $max);

    cbdc_posttypes_restore($switched);

    if ($deleted > 0) {
        cbdc_flush_posttypes_cache();
    }

    return $deleted;
}

function cbdc_delete_all_posts_by_status($status, $batch_size = 200, $site_id = null)
{
    $status = sanitize_key($status);

    if ('' === $status) {
        return 0;
    }

    $target = null === $site_id ? (int) get_current_blog_id() : cbdc_posttypes_resolve_site_id($site_id);

    if ($target <= 0) {
        return 0;
    }

    $switched = cbdc_posttypes_switch($target);

    $max = (int) apply_filters('cbdc_pt_max_deletes_per_operation', CBDC_PT_MAX_DELETES_PER_OPERATION);
    $deleted = cbdc_posttypes_delete_batches('post_status = %s', [$status], $target, $batch_size, $max);

    cbdc_posttypes_restore($switched);

    if ($deleted > 0) {
        cbdc_flush_posttypes_cache();
    }

    return $deleted;
}

function cbdc_posttypes_notice_map()
{
    return [
        'protected_posttype' => ['notice notice-error', __('That post type is registered by WordPress or by an active plugin and cannot be deleted.', 'codingbunny-database-cleaner')],
        'unverified_site' => ['notice notice-error', __('Post types on other sites of the network cannot be verified from here, so they cannot be deleted.', 'codingbunny-database-cleaner')],
        'site_denied' => ['notice notice-error', __('You do not have permission to manage post types for that site.', 'codingbunny-database-cleaner')],
    ];
}

function cbdc_posttypes_admin_notices()
{
    if (!current_user_can('manage_options')) {
        return;
    }

    $notice = isset($_GET['cbdc_posttypes_notice']) ? sanitize_key(wp_unslash($_GET['cbdc_posttypes_notice'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
    $skipped = isset($_GET['cbdc_posttypes_skipped']) ? absint(wp_unslash($_GET['cbdc_posttypes_skipped'])) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
    $protected = isset($_GET['cbdc_posttypes_protected']) ? absint(wp_unslash($_GET['cbdc_posttypes_protected'])) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended

    $map = cbdc_posttypes_notice_map();

    if ('' !== $notice && isset($map[$notice])) {
        echo '<div class="notice ' . esc_attr($map[$notice][0]) . ' is-dismissible"><p>' . esc_html($map[$notice][1]) . '</p></div>';
    }

    $parts = [];

    if ($skipped > 0) {
        $parts[] = sprintf(
            /* translators: %s: Number of posts that were not processed */
            _n('%s post was skipped because of the per-operation limit.', '%s posts were skipped because of the per-operation limit.', $skipped, 'codingbunny-database-cleaner'),
            number_format_i18n($skipped)
        );
    }

    if ($protected > 0) {
        $parts[] = sprintf(
            /* translators: %s: Number of protected post types */
            _n('%s post type was skipped because it is protected.', '%s post types were skipped because they are protected.', $protected, 'codingbunny-database-cleaner'),
            number_format_i18n($protected)
        );
    }

    if (!empty($parts)) {
        echo '<div class="notice notice-warning is-dismissible"><p>' . esc_html(implode(' ', $parts)) . '</p></div>';
    }
}

if (is_admin()) {
    add_action('admin_notices', 'cbdc_posttypes_admin_notices');
}

trait CBDC_Admin_Posttypes
{
    protected function get_posttypes_action_url($action, array $extra = [])
    {
        return add_query_arg(array_merge(['action' => $action], $extra), admin_url('admin-post.php'));
    }

    protected function resolve_posttypes_origins(array $row)
    {
        $origins = isset($row['origins_matched']) ? (array) $row['origins_matched'] : [];

        if (empty($origins) && isset($row['origin'])) {
            $origins = [(string) $row['origin']];
        }

        return array_values(array_unique(array_filter($origins)));
    }

    protected function is_posttype_origin_unknown(array $origins)
    {
        return empty($origins) || (1 === count($origins) && 'Unknown' === (string) $origins[0]);
    }

    protected function is_posttype_row_protected(array $row)
    {
        if (!empty($row['built_in'])) {
            return true;
        }

        if (isset($row['protected'])) {
            return (bool) $row['protected'];
        }

        return cbdc_is_protected_post_type(isset($row['slug']) ? $row['slug'] : '');
    }

    protected function is_posttype_row_deletable(array $row)
    {
        if ($this->is_posttype_row_protected($row)) {
            return false;
        }

        if (isset($row['verified']) && !$row['verified']) {
            return false;
        }

        $slug = isset($row['slug']) ? (string) $row['slug'] : '';

        if ('' === $slug) {
            return false;
        }

        if (function_exists('cbdc_is_force_deletable') && cbdc_is_force_deletable($slug, 'posttype')) {
            return true;
        }

        if (!empty($row['orphan'])) {
            return true;
        }

        if (!empty($row['installed'])) {
            return false;
        }

        $origins = $this->resolve_posttypes_origins($row);

        if ($this->is_posttype_origin_unknown($origins)) {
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

    protected function is_posttype_force_deletable($slug)
    {
        return '' !== (string) $slug && function_exists('cbdc_is_force_deletable') && cbdc_is_force_deletable($slug, 'posttype');
    }

    protected function get_posttypes_tab_counts(array $rows_all, $site_id_filter = 'all')
    {
        $cache_suffix = 'tabcounts_' . md5((string) $site_id_filter . '|' . count($rows_all));
        $cached = cbdc_posttypes_cache_get($cache_suffix);

        if (false !== $cached && is_array($cached)) {
            return $cached;
        }

        $counts = ['all' => 0, 'used' => 0, 'not-used' => 0, 'unknown' => 0];

        foreach ($rows_all as $row) {
            if ('all' !== (string) $site_id_filter && (string) $row['site_id'] !== (string) $site_id_filter) {
                continue;
            }

            $counts['all']++;

            $origins = $this->resolve_posttypes_origins($row);

            if ($this->is_posttype_row_deletable($row)) {
                $counts['not-used']++;
            } elseif (!empty($row['built_in']) || !empty($row['installed'])) {
                $counts['used']++;
            }

            if (empty($row['built_in']) && $this->is_posttype_origin_unknown($origins)) {
                $counts['unknown']++;
            }
        }

        cbdc_posttypes_cache_set($cache_suffix, $counts);

        return $counts;
    }

    protected function get_unused_posttypes_count($site_id_filter = 'all')
    {
        $suffix = 'unused_count_' . md5((string) $site_id_filter);
        $cached = cbdc_posttypes_cache_get($suffix);

        if (false !== $cached) {
            return (int) $cached;
        }

        $count = count($this->collect_deletable_unused_posttypes($site_id_filter));
        cbdc_posttypes_cache_set($suffix, $count);

        return $count;
    }

    protected function apply_posttypes_filter(array $rows_all, $filter, $site_id_filter = 'all')
    {
        $filtered = $rows_all;

        if ('all' !== (string) $site_id_filter) {
            $filtered = array_values(
                array_filter($filtered, static function ($row) use ($site_id_filter) {
                    return (string) $row['site_id'] === (string) $site_id_filter;
                })
            );
        }

        switch ($filter) {
            case 'used':
                return array_values(
                    array_filter($filtered, function ($r) {
                        return !$this->is_posttype_row_deletable($r) && (!empty($r['built_in']) || !empty($r['installed']));
                    })
                );

            case 'not-used':
                return array_values(
                    array_filter($filtered, function ($r) {
                        return $this->is_posttype_row_deletable($r);
                    })
                );

            case 'unknown':
                return array_values(
                    array_filter($filtered, function ($r) {
                        return empty($r['built_in']) && $this->is_posttype_origin_unknown($this->resolve_posttypes_origins($r));
                    })
                );

            default:
                return array_values($filtered);
        }
    }

    protected function sort_posttypes(array $rows, $orderby, $order)
    {
        $direction = 'asc' === $order ? 1 : -1;

        usort($rows, static function ($a, $b) use ($orderby, $direction) {
            if (in_array($orderby, ['total', 'site_id', 'size_bytes'], true)) {
                $cmp = (int) (isset($a[$orderby]) ? $a[$orderby] : 0) <=> (int) (isset($b[$orderby]) ? $b[$orderby] : 0);
            } else {
                $cmp = strcasecmp((string) (isset($a[$orderby]) ? $a[$orderby] : ''), (string) (isset($b[$orderby]) ? $b[$orderby] : ''));
            }

            if (0 === $cmp) {
                return strcasecmp((string) (isset($a['slug']) ? $a['slug'] : ''), (string) (isset($b['slug']) ? $b['slug'] : ''));
            }

            return $direction * $cmp;
        });

        return $rows;
    }

    protected function collect_deletable_unused_posttypes($site_id_filter = 'all')
    {
        $rows = [];

        foreach (cbdc_get_posttypes_info('') as $row) {
            if ('all' !== (string) $site_id_filter && (string) $row['site_id'] !== (string) $site_id_filter) {
                continue;
            }

            if ($this->is_posttype_row_deletable($row)) {
                $rows[] = $row;
            }
        }

        return $rows;
    }

    protected function filter_deletable_posttype_slugs(array $items)
    {
        if (empty($items)) {
            return [];
        }

        $index = [];

        foreach ($items as $item) {
            $slug = isset($item['slug']) ? sanitize_key($item['slug']) : '';
            $site = isset($item['site_id']) ? cbdc_posttypes_resolve_site_id($item['site_id']) : 0;

            if ('' !== $slug && $site > 0) {
                $index[$slug . '_' . $site] = true;
            }
        }

        $allowed = [];

        foreach (cbdc_get_posttypes_info('') as $row) {
            $key = $row['slug'] . '_' . (int) $row['site_id'];

            if (!isset($index[$key])) {
                continue;
            }

            if ($this->is_posttype_row_deletable($row)) {
                $allowed[] = ['slug' => (string) $row['slug'], 'site_id' => (int) $row['site_id']];
            }
        }

        return $allowed;
    }

    protected function find_posttype_row($slug, $site_id = null)
    {
        foreach (cbdc_get_posttypes_info('') as $row) {
            if ((string) $row['slug'] !== (string) $slug) {
                continue;
            }

            if (null === $site_id || (string) $row['site_id'] === (string) $site_id) {
                return $row;
            }
        }

        return false;
    }

    protected function get_site_filter_options_posttypes()
    {
        if (!is_multisite()) {
            return [];
        }

        $allowed = cbdc_get_posttypes_site_ids();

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

    protected function enqueue_posttypes_inline_script()
    {
        if (wp_script_is('cbdc-posttypes-screen', 'enqueued')) {
            return;
        }

        wp_register_script('cbdc-posttypes-screen', false, [], CBDC_PLUGIN_VERSION, true);
        wp_enqueue_script('cbdc-posttypes-screen');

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
        var screen = document.querySelector(".cbdc-posttypes-screen");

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

        wp_add_inline_script('cbdc-posttypes-screen', $script);
    }

    protected function print_posttypes_hidden_forms()
    {
        $post_url = esc_url(admin_url('admin-post.php'));

        echo '<form method="post" action="' . $post_url . '" id="cbdc-form-posttypes-bulk" style="display:none;">'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
        echo '<input type="hidden" name="action" value="cbdc_delete_posttypes_bulk" />';
        wp_nonce_field('cbdc_delete_posttypes_bulk', 'cbdc_nonce_bulk');
        echo '</form>';

        echo '<form method="post" action="' . $post_url . '" id="cbdc-form-posttypes-single" style="display:none;">'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
        wp_nonce_field('cbdc_delete_posts_by_type', 'cbdc_nonce');
        echo '</form>';
    }

    protected function render_posttypes_page($orderby = '', $order = '', $paged = 0, $filter = '')
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Access denied.', 'codingbunny-database-cleaner'));
        }

        $sortable_cols = ['slug', 'total', 'size_bytes'];
        $allowed_filters = ['all', 'used', 'not-used', 'unknown'];

        // phpcs:disable WordPress.Security.NonceVerification.Recommended
        $orderby = isset($_GET['orderby']) ? sanitize_text_field(wp_unslash($_GET['orderby'])) : ($orderby ?: 'slug');
        $order = isset($_GET['order']) ? sanitize_text_field(wp_unslash($_GET['order'])) : ($order ?: 'asc');
        $filter = isset($_GET['status']) ? sanitize_text_field(wp_unslash($_GET['status'])) : ($filter ?: 'all');
        $paged = isset($_GET['paged']) ? absint(wp_unslash($_GET['paged'])) : ((int) $paged ?: 1);
        $search = isset($_GET['cbdc_search']) ? sanitize_text_field(wp_unslash($_GET['cbdc_search'])) : '';
        $site_id_filter = isset($_GET['cbdc_site_id']) ? sanitize_text_field(wp_unslash($_GET['cbdc_site_id'])) : 'all';
        // phpcs:enable WordPress.Security.NonceVerification.Recommended

        $orderby = in_array($orderby, $sortable_cols, true) ? $orderby : 'slug';
        $order = 'desc' === strtolower($order) ? 'desc' : 'asc';
        $filter = in_array($filter, $allowed_filters, true) ? $filter : 'all';
        $paged = max(1, $paged);
        $per_page = max(1, (int) apply_filters('cbdc_pt_per_page', CBDC_PT_PER_PAGE_DEFAULT));

        if ('all' !== $site_id_filter) {
            $resolved = cbdc_posttypes_resolve_site_id($site_id_filter);
            $site_id_filter = $resolved > 0 ? (string) $resolved : 'all';
        }

        $rows_all = cbdc_get_posttypes_info('');
        $counts = $this->get_posttypes_tab_counts($rows_all, $site_id_filter);
        $rows = $this->apply_posttypes_filter($rows_all, $filter, $site_id_filter);

        if ('' !== $search) {
            $search_lc = mb_strtolower($search, 'UTF-8');
            $rows = array_values(
                array_filter($rows, static function ($r) use ($search_lc) {
                    return false !== mb_strpos(mb_strtolower(isset($r['slug']) ? (string) $r['slug'] : '', 'UTF-8'), $search_lc, 0, 'UTF-8');
                })
            );
        }

        $rows = $this->sort_posttypes($rows, $orderby, $order);
        $count_unused = $this->get_unused_posttypes_count($site_id_filter);
        $site_opts = $this->get_site_filter_options_posttypes();

        $total = count($rows);
        $pages = max(1, (int) ceil($total / $per_page));
        $paged = min($paged, $pages);
        $offset = ($paged - 1) * $per_page;
        $page_rows = array_slice($rows, $offset, $per_page);

        $this->enqueue_posttypes_inline_script();

        echo '<div class="cbdc-posttypes-screen">';

        echo '<details class="cbdc-info">';
        echo '<summary class="cbdc-info__summary">';
        echo esc_html__('About Post Types', 'codingbunny-database-cleaner');
        echo '</summary>';
        echo '<div class="cbdc-info__content">';
        echo '<h4>' . esc_html__('What are WordPress Post Types?', 'codingbunny-database-cleaner') . '</h4>';
        echo '<p>' .
            esc_html__(
                'In WordPress, almost all content is structured as a post type. Beyond standard posts and pages, many plugins and themes register Custom Post Types (CPTs) to handle specific data, such as WooCommerce products, portfolio items, forum topics, or event calendars.',
                'codingbunny-database-cleaner'
            ) .
            '</p>';
        echo '<h4>' . esc_html__('How do they impact your database?', 'codingbunny-database-cleaner') . '</h4>';
        echo '<p>' .
            esc_html__(
                'Every single entry from these post types is stored in the wp_posts table, with its associated data packed into wp_postmeta. When you deactivate or delete a plugin, its custom post types often remain trapped in your database as orphaned records. Cleaning out these leftover post types is crucial to shrinking your database size and speeding up core content queries.',
                'codingbunny-database-cleaner'
            ) .
            '</p>';
        echo '</div>';
        echo '</details>';

        $this->render_tab_summary_notice('posttypes');

        $filter_options = [
            'all' => __('All post types', 'codingbunny-database-cleaner'),
            'not-used' => __('Unused post types', 'codingbunny-database-cleaner'),
            'unknown' => __('Unknown origin', 'codingbunny-database-cleaner'),
        ];

        $redirect_base = add_query_arg(
            array_filter([
                'page' => 'codingbunny-database-cleaner',
                'tab' => 'posttypes',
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
                'tab' => 'posttypes',
                'orderby' => $orderby,
                'order' => $order,
                'paged' => 1,
                'status' => $filter,
                'cbdc_search' => '' !== $search ? $search : null,
            ]),
            admin_url('admin.php')
        );

        echo '<div class="cbdc-filters-search" style="display:flex;align-items:flex-end;gap:16px;flex-wrap:wrap;justify-content:flex-start;">';

        echo '<label class="cbdc-toolbar-label" style="display:flex;flex-direction:column;gap:4px;">';
        echo '<span>' . esc_html__('Filter Post Types', 'codingbunny-database-cleaner') . '</span>';
        echo '<select id="cbdc-as-status-filter" data-redirect-base="' . esc_attr($redirect_base) . '">';
        foreach ($filter_options as $val => $label) {
            $count = isset($counts[$val]) ? (int) $counts[$val] : 0;
            echo '<option value="' . esc_attr($val) . '"' . selected($filter, $val, false) . '>' . esc_html($label) . ' (' . esc_html(number_format_i18n($count)) . ')</option>';
        }
        echo '</select>';
        echo '</label>';

        echo '<label class="cbdc-toolbar-label" style="display:flex;flex-direction:column;gap:4px;">';
        echo '<span>' . esc_html__('Search Post Types', 'codingbunny-database-cleaner') . '</span>';
        echo '<input type="search" id="cbdc-search-input" class="cbdc-search-input" value="' . esc_attr($search) . '" placeholder="' . esc_attr__('Search by post type…', 'codingbunny-database-cleaner') . '" autocomplete="off" />';
        echo '</label>';

        if (!empty($site_opts)) {
            echo '<label class="cbdc-toolbar-label" style="display:flex;flex-direction:column;gap:4px;">';
            echo '<span>' . esc_html__('Filter by site:', 'codingbunny-database-cleaner') . '</span>';
            echo '<select id="cbdc-site-filter" data-cbdc-redirect-base="' . esc_attr($site_redirect_base) . '">';
            echo '<option value="all"' . selected($site_id_filter, 'all', false) . '>' . esc_html__('All sites', 'codingbunny-database-cleaner') . '</option>';
            foreach ($site_opts as $sid => $slabel) {
                echo '<option value="' . esc_attr((string) $sid) . '"' . selected((string) $site_id_filter, (string) $sid, false) . '>' . esc_html($slabel) . '</option>';
            }
            echo '</select>';
            echo '</label>';
        }

        echo '</div>';

        $this->print_posttypes_hidden_forms();

        echo '<div class="cbdc-top-actions-pagination-wrapper" style="display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;margin-bottom:1em;">';
        echo '<div style="display:flex;flex-wrap:wrap;align-items:center;gap:8px;">';

        printf(
            '<button type="submit" id="cbdc-bulk-delete-selected-posttype" form="cbdc-form-posttypes-bulk" name="cbdc-bulk-action" value="delete_selected" class="button button-small button-link-delete" title="%1$s" disabled data-cbdc-confirm="%2$s"><span class="dashicons dashicons-trash" aria-hidden="true"></span> %3$s <span id="cbdc-bulk-selected-posttype-count" class="cbdc-bulk-selected-count" style="margin-left:2px;display:none;"></span></button>',
            esc_attr__('Delete selected post types', 'codingbunny-database-cleaner'),
            esc_attr__('Are you sure you want to delete the selected post types? Every post of those types will be permanently removed.', 'codingbunny-database-cleaner'),
            esc_html__('Delete selected post types', 'codingbunny-database-cleaner')
        );

        printf(
            '<button type="submit" form="cbdc-form-posttypes-bulk" name="cbdc-bulk-action" value="delete_unused" class="button button-small button-link-delete"%1$s%2$s><span class="dashicons dashicons-trash" aria-hidden="true"></span> %3$s</button>',
            $count_unused > 0 ? '' : ' disabled',
            $count_unused > 0 ? ' data-cbdc-confirm="' . esc_attr__('Delete all unused post types? Every post of those types will be permanently removed. This action cannot be undone.', 'codingbunny-database-cleaner') . '"' : '',
            esc_html(
                sprintf(
                    /* translators: %d: number of unused post types */
                    __('Delete unused post types (%d)', 'codingbunny-database-cleaner'),
                    $count_unused
                )
            )
        );

        echo '</div>';
        echo '<div class="cbdc-top-pagination-right" style="margin-left:auto;">';
        $this->print_pagination($paged, $pages, 'posttypes', $orderby, $order, $filter);
        echo '</div>';
        echo '</div>';

        $colspan = is_multisite() ? 8 : 7;

        echo '<table class="widefat cbdc-table" cellspacing="0"><thead><tr>';
        $this->print_bulk_checkbox_column_header('cbdc-bulk-check-all-posttype');
        $this->print_sortable_header('slug', __('Post type', 'codingbunny-database-cleaner'), $orderby, $order, 'posttypes', $filter);
        $this->print_sortable_header('total', __('Posts count', 'codingbunny-database-cleaner'), $orderby, $order, 'posttypes', $filter);
        $this->print_sortable_header('size_bytes', __('Size', 'codingbunny-database-cleaner'), $orderby, $order, 'posttypes', $filter);
        echo '<th>' . esc_html__('Visibility', 'codingbunny-database-cleaner') . '</th>';
        echo '<th>' . esc_html__('Origin', 'codingbunny-database-cleaner') . '</th>';
        if (is_multisite()) {
            echo '<th>' . esc_html__('Site', 'codingbunny-database-cleaner') . '</th>';
        }
        echo '<th>' . esc_html__('Actions', 'codingbunny-database-cleaner') . '</th>';
        echo '</tr></thead><tbody>';

        if (empty($page_rows)) {
            echo '<tr><td colspan="' . esc_attr($colspan) . '">' . esc_html__('No post types found.', 'codingbunny-database-cleaner') . '</td></tr>';
        } else {
            foreach ($page_rows as $row) {
                $this->render_posttypes_row($row);
            }
        }

        echo '</tbody></table>';

        echo '<div class="cbdc-bottom-pagination" style="margin-top:0.5em;text-align:right;">';
        $this->print_pagination($paged, $pages, 'posttypes', $orderby, $order, $filter);
        echo '</div>';

        echo '</div>';
    }

    protected function render_posttypes_row(array $row)
    {
        $slug = isset($row['slug']) ? (string) $row['slug'] : '';
        $total = isset($row['total']) ? (int) $row['total'] : 0;
        $size_bytes = isset($row['size_bytes']) ? (int) $row['size_bytes'] : 0;
        $site_id = isset($row['site_id']) ? (int) $row['site_id'] : (int) get_current_blog_id();
        $public = !empty($row['public']);
        $built_in = !empty($row['built_in']);
        $orphan = !empty($row['orphan']);
        $verified = !isset($row['verified']) || !empty($row['verified']);
        $is_deletable = $this->is_posttype_row_deletable($row);
        $origins = $this->resolve_posttypes_origins($row);

        $allowed_kses = ['span' => ['class' => []], 'br' => []];

        echo $orphan ? '<tr class="cbdc-row-orphan">' : '<tr>';

        if ($is_deletable) {
            echo '<td style="text-align:center;"><input type="checkbox" class="cbdc-bulk-check-item-posttype" name="items[]" value="' . esc_attr($site_id . '|' . $slug) . '" form="cbdc-form-posttypes-bulk" /></td>';
        } else {
            echo '<td style="text-align:center;"></td>';
        }

        echo '<td class="cbdc-mono">' . esc_html($slug) . '</td>';
        echo '<td>' . esc_html(number_format_i18n($total)) . '</td>';
        echo '<td>' . esc_html(function_exists('cbdc_format_size') ? cbdc_format_size($size_bytes) : (string) $size_bytes) . '</td>';

        echo '<td>';
        if (!$verified) {
            echo '<span class="cbdc-visibility-badge cbdc-visibility-private">' . esc_html__('Not verifiable', 'codingbunny-database-cleaner') . '</span>';
        } elseif ($orphan) {
            echo '<span class="cbdc-visibility-badge cbdc-visibility-private">' . esc_html__('Unregistered', 'codingbunny-database-cleaner') . '</span>';
        } elseif ($public) {
            echo '<span class="cbdc-visibility-badge cbdc-visibility-public">' . esc_html__('Public', 'codingbunny-database-cleaner') . '</span>';
        } else {
            echo '<span class="cbdc-visibility-badge cbdc-visibility-private">' . esc_html__('Non-public', 'codingbunny-database-cleaner') . '</span>';
        }
        echo '</td>';

        $origin_html_arr = [];

        if (empty($origins)) {
            $oclass = method_exists($this, 'get_origin_class') ? $this->get_origin_class('Unknown', false) : '';
            $origin_html_arr[] = '<span class="' . esc_attr($oclass) . '">' . esc_html__('Unknown', 'codingbunny-database-cleaner') . '</span>';
        } else {
            foreach ($origins as $o) {
                $o_label = $built_in ? 'WordPress core' : (string) $o;
                $o_installed = $built_in || (!empty($row['installed']) && function_exists('cbdc_is_origin_installed') && cbdc_is_origin_installed($o_label, ['needle' => $slug, 'type' => 'posttype', 'origins_matched' => $origins]));
                $oclass = method_exists($this, 'get_origin_class') ? $this->get_origin_class($o_label, $o_installed) : '';
                $badge = $o_installed ? '<span class="cbdc-origin-badge-installed"></span>' : '<span class="cbdc-origin-badge-not-installed"></span>';
                $origin_html_arr[] = '<span class="' . esc_attr($oclass) . '">' . $badge . ' ' . esc_html($o_label) . '</span>';
            }
        }

        echo '<td>' . wp_kses(implode('<br/>', $origin_html_arr), $allowed_kses) . '</td>';

        if (is_multisite()) {
            echo '<td>' . esc_html(number_format_i18n($site_id)) . '</td>';
        }

        echo '<td><div class="cbdc-actions-group">';

        if ($is_deletable && $total > 0) {
            printf(
                '<button type="submit" form="cbdc-form-posttypes-single" formaction="%1$s" class="button button-small button-link-delete" data-cbdc-confirm="%2$s"><span class="dashicons dashicons-trash" aria-hidden="true"></span> %3$s (%4$s)</button>',
                esc_url($this->get_posttypes_action_url('cbdc_delete_posts_by_type', ['post_type' => $slug, 'site_id' => $site_id])),
                esc_attr(
                    sprintf(
                        /* translators: %s: post type slug */
                        __('Delete all posts of type "%s"? This cannot be undone.', 'codingbunny-database-cleaner'),
                        $slug
                    )
                ),
                esc_html__('Delete', 'codingbunny-database-cleaner'),
                esc_html(number_format_i18n($total))
            );
        } else {
            echo '<button type="button" class="button button-small button-link-delete" disabled><span class="dashicons dashicons-trash" aria-hidden="true"></span> ' . esc_html__('Delete', 'codingbunny-database-cleaner') . '</button>';
        }

        echo '</div></td>';
        echo '</tr>';
    }

    protected function redirect_posttypes_result($notice, $posttypes_notice = '')
    {
        $args = ['page' => 'codingbunny-database-cleaner', 'tab' => 'posttypes'];

        if ('' !== $notice) {
            $args['cbdc_notice'] = $notice;
        }

        if ('' !== $posttypes_notice) {
            $args['cbdc_posttypes_notice'] = $posttypes_notice;
        }

        $skipped = (int) cbdc_posttypes_state('skipped');
        $protected = (int) cbdc_posttypes_state('protected');

        if ($skipped > 0) {
            $args['cbdc_posttypes_skipped'] = $skipped;
        }

        if ($protected > 0) {
            $args['cbdc_posttypes_protected'] = $protected;
        }

        wp_safe_redirect(add_query_arg($args, admin_url('admin.php')));
        exit();
    }

    protected function redirect_posttypes_invalid()
    {
        wp_safe_redirect($this->get_admin_redirect_url('posttypes', 'invalid_request'));
        exit();
    }

    protected function parse_posted_posttype_items()
    {
        $items_raw = isset($_POST['items']) ? array_map('sanitize_text_field', array_map('wp_unslash', (array) $_POST['items'])) : []; // phpcs:ignore WordPress.Security.NonceVerification.Missing
        $items = [];

        foreach ($items_raw as $value) {
            $value = (string) $value;
            $separator = strpos($value, '|');

            if (false === $separator) {
                continue;
            }

            $slug = sanitize_key(substr($value, $separator + 1));

            if ('' === $slug) {
                continue;
            }

            $items[] = [
                'slug' => $slug,
                'site_id' => absint(substr($value, 0, $separator)),
            ];
        }

        return $items;
    }

    protected function delete_posttype_items(array $items)
    {
        global $wpdb;

        $budget = (int) apply_filters('cbdc_pt_max_deletes_per_operation', CBDC_PT_MAX_DELETES_PER_OPERATION);
        $budget = $budget > 0 ? $budget : PHP_INT_MAX;
        $deleted = 0;
        $requested = 0;
        $targets = [];

        foreach ($items as $item) {
            $slug = isset($item['slug']) ? sanitize_key($item['slug']) : '';
            $site_id = isset($item['site_id']) ? cbdc_posttypes_resolve_site_id($item['site_id']) : 0;

            if ('' === $slug || $site_id <= 0) {
                continue;
            }

            $row = $this->find_posttype_row($slug, $site_id);

            if (!$row || !$this->is_posttype_row_deletable($row)) {
                continue;
            }

            $requested += isset($row['total']) ? (int) $row['total'] : 0;
            $targets[] = ['slug' => $slug, 'site_id' => $site_id];
        }

        foreach ($targets as $target) {
            if ($deleted >= $budget) {
                break;
            }

            $slug = $target['slug'];
            $site_id = $target['site_id'];

            $switched = cbdc_posttypes_switch($site_id);
            $removed = cbdc_posttypes_delete_batches('post_type = %s', [$slug], $site_id, CBDC_PT_DELETE_BATCH, $budget - $deleted);
            cbdc_posttypes_restore($switched);

            $deleted += $removed;
        }

        $skipped = $requested - $deleted;
        cbdc_posttypes_state('skipped', $skipped > 0 ? $skipped : 0);

        if ($deleted > 0) {
            cbdc_flush_posttypes_cache();
        }

        return $deleted;
    }

    public function handle_delete_posttypes_bulk()
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Access denied.', 'codingbunny-database-cleaner'));
        }

        check_admin_referer('cbdc_delete_posttypes_bulk', 'cbdc_nonce_bulk');

        $allowed = ['delete_selected', 'delete_unused'];
        $bulk_action = isset($_POST['cbdc-bulk-action']) ? sanitize_text_field(wp_unslash($_POST['cbdc-bulk-action'])) : '';

        if (!in_array($bulk_action, $allowed, true)) {
            $this->redirect_posttypes_invalid();
        }

        if ('delete_unused' === $bulk_action) {
            $to_delete = [];

            foreach ($this->collect_deletable_unused_posttypes() as $row) {
                $to_delete[] = ['slug' => (string) $row['slug'], 'site_id' => (int) $row['site_id']];
            }
        } else {
            $to_delete = $this->filter_deletable_posttype_slugs($this->parse_posted_posttype_items());
        }

        if (empty($to_delete)) {
            $this->redirect_posttypes_invalid();
        }

        $deleted = $this->delete_posttype_items($to_delete);
        $this->flush_all_caches();

        $this->redirect_posttypes_result($deleted > 0 ? 'posts_deleted' : 'nothing_to_delete');
    }

    public function handle_delete_posts_by_type()
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Access denied.', 'codingbunny-database-cleaner'));
        }

        check_admin_referer('cbdc_delete_posts_by_type', 'cbdc_nonce');

        // phpcs:disable WordPress.Security.NonceVerification.Recommended
        $post_type = isset($_REQUEST['post_type']) ? sanitize_key(wp_unslash($_REQUEST['post_type'])) : '';
        $site_id = isset($_REQUEST['site_id']) ? absint(wp_unslash($_REQUEST['site_id'])) : 0;
        // phpcs:enable WordPress.Security.NonceVerification.Recommended

        if ('' === $post_type) {
            $this->redirect_posttypes_invalid();
        }

        if ($site_id > 0 && cbdc_posttypes_resolve_site_id($site_id) <= 0) {
            $this->redirect_posttypes_result('', 'site_denied');
        }

        $row = $this->find_posttype_row($post_type, $site_id > 0 ? $site_id : null);

        if (!$row) {
            $this->redirect_posttypes_invalid();
        }

        if (isset($row['verified']) && !$row['verified']) {
            $this->redirect_posttypes_result('', 'unverified_site');
        }

        if (!$this->is_posttype_row_deletable($row)) {
            $this->redirect_posttypes_result('', 'protected_posttype');
        }

        $deleted = $this->delete_posttype_items([['slug' => $post_type, 'site_id' => (int) $row['site_id']]]);
        $this->flush_all_caches();

        $this->redirect_posttypes_result($deleted > 0 ? 'posts_deleted' : 'nothing_to_delete');
    }

    public function handle_delete_posts_by_status()
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Access denied.', 'codingbunny-database-cleaner'));
        }

        check_admin_referer('cbdc_delete_posts_by_status', 'cbdc_nonce');

        // phpcs:disable WordPress.Security.NonceVerification.Recommended
        $post_type = isset($_REQUEST['post_type']) ? sanitize_key(wp_unslash($_REQUEST['post_type'])) : '';
        $post_status = isset($_REQUEST['post_status']) ? sanitize_key(wp_unslash($_REQUEST['post_status'])) : '';
        $site_id = isset($_REQUEST['site_id']) ? absint(wp_unslash($_REQUEST['site_id'])) : 0;
        // phpcs:enable WordPress.Security.NonceVerification.Recommended

        if ('' === $post_type || '' === $post_status) {
            $this->redirect_posttypes_invalid();
        }

        if ($site_id > 0 && cbdc_posttypes_resolve_site_id($site_id) <= 0) {
            $this->redirect_posttypes_result('', 'site_denied');
        }

        $row = $this->find_posttype_row($post_type, $site_id > 0 ? $site_id : null);

        if (!$row || !$this->is_posttype_row_deletable($row)) {
            $this->redirect_posttypes_result('', 'protected_posttype');
        }

        $deleted = cbdc_delete_posts_by_type_and_status($post_type, $post_status, CBDC_PT_DELETE_BATCH, (int) $row['site_id']);
        $this->flush_all_caches();

        $this->redirect_posttypes_result($deleted > 0 ? 'posts_deleted' : 'nothing_to_delete');
    }

    protected function run_posttypes_status_cleanup($status, $revisions = false)
    {
        $budget = (int) apply_filters('cbdc_pt_max_deletes_per_operation', CBDC_PT_MAX_DELETES_PER_OPERATION);
        $budget = $budget > 0 ? $budget : PHP_INT_MAX;
        $deleted = 0;

        foreach (cbdc_get_posttypes_site_ids() as $site_id) {
            if ($deleted >= $budget) {
                break;
            }

            $site_id = (int) $site_id;
            $switched = cbdc_posttypes_switch($site_id);

            if ($revisions) {
                $deleted += cbdc_posttypes_delete_batches('post_type = %s', ['revision'], $site_id, CBDC_PT_DELETE_BATCH, $budget - $deleted);
            } else {
                $deleted += cbdc_posttypes_delete_batches('post_status = %s', [$status], $site_id, CBDC_PT_DELETE_BATCH, $budget - $deleted);
            }

            cbdc_posttypes_restore($switched);
        }

        if ($deleted > 0) {
            cbdc_flush_posttypes_cache();
        }

        return $deleted;
    }

    public function handle_delete_all_revisions()
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Access denied.', 'codingbunny-database-cleaner'));
        }

        check_admin_referer('cbdc_delete_all_revisions', 'cbdc_nonce');

        $deleted = $this->run_posttypes_status_cleanup('inherit', true);
        $this->flush_all_caches();

        $this->redirect_posttypes_result($deleted > 0 ? 'posts_deleted' : 'nothing_to_delete');
    }

    public function handle_delete_all_auto_drafts()
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Access denied.', 'codingbunny-database-cleaner'));
        }

        check_admin_referer('cbdc_delete_all_auto_drafts', 'cbdc_nonce');

        $deleted = $this->run_posttypes_status_cleanup('auto-draft');
        $this->flush_all_caches();

        $this->redirect_posttypes_result($deleted > 0 ? 'posts_deleted' : 'nothing_to_delete');
    }

    public function handle_delete_all_trashed_posts()
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Access denied.', 'codingbunny-database-cleaner'));
        }

        check_admin_referer('cbdc_delete_all_trashed_posts', 'cbdc_nonce');

        $deleted = $this->run_posttypes_status_cleanup('trash');
        $this->flush_all_caches();

        $this->redirect_posttypes_result($deleted > 0 ? 'posts_deleted' : 'nothing_to_delete');
    }
}
