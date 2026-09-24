<?php
if (!defined('ABSPATH')) {
    exit();
}

defined('CBDC_TR_DB_CHUNK') || define('CBDC_TR_DB_CHUNK', 1000);
defined('CBDC_TR_CACHE_TTL') || define('CBDC_TR_CACHE_TTL', 10 * MINUTE_IN_SECONDS);
defined('CBDC_TR_CACHE_MAX_BYTES') || define('CBDC_TR_CACHE_MAX_BYTES', 4194304);
defined('CBDC_TR_DELETE_BATCH') || define('CBDC_TR_DELETE_BATCH', 200);
defined('CBDC_TR_MAX_DELETES_PER_OPERATION') || define('CBDC_TR_MAX_DELETES_PER_OPERATION', 10000);
defined('CBDC_MULTISITE_MAX_SITES') || define('CBDC_MULTISITE_MAX_SITES', 200);
defined('CBDC_TR_CACHE_KEY_PREFIX') || define('CBDC_TR_CACHE_KEY_PREFIX', 'cbdc_transients_cache_');
defined('CBDC_TR_CACHE_VERSION_OPTION') || define('CBDC_TR_CACHE_VERSION_OPTION', 'cbdc_transients_cache_version');
defined('CBDC_TR_PER_PAGE_DEFAULT') || define('CBDC_TR_PER_PAGE_DEFAULT', 50);
defined('CBDC_ENABLE_DB_OPERATIONS_LOG') || define('CBDC_ENABLE_DB_OPERATIONS_LOG', false);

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

function cbdc_transients_state($key, $value = null)
{
    static $state = [
        'skipped' => 0,
        'locked' => 0,
    ];

    if (null !== $value) {
        $state[$key] = $value;
    }

    return isset($state[$key]) ? $state[$key] : null;
}

function cbdc_transients_log($message)
{
    if (!CBDC_ENABLE_DB_OPERATIONS_LOG) {
        return;
    }

    error_log('[CBDC Transients] ' . (string) $message); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
}

function cbdc_transient_like_patterns()
{
    global $wpdb;

    return [
        'transient' => $wpdb->esc_like('_transient_') . '%',
        'site_transient' => $wpdb->esc_like('_site_transient_') . '%',
        'transient_timeout' => $wpdb->esc_like('_transient_timeout_') . '%',
        'site_transient_timeout' => $wpdb->esc_like('_site_transient_timeout_') . '%',
    ];
}

function cbdc_transients_cache_version()
{
    $version = (int) get_site_option(CBDC_TR_CACHE_VERSION_OPTION, 1);
    return $version > 0 ? $version : 1;
}

function cbdc_transients_bump_cache_version()
{
    update_site_option(CBDC_TR_CACHE_VERSION_OPTION, cbdc_transients_cache_version() + 1);
}

function cbdc_transients_cache_key()
{
    $version = function_exists('cbdc_get_patterns_version') ? (string) cbdc_get_patterns_version() : '0';
    return CBDC_TR_CACHE_KEY_PREFIX . md5($version . '|' . cbdc_transients_cache_version() . '|' . (int) get_current_blog_id() . '|' . implode(',', cbdc_transients_excluded_prefixes()));
}

function cbdc_transients_excluded_prefixes()
{
    $prefixes = [];

    foreach ((array) apply_filters('cbdc_transients_excluded_prefixes', []) as $prefix) {
        $prefix = (string) $prefix;

        if ('' !== $prefix) {
            $prefixes[] = $prefix;
        }
    }

    $prefixes = array_values(array_unique($prefixes));
    sort($prefixes);

    return $prefixes;
}

function cbdc_transients_is_excluded($name)
{
    $name = (string) $name;

    foreach (cbdc_transients_excluded_prefixes() as $prefix) {
        if (0 === strpos($name, $prefix)) {
            return true;
        }
    }

    return false;
}

function cbdc_transients_exclusion_sql($column, array $option_prefixes)
{
    global $wpdb;

    $parts = [];
    $params = [];

    foreach (cbdc_transients_excluded_prefixes() as $prefix) {
        foreach ($option_prefixes as $option_prefix) {
            $parts[] = $column . ' NOT LIKE %s';
            $params[] = $wpdb->esc_like($option_prefix . $prefix) . '%';
        }
    }

    return ['sql' => empty($parts) ? '' : ' AND ' . implode(' AND ', $parts), 'params' => $params];
}

function cbdc_transients_cache_id($suffix)
{
    return cbdc_transients_cache_key() . '_' . sanitize_key((string) $suffix);
}

function cbdc_transients_cache_get($suffix = 'rows')
{
    $key = cbdc_transients_cache_id($suffix);

    $data = wp_cache_get($key, 'cbdc');
    if (false !== $data) {
        return $data;
    }

    $data = CBDC_Cache_Bucket::get(CBDC_TR_CACHE_KEY_PREFIX, $key);
    if (false !== $data) {
        wp_cache_set($key, $data, 'cbdc', CBDC_TR_CACHE_TTL);
        return $data;
    }

    return false;
}

function cbdc_transients_cache_set($suffix, array $data)
{
    $key = cbdc_transients_cache_id($suffix);

    wp_cache_set($key, $data, 'cbdc', CBDC_TR_CACHE_TTL);

    $max_bytes = (int) apply_filters('cbdc_tr_cache_max_bytes', CBDC_TR_CACHE_MAX_BYTES, $suffix);

    if ($max_bytes > 0 && strlen((string) maybe_serialize($data)) > $max_bytes) {
        cbdc_transients_log(sprintf('payload "%s" exceeds %d bytes, persistent cache skipped', $suffix, $max_bytes));
        return;
    }

    CBDC_Cache_Bucket::set(CBDC_TR_CACHE_KEY_PREFIX, $key, $data, CBDC_TR_CACHE_TTL);
}

function cbdc_flush_transients_cache()
{
    cbdc_transients_bump_cache_version();
    CBDC_Cache_Bucket::flush(CBDC_TR_CACHE_KEY_PREFIX);

    if (function_exists('wp_cache_supports') && wp_cache_supports('flush_group')) {
        wp_cache_flush_group('cbdc');
    }

    wp_cache_delete('alloptions', 'options');
}

function cbdc_transients_user_can_read_network()
{
    if (!is_multisite()) {
        return true;
    }

    if (!function_exists('is_user_logged_in') || !is_user_logged_in()) {
        return true;
    }

    return current_user_can('manage_network');
}

function cbdc_get_transients_site_ids()
{
    if (!is_multisite()) {
        return [(int) get_current_blog_id()];
    }

    if (!cbdc_transients_user_can_read_network()) {
        return [(int) get_current_blog_id()];
    }

    $cached = cbdc_transients_cache_get('site_ids');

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

    cbdc_transients_cache_set('site_ids', $site_ids);

    return $site_ids;
}

function cbdc_transients_resolve_site_id($site_id)
{
    $site_id = absint($site_id);

    if ($site_id <= 0) {
        return (int) get_current_blog_id();
    }

    if ($site_id === (int) get_current_blog_id()) {
        return $site_id;
    }

    return in_array($site_id, cbdc_get_transients_site_ids(), true) ? $site_id : 0;
}

function cbdc_transients_split_name($option_name)
{
    $option_name = (string) $option_name;

    if (0 === strpos($option_name, '_site_transient_')) {
        return ['type' => 'site_transient', 'name' => substr($option_name, strlen('_site_transient_'))];
    }

    if (0 === strpos($option_name, '_transient_')) {
        return ['type' => 'transient', 'name' => substr($option_name, strlen('_transient_'))];
    }

    return ['type' => 'transient', 'name' => $option_name];
}

function cbdc_transients_resolve_origin($name)
{
    static $memo = [];

    $name = (string) $name;

    if (array_key_exists($name, $memo)) {
        return $memo[$name];
    }

    if (preg_match('/^[a-f0-9]{32}$/', $name)) {
        $det_all = ['origins' => ['WordPress core'], 'patterns' => []];
    } else {
        $det_all = function_exists('cbdc_guess_origin_details') ? cbdc_guess_origin_details($name, 'transient') : [];
    }

    $origins_matched = isset($det_all['origins']) ? (array) $det_all['origins'] : [];

    if (function_exists('cbdc_filter_active_origins')) {
        $origins_matched = cbdc_filter_active_origins($origins_matched, ['needle' => $name, 'type' => 'transient']);
    }

    $origins_matched = array_values(array_unique(array_filter($origins_matched)));
    $origin = !empty($origins_matched) ? (string) $origins_matched[0] : 'Unknown';
    $installed = false;

    if (function_exists('cbdc_is_origin_installed')) {
        foreach ($origins_matched as $om) {
            if (cbdc_is_origin_installed($om, ['needle' => $name, 'type' => 'transient', 'origins_matched' => $origins_matched])) {
                $installed = true;
                break;
            }
        }
    }

    return $memo[$name] = [
        'origin' => $origin,
        'origins_matched' => $origins_matched,
        'installed' => $installed ? 1 : 0,
    ];
}

function cbdc_transients_fetch_timeouts_from_options()
{
    global $wpdb;

    $like = cbdc_transient_like_patterns();

    $rows = $wpdb->get_results(
        $wpdb->prepare(
            'SELECT option_name, option_value FROM ' . $wpdb->options . ' WHERE option_name LIKE %s OR option_name LIKE %s',
            $like['transient_timeout'],
            $like['site_transient_timeout']
        ),
        ARRAY_A
    );

    $map = [];

    foreach ((array) $rows as $row) {
        $option_name = isset($row['option_name']) ? (string) $row['option_name'] : '';

        if (0 === strpos($option_name, '_site_transient_timeout_')) {
            $map['site_transient|' . substr($option_name, strlen('_site_transient_timeout_'))] = (int) $row['option_value'];
            continue;
        }

        if (0 === strpos($option_name, '_transient_timeout_')) {
            $map['transient|' . substr($option_name, strlen('_transient_timeout_'))] = (int) $row['option_value'];
        }
    }

    $wpdb->flush();

    return $map;
}

function cbdc_transients_build_site_rows($site_id)
{
    global $wpdb;

    $site_id = (int) $site_id;
    $like = cbdc_transient_like_patterns();

    $rows = $wpdb->get_results(
        $wpdb->prepare(
            'SELECT option_id, option_name, autoload,
				LENGTH(option_value) AS val_len,
				SUBSTRING(option_value,1,81) AS value_preview
			 FROM ' .
                $wpdb->options .
                ' WHERE ( option_name LIKE %s OR option_name LIKE %s )
			   AND option_name NOT LIKE %s
			   AND option_name NOT LIKE %s
			 ORDER BY option_id ASC',
            $like['transient'],
            $like['site_transient'],
            $like['transient_timeout'],
            $like['site_transient_timeout']
        ),
        ARRAY_A
    );

    $timeouts = cbdc_transients_fetch_timeouts_from_options();
    $info = [];

    foreach ((array) $rows as $row) {
        $option_name = isset($row['option_name']) ? (string) $row['option_name'] : '';

        if ('' === $option_name) {
            continue;
        }

        $split = cbdc_transients_split_name($option_name);

        if (cbdc_transients_is_excluded($split['name'])) {
            continue;
        }

        $lookup = $split['type'] . '|' . $split['name'];
        $oc = cbdc_transients_resolve_origin($split['name']);
        $preview = isset($row['value_preview']) ? (string) $row['value_preview'] : '';

        $info[] = [
            'name' => $split['name'],
            'full_name' => $option_name,
            'type' => $split['type'],
            'value' => mb_strlen($preview, 'UTF-8') > 80 ? mb_substr($preview, 0, 80, 'UTF-8') . '…' : $preview,
            'size_bytes' => isset($row['val_len']) ? (int) $row['val_len'] : 0,
            'autoload' => isset($row['autoload']) ? (string) $row['autoload'] : '',
            'expiry' => isset($timeouts[$lookup]) ? (int) $timeouts[$lookup] : 0,
            'origin' => $oc['origin'],
            'origins_matched' => $oc['origins_matched'],
            'installed' => $oc['installed'],
            'id' => isset($row['option_id']) ? (int) $row['option_id'] : 0,
            'site_id' => $site_id,
            'network' => 0,
        ];
    }

    $wpdb->flush();

    return $info;
}

function cbdc_transients_build_network_rows()
{
    if (!is_multisite()) {
        return [];
    }

    global $wpdb;

    if (empty($wpdb->sitemeta)) {
        return [];
    }

    $like = cbdc_transient_like_patterns();
    $network_id = function_exists('get_current_network_id') ? (int) get_current_network_id() : 1;

    $rows = $wpdb->get_results(
        $wpdb->prepare(
            'SELECT meta_id, meta_key,
				LENGTH(meta_value) AS val_len,
				SUBSTRING(meta_value,1,81) AS value_preview
			 FROM ' .
                $wpdb->sitemeta .
                ' WHERE site_id = %d
			   AND meta_key LIKE %s
			   AND meta_key NOT LIKE %s
			 ORDER BY meta_id ASC',
            $network_id,
            $like['site_transient'],
            $like['site_transient_timeout']
        ),
        ARRAY_A
    );

    $timeout_rows = $wpdb->get_results(
        $wpdb->prepare(
            'SELECT meta_key, meta_value FROM ' . $wpdb->sitemeta . ' WHERE site_id = %d AND meta_key LIKE %s',
            $network_id,
            $like['site_transient_timeout']
        ),
        ARRAY_A
    );

    $timeouts = [];

    foreach ((array) $timeout_rows as $row) {
        $meta_key = isset($row['meta_key']) ? (string) $row['meta_key'] : '';

        if (0 === strpos($meta_key, '_site_transient_timeout_')) {
            $timeouts[substr($meta_key, strlen('_site_transient_timeout_'))] = (int) $row['meta_value'];
        }
    }

    $main_site_id = function_exists('get_main_site_id') ? (int) get_main_site_id() : 1;
    $info = [];

    foreach ((array) $rows as $row) {
        $meta_key = isset($row['meta_key']) ? (string) $row['meta_key'] : '';

        if ('' === $meta_key) {
            continue;
        }

        $name = substr($meta_key, strlen('_site_transient_'));
        $oc = cbdc_transients_resolve_origin($name);
        $preview = isset($row['value_preview']) ? (string) $row['value_preview'] : '';

        $info[] = [
            'name' => $name,
            'full_name' => $meta_key,
            'type' => 'site_transient',
            'value' => mb_strlen($preview, 'UTF-8') > 80 ? mb_substr($preview, 0, 80, 'UTF-8') . '…' : $preview,
            'size_bytes' => isset($row['val_len']) ? (int) $row['val_len'] : 0,
            'autoload' => '',
            'expiry' => isset($timeouts[$name]) ? (int) $timeouts[$name] : 0,
            'origin' => $oc['origin'],
            'origins_matched' => $oc['origins_matched'],
            'installed' => $oc['installed'],
            'id' => isset($row['meta_id']) ? (int) $row['meta_id'] : 0,
            'site_id' => $main_site_id,
            'network' => 1,
        ];
    }

    $wpdb->flush();

    return $info;
}

function cbdc_build_transients_data($search = '')
{
    unset($search);

    $multisite = is_multisite();
    $info = [];

    foreach (cbdc_get_transients_site_ids() as $site_id) {
        if ($multisite) {
            switch_to_blog((int) $site_id);
        }

        foreach (cbdc_transients_build_site_rows((int) $site_id) as $row) {
            $info[] = $row;
        }

        if ($multisite) {
            restore_current_blog();
        }
    }

    if ($multisite && cbdc_transients_user_can_read_network()) {
        foreach (cbdc_transients_build_network_rows() as $row) {
            $info[] = $row;
        }
    }

    return [
        'rows' => $info,
        'total' => count($info),
    ];
}

function cbdc_get_transients_payload($search = '')
{
    $cached = cbdc_transients_cache_get('rows');

    if (false !== $cached && is_array($cached) && isset($cached['rows'])) {
        $payload = $cached;
    } else {
        $payload = cbdc_build_transients_data();
        cbdc_transients_cache_set('rows', $payload);
    }

    $search = sanitize_text_field((string) $search);

    if ('' === $search) {
        return $payload;
    }

    $rows = [];

    foreach ($payload['rows'] as $row) {
        if (false !== mb_stripos((string) $row['full_name'], $search, 0, 'UTF-8')) {
            $rows[] = $row;
        }
    }

    return ['rows' => $rows, 'total' => count($rows)];
}

function cbdc_get_transients_info($search = '')
{
    return cbdc_get_transients_payload($search)['rows'];
}

function cbdc_get_transients_count()
{
    return (int) cbdc_get_transients_payload('')['total'];
}

function cbdc_transients_purge_object_cache($name, $type)
{
    $name = (string) $name;

    wp_cache_delete($name, 'transient');
    wp_cache_delete($name, 'site-transient');
    wp_cache_delete($name . '_timeout', 'transient');
    wp_cache_delete($name . '_timeout', 'site-transient');
    wp_cache_delete('site_transient' === $type ? '_site_transient_' . $name : '_transient_' . $name, 'options');
    wp_cache_delete('site_transient' === $type ? '_site_transient_timeout_' . $name : '_transient_timeout_' . $name, 'options');
}

function cbdc_transients_delete_option_names(array $option_names, $use_sitemeta = false)
{
    if (empty($option_names)) {
        return 0;
    }

    global $wpdb;

    $table = $use_sitemeta ? $wpdb->sitemeta : $wpdb->options;
    $column = $use_sitemeta ? 'meta_key' : 'option_name';
    $batch = max(1, (int) apply_filters('cbdc_tr_delete_batch', CBDC_TR_DELETE_BATCH));
    $affected = 0;

    foreach (array_chunk(array_values($option_names), $batch) as $chunk) {
        $placeholders = implode(',', array_fill(0, count($chunk), '%s'));
        $res = $wpdb->query($wpdb->prepare('DELETE FROM ' . $table . ' WHERE ' . $column . ' IN (' . $placeholders . ')', $chunk));

        if (false !== $res) {
            $affected += (int) $res;
        }
    }

    return $affected;
}

function cbdc_delete_transients_by_name($items)
{
    $items = array_values(
        array_filter((array) $items, static function ($i) {
            return is_array($i) && isset($i['name'], $i['type']) && '' !== (string) $i['name'];
        })
    );

    if (empty($items)) {
        return 0;
    }

    $max = (int) apply_filters('cbdc_tr_max_items_per_operation', CBDC_TR_MAX_DELETES_PER_OPERATION);

    if ($max > 0 && count($items) > $max) {
        cbdc_transients_state('skipped', count($items) - $max);
        cbdc_transients_log(sprintf('operation capped: %d of %d transients skipped', count($items) - $max, count($items)));
        $items = array_slice($items, 0, $max);
    } else {
        cbdc_transients_state('skipped', 0);
    }

    $multisite = is_multisite();
    $by_site = [];
    $network_items = [];

    foreach ($items as $item) {
        $type = 'site_transient' === (string) $item['type'] ? 'site_transient' : 'transient';
        $name = (string) $item['name'];

        if ($multisite && 'site_transient' === $type) {
            $network_items[$name] = true;
            continue;
        }

        if (cbdc_transients_is_excluded($name)) {
            cbdc_transients_state('skipped', (int) cbdc_transients_state('skipped') + 1);
            continue;
        }

        $site = isset($item['site_id']) ? cbdc_transients_resolve_site_id($item['site_id']) : (int) get_current_blog_id();

        if ($site <= 0) {
            continue;
        }

        $by_site[$site][$type . '|' . $name] = ['name' => $name, 'type' => $type];
    }

    $deleted = 0;

    foreach ($by_site as $site_id => $site_items) {
        if ($multisite) {
            switch_to_blog((int) $site_id);
        }

        $value_names = [];
        $timeout_names = [];

        foreach ($site_items as $item) {
            $prefix = 'site_transient' === $item['type'] ? '_site_transient_' : '_transient_';
            $value_names[] = $prefix . $item['name'];
            $timeout_names[] = 'site_transient' === $item['type'] ? '_site_transient_timeout_' . $item['name'] : '_transient_timeout_' . $item['name'];
        }

        $deleted += cbdc_transients_delete_option_names($value_names);
        cbdc_transients_delete_option_names($timeout_names);

        foreach ($site_items as $item) {
            cbdc_transients_purge_object_cache($item['name'], $item['type']);
        }

        wp_cache_delete('alloptions', 'options');

        if ($multisite) {
            restore_current_blog();
        }
    }

    if (!empty($network_items)) {
        $names = array_keys($network_items);
        $value_names = [];
        $timeout_names = [];

        foreach ($names as $name) {
            $value_names[] = '_site_transient_' . $name;
            $timeout_names[] = '_site_transient_timeout_' . $name;
        }

        $deleted += cbdc_transients_delete_option_names($value_names, true);
        cbdc_transients_delete_option_names($timeout_names, true);

        foreach ($names as $name) {
            cbdc_transients_purge_object_cache($name, 'site_transient');
        }
    }

    if ($deleted > 0) {
        cbdc_flush_transients_cache();
    }

    return $deleted;
}

function cbdc_transients_collect_expired_from_options($limit)
{
    global $wpdb;

    $like = cbdc_transient_like_patterns();
    $exclusion = cbdc_transients_exclusion_sql('option_name', ['_transient_timeout_', '_site_transient_timeout_']);

    $keys = $wpdb->get_col(
        $wpdb->prepare(
            'SELECT option_name FROM ' .
                $wpdb->options .
                ' WHERE ( option_name LIKE %s OR option_name LIKE %s )
			   AND option_value > 0
			   AND option_value < %d' .
                $exclusion['sql'] .
                ' ORDER BY option_id ASC
			 LIMIT %d',
            array_merge([$like['transient_timeout'], $like['site_transient_timeout'], time()], $exclusion['params'], [max(1, (int) $limit)])
        )
    );

    $items = [];

    foreach ((array) $keys as $timeout_key) {
        $timeout_key = (string) $timeout_key;

        if (0 === strpos($timeout_key, '_site_transient_timeout_')) {
            $items[] = ['type' => 'site_transient', 'name' => substr($timeout_key, strlen('_site_transient_timeout_'))];
            continue;
        }

        $items[] = ['type' => 'transient', 'name' => substr($timeout_key, strlen('_transient_timeout_'))];
    }

    return $items;
}

function cbdc_transients_collect_expired_from_sitemeta($limit)
{
    global $wpdb;

    if (!is_multisite() || empty($wpdb->sitemeta)) {
        return [];
    }

    $like = cbdc_transient_like_patterns();
    $network_id = function_exists('get_current_network_id') ? (int) get_current_network_id() : 1;

    $keys = $wpdb->get_col(
        $wpdb->prepare(
            'SELECT meta_key FROM ' .
                $wpdb->sitemeta .
                ' WHERE site_id = %d
			   AND meta_key LIKE %s
			   AND meta_value > 0
			   AND meta_value < %d
			 ORDER BY meta_id ASC
			 LIMIT %d',
            $network_id,
            $like['site_transient_timeout'],
            time(),
            max(1, (int) $limit)
        )
    );

    $items = [];

    foreach ((array) $keys as $timeout_key) {
        $items[] = ['type' => 'site_transient', 'name' => substr((string) $timeout_key, strlen('_site_transient_timeout_'))];
    }

    return $items;
}

function cbdc_delete_expired_transients()
{
    $multisite = is_multisite();
    $max = (int) apply_filters('cbdc_tr_max_deletes_per_operation', CBDC_TR_MAX_DELETES_PER_OPERATION);
    $budget = $max > 0 ? $max : PHP_INT_MAX;
    $batch = max(1, (int) apply_filters('cbdc_tr_delete_batch', CBDC_TR_DELETE_BATCH));
    $deleted = 0;

    foreach (cbdc_get_transients_site_ids() as $site_id) {
        if ($budget <= 0) {
            break;
        }

        if ($multisite) {
            switch_to_blog((int) $site_id);
        }

        while ($budget > 0) {
            $items = cbdc_transients_collect_expired_from_options(min($batch, $budget));

            if (empty($items)) {
                break;
            }

            $value_names = [];
            $timeout_names = [];

            foreach ($items as $item) {
                $prefix = 'site_transient' === $item['type'] ? '_site_transient_' : '_transient_';
                $value_names[] = $prefix . $item['name'];
                $timeout_names[] = 'site_transient' === $item['type'] ? '_site_transient_timeout_' . $item['name'] : '_transient_timeout_' . $item['name'];
            }

            cbdc_transients_delete_option_names($value_names);
            $removed = cbdc_transients_delete_option_names($timeout_names);

            foreach ($items as $item) {
                cbdc_transients_purge_object_cache($item['name'], $item['type']);
            }

            $deleted += count($items);
            $budget -= count($items);

            if (0 === $removed) {
                break;
            }
        }

        wp_cache_delete('alloptions', 'options');

        if ($multisite) {
            restore_current_blog();
        }
    }

    if ($multisite && cbdc_transients_user_can_read_network()) {
        while ($budget > 0) {
            $items = cbdc_transients_collect_expired_from_sitemeta(min($batch, $budget));

            if (empty($items)) {
                break;
            }

            $value_names = [];
            $timeout_names = [];

            foreach ($items as $item) {
                $value_names[] = '_site_transient_' . $item['name'];
                $timeout_names[] = '_site_transient_timeout_' . $item['name'];
            }

            cbdc_transients_delete_option_names($value_names, true);
            $removed = cbdc_transients_delete_option_names($timeout_names, true);

            foreach ($items as $item) {
                cbdc_transients_purge_object_cache($item['name'], 'site_transient');
            }

            $deleted += count($items);
            $budget -= count($items);

            if (0 === $removed) {
                break;
            }
        }
    }

    if ($deleted > 0) {
        cbdc_flush_transients_cache();
    }

    return $deleted;
}

function cbdc_transients_notice_map()
{
    return [
        'site_denied' => ['notice notice-error', __('You do not have permission to manage transients for that site.', 'codingbunny-database-cleaner')],
        'locked_skipped' => ['notice notice-warning', __('Some transients were skipped because they still belong to an active plugin and have not expired yet.', 'codingbunny-database-cleaner')],
    ];
}

function cbdc_transients_admin_notices()
{
    if (!current_user_can('manage_options')) {
        return;
    }

    $notice = isset($_GET['cbdc_transients_notice']) ? sanitize_key(wp_unslash($_GET['cbdc_transients_notice'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
    $skipped = isset($_GET['cbdc_transients_skipped']) ? absint(wp_unslash($_GET['cbdc_transients_skipped'])) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended

    $map = cbdc_transients_notice_map();

    if ('' !== $notice && isset($map[$notice])) {
        echo '<div class="notice ' . esc_attr($map[$notice][0]) . ' is-dismissible"><p>' . esc_html($map[$notice][1]) . '</p></div>';
    }

    if ($skipped > 0) {
        echo '<div class="notice notice-warning is-dismissible"><p>' .
            esc_html(
                sprintf(
                    /* translators: %s: Number of transients that were not processed */
                    _n('%s transient was skipped because of the per-operation limit.', '%s transients were skipped because of the per-operation limit.', $skipped, 'codingbunny-database-cleaner'),
                    number_format_i18n($skipped)
                )
            ) .
            '</p></div>';
    }
}

if (is_admin()) {
    add_action('admin_notices', 'cbdc_transients_admin_notices');
}

trait CBDC_Admin_Transients
{
    protected function flush_transients_tab_cache()
    {
        wp_cache_delete('cbdc_cleanup_summary', 'transient');
        wp_cache_delete('cbdc_cleanup_summary_by_tab', 'transient');
        cbdc_flush_transients_cache();
    }

    protected function get_transients_action_url($action, array $extra = [])
    {
        return add_query_arg(array_merge(['action' => $action], $extra), admin_url('admin-post.php'));
    }

    protected function get_transients_index()
    {
        static $index = null;

        if (null !== $index) {
            return $index;
        }

        $index = [];

        foreach (cbdc_get_transients_info('') as $row) {
            $index[$row['type'] . '|' . $row['name'] . '|' . (int) $row['site_id']] = $row;
        }

        return $index;
    }

    protected function is_transient_row_deletable(array $row, $now = null)
    {
        $now = null === $now ? time() : (int) $now;
        $expiry = isset($row['expiry']) ? (int) $row['expiry'] : 0;
        $expired = $expiry > 0 && $expiry < $now;

        return empty($row['installed']) || $expired;
    }

    protected function is_transient_row_unused(array $row)
    {
        $origin = isset($row['origin']) ? (string) $row['origin'] : 'Unknown';

        if (!empty($row['installed']) || 'Unknown' === $origin) {
            return false;
        }

        foreach (['core', 'wordpress', 'wordpress core'] as $reserved) {
            if (0 === strcasecmp(trim($origin), $reserved)) {
                return false;
            }
        }

        return true;
    }

    protected function get_site_filter_options_transients()
    {
        if (!is_multisite()) {
            return [];
        }

        $allowed = cbdc_get_transients_site_ids();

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

    protected function enqueue_transients_inline_script()
    {
        if (wp_script_is('cbdc-transients-screen', 'enqueued')) {
            return;
        }

        wp_register_script('cbdc-transients-screen', false, [], CBDC_PLUGIN_VERSION, true);
        wp_enqueue_script('cbdc-transients-screen');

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
        var screen = document.querySelector(".cbdc-transients-screen");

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

        var siteFilter = document.getElementById("cbdc-site-filter-transients");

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

        wp_add_inline_script('cbdc-transients-screen', $script);
    }

    protected function print_transients_hidden_forms()
    {
        $post_url = esc_url(admin_url('admin-post.php'));

        echo '<form method="post" action="' . $post_url . '" id="cbdc-form-transients-bulk" style="display:none;">'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
        echo '<input type="hidden" name="action" value="cbdc_delete_transients_bulk" />';
        wp_nonce_field('cbdc_delete_transients_bulk', 'cbdc_nonce_bulk');
        echo '</form>';

        echo '<form method="post" action="' . $post_url . '" id="cbdc-form-transient-single" style="display:none;">'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
        wp_nonce_field('cbdc_delete_transient_single', 'cbdc_nonce');
        echo '</form>';
    }

    protected function render_transients_page($orderby, $order, $paged, $status)
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Access denied.', 'codingbunny-database-cleaner'));
        }

        $sortable_cols = ['name', 'size_bytes', 'autoload', 'expiry'];
        $allowed_filters = ['all', 'expired', 'used', 'not-used', 'unknown'];

        $orderby = in_array($orderby, $sortable_cols, true) ? $orderby : 'expiry';
        $order = 'desc' === strtolower((string) $order) ? 'desc' : 'asc';
        $filter = in_array($status, $allowed_filters, true) ? $status : 'all';
        $paged = max(1, (int) $paged);
        $per_page = max(1, (int) apply_filters('cbdc_tr_per_page', CBDC_TR_PER_PAGE_DEFAULT));
        $now = time();

        // phpcs:disable WordPress.Security.NonceVerification.Recommended
        $site_id_filter = isset($_GET['cbdc_site_id']) ? sanitize_text_field(wp_unslash($_GET['cbdc_site_id'])) : 'all';
        $search = isset($_GET['cbdc_search']) ? sanitize_text_field(wp_unslash($_GET['cbdc_search'])) : '';
        // phpcs:enable WordPress.Security.NonceVerification.Recommended

        $site_options = $this->get_site_filter_options_transients();

        if ('all' !== $site_id_filter) {
            $candidate = absint($site_id_filter);
            $site_id_filter = $candidate > 0 && isset($site_options[$candidate]) ? (string) $candidate : 'all';
        }

        $all_rows = cbdc_get_transients_info('');

        if ('all' !== $site_id_filter) {
            $all_rows = array_values(
                array_filter($all_rows, static function ($r) use ($site_id_filter) {
                    return (int) $r['site_id'] === (int) $site_id_filter;
                })
            );
        }

        $counts = ['all' => 0, 'expired' => 0, 'used' => 0, 'not-used' => 0, 'unknown' => 0];
        $count_unused = 0;

        foreach ($all_rows as $row) {
            $origin = isset($row['origin']) ? (string) $row['origin'] : 'Unknown';
            $installed = !empty($row['installed']);
            $expiry = isset($row['expiry']) ? (int) $row['expiry'] : 0;

            $counts['all']++;

            if ($expiry > 0 && $expiry < $now) {
                $counts['expired']++;
            }

            if ('Unknown' === $origin) {
                $counts['unknown']++;
            } elseif ($installed) {
                $counts['used']++;
            } else {
                $counts['not-used']++;
            }

            if ($this->is_transient_row_unused($row)) {
                $count_unused++;
            }
        }

        $filtered = $all_rows;

        if ('expired' === $filter) {
            $filtered = array_values(
                array_filter($filtered, static function ($r) use ($now) {
                    $expiry = isset($r['expiry']) ? (int) $r['expiry'] : 0;
                    return $expiry > 0 && $expiry < $now;
                })
            );
        } elseif ('used' === $filter) {
            $filtered = array_values(
                array_filter($filtered, static function ($r) {
                    return !empty($r['installed']);
                })
            );
        } elseif ('not-used' === $filter) {
            $filtered = array_values(
                array_filter($filtered, static function ($r) {
                    return empty($r['installed']) && 'Unknown' !== (isset($r['origin']) ? (string) $r['origin'] : 'Unknown');
                })
            );
        } elseif ('unknown' === $filter) {
            $filtered = array_values(
                array_filter($filtered, static function ($r) {
                    return 'Unknown' === (isset($r['origin']) ? (string) $r['origin'] : 'Unknown');
                })
            );
        }

        if ('' !== $search) {
            $filtered = array_values(
                array_filter($filtered, static function ($r) use ($search) {
                    return false !== mb_stripos((string) (isset($r['full_name']) ? $r['full_name'] : ''), $search, 0, 'UTF-8');
                })
            );
        }

        $direction = 'asc' === $order ? 1 : -1;

        usort($filtered, static function ($a, $b) use ($orderby, $direction) {
            if (in_array($orderby, ['size_bytes', 'expiry', 'site_id'], true)) {
                $cmp = (int) (isset($a[$orderby]) ? $a[$orderby] : 0) <=> (int) (isset($b[$orderby]) ? $b[$orderby] : 0);
            } else {
                $cmp = strcasecmp((string) (isset($a[$orderby]) ? $a[$orderby] : ''), (string) (isset($b[$orderby]) ? $b[$orderby] : ''));
            }

            if (0 === $cmp) {
                return strcasecmp((string) (isset($a['full_name']) ? $a['full_name'] : ''), (string) (isset($b['full_name']) ? $b['full_name'] : ''));
            }

            return $direction * $cmp;
        });

        $total = count($filtered);
        $pages = max(1, (int) ceil($total / $per_page));
        $paged = min($paged, $pages);
        $rows = array_slice($filtered, ($paged - 1) * $per_page, $per_page);

        $this->enqueue_transients_inline_script();

        echo '<div class="cbdc-transients-screen">';

        echo '<details class="cbdc-info">';
        echo '<summary class="cbdc-info__summary">';
        echo esc_html__('About Transients', 'codingbunny-database-cleaner');
        echo '</summary>';
        echo '<div class="cbdc-info__content">';
        echo '<h4>' . esc_html__('What are WordPress Transients?', 'codingbunny-database-cleaner') . '</h4>';
        echo '<p>' .
            esc_html__(
                'Transients are a temporary caching mechanism used by WordPress and plugins to store data with an expiration time. By saving resource-heavy information—such as external API responses, complex database queries, or remote weather data—transients prevent your site from recalculating or fetching this data on every page load.',
                'codingbunny-database-cleaner'
            ) .
            '</p>';
        echo '<h4>' . esc_html__('How do they impact your database?', 'codingbunny-database-cleaner') . '</h4>';
        echo '<p>' .
            esc_html__(
                'Transients are saved in the wp_options table, and while they are supposed to expire, WordPress does not automatically delete them from the database once they run out of time. Instead, expired transients often linger indefinitely unless triggered by a specific event. This creates massive database bloat, resulting in a cluttered wp_options table and slower database query times.',
                'codingbunny-database-cleaner'
            ) .
            '</p>';
        echo '</div>';
        echo '</details>';

        $this->render_tab_summary_notice('transients');

        $filter_options = [
            'all' => __('All transients', 'codingbunny-database-cleaner'),
            'expired' => __('Expired transients', 'codingbunny-database-cleaner'),
            'not-used' => __('Unused transients', 'codingbunny-database-cleaner'),
            'unknown' => __('Unknown origin', 'codingbunny-database-cleaner'),
        ];

        $redirect_base = add_query_arg(
            array_filter([
                'page' => 'codingbunny-database-cleaner',
                'tab' => 'transients',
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
                'tab' => 'transients',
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
        echo '<span>' . esc_html__('Filter Transients', 'codingbunny-database-cleaner') . '</span>';
        echo '<select id="cbdc-as-status-filter" data-redirect-base="' . esc_attr($redirect_base) . '">';
        foreach ($filter_options as $val => $label) {
            $count = isset($counts[$val]) ? (int) $counts[$val] : 0;
            echo '<option value="' . esc_attr($val) . '"' . selected($filter, $val, false) . '>' . esc_html($label) . ' (' . esc_html(number_format_i18n($count)) . ')</option>';
        }
        echo '</select>';
        echo '</label>';

        echo '<label class="cbdc-toolbar-label" style="display:flex;flex-direction:column;gap:4px;">';
        echo '<span>' . esc_html__('Search Transients', 'codingbunny-database-cleaner') . '</span>';
        echo '<input type="search" id="cbdc-search-input" class="cbdc-search-input" value="' . esc_attr($search) . '" placeholder="' . esc_attr__('Search by name…', 'codingbunny-database-cleaner') . '" autocomplete="off" />';
        echo '</label>';

        if (!empty($site_options)) {
            echo '<label class="cbdc-toolbar-label" style="display:flex;flex-direction:column;gap:4px;">';
            echo '<span>' . esc_html__('Filter by site:', 'codingbunny-database-cleaner') . '</span>';
            echo '<select id="cbdc-site-filter-transients" data-cbdc-redirect-base="' . esc_attr($site_redirect_base) . '">';
            echo '<option value="all"' . selected($site_id_filter, 'all', false) . '>' . esc_html__('All sites', 'codingbunny-database-cleaner') . '</option>';
            foreach ($site_options as $sid => $slabel) {
                echo '<option value="' . esc_attr((string) $sid) . '"' . selected((string) $site_id_filter, (string) $sid, false) . '>' . esc_html($slabel) . '</option>';
            }
            echo '</select>';
            echo '</label>';
        }

        echo '<label class="cbdc-toolbar-label" style="display:flex;flex-direction:column;gap:4px;margin-left:auto;">';
        echo '<span>' . esc_html__('Auto Clean', 'codingbunny-database-cleaner') . '</span>';
        cbdc_auto_clean_render_select('transients');
        echo '</label>';
        echo '</div>';

        $this->print_transients_hidden_forms();

        echo '<div class="cbdc-top-actions-pagination-wrapper" style="display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;margin-bottom:1em;">';
        echo '<div style="display:flex;align-items:center;gap:8px;margin:0;flex-wrap:wrap;">';

        printf(
            '<button type="submit" id="cbdc-bulk-delete-selected-transient" form="cbdc-form-transients-bulk" name="cbdc-bulk-action" value="delete_selected" class="button button-small button-link-delete" title="%1$s" disabled data-cbdc-confirm="%2$s"><span class="dashicons dashicons-trash" aria-hidden="true"></span> %3$s <span id="cbdc-bulk-selected-transient-count" class="cbdc-bulk-selected-count" style="margin-left:6px;display:none;"></span></button>',
            esc_attr__('Delete selected transients', 'codingbunny-database-cleaner'),
            esc_attr__('Are you sure you want to delete the selected transients?', 'codingbunny-database-cleaner'),
            esc_html__('Delete selected transients', 'codingbunny-database-cleaner')
        );

        printf(
            '<button type="submit" form="cbdc-form-transients-bulk" name="cbdc-bulk-action" value="delete_unused" class="button button-small button-link-delete"%1$s%2$s><span class="dashicons dashicons-trash" aria-hidden="true"></span> %3$s</button>',
            $count_unused > 0 ? '' : ' disabled',
            $count_unused > 0 ? ' data-cbdc-confirm="' . esc_attr__('Delete all unused transients?', 'codingbunny-database-cleaner') . '"' : '',
            esc_html(
                sprintf(
                    /* translators: %d: number of unused transients */
                    __('Delete unused transients (%d)', 'codingbunny-database-cleaner'),
                    $count_unused
                )
            )
        );

        printf(
            '<button type="submit" form="cbdc-form-transients-bulk" name="cbdc-bulk-action" value="delete_expired" class="button button-small button-link-delete"%1$s%2$s><span class="dashicons dashicons-trash" aria-hidden="true"></span> %3$s</button>',
            $counts['expired'] > 0 ? '' : ' disabled',
            $counts['expired'] > 0 ? ' data-cbdc-confirm="' . esc_attr__('Delete all expired transients? This cannot be undone.', 'codingbunny-database-cleaner') . '"' : '',
            esc_html(
                sprintf(
                    /* translators: %d: number of expired transients */
                    __('Delete expired transients (%d)', 'codingbunny-database-cleaner'),
                    $counts['expired']
                )
            )
        );

        echo '</div>';
        echo '<div class="cbdc-top-pagination-right" style="margin-left:auto;">';
        $this->print_pagination($paged, $pages, 'transients', $orderby, $order, $filter);
        echo '</div>';
        echo '</div>';

        $colspan = is_multisite() ? 8 : 7;

        echo '<table class="widefat cbdc-table" cellspacing="0"><thead><tr>';
        $this->print_bulk_checkbox_column_header('cbdc-bulk-check-all-transient');
        $this->print_sortable_header('name', __('Transient name', 'codingbunny-database-cleaner'), $orderby, $order, 'transients', $filter);
        $this->print_sortable_header('size_bytes', __('Size', 'codingbunny-database-cleaner'), $orderby, $order, 'transients', $filter);
        $this->print_sortable_header('autoload', __('Autoload', 'codingbunny-database-cleaner'), $orderby, $order, 'transients', $filter);
        $this->print_sortable_header('expiry', __('Expiry', 'codingbunny-database-cleaner'), $orderby, $order, 'transients', $filter);
        echo '<th>' . esc_html__('Origin', 'codingbunny-database-cleaner') . '</th>';
        if (is_multisite()) {
            echo '<th>' . esc_html__('Site', 'codingbunny-database-cleaner') . '</th>';
        }
        echo '<th>' . esc_html__('Actions', 'codingbunny-database-cleaner') . '</th>';
        echo '</tr></thead><tbody>';

        if (empty($rows)) {
            echo '<tr><td colspan="' . esc_attr($colspan) . '">' . esc_html__('No transients found.', 'codingbunny-database-cleaner') . '</td></tr>';
        } else {
            $date_format = get_option('date_format') . ' ' . get_option('time_format');

            foreach ($rows as $row) {
                $this->render_transient_row($row, $now, $date_format);
            }
        }

        echo '</tbody></table>';

        echo '<div class="cbdc-bottom-pagination" style="margin-top:0.5em;text-align:right;">';
        $this->print_pagination($paged, $pages, 'transients', $orderby, $order, $filter);
        echo '</div>';

        echo '</div>';
    }

    protected function render_transient_row(array $row, $now, $date_format)
    {
        $name = isset($row['name']) ? (string) $row['name'] : '';
        $full_name = isset($row['full_name']) ? (string) $row['full_name'] : $name;
        $type = isset($row['type']) ? (string) $row['type'] : 'transient';
        $size_bytes = isset($row['size_bytes']) ? (int) $row['size_bytes'] : 0;
        $autoload_raw = isset($row['autoload']) ? (string) $row['autoload'] : '';
        $expiry = isset($row['expiry']) ? (int) $row['expiry'] : 0;
        $site_id = isset($row['site_id']) ? (int) $row['site_id'] : (function_exists('get_main_site_id') ? (int) get_main_site_id() : 1);
        $is_network = !empty($row['network']);
        $expired = $expiry > 0 && $expiry < $now;
        $is_deletable = $this->is_transient_row_deletable($row, $now);
        $autoload_label = function_exists('cbdc_autoload_label') ? cbdc_autoload_label($autoload_raw) : $autoload_raw;

        $allowed_badge_tags = ['span' => ['class' => true]];

        echo '<tr' . ($expired ? ' class="cbdc-row-expired"' : '') . '>';

        if ($is_deletable) {
            echo '<td style="text-align:center;"><input type="checkbox" class="cbdc-bulk-check-item-transient" name="items[]" value="' .
                esc_attr($site_id . '|' . $type . '|' . $name) .
                '" form="cbdc-form-transients-bulk" /></td>';
        } else {
            echo '<td style="text-align:center;"></td>';
        }

        echo '<td class="cbdc-mono"><a href="#" class="cbdc-preview-trigger" data-entity="' .
            esc_attr($type) .
            '" data-key="' .
            esc_attr($full_name) .
            '" data-site-id="' .
            esc_attr((string) $site_id) .
            '">' .
            esc_html($full_name) .
            '</a></td>';

        echo '<td>' . esc_html(cbdc_format_size($size_bytes)) . '</td>';

        echo '<td>';
        if ('AUTO' === $autoload_label) {
            echo '<span class="cbdc-autoload-on">' . esc_html__('AUTO', 'codingbunny-database-cleaner') . '</span>';
        } elseif ('' === trim((string) $autoload_label)) {
            echo '<span class="cbdc-autoload-off">' . esc_html__('n/a', 'codingbunny-database-cleaner') . '</span>';
        } else {
            echo '<span class="cbdc-autoload-off">' . esc_html($autoload_label) . '</span>';
        }
        echo '</td>';

        echo '<td>';
        if ($expiry > 0) {
            echo '<span class="cbdc-expiry cbdc-expiry--valid">' . esc_html(wp_date($date_format, $expiry)) . '</span>';
        } else {
            echo '<span class="cbdc-expiry cbdc-expiry--none">' . esc_html__('No expiry', 'codingbunny-database-cleaner') . '</span>';
        }
        echo '</td>';

        $origins = isset($row['origins_matched']) ? (array) $row['origins_matched'] : [];

        if (empty($origins) && isset($row['origin'])) {
            $origins = [$row['origin']];
        }

        $origins = array_values(array_unique(array_filter($origins)));
        $origin_html_arr = [];

        if (empty($origins)) {
            $oclass = method_exists($this, 'get_origin_class') ? $this->get_origin_class('Unknown', false) : '';
            $origin_html_arr[] = '<span class="' . esc_attr($oclass) . '">' . esc_html__('Unknown', 'codingbunny-database-cleaner') . '</span>';
        } else {
            $any_installed = !empty($row['installed']);

            foreach ($origins as $o) {
                $o_label = (string) $o;
                $o_installed = $any_installed && function_exists('cbdc_is_origin_installed') ? cbdc_is_origin_installed($o, ['needle' => $name, 'type' => 'transient', 'origins_matched' => $origins]) : false;
                $oclass = method_exists($this, 'get_origin_class') ? $this->get_origin_class($o_label, $o_installed) : '';
                $badge = $o_installed ? '<span class="cbdc-origin-badge-installed"></span>' : '<span class="cbdc-origin-badge-not-installed"></span>';
                $origin_html_arr[] = '<span class="' . esc_attr($oclass) . '">' . $badge . ' ' . esc_html($o_label) . '</span>';
            }
        }

        echo '<td>' . wp_kses(implode('<br/>', $origin_html_arr), $allowed_badge_tags) . '</td>';

        if (is_multisite()) {
            echo '<td>' . ($is_network ? esc_html__('Network', 'codingbunny-database-cleaner') : esc_html(number_format_i18n($site_id))) . '</td>';
        }

        echo '<td><div class="cbdc-actions-group">';

        if ($is_deletable) {
            printf(
                '<button type="submit" form="cbdc-form-transient-single" formaction="%1$s" class="button button-small button-link-delete" data-cbdc-confirm="%2$s"><span class="dashicons dashicons-trash" aria-hidden="true"></span> %3$s</button>',
                esc_url($this->get_transients_action_url('cbdc_delete_transient_single', ['name' => $name, 'type' => $type, 'site_id' => $site_id])),
                esc_attr__('Delete this transient?', 'codingbunny-database-cleaner'),
                esc_html__('Delete', 'codingbunny-database-cleaner')
            );
        } else {
            echo '<button type="button" class="button button-small button-link-delete" disabled><span class="dashicons dashicons-trash" aria-hidden="true"></span> ' . esc_html__('Delete', 'codingbunny-database-cleaner') . '</button>';
        }

        echo '</div></td>';
        echo '</tr>';
    }

    protected function redirect_transients_result($notice, $transients_notice = '')
    {
        $args = ['page' => 'codingbunny-database-cleaner', 'tab' => 'transients'];

        if ('' !== $notice) {
            $args['cbdc_notice'] = $notice;
        }

        if ('' !== $transients_notice) {
            $args['cbdc_transients_notice'] = $transients_notice;
        }

        $skipped = (int) cbdc_transients_state('skipped');

        if ($skipped > 0) {
            $args['cbdc_transients_skipped'] = $skipped;
        }

        wp_safe_redirect(add_query_arg($args, admin_url('admin.php')));
        exit();
    }

    protected function parse_posted_transient_items()
    {
        $items_raw = isset($_POST['items']) ? array_map('wp_unslash', (array) $_POST['items']) : []; // phpcs:ignore WordPress.Security.NonceVerification.Missing
        $index = $this->get_transients_index();
        $items = [];
        $locked = 0;

        foreach ($items_raw as $value) {
            $value = (string) $value;
            $first = strpos($value, '|');

            if (false === $first) {
                continue;
            }

            $second = strpos($value, '|', $first + 1);

            if (false === $second) {
                continue;
            }

            $site_id = absint(substr($value, 0, $first));
            $type = 'site_transient' === substr($value, $first + 1, $second - $first - 1) ? 'site_transient' : 'transient';
            $name = substr($value, $second + 1);

            if ('' === $name) {
                continue;
            }

            $key = $type . '|' . $name . '|' . $site_id;

            if (!isset($index[$key])) {
                continue;
            }

            if (!$this->is_transient_row_deletable($index[$key])) {
                $locked++;
                continue;
            }

            $items[] = [
                'name' => $index[$key]['name'],
                'type' => $index[$key]['type'],
                'site_id' => (int) $index[$key]['site_id'],
            ];
        }

        cbdc_transients_state('locked', $locked);

        return $items;
    }

    public function handle_delete_transients_bulk()
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Access denied.', 'codingbunny-database-cleaner'));
        }

        check_admin_referer('cbdc_delete_transients_bulk', 'cbdc_nonce_bulk');

        $allowed = ['delete_selected', 'delete_unused', 'delete_expired'];
        $bulk_action = isset($_POST['cbdc-bulk-action']) ? sanitize_text_field(wp_unslash($_POST['cbdc-bulk-action'])) : 'delete_selected';

        if (!in_array($bulk_action, $allowed, true)) {
            $this->redirect_transients_result('invalid_request');
        }

        if ('delete_expired' === $bulk_action) {
            $deleted = cbdc_delete_expired_transients();
            $this->flush_transients_tab_cache();
            $this->flush_all_caches();
            $this->redirect_transients_result($deleted > 0 ? 'transients_deleted' : 'nothing_to_delete');
        }

        if ('delete_unused' === $bulk_action) {
            $to_delete = [];

            foreach (cbdc_get_transients_info('') as $row) {
                if ($this->is_transient_row_unused($row)) {
                    $to_delete[] = [
                        'name' => $row['name'],
                        'type' => $row['type'],
                        'site_id' => (int) $row['site_id'],
                    ];
                }
            }
        } else {
            $to_delete = $this->parse_posted_transient_items();
        }

        if (empty($to_delete)) {
            $this->redirect_transients_result((int) cbdc_transients_state('locked') > 0 ? 'nothing_to_delete' : 'invalid_request', (int) cbdc_transients_state('locked') > 0 ? 'locked_skipped' : '');
        }

        $deleted = cbdc_delete_transients_by_name($to_delete);
        $this->flush_transients_tab_cache();
        $this->flush_all_caches();

        $this->redirect_transients_result($deleted > 0 ? 'transients_deleted' : 'invalid_request');
    }

    public function handle_delete_transient_single()
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Access denied.', 'codingbunny-database-cleaner'));
        }

        check_admin_referer('cbdc_delete_transient_single', 'cbdc_nonce');

        // phpcs:disable WordPress.Security.NonceVerification.Recommended
        $name = isset($_REQUEST['name']) ? sanitize_text_field(wp_unslash($_REQUEST['name'])) : '';
        $type = isset($_REQUEST['type']) && 'site_transient' === $_REQUEST['type'] ? 'site_transient' : 'transient';
        $site_id = isset($_REQUEST['site_id']) ? absint(wp_unslash($_REQUEST['site_id'])) : (int) get_current_blog_id();
        // phpcs:enable WordPress.Security.NonceVerification.Recommended

        if ('' === $name) {
            $this->redirect_transients_result('invalid_request');
        }

        if (cbdc_transients_resolve_site_id($site_id) <= 0) {
            $this->redirect_transients_result('', 'site_denied');
        }

        $index = $this->get_transients_index();
        $key = $type . '|' . $name . '|' . $site_id;

        if (!isset($index[$key])) {
            $this->redirect_transients_result('invalid_request');
        }

        if (!$this->is_transient_row_deletable($index[$key])) {
            $this->redirect_transients_result('', 'locked_skipped');
        }

        $deleted = cbdc_delete_transients_by_name([
            [
                'name' => $index[$key]['name'],
                'type' => $index[$key]['type'],
                'site_id' => (int) $index[$key]['site_id'],
            ],
        ]);

        $this->flush_transients_tab_cache();
        $this->flush_all_caches();

        $this->redirect_transients_result($deleted > 0 ? 'transients_deleted' : 'invalid_request');
    }
}
