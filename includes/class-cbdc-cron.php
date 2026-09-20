<?php
if (!defined('ABSPATH')) {
    exit();
}

defined('CBDC_CRON_CACHE_TTL') || define('CBDC_CRON_CACHE_TTL', 5 * MINUTE_IN_SECONDS);
defined('CBDC_CRON_CACHE_MAX_BYTES') || define('CBDC_CRON_CACHE_MAX_BYTES', 4194304);
defined('CBDC_CRON_BATCH_DELAY') || define('CBDC_CRON_BATCH_DELAY', 0);
defined('CBDC_CRON_MAX_DELETES_PER_OPERATION') || define('CBDC_CRON_MAX_DELETES_PER_OPERATION', 10000);
defined('CBDC_CRON_ROW_BYTES') || define('CBDC_CRON_ROW_BYTES', 32);
defined('CBDC_ENABLE_DB_OPERATIONS_LOG') || define('CBDC_ENABLE_DB_OPERATIONS_LOG', false);
defined('CBDC_MULTISITE_MAX_SITES') || define('CBDC_MULTISITE_MAX_SITES', 200);
defined('CBDC_CRON_CACHE_KEY_PREFIX') || define('CBDC_CRON_CACHE_KEY_PREFIX', 'cbdc_cron_');
defined('CBDC_CRON_CACHE_VERSION_OPTION') || define('CBDC_CRON_CACHE_VERSION_OPTION', 'cbdc_cron_cache_version');
defined('CBDC_CRON_PER_PAGE_DEFAULT') || define('CBDC_CRON_PER_PAGE_DEFAULT', 50);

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

function cbdc_cron_state($key, $value = null)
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

function cbdc_cron_log($message)
{
    if (!CBDC_ENABLE_DB_OPERATIONS_LOG) {
        return;
    }

    error_log('[CBDC Cron] ' . (string) $message); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
}

function cbdc_cron_cache_version()
{
    $version = (int) get_site_option(CBDC_CRON_CACHE_VERSION_OPTION, 1);
    return $version > 0 ? $version : 1;
}

function cbdc_cron_bump_cache_version()
{
    update_site_option(CBDC_CRON_CACHE_VERSION_OPTION, cbdc_cron_cache_version() + 1);
}

function cbdc_cron_cache_key()
{
    $version = function_exists('cbdc_get_patterns_version') ? (string) cbdc_get_patterns_version() : '0';
    return CBDC_CRON_CACHE_KEY_PREFIX . md5($version . '|' . cbdc_cron_cache_version());
}

function cbdc_cron_cache_id($suffix)
{
    return cbdc_cron_cache_key() . '_' . sanitize_key((string) $suffix);
}

function cbdc_cron_cache_get($suffix)
{
    $key = cbdc_cron_cache_id($suffix);

    $data = wp_cache_get($key, 'cbdc');
    if (false !== $data) {
        return $data;
    }

    $data = CBDC_Cache_Bucket::get(CBDC_CRON_CACHE_KEY_PREFIX, $key);
    if (false !== $data) {
        wp_cache_set($key, $data, 'cbdc', CBDC_CRON_CACHE_TTL);
        return $data;
    }

    return false;
}

function cbdc_cron_cache_set($suffix, $data, $ttl = null)
{
    $key = cbdc_cron_cache_id($suffix);
    $ttl = null === $ttl ? (int) CBDC_CRON_CACHE_TTL : (int) $ttl;

    wp_cache_set($key, $data, 'cbdc', $ttl);

    $max_bytes = (int) apply_filters('cbdc_cron_cache_max_bytes', CBDC_CRON_CACHE_MAX_BYTES, $suffix);

    if ($max_bytes > 0 && strlen((string) maybe_serialize($data)) > $max_bytes) {
        cbdc_cron_log(sprintf('payload "%s" exceeds %d bytes, persistent cache skipped', $suffix, $max_bytes));
        return;
    }

    CBDC_Cache_Bucket::set(CBDC_CRON_CACHE_KEY_PREFIX, $key, $data, $ttl);
}

function cbdc_flush_cron_cache()
{
    cbdc_cron_bump_cache_version();
    CBDC_Cache_Bucket::flush(CBDC_CRON_CACHE_KEY_PREFIX);

    if (function_exists('wp_cache_supports') && wp_cache_supports('flush_group')) {
        wp_cache_flush_group('cbdc');
    }
}

function cbdc_cron_user_can_read_network()
{
    if (!is_multisite()) {
        return true;
    }

    if (!function_exists('is_user_logged_in') || !is_user_logged_in()) {
        return true;
    }

    return current_user_can('manage_network');
}

function cbdc_get_cron_site_ids()
{
    if (!is_multisite()) {
        return [(int) get_current_blog_id()];
    }

    if (!cbdc_cron_user_can_read_network()) {
        return [(int) get_current_blog_id()];
    }

    $cached = cbdc_cron_cache_get('site_ids');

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

    cbdc_cron_cache_set('site_ids', $site_ids, DAY_IN_SECONDS);

    return $site_ids;
}

function cbdc_cron_resolve_site_id($site_id)
{
    $site_id = absint($site_id);

    if ($site_id <= 0) {
        return (int) get_current_blog_id();
    }

    if ($site_id === (int) get_current_blog_id()) {
        return $site_id;
    }

    return in_array($site_id, cbdc_get_cron_site_ids(), true) ? $site_id : 0;
}

function cbdc_cron_switch($site_id)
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

function cbdc_cron_restore($switched = true)
{
    if (is_multisite() && $switched) {
        restore_current_blog();
    }
}

function cbdc_cron_site_is_verifiable($site_id)
{
    return (int) $site_id === (int) get_current_blog_id();
}

function cbdc_get_protected_cron_hooks()
{
    $defaults = [
        'wp_version_check',
        'wp_update_plugins',
        'wp_update_themes',
        'wp_scheduled_delete',
        'wp_scheduled_auto_draft_delete',
        'delete_expired_transients',
        'wp_privacy_delete_old_export_files',
        'recovery_mode_clean_expired_keys',
        'wp_site_health_scheduled_check',
        'wp_https_detection',
        'wp_update_user_counts',
        'wp_delete_temp_updater_backups',
        'publish_future_post',
        'do_pings',
        'importer_scheduled_cleanup',
        'upgrader_scheduled_cleanup',
    ];

    return array_map('strval', (array) apply_filters('cbdc_protected_cron_hooks', $defaults));
}

function cbdc_get_protected_cron_prefixes()
{
    return array_map('strval', (array) apply_filters('cbdc_protected_cron_prefixes', ['cbdc_']));
}

function cbdc_is_protected_cron_hook($hook)
{
    $hook = (string) $hook;

    if ('' === $hook) {
        return true;
    }

    if (in_array(strtolower($hook), array_map('strtolower', cbdc_get_protected_cron_hooks()), true)) {
        return true;
    }

    foreach (cbdc_get_protected_cron_prefixes() as $prefix) {
        if ('' !== $prefix && 0 === strpos($hook, $prefix)) {
            return true;
        }
    }

    return (bool) apply_filters('cbdc_is_protected_cron_hook', false, $hook);
}

function cbdc_cron_resolve_origin($hook)
{
    static $memo = [];

    $hook = (string) $hook;

    if (array_key_exists($hook, $memo)) {
        return $memo[$hook];
    }

    $det = function_exists('cbdc_guess_origin_details') ? cbdc_guess_origin_details($hook, 'cron') : [];
    $origins_matched = isset($det['origins']) ? (array) $det['origins'] : [];
    $patterns_matched = isset($det['patterns']) ? (array) $det['patterns'] : [];

    if (function_exists('cbdc_filter_active_origins')) {
        $origins_matched = cbdc_filter_active_origins($origins_matched, ['needle' => $hook, 'type' => 'cron', 'origins' => $origins_matched]);
    }

    $origins_matched = array_values(array_unique(array_filter($origins_matched)));
    $installed = false;

    if (function_exists('cbdc_is_origin_installed')) {
        foreach ($origins_matched as $om) {
            if (cbdc_is_origin_installed($om, ['needle' => $hook, 'type' => 'cron', 'origins' => $origins_matched, 'origins_matched' => $origins_matched])) {
                $installed = true;
                break;
            }
        }
    }

    return $memo[$hook] = [
        'origin' => !empty($origins_matched) ? (string) $origins_matched[0] : 'Unknown',
        'origins_matched' => $origins_matched,
        'patterns_matched' => $patterns_matched,
        'installed' => $installed ? 1 : 0,
    ];
}

function cbdc_cron_hook_has_listener($hook, $site_id)
{
    if (!cbdc_cron_site_is_verifiable($site_id)) {
        return false;
    }

    return function_exists('has_action') && (bool) has_action((string) $hook);
}

function cbdc_build_cron_data($search = '')
{
    $search = sanitize_text_field((string) $search);
    $rows = [];
    $now = time();
    $home_blog = (int) get_current_blog_id();

    foreach (cbdc_get_cron_site_ids() as $site_id) {
        $site_id = (int) $site_id;
        $verifiable = $site_id === $home_blog;
        $switched = cbdc_cron_switch($site_id);

        $cron_array = function_exists('_get_cron_array') ? _get_cron_array() : [];
        $schedules = function_exists('wp_get_schedules') ? wp_get_schedules() : [];

        cbdc_cron_restore($switched);

        if (!is_array($cron_array)) {
            continue;
        }

        foreach ($cron_array as $timestamp => $hooks) {
            if (!is_array($hooks)) {
                continue;
            }

            foreach ($hooks as $hook => $events) {
                if (!is_array($events)) {
                    continue;
                }

                if ('' !== $search && false === mb_stripos((string) $hook, $search, 0, 'UTF-8')) {
                    continue;
                }

                $oc = cbdc_cron_resolve_origin((string) $hook);
                $protected = cbdc_is_protected_cron_hook((string) $hook) ? 1 : 0;
                $has_listener = $verifiable && function_exists('has_action') && has_action((string) $hook) ? 1 : 0;

                foreach ($events as $key => $event) {
                    $schedule = isset($event['schedule']) && is_string($event['schedule']) ? (string) $event['schedule'] : '';
                    $args = isset($event['args']) ? (array) $event['args'] : [];
                    $interval = isset($event['interval']) ? (int) $event['interval'] : 0;
                    $frequency = '';

                    if ('' !== $schedule) {
                        $frequency = isset($schedules[$schedule]['display']) ? (string) $schedules[$schedule]['display'] : $schedule;
                    }

                    $rows[] = [
                        'hook' => (string) $hook,
                        'timestamp' => (int) $timestamp,
                        'schedule' => $schedule,
                        'frequency' => $frequency,
                        'interval' => $interval,
                        'args' => $args,
                        'key' => (string) $key,
                        'origin' => $oc['origin'],
                        'origins_matched' => $oc['origins_matched'],
                        'patterns_matched' => $oc['patterns_matched'],
                        'installed' => $oc['installed'],
                        'protected' => $protected,
                        'has_listener' => $has_listener,
                        'verified' => $verifiable ? 1 : 0,
                        'size_bytes' => strlen((string) $hook) + strlen((string) maybe_serialize($args)) + CBDC_CRON_ROW_BYTES,
                        'site_id' => $site_id,
                    ];
                }
            }
        }
    }

    $overdue = 0;

    foreach ($rows as $row) {
        if (isset($row['timestamp']) && (int) $row['timestamp'] < $now) {
            $overdue++;
        }
    }

    return [
        'rows' => $rows,
        'summary' => ['count' => count($rows), 'total' => count($rows), 'overdue' => $overdue],
        'generated' => $now,
    ];
}

function cbdc_get_cron_payload($search = '')
{
    $search = sanitize_text_field((string) $search);
    $suffix = '' === $search ? 'rows' : 'rows_' . md5($search);

    $cached = cbdc_cron_cache_get($suffix);

    if (false !== $cached && is_array($cached) && isset($cached['rows'])) {
        return $cached;
    }

    $data = cbdc_build_cron_data($search);
    cbdc_cron_cache_set($suffix, $data);

    return $data;
}

function cbdc_get_cron_info($search = '')
{
    $payload = cbdc_get_cron_payload($search);

    return isset($payload['rows']) && is_array($payload['rows']) ? $payload['rows'] : [];
}

function cbdc_get_cron_count()
{
    $payload = cbdc_get_cron_payload('');

    return isset($payload['summary']['count']) ? (int) $payload['summary']['count'] : 0;
}

function cbdc_get_cron_summary()
{
    $payload = cbdc_get_cron_payload('');

    return isset($payload['summary']) && is_array($payload['summary']) ? $payload['summary'] : [];
}

function cbdc_cron_uses_external_scheduler()
{
    return function_exists('has_filter') && (has_filter('pre_unschedule_event') || has_filter('pre_schedule_event'));
}

function cbdc_cron_delete_site_events($site_id, array $items, $budget)
{
    if (empty($items) || $budget <= 0) {
        return 0;
    }

    if (!function_exists('_get_cron_array') || !function_exists('_set_cron_array')) {
        return 0;
    }

    $delay = max(0, (int) apply_filters('cbdc_cron_batch_delay', CBDC_CRON_BATCH_DELAY));
    $external = cbdc_cron_uses_external_scheduler();
    $deleted = 0;

    $cron_array = _get_cron_array();

    if (!is_array($cron_array)) {
        return 0;
    }

    $modified = false;
    $position = 0;
    $last = count($items) - 1;

    foreach ($items as $item) {
        if ($deleted >= $budget) {
            break;
        }

        $hook = isset($item['hook']) ? (string) $item['hook'] : '';
        $timestamp = isset($item['timestamp']) ? (int) $item['timestamp'] : 0;
        $key = isset($item['key']) ? (string) $item['key'] : '';

        if ('' === $hook || $timestamp <= 0 || '' === $key) {
            continue;
        }

        if (cbdc_is_protected_cron_hook($hook)) {
            cbdc_cron_state('protected', (int) cbdc_cron_state('protected') + 1);
            cbdc_cron_log(sprintf('protected cron hook refused: %s', $hook));
            continue;
        }

        if (!isset($cron_array[$timestamp][$hook][$key])) {
            continue;
        }

        $args = isset($cron_array[$timestamp][$hook][$key]['args']) ? (array) $cron_array[$timestamp][$hook][$key]['args'] : [];

        if ($external) {
            if ($modified) {
                _set_cron_array($cron_array);
                $modified = false;
            }

            $result = wp_unschedule_event($timestamp, $hook, $args);
            $cron_array = _get_cron_array();

            if (!is_array($cron_array)) {
                $cron_array = [];
            }

            if (false !== $result && !isset($cron_array[$timestamp][$hook][$key])) {
                $deleted++;
            } elseif (isset($cron_array[$timestamp][$hook][$key])) {
                unset($cron_array[$timestamp][$hook][$key]);

                if (empty($cron_array[$timestamp][$hook])) {
                    unset($cron_array[$timestamp][$hook]);
                }

                if (empty($cron_array[$timestamp])) {
                    unset($cron_array[$timestamp]);
                }

                $deleted++;
                $modified = true;
            }
        } else {
            unset($cron_array[$timestamp][$hook][$key]);

            if (empty($cron_array[$timestamp][$hook])) {
                unset($cron_array[$timestamp][$hook]);
            }

            if (empty($cron_array[$timestamp])) {
                unset($cron_array[$timestamp]);
            }

            $deleted++;
            $modified = true;
        }

        if ($delay > 0 && $position < $last) {
            sleep($delay); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.prevent_path_disclosure_sleep
        }

        $position++;
    }

    if ($modified) {
        _set_cron_array($cron_array);
    }

    return $deleted;
}

function cbdc_delete_cron_events($items)
{
    if (empty($items)) {
        return 0;
    }

    $by_site = [];
    $requested = 0;

    foreach ((array) $items as $item) {
        $site_id = isset($item['site_id']) ? cbdc_cron_resolve_site_id($item['site_id']) : (int) get_current_blog_id();

        if ($site_id <= 0) {
            continue;
        }

        $by_site[$site_id][] = $item;
        $requested++;
    }

    if (empty($by_site)) {
        return 0;
    }

    $max = (int) apply_filters('cbdc_cron_max_deletes_per_operation', CBDC_CRON_MAX_DELETES_PER_OPERATION);
    $budget = $max > 0 ? $max : PHP_INT_MAX;
    $protected_before = (int) cbdc_cron_state('protected');
    $deleted = 0;

    foreach ($by_site as $site_id => $site_items) {
        if ($budget <= 0) {
            break;
        }

        $switched = cbdc_cron_switch($site_id);
        $removed = cbdc_cron_delete_site_events($site_id, $site_items, $budget);
        cbdc_cron_restore($switched);

        $deleted += $removed;
        $budget -= $removed;
    }

    $skipped = $requested - $deleted - ((int) cbdc_cron_state('protected') - $protected_before);
    cbdc_cron_state('skipped', $skipped > 0 ? $skipped : 0);

    if ($deleted > 0) {
        cbdc_flush_cron_cache();
    }

    return $deleted;
}

function cbdc_format_interval($seconds)
{
    $seconds = (int) $seconds;

    if ($seconds <= 0) {
        return '';
    }

    $days = (int) floor($seconds / DAY_IN_SECONDS);
    $hours = (int) floor(($seconds % DAY_IN_SECONDS) / HOUR_IN_SECONDS);
    $minutes = (int) floor(($seconds % HOUR_IN_SECONDS) / MINUTE_IN_SECONDS);
    $secs = $seconds % MINUTE_IN_SECONDS;
    $parts = [];

    if ($days > 0) {
        /* translators: %d: Number of days */
        $parts[] = sprintf(_n('%d day', '%d days', $days, 'codingbunny-database-cleaner'), $days);
    }

    if ($hours > 0) {
        /* translators: %d: Number of hours */
        $parts[] = sprintf(_n('%d hour', '%d hours', $hours, 'codingbunny-database-cleaner'), $hours);
    }

    if ($minutes > 0) {
        /* translators: %d: Number of minutes */
        $parts[] = sprintf(_n('%d min', '%d min', $minutes, 'codingbunny-database-cleaner'), $minutes);
    }

    if ($secs > 0 && empty($parts)) {
        /* translators: %d: Number of seconds */
        $parts[] = sprintf(_n('%d sec', '%d sec', $secs, 'codingbunny-database-cleaner'), $secs);
    }

    return implode(' ', $parts);
}

function cbdc_cron_notice_map()
{
    return [
        'protected_cron' => ['notice notice-error', __('That cron event belongs to WordPress or to code that is still running, so it was not deleted.', 'codingbunny-database-cleaner')],
        'unverified_site' => ['notice notice-error', __('Cron events on other sites of the network cannot be verified from here, so they cannot be deleted.', 'codingbunny-database-cleaner')],
        'site_denied' => ['notice notice-error', __('You do not have permission to manage cron events for that site.', 'codingbunny-database-cleaner')],
    ];
}

function cbdc_cron_admin_notices()
{
    if (!current_user_can('manage_options')) {
        return;
    }

    $notice = isset($_GET['cbdc_cron_notice']) ? sanitize_key(wp_unslash($_GET['cbdc_cron_notice'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
    $skipped = isset($_GET['cbdc_cron_skipped']) ? absint(wp_unslash($_GET['cbdc_cron_skipped'])) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
    $protected = isset($_GET['cbdc_cron_protected']) ? absint(wp_unslash($_GET['cbdc_cron_protected'])) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended

    $map = cbdc_cron_notice_map();

    if ('' !== $notice && isset($map[$notice])) {
        echo '<div class="notice ' . esc_attr($map[$notice][0]) . ' is-dismissible"><p>' . esc_html($map[$notice][1]) . '</p></div>';
    }

    $parts = [];

    if ($skipped > 0) {
        $parts[] = sprintf(
            /* translators: %s: Number of events that were not processed */
            _n('%s event was skipped because of the per-operation limit.', '%s events were skipped because of the per-operation limit.', $skipped, 'codingbunny-database-cleaner'),
            number_format_i18n($skipped)
        );
    }

    if ($protected > 0) {
        $parts[] = sprintf(
            /* translators: %s: Number of protected events */
            _n('%s event was skipped because it is protected.', '%s events were skipped because they are protected.', $protected, 'codingbunny-database-cleaner'),
            number_format_i18n($protected)
        );
    }

    if (!empty($parts)) {
        echo '<div class="notice notice-warning is-dismissible"><p>' . esc_html(implode(' ', $parts)) . '</p></div>';
    }
}

if (is_admin()) {
    add_action('admin_notices', 'cbdc_cron_admin_notices');
}

trait CBDC_Admin_Cron
{
    protected function get_cron_action_url($action, array $extra = [])
    {
        return add_query_arg(array_merge(['action' => $action], $extra), admin_url('admin-post.php'));
    }

    protected function resolve_cron_origins(array $row)
    {
        $origins = isset($row['origins_matched']) ? (array) $row['origins_matched'] : [];

        if (empty($origins) && isset($row['origin'])) {
            $origins = [(string) $row['origin']];
        }

        return array_values(array_unique(array_filter($origins)));
    }

    protected function is_cron_origin_unknown(array $origins)
    {
        return empty($origins) || (1 === count($origins) && 'Unknown' === (string) $origins[0]);
    }

    protected function is_cron_row_protected(array $row)
    {
        if (isset($row['protected'])) {
            return (bool) $row['protected'];
        }

        return cbdc_is_protected_cron_hook(isset($row['hook']) ? $row['hook'] : '');
    }

    protected function is_cron_row_deletable(array $row)
    {
        if ($this->is_cron_row_protected($row)) {
            return false;
        }

        if (isset($row['verified']) && !$row['verified']) {
            return false;
        }

        if (!empty($row['has_listener'])) {
            return false;
        }

        if (!empty($row['installed'])) {
            return false;
        }

        foreach ($this->resolve_cron_origins($row) as $origin) {
            foreach (['core', 'wordpress', 'wordpress core'] as $reserved) {
                if (0 === strcasecmp(trim((string) $origin), $reserved)) {
                    return false;
                }
            }
        }

        return true;
    }

    protected function get_cron_tab_counts(array $all_rows, $site_id_filter = 'all')
    {
        $cache_suffix = 'tabcounts_' . md5((string) $site_id_filter . '|' . count($all_rows));
        $cached = cbdc_cron_cache_get($cache_suffix);

        if (false !== $cached && is_array($cached)) {
            return $cached;
        }

        $counts = ['all' => 0, 'used' => 0, 'not-used' => 0, 'unknown' => 0];

        foreach ($all_rows as $row) {
            if ('all' !== (string) $site_id_filter && (string) $row['site_id'] !== (string) $site_id_filter) {
                continue;
            }

            $counts['all']++;

            if ($this->is_cron_row_deletable($row)) {
                $counts['not-used']++;
            } else {
                $counts['used']++;
            }

            if ($this->is_cron_origin_unknown($this->resolve_cron_origins($row))) {
                $counts['unknown']++;
            }
        }

        cbdc_cron_cache_set($cache_suffix, $counts);

        return $counts;
    }

    protected function get_unused_cron_count($site_id_filter = 'all')
    {
        $suffix = 'unused_count_' . md5((string) $site_id_filter);
        $cached = cbdc_cron_cache_get($suffix);

        if (false !== $cached) {
            return (int) $cached;
        }

        $count = count($this->collect_deletable_unused_cron($site_id_filter));
        cbdc_cron_cache_set($suffix, $count);

        return $count;
    }

    protected function collect_deletable_unused_cron($site_id_filter = 'all')
    {
        $rows = [];

        foreach (cbdc_get_cron_info('') as $row) {
            if ('all' !== (string) $site_id_filter && (string) $row['site_id'] !== (string) $site_id_filter) {
                continue;
            }

            if ($this->is_cron_row_deletable($row)) {
                $rows[] = $row;
            }
        }

        return $rows;
    }

    protected function cron_row_id(array $row)
    {
        return (int) $row['site_id'] . '|' . (int) $row['timestamp'] . '|' . (string) $row['key'] . '|' . (string) $row['hook'];
    }

    protected function filter_deletable_cron_items(array $items)
    {
        if (empty($items)) {
            return [];
        }

        $index = [];

        foreach (cbdc_get_cron_info('') as $row) {
            $index[$this->cron_row_id($row)] = $row;
        }

        $allowed = [];

        foreach ($items as $item) {
            $site_id = isset($item['site_id']) ? cbdc_cron_resolve_site_id($item['site_id']) : 0;

            if ($site_id <= 0) {
                continue;
            }

            $id =
                $site_id .
                '|' .
                (isset($item['timestamp']) ? (int) $item['timestamp'] : 0) .
                '|' .
                (isset($item['key']) ? (string) $item['key'] : '') .
                '|' .
                (isset($item['hook']) ? (string) $item['hook'] : '');

            if (!isset($index[$id])) {
                continue;
            }

            if ($this->is_cron_row_deletable($index[$id])) {
                $allowed[] = [
                    'hook' => (string) $index[$id]['hook'],
                    'timestamp' => (int) $index[$id]['timestamp'],
                    'key' => (string) $index[$id]['key'],
                    'site_id' => (int) $index[$id]['site_id'],
                ];
            }
        }

        return $allowed;
    }

    protected function get_site_filter_options_cron()
    {
        if (!is_multisite()) {
            return [];
        }

        $allowed = cbdc_get_cron_site_ids();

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

    protected function enqueue_cron_inline_script()
    {
        if (wp_script_is('cbdc-cron-screen', 'enqueued')) {
            return;
        }

        wp_register_script('cbdc-cron-screen', false, [], CBDC_PLUGIN_VERSION, true);
        wp_enqueue_script('cbdc-cron-screen');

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
        var screen = document.querySelector(".cbdc-cron-screen");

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

        var siteFilter = document.getElementById("cbdc-site-filter-cron");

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

        wp_add_inline_script('cbdc-cron-screen', $script);
    }

    protected function print_cron_hidden_forms()
    {
        $post_url = esc_url(admin_url('admin-post.php'));

        echo '<form method="post" action="' . $post_url . '" id="cbdc-form-cron-bulk" style="display:none;">'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
        echo '<input type="hidden" name="action" value="cbdc_delete_cron_bulk" />';
        wp_nonce_field('cbdc_delete_cron_bulk', 'cbdc_nonce_bulk');
        echo '</form>';

        echo '<form method="post" action="' . $post_url . '" id="cbdc-form-cron-single" style="display:none;">'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
        wp_nonce_field('cbdc_delete_cron_single', 'cbdc_nonce');
        echo '</form>';
    }

    protected function render_cron_page($orderby = '', $order = '', $paged = 0, $status = '')
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Access denied.', 'codingbunny-database-cleaner'));
        }

        $sortable_cols = ['hook', 'timestamp', 'schedule'];
        $allowed_filters = ['all', 'used', 'not-used', 'unknown'];

        // phpcs:disable WordPress.Security.NonceVerification.Recommended
        $orderby = isset($_GET['orderby']) ? sanitize_text_field(wp_unslash($_GET['orderby'])) : ($orderby ?: 'timestamp');
        $order = isset($_GET['order']) ? sanitize_text_field(wp_unslash($_GET['order'])) : ($order ?: 'asc');
        $filter = isset($_GET['status']) ? sanitize_text_field(wp_unslash($_GET['status'])) : ($status ?: 'all');
        $paged = isset($_GET['paged']) ? absint(wp_unslash($_GET['paged'])) : ((int) $paged ?: 1);
        $search = isset($_GET['cbdc_search']) ? sanitize_text_field(wp_unslash($_GET['cbdc_search'])) : '';
        $site_id_filter = isset($_GET['cbdc_site_id']) ? sanitize_text_field(wp_unslash($_GET['cbdc_site_id'])) : 'all';
        // phpcs:enable WordPress.Security.NonceVerification.Recommended

        $orderby = in_array($orderby, $sortable_cols, true) ? $orderby : 'timestamp';
        $order = 'desc' === strtolower($order) ? 'desc' : 'asc';
        $filter = in_array($filter, $allowed_filters, true) ? $filter : 'all';
        $paged = max(1, $paged);
        $per_page = max(1, (int) apply_filters('cbdc_cron_per_page', CBDC_CRON_PER_PAGE_DEFAULT));
        $now = time();

        if ('all' !== $site_id_filter) {
            $resolved = cbdc_cron_resolve_site_id($site_id_filter);
            $site_id_filter = $resolved > 0 ? (string) $resolved : 'all';
        }

        $all_rows_raw = cbdc_get_cron_info('');
        $site_opts = $this->get_site_filter_options_cron();
        $counts = $this->get_cron_tab_counts($all_rows_raw, $site_id_filter);
        $count_unused = $this->get_unused_cron_count($site_id_filter);

        $rows = $all_rows_raw;

        if ('all' !== $site_id_filter) {
            $rows = array_values(
                array_filter($rows, static function ($row) use ($site_id_filter) {
                    return (string) $row['site_id'] === (string) $site_id_filter;
                })
            );
        }

        if ('used' === $filter) {
            $rows = array_values(
                array_filter($rows, function ($r) {
                    return !$this->is_cron_row_deletable($r);
                })
            );
        } elseif ('not-used' === $filter) {
            $rows = array_values(
                array_filter($rows, function ($r) {
                    return $this->is_cron_row_deletable($r);
                })
            );
        } elseif ('unknown' === $filter) {
            $rows = array_values(
                array_filter($rows, function ($r) {
                    return $this->is_cron_origin_unknown($this->resolve_cron_origins($r));
                })
            );
        }

        if ('' !== $search) {
            $search_lc = mb_strtolower($search, 'UTF-8');
            $rows = array_values(
                array_filter($rows, static function ($r) use ($search_lc) {
                    return false !== mb_strpos(mb_strtolower(isset($r['hook']) ? (string) $r['hook'] : '', 'UTF-8'), $search_lc, 0, 'UTF-8');
                })
            );
        }

        $direction = 'asc' === $order ? 1 : -1;

        usort($rows, static function ($a, $b) use ($orderby, $direction) {
            if (in_array($orderby, ['timestamp', 'site_id'], true)) {
                $cmp = (int) (isset($a[$orderby]) ? $a[$orderby] : 0) <=> (int) (isset($b[$orderby]) ? $b[$orderby] : 0);
            } else {
                $cmp = strcasecmp((string) (isset($a[$orderby]) ? $a[$orderby] : ''), (string) (isset($b[$orderby]) ? $b[$orderby] : ''));
            }

            if (0 === $cmp) {
                return (int) $a['timestamp'] <=> (int) $b['timestamp'];
            }

            return $direction * $cmp;
        });

        $total = count($rows);
        $pages = max(1, (int) ceil($total / $per_page));
        $paged = min($paged, $pages);
        $page_rows = array_slice($rows, ($paged - 1) * $per_page, $per_page);

        $this->enqueue_cron_inline_script();

        echo '<div class="cbdc-cron-screen">';

        echo '<details class="cbdc-info">';
        echo '<summary class="cbdc-info__summary">';
        echo esc_html__('About Cron Jobs', 'codingbunny-database-cleaner');
        echo '</summary>';
        echo '<div class="cbdc-info__content">';
        echo '<h4>' . esc_html__('What are WordPress Cron Jobs?', 'codingbunny-database-cleaner') . '</h4>';
        echo '<p>' .
            esc_html__(
                'WordPress uses a built-in system called WP-Cron to automate scheduled tasks. This system handles background operations such as checking for core updates, publishing scheduled posts, sending email notifications, or running backup plugins without requiring manual intervention.',
                'codingbunny-database-cleaner'
            ) .
            '</p>';
        echo '<h4>' . esc_html__('How do they impact your database?', 'codingbunny-database-cleaner') . '</h4>';
        echo '<p>' .
            esc_html__(
                'All scheduled tasks are stored inside a single option within the wp_options table. Over time, uninstalled plugins or poorly coded themes can leave behind orphaned cron jobs that continue to trigger or fail in the background. When this list grows excessively, it bloats the database, increases server overhead, and can significantly slow down your website page load times.',
                'codingbunny-database-cleaner'
            ) .
            '</p>';
        echo '</div>';
        echo '</details>';

        $this->render_tab_summary_notice('cron');

        $filter_options = [
            'all' => __('All cron jobs', 'codingbunny-database-cleaner'),
            'not-used' => __('Unused cron jobs', 'codingbunny-database-cleaner'),
            'unknown' => __('Unknown origin', 'codingbunny-database-cleaner'),
        ];

        $redirect_base = add_query_arg(
            array_filter([
                'page' => 'codingbunny-database-cleaner',
                'tab' => 'cron',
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
                'tab' => 'cron',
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
        echo '<span>' . esc_html__('Filter Cron Jobs', 'codingbunny-database-cleaner') . '</span>';
        echo '<select id="cbdc-as-status-filter" data-redirect-base="' . esc_attr($redirect_base) . '">';
        foreach ($filter_options as $val => $label) {
            $count = isset($counts[$val]) ? (int) $counts[$val] : 0;
            echo '<option value="' . esc_attr($val) . '"' . selected($filter, $val, false) . '>' . esc_html($label) . ' (' . esc_html(number_format_i18n($count)) . ')</option>';
        }
        echo '</select>';
        echo '</label>';

        echo '<label class="cbdc-toolbar-label" style="display:flex;flex-direction:column;gap:4px;">';
        echo '<span>' . esc_html__('Search Cron Jobs', 'codingbunny-database-cleaner') . '</span>';
        echo '<input type="search" id="cbdc-search-input" class="cbdc-search-input" value="' . esc_attr($search) . '" placeholder="' . esc_attr__('Search by hook…', 'codingbunny-database-cleaner') . '" autocomplete="off" />';
        echo '</label>';

        if (!empty($site_opts)) {
            echo '<label class="cbdc-toolbar-label" style="display:flex;flex-direction:column;gap:4px;">';
            echo '<span>' . esc_html__('Filter by site:', 'codingbunny-database-cleaner') . '</span>';
            echo '<select id="cbdc-site-filter-cron" data-cbdc-redirect-base="' . esc_attr($site_redirect_base) . '">';
            echo '<option value="all"' . selected($site_id_filter, 'all', false) . '>' . esc_html__('All sites', 'codingbunny-database-cleaner') . '</option>';
            foreach ($site_opts as $sid => $label) {
                echo '<option value="' . esc_attr((string) $sid) . '"' . selected((string) $site_id_filter, (string) $sid, false) . '>' . esc_html($label) . '</option>';
            }
            echo '</select>';
            echo '</label>';
        }

        echo '<label class="cbdc-toolbar-label" style="display:flex;flex-direction:column;gap:4px;margin-left:auto;">';
        echo '<span>' . esc_html__('Auto Clean', 'codingbunny-database-cleaner') . '</span>';
        cbdc_auto_clean_render_select('cron');
        echo '</label>';
        echo '</div>';

        $this->print_cron_hidden_forms();

        echo '<div class="cbdc-top-actions-pagination-wrapper" style="display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;margin-bottom:1em;">';
        echo '<div style="display:flex;flex-wrap:wrap;align-items:center;gap:8px;">';

        printf(
            '<button type="submit" id="cbdc-bulk-delete-selected-cron" form="cbdc-form-cron-bulk" name="cbdc-bulk-action" value="delete_selected" class="button button-small button-link-delete" title="%1$s" disabled data-cbdc-confirm="%2$s"><span class="dashicons dashicons-trash" aria-hidden="true"></span> %3$s <span id="cbdc-bulk-selected-cron-count" class="cbdc-bulk-selected-count" style="margin-left:2px;display:none;"></span></button>',
            esc_attr__('Delete selected cron jobs', 'codingbunny-database-cleaner'),
            esc_attr__('Are you sure you want to delete the selected cron jobs?', 'codingbunny-database-cleaner'),
            esc_html__('Delete selected cron jobs', 'codingbunny-database-cleaner')
        );

        printf(
            '<button type="submit" form="cbdc-form-cron-bulk" name="cbdc-bulk-action" value="delete_unused" class="button button-small button-link-delete"%1$s%2$s><span class="dashicons dashicons-trash" aria-hidden="true"></span> %3$s</button>',
            $count_unused > 0 ? '' : ' disabled',
            $count_unused > 0 ? ' data-cbdc-confirm="' . esc_attr__('Delete all unused cron jobs? This action cannot be undone.', 'codingbunny-database-cleaner') . '"' : '',
            esc_html(
                sprintf(
                    /* translators: %d: Number of unused cron jobs */
                    __('Delete unused cron jobs (%d)', 'codingbunny-database-cleaner'),
                    $count_unused
                )
            )
        );

        echo '</div>';
        echo '<div class="cbdc-top-pagination-right" style="margin-left:auto;">';
        $this->print_pagination($paged, $pages, 'cron', $orderby, $order, $filter);
        echo '</div>';
        echo '</div>';

        $colspan = is_multisite() ? 8 : 7;

        echo '<table class="widefat cbdc-table" cellspacing="0"><thead><tr>';
        $this->print_bulk_checkbox_column_header('cbdc-bulk-check-all-cron');
        $this->print_sortable_header('hook', __('Hook', 'codingbunny-database-cleaner'), $orderby, $order, 'cron', $filter);
        $this->print_sortable_header('timestamp', __('Next run', 'codingbunny-database-cleaner'), $orderby, $order, 'cron', $filter);
        $this->print_sortable_header('schedule', __('Frequency', 'codingbunny-database-cleaner'), $orderby, $order, 'cron', $filter);
        echo '<th>' . esc_html__('Origin', 'codingbunny-database-cleaner') . '</th>';
        echo '<th>' . esc_html__('Status', 'codingbunny-database-cleaner') . '</th>';
        if (is_multisite()) {
            echo '<th>' . esc_html__('Site', 'codingbunny-database-cleaner') . '</th>';
        }
        echo '<th>' . esc_html__('Actions', 'codingbunny-database-cleaner') . '</th>';
        echo '</tr></thead><tbody>';

        if (empty($page_rows)) {
            echo '<tr><td colspan="' . esc_attr($colspan) . '">' . esc_html__('No cron events found.', 'codingbunny-database-cleaner') . '</td></tr>';
        } else {
            $date_format = get_option('date_format') . ' ' . get_option('time_format');

            foreach ($page_rows as $row) {
                $this->render_cron_row($row, $date_format, $now);
            }
        }

        echo '</tbody></table>';

        echo '<div class="cbdc-bottom-pagination" style="margin-top:0.5em;text-align:right;">';
        $this->print_pagination($paged, $pages, 'cron', $orderby, $order, $filter);
        echo '</div>';

        echo '</div>';
    }

    protected function render_cron_row(array $row, $date_format, $now)
    {
        $hook = isset($row['hook']) ? (string) $row['hook'] : '';
        $timestamp = isset($row['timestamp']) ? (int) $row['timestamp'] : 0;
        $key = isset($row['key']) ? (string) $row['key'] : '';
        $schedule = isset($row['schedule']) ? (string) $row['schedule'] : '';
        $frequency = isset($row['frequency']) ? (string) $row['frequency'] : '';
        $site_id = isset($row['site_id']) ? (int) $row['site_id'] : (int) get_current_blog_id();
        $verified = !isset($row['verified']) || !empty($row['verified']);
        $is_protected = $this->is_cron_row_protected($row);
        $has_listener = !empty($row['has_listener']);
        $installed = !empty($row['installed']);
        $is_deletable = $this->is_cron_row_deletable($row);
        $is_overdue = $timestamp > 0 && $timestamp < $now;
        $origins = $this->resolve_cron_origins($row);

        $allowed_kses = ['span' => ['class' => []], 'br' => []];
        $origin_html_arr = [];

        if (empty($origins)) {
            $oclass = method_exists($this, 'get_origin_class') ? $this->get_origin_class('Unknown', false) : '';
            $origin_html_arr[] = '<span class="' . esc_attr($oclass) . '">' . esc_html__('Unknown', 'codingbunny-database-cleaner') . '</span>';
        } else {
            foreach ($origins as $o) {
                $o_label = (string) $o;
                $o_installed = $installed && function_exists('cbdc_is_origin_installed') ? cbdc_is_origin_installed($o, ['needle' => $hook, 'type' => 'cron', 'origins_matched' => $origins]) : false;
                $oclass = method_exists($this, 'get_origin_class') ? $this->get_origin_class($o_label, $o_installed) : '';
                $badge = $o_installed ? '<span class="cbdc-origin-badge-installed"></span>' : '<span class="cbdc-origin-badge-not-installed"></span>';
                $origin_html_arr[] = '<span class="' . esc_attr($oclass) . '">' . $badge . ' ' . esc_html($o_label) . '</span>';
            }
        }

        $next_run_label = $timestamp > 0 ? wp_date($date_format, $timestamp) : '';

        echo $is_overdue ? '<tr class="cbdc-row-overdue">' : '<tr>';

        if ($is_deletable) {
            echo '<td style="text-align:center;"><input type="checkbox" class="cbdc-bulk-check-item-cron" name="items[]" value="' . esc_attr($site_id . '|' . $timestamp . '|' . $key . '|' . $hook) . '" form="cbdc-form-cron-bulk" /></td>';
        } else {
            echo '<td style="text-align:center;"></td>';
        }

        echo '<td class="cbdc-mono"><a href="#" class="cbdc-preview-trigger" data-entity="cron" data-key="' .
            esc_attr($hook) .
            '" data-id="' .
            esc_attr((string) $timestamp) .
            '" data-site-id="' .
            esc_attr((string) $site_id) .
            '">' .
            esc_html($hook) .
            '</a></td>';

        echo '<td>';
        if ('' !== $next_run_label) {
            echo esc_html($next_run_label);

            if ($is_overdue) {
                echo ' <span class="cbdc-overdue-badge">' . esc_html__('Overdue', 'codingbunny-database-cleaner') . '</span>';
            }
        } else {
            echo '&mdash;';
        }
        echo '</td>';

        echo '<td>';
        if ('' !== $frequency) {
            echo esc_html($frequency);
        } elseif ('' === $schedule) {
            echo '<span class="cbdc-cron-onetime">' . esc_html__('One-time', 'codingbunny-database-cleaner') . '</span>';
        } else {
            echo esc_html($schedule);
        }
        echo '</td>';

        echo '<td>' . wp_kses(implode('<br/>', $origin_html_arr), $allowed_kses) . '</td>';

        echo '<td>';
        if ($is_protected) {
            echo '<span class="cbdc-status-badge cbdc-status-used">' . esc_html__('Protected', 'codingbunny-database-cleaner') . '</span>';
        } elseif (!$verified) {
            echo '<span class="cbdc-status-badge cbdc-status-unknown">' . esc_html__('Not verifiable', 'codingbunny-database-cleaner') . '</span>';
        } elseif ($has_listener) {
            echo '<span class="cbdc-status-badge cbdc-status-used">' . esc_html__('Hooked', 'codingbunny-database-cleaner') . '</span>';
        } elseif ($installed) {
            echo '<span class="cbdc-status-badge cbdc-status-used">' . esc_html__('In use', 'codingbunny-database-cleaner') . '</span>';
        } elseif ($this->is_cron_origin_unknown($origins)) {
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
                '<button type="submit" form="cbdc-form-cron-single" formaction="%1$s" class="button button-small button-link-delete" data-cbdc-confirm="%2$s"><span class="dashicons dashicons-trash" aria-hidden="true"></span> %3$s</button>',
                esc_url(
                    $this->get_cron_action_url('cbdc_delete_cron_single', [
                        'site_id' => $site_id,
                        'timestamp' => $timestamp,
                        'cron_key' => $key,
                        'hook' => $hook,
                    ])
                ),
                esc_attr__('Delete this cron event?', 'codingbunny-database-cleaner'),
                esc_html__('Delete', 'codingbunny-database-cleaner')
            );
        } else {
            echo '<button type="button" class="button button-small button-link-delete" disabled><span class="dashicons dashicons-trash" aria-hidden="true"></span> ' . esc_html__('Delete', 'codingbunny-database-cleaner') . '</button>';
        }

        echo '</div></td>';
        echo '</tr>';
    }

    protected function redirect_cron_result($notice, $cron_notice = '')
    {
        $args = ['page' => 'codingbunny-database-cleaner', 'tab' => 'cron'];

        if ('' !== $notice) {
            $args['cbdc_notice'] = $notice;
        }

        if ('' !== $cron_notice) {
            $args['cbdc_cron_notice'] = $cron_notice;
        }

        $skipped = (int) cbdc_cron_state('skipped');
        $protected = (int) cbdc_cron_state('protected');

        if ($skipped > 0) {
            $args['cbdc_cron_skipped'] = $skipped;
        }

        if ($protected > 0) {
            $args['cbdc_cron_protected'] = $protected;
        }

        wp_safe_redirect(add_query_arg($args, admin_url('admin.php')));
        exit();
    }

    protected function redirect_cron_invalid()
    {
        wp_safe_redirect($this->get_admin_redirect_url('cron', 'invalid_request'));
        exit();
    }

    protected function parse_posted_cron_items()
    {
        $items_raw = isset($_POST['items']) ? array_map('sanitize_text_field', array_map('wp_unslash', (array) $_POST['items'])) : []; // phpcs:ignore WordPress.Security.NonceVerification.Missing
        $items = [];

        foreach ($items_raw as $value) {
            $parts = explode('|', (string) $value, 4);

            if (4 !== count($parts)) {
                continue;
            }

            $timestamp = absint($parts[1]);
            $key = (string) $parts[2];
            $hook = (string) $parts[3];

            if ($timestamp <= 0 || '' === $key || '' === $hook) {
                continue;
            }

            $items[] = [
                'site_id' => absint($parts[0]),
                'timestamp' => $timestamp,
                'key' => $key,
                'hook' => $hook,
            ];
        }

        return $items;
    }

    public function handle_delete_cron_bulk()
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Access denied.', 'codingbunny-database-cleaner'));
        }

        check_admin_referer('cbdc_delete_cron_bulk', 'cbdc_nonce_bulk');

        $allowed = ['delete_selected', 'delete_unused'];
        $bulk_action = isset($_POST['cbdc-bulk-action']) ? sanitize_text_field(wp_unslash($_POST['cbdc-bulk-action'])) : '';

        if (!in_array($bulk_action, $allowed, true)) {
            $this->redirect_cron_invalid();
        }

        if ('delete_unused' === $bulk_action) {
            $to_delete = [];

            foreach ($this->collect_deletable_unused_cron() as $row) {
                $to_delete[] = [
                    'hook' => (string) $row['hook'],
                    'timestamp' => (int) $row['timestamp'],
                    'key' => (string) $row['key'],
                    'site_id' => (int) $row['site_id'],
                ];
            }
        } else {
            $to_delete = $this->filter_deletable_cron_items($this->parse_posted_cron_items());
        }

        if (empty($to_delete)) {
            $this->redirect_cron_invalid();
        }

        $deleted = cbdc_delete_cron_events($to_delete);
        $this->flush_all_caches();

        $this->redirect_cron_result($deleted > 0 ? 'cron_deleted' : 'nothing_to_delete');
    }

    public function handle_delete_cron_single()
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Access denied.', 'codingbunny-database-cleaner'));
        }

        check_admin_referer('cbdc_delete_cron_single', 'cbdc_nonce');

        // phpcs:disable WordPress.Security.NonceVerification.Recommended
        $site_id = isset($_REQUEST['site_id']) ? absint(wp_unslash($_REQUEST['site_id'])) : 0;
        $timestamp = isset($_REQUEST['timestamp']) ? absint(wp_unslash($_REQUEST['timestamp'])) : 0;
        $key = isset($_REQUEST['cron_key']) ? sanitize_text_field(wp_unslash($_REQUEST['cron_key'])) : '';
        $hook = isset($_REQUEST['hook']) ? sanitize_text_field(wp_unslash($_REQUEST['hook'])) : '';
        // phpcs:enable WordPress.Security.NonceVerification.Recommended

        if ($timestamp <= 0 || '' === $key || '' === $hook) {
            $this->redirect_cron_invalid();
        }

        if ($site_id > 0 && cbdc_cron_resolve_site_id($site_id) <= 0) {
            $this->redirect_cron_result('', 'site_denied');
        }

        $candidate = [
            'hook' => $hook,
            'timestamp' => $timestamp,
            'key' => $key,
            'site_id' => $site_id > 0 ? $site_id : (int) get_current_blog_id(),
        ];

        $allowed = $this->filter_deletable_cron_items([$candidate]);

        if (empty($allowed)) {
            $this->redirect_cron_result('', 'protected_cron');
        }

        $deleted = cbdc_delete_cron_events($allowed);
        $this->flush_all_caches();

        $this->redirect_cron_result($deleted > 0 ? 'cron_deleted' : 'nothing_to_delete');
    }
}