<?php
if (!defined('ABSPATH')) {
    exit();
}

defined('CBDC_OPTIONS_CACHE_TTL') || define('CBDC_OPTIONS_CACHE_TTL', 10 * MINUTE_IN_SECONDS);
defined('CBDC_OPTIONS_CACHE_MAX_BYTES') || define('CBDC_OPTIONS_CACHE_MAX_BYTES', 4194304);
defined('CBDC_OPTIONS_DB_CHUNK') || define('CBDC_OPTIONS_DB_CHUNK', 1000);
defined('CBDC_OPTIONS_BATCH_SIZE') || define('CBDC_OPTIONS_BATCH_SIZE', 50);
defined('CBDC_OPTIONS_BATCH_DELAY') || define('CBDC_OPTIONS_BATCH_DELAY', 0);
defined('CBDC_MAX_OPTIONS_PER_OPERATION') || define('CBDC_MAX_OPTIONS_PER_OPERATION', 500);
defined('CBDC_OPTION_NAME_REGEX') || define('CBDC_OPTION_NAME_REGEX', '/^[^\x00-\x1F\x7F]+$/u');
defined('CBDC_MULTISITE_MAX_SITES') || define('CBDC_MULTISITE_MAX_SITES', 200);
defined('CBDC_OPTIONS_CACHE_KEY_PREFIX') || define('CBDC_OPTIONS_CACHE_KEY_PREFIX', 'cbdc_options_');
defined('CBDC_OPTIONS_CACHE_VERSION_OPTION') || define('CBDC_OPTIONS_CACHE_VERSION_OPTION', 'cbdc_options_cache_version');
defined('CBDC_OPTIONS_PER_PAGE_DEFAULT') || define('CBDC_OPTIONS_PER_PAGE_DEFAULT', 50);
defined('CBDC_OPTIONS_MEMO_SITES') || define('CBDC_OPTIONS_MEMO_SITES', 2);
defined('CBDC_AUTOLOAD_WARN_BYTES') || define('CBDC_AUTOLOAD_WARN_BYTES', 1048576);
defined('CBDC_AUTOLOAD_CRITICAL_BYTES') || define('CBDC_AUTOLOAD_CRITICAL_BYTES', 3145728);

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

function cbdc_options_state($key, $value = null)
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

function cbdc_options_log($message)
{
    if (!defined('CBDC_ENABLE_DB_OPERATIONS_LOG') || !CBDC_ENABLE_DB_OPERATIONS_LOG) {
        return;
    }

    error_log('[CBDC Options] ' . (string) $message); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
}

function cbdc_format_size($bytes)
{
    $bytes = (int) $bytes;

    if ($bytes <= 0) {
        return '0 B';
    }

    if ($bytes < 1024) {
        return $bytes . ' B';
    }

    if ($bytes < 1048576) {
        return number_format_i18n($bytes / 1024, 1) . ' KB';
    }

    return number_format_i18n($bytes / 1048576, 1) . ' MB';
}

function cbdc_options_autoload_true_values()
{
    static $values = null;

    if (null !== $values) {
        return $values;
    }

    if (function_exists('wp_autoload_values_to_autoload')) {
        $values = array_values(array_unique(array_map('strval', (array) wp_autoload_values_to_autoload())));
    } else {
        $values = ['yes', 'on', 'auto-on', 'auto'];
    }

    if (empty($values)) {
        $values = ['yes', 'on'];
    }

    return $values = array_values(array_unique(array_merge($values, ['yes', 'on'])));
}

function cbdc_options_is_autoloaded($value)
{
    return in_array(strtolower(trim((string) $value)), array_map('strtolower', cbdc_options_autoload_true_values()), true);
}

function cbdc_options_autoload_clause($autoloaded)
{
    if (!$autoloaded) {
        return '';
    }

    global $wpdb;

    $values = cbdc_options_autoload_true_values();
    $escaped = [];

    foreach ($values as $value) {
        $escaped[] = $wpdb->prepare('%s', $value);
    }

    return 'AND autoload IN (' . implode(',', $escaped) . ')';
}

function cbdc_get_autoload_db_value($canonical)
{
    $canonical = 'yes' === $canonical ? 'yes' : 'no';
    $modern = function_exists('wp_autoload_values_to_autoload');

    if ($modern) {
        return 'yes' === $canonical ? 'on' : 'off';
    }

    return $canonical;
}

function cbdc_options_cache_version()
{
    $version = (int) get_site_option(CBDC_OPTIONS_CACHE_VERSION_OPTION, 1);
    return $version > 0 ? $version : 1;
}

function cbdc_options_bump_cache_version()
{
    update_site_option(CBDC_OPTIONS_CACHE_VERSION_OPTION, cbdc_options_cache_version() + 1);
}

function cbdc_options_cache_key()
{
    $version = function_exists('cbdc_get_patterns_version') ? (string) cbdc_get_patterns_version() : '0';
    return CBDC_OPTIONS_CACHE_KEY_PREFIX . md5($version . '|' . cbdc_options_cache_version());
}

function cbdc_options_cache_id($suffix)
{
    return cbdc_options_cache_key() . '_' . sanitize_key((string) $suffix);
}

function cbdc_options_cache_get($suffix)
{
    $key = cbdc_options_cache_id($suffix);

    $data = wp_cache_get($key, 'cbdc');
    if (false !== $data) {
        return $data;
    }

    $data = CBDC_Cache_Bucket::get(CBDC_OPTIONS_CACHE_KEY_PREFIX, $key);
    if (false !== $data) {
        wp_cache_set($key, $data, 'cbdc', CBDC_OPTIONS_CACHE_TTL);
        return $data;
    }

    return false;
}

function cbdc_options_cache_set($suffix, $data, $ttl = null)
{
    $key = cbdc_options_cache_id($suffix);
    $ttl = null === $ttl ? (int) CBDC_OPTIONS_CACHE_TTL : (int) $ttl;

    wp_cache_set($key, $data, 'cbdc', $ttl);

    $max_bytes = (int) apply_filters('cbdc_options_cache_max_bytes', CBDC_OPTIONS_CACHE_MAX_BYTES, $suffix);

    if ($max_bytes > 0 && strlen((string) maybe_serialize($data)) > $max_bytes) {
        cbdc_options_log(sprintf('payload "%s" exceeds %d bytes, persistent cache skipped', $suffix, $max_bytes));
        return;
    }

    CBDC_Cache_Bucket::set(CBDC_OPTIONS_CACHE_KEY_PREFIX, $key, $data, $ttl);
}

function cbdc_options_reset_runtime_cache()
{
    cbdc_options_lean_rows_memo(null, null, true);
}

function cbdc_flush_options_cache()
{
    cbdc_options_bump_cache_version();
    CBDC_Cache_Bucket::flush(CBDC_OPTIONS_CACHE_KEY_PREFIX);

    if (function_exists('wp_cache_supports') && wp_cache_supports('flush_group')) {
        wp_cache_flush_group('cbdc');
    }

    wp_cache_delete('alloptions', 'options');
    cbdc_options_reset_runtime_cache();
}

function cbdc_options_user_can_read_network()
{
    return is_multisite() ? current_user_can('manage_network') : true;
}

function cbdc_get_target_site_ids()
{
    if (!is_multisite()) {
        return [(int) get_current_blog_id()];
    }

    if (!cbdc_options_user_can_read_network()) {
        return [(int) get_current_blog_id()];
    }

    $cached = cbdc_options_cache_get('site_ids');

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
        array_filter(array_map('intval', (array) $site_ids), static function ($sid) {
            return $sid > 0;
        })
    );

    if (empty($site_ids)) {
        $site_ids = [(int) get_current_blog_id()];
    }

    cbdc_options_cache_set('site_ids', $site_ids);

    return $site_ids;
}

function cbdc_options_resolve_site_id($site_id)
{
    $site_id = absint($site_id);

    if ($site_id <= 0) {
        return (int) get_current_blog_id();
    }

    if (!is_multisite()) {
        return $site_id === (int) get_current_blog_id() ? $site_id : 0;
    }

    if ($site_id === (int) get_current_blog_id()) {
        return $site_id;
    }

    if (!cbdc_options_user_can_read_network()) {
        return 0;
    }

    return in_array($site_id, cbdc_get_target_site_ids(), true) ? $site_id : 0;
}

function cbdc_options_switch($site_id)
{
    if (is_multisite()) {
        switch_to_blog((int) $site_id);
    }
}

function cbdc_options_restore()
{
    if (is_multisite()) {
        restore_current_blog();
    }
}

function cbdc_options_transient_where()
{
    global $wpdb;

    return $wpdb->prepare('option_name NOT LIKE %s AND option_name NOT LIKE %s', $wpdb->esc_like('_transient_') . '%', $wpdb->esc_like('_site_transient_') . '%');
}

function cbdc_options_is_transient_name($name)
{
    $name = (string) $name;
    return 0 === strpos($name, '_transient_') || 0 === strpos($name, '_site_transient_');
}

function cbdc_get_protected_option_names($site_id = 0)
{
    global $wpdb;

    $prefix = is_multisite() && $site_id > 0 ? $wpdb->get_blog_prefix((int) $site_id) : $wpdb->prefix;

    $core = [
        'siteurl',
        'home',
        'blogname',
        'blogdescription',
        'blog_charset',
        'blog_public',
        'admin_email',
        'new_admin_email',
        'users_can_register',
        'default_role',
        'db_version',
        'initial_db_version',
        'active_plugins',
        'template',
        'stylesheet',
        'current_theme',
        'permalink_structure',
        'rewrite_rules',
        'cron',
        'sidebars_widgets',
        'nav_menu_options',
        'show_on_front',
        'page_on_front',
        'page_for_posts',
        'sticky_posts',
        'posts_per_page',
        'date_format',
        'time_format',
        'start_of_week',
        'gmt_offset',
        'timezone_string',
        'upload_path',
        'upload_url_path',
        'uploads_use_yearmonth_folders',
        'WPLANG',
        'fresh_site',
        'site_icon',
        'default_category',
        'category_base',
        'tag_base',
        'html_type',
        'can_compress_scripts',
        'recovery_keys',
        'auto_update_core_dev',
        'auto_update_core_minor',
        'auto_update_core_major',
        'wp_page_for_privacy_policy',
        'user_count',
    ];

    $core[] = $prefix . 'user_roles';

    return (array) apply_filters('cbdc_protected_option_names', $core, $site_id);
}

function cbdc_get_protected_option_prefixes()
{
    return (array) apply_filters('cbdc_protected_option_prefixes', ['theme_mods_', 'widget_', '_transient_', '_site_transient_']);
}

function cbdc_theme_mods_option_slug($name)
{
    $name = (string) $name;
    $prefix = 'theme_mods_';

    if (0 !== strpos($name, $prefix)) {
        return '';
    }

    return mb_strtolower(substr($name, strlen($prefix)), 'UTF-8');
}

function cbdc_theme_mods_option_is_protected($name, $site_id = 0)
{
    $slug = cbdc_theme_mods_option_slug($name);

    if ('' === $slug) {
        return true;
    }

    $protected = !function_exists('cbdc_theme_slug_is_installed') || cbdc_theme_slug_is_installed($slug);

    return (bool) apply_filters('cbdc_theme_mods_option_is_protected', $protected, $name, $slug, (int) $site_id);
}

function cbdc_widget_option_id_base($name)
{
    $name = (string) $name;
    $prefix = 'widget_';

    if (0 !== strpos($name, $prefix)) {
        return '';
    }

    return mb_strtolower(substr($name, strlen($prefix)), 'UTF-8');
}

function cbdc_widget_core_id_bases()
{
    return (array) apply_filters('cbdc_widget_core_id_bases', [
        'archives',
        'block',
        'calendar',
        'categories',
        'custom_html',
        'links',
        'media_audio',
        'media_gallery',
        'media_image',
        'media_video',
        'meta',
        'nav_menu',
        'pages',
        'recent-comments',
        'recent-posts',
        'rss',
        'search',
        'tag_cloud',
        'text',
    ]);
}

function cbdc_widget_id_base_from_instance($widget_id)
{
    $widget_id = mb_strtolower(trim((string) $widget_id), 'UTF-8');

    return (string) preg_replace('/-\d+$/', '', $widget_id);
}

function cbdc_widget_registered_id_bases()
{
    static $memo = null;

    if (null !== $memo) {
        return $memo;
    }

    global $wp_widget_factory, $wp_registered_widgets;

    $id_bases = [];

    if (is_object($wp_widget_factory) && isset($wp_widget_factory->widgets) && is_array($wp_widget_factory->widgets)) {
        foreach ($wp_widget_factory->widgets as $widget) {
            if (is_object($widget) && isset($widget->id_base) && '' !== (string) $widget->id_base) {
                $id_bases[mb_strtolower((string) $widget->id_base, 'UTF-8')] = true;
            }
        }
    }

    if (is_array($wp_registered_widgets)) {
        foreach (array_keys($wp_registered_widgets) as $widget_id) {
            $id_base = cbdc_widget_id_base_from_instance($widget_id);

            if ('' !== $id_base) {
                $id_bases[$id_base] = true;
            }
        }
    }

    return $memo = $id_bases;
}

function cbdc_widget_collect_sidebar_references($sidebars, array &$id_bases)
{
    if (!is_array($sidebars)) {
        return;
    }

    foreach ($sidebars as $sidebar => $widgets) {
        if ('array_version' === $sidebar || !is_array($widgets)) {
            continue;
        }

        foreach ($widgets as $widget_id) {
            if (!is_scalar($widget_id)) {
                continue;
            }

            $id_base = cbdc_widget_id_base_from_instance($widget_id);

            if ('' !== $id_base) {
                $id_bases[$id_base] = true;
            }
        }
    }
}

function cbdc_widget_read_option($site_id, $option_name)
{
    $site_id = (int) $site_id;

    if (is_multisite() && $site_id > 0 && $site_id !== (int) get_current_blog_id() && function_exists('get_blog_option')) {
        return get_blog_option($site_id, $option_name, []);
    }

    return get_option($option_name, []);
}

function cbdc_widget_referenced_id_bases($site_id = 0)
{
    static $memo = [];

    $site_id = (int) $site_id > 0 ? (int) $site_id : (int) get_current_blog_id();

    if (isset($memo[$site_id])) {
        return $memo[$site_id];
    }

    $id_bases = [];

    cbdc_widget_collect_sidebar_references(cbdc_widget_read_option($site_id, 'sidebars_widgets'), $id_bases);

    global $wpdb;

    if (is_object($wpdb) && method_exists($wpdb, 'get_col')) {
        $switched = is_multisite() && $site_id !== (int) get_current_blog_id() && function_exists('switch_to_blog');

        if ($switched) {
            switch_to_blog($site_id);
        }

        $names = (array) $wpdb->get_col($wpdb->prepare('SELECT option_name FROM ' . $wpdb->options . ' WHERE option_name LIKE %s', $wpdb->esc_like('theme_mods_') . '%')); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

        foreach ($names as $theme_mods_name) {
            $mods = get_option((string) $theme_mods_name, []);

            if (is_array($mods) && isset($mods['sidebars_widgets']) && is_array($mods['sidebars_widgets'])) {
                $stored = $mods['sidebars_widgets'];
                cbdc_widget_collect_sidebar_references(isset($stored['data']) && is_array($stored['data']) ? $stored['data'] : $stored, $id_bases);
            }
        }

        if ($switched) {
            restore_current_blog();
        }
    }

    return $memo[$site_id] = $id_bases;
}

function cbdc_widget_option_is_protected($name, $site_id = 0)
{
    $id_base = cbdc_widget_option_id_base($name);

    if ('' === $id_base) {
        return true;
    }

    $protected = true;

    if (function_exists('did_action') && did_action('widgets_init')) {
        $registered = cbdc_widget_registered_id_bases();
        $referenced = cbdc_widget_referenced_id_bases($site_id);
        $protected = isset($registered[$id_base]) || isset($referenced[$id_base]) || in_array($id_base, cbdc_widget_core_id_bases(), true);
    }

    return (bool) apply_filters('cbdc_widget_option_is_protected', $protected, $name, $id_base, (int) $site_id);
}

function cbdc_widget_origin_is_generic($name, array $patterns)
{
    if (0 !== strpos((string) $name, 'widget_')) {
        return false;
    }

    $patterns = array_values(array_unique(array_filter(array_map('strval', $patterns))));

    return empty($patterns) || ['widget_'] === $patterns;
}

function cbdc_is_protected_option($name, $site_id = 0)
{
    $name = (string) $name;

    if ('' === $name) {
        return true;
    }

    if (in_array($name, cbdc_get_protected_option_names($site_id), true)) {
        return true;
    }

    foreach (cbdc_get_protected_option_prefixes() as $prefix) {
        $prefix = (string) $prefix;

        if ('' === $prefix || 0 !== strpos($name, $prefix)) {
            continue;
        }

        if ('theme_mods_' === $prefix && !cbdc_theme_mods_option_is_protected($name, $site_id)) {
            continue;
        }

        if ('widget_' === $prefix && !cbdc_widget_option_is_protected($name, $site_id)) {
            continue;
        }

        return true;
    }

    return (bool) apply_filters('cbdc_is_protected_option', false, $name, $site_id);
}

function cbdc_options_is_valid_name($name)
{
    $name = (string) $name;

    if ('' === $name || strlen($name) > 191) {
        return false;
    }

    $regex = (string) apply_filters('cbdc_option_name_regex', CBDC_OPTION_NAME_REGEX);

    return (bool) preg_match($regex, $name);
}

function cbdc_options_lean_rows_memo($site_id = null, $data = null, $reset = false)
{
    static $memo = [];

    if ($reset) {
        $memo = [];
        return null;
    }

    $site_id = (int) $site_id;

    if (null !== $data) {
        $memo[$site_id] = $data;

        $max = max(1, (int) CBDC_OPTIONS_MEMO_SITES);
        while (count($memo) > $max) {
            array_shift($memo);
        }

        return $data;
    }

    return isset($memo[$site_id]) ? $memo[$site_id] : null;
}

function cbdc_options_get_lean_rows($site_id)
{
    $site_id = (int) $site_id;
    $memo = cbdc_options_lean_rows_memo($site_id);

    if (is_array($memo)) {
        return $memo;
    }

    $cached = cbdc_options_cache_get('lean_' . $site_id);

    if (false !== $cached && is_array($cached) && isset($cached['sizes'])) {
        return cbdc_options_lean_rows_memo($site_id, $cached);
    }

    if (function_exists('wp_raise_memory_limit')) {
        wp_raise_memory_limit('admin');
    }

    global $wpdb;

    cbdc_options_switch($site_id);

    $sql = 'SELECT option_name, LENGTH(option_value) AS val_len, autoload FROM ' . $wpdb->options . ' WHERE ' . cbdc_options_transient_where();
    $rows = $wpdb->get_results($sql, ARRAY_A);
    $wpdb->flush();

    cbdc_options_restore();

    $sizes = [];
    $autoload = [];
    $autoload_bytes = 0;
    $total_bytes = 0;

    if (is_array($rows)) {
        foreach ($rows as $key => $row) {
            unset($rows[$key]);

            $name = isset($row['option_name']) ? (string) $row['option_name'] : '';

            if ('' === $name) {
                continue;
            }

            $len = isset($row['val_len']) ? (int) $row['val_len'] : 0;
            $sizes[$name] = $len;
            $total_bytes += $len;

            if (cbdc_options_is_autoloaded(isset($row['autoload']) ? $row['autoload'] : '')) {
                $autoload[$name] = true;
                $autoload_bytes += $len;
            }
        }
    }

    unset($rows);

    $data = [
        'sizes' => $sizes,
        'autoload' => $autoload,
        'total_bytes' => $total_bytes,
        'autoload_bytes' => $autoload_bytes,
    ];

    cbdc_options_cache_set('lean_' . $site_id, $data);

    return cbdc_options_lean_rows_memo($site_id, $data);
}

function cbdc_options_match_names(array $sizes, $search)
{
    $search = (string) $search;

    if ('' === $search) {
        return array_keys($sizes);
    }

    $matched = [];

    foreach ($sizes as $name => $len) {
        if (false !== mb_stripos((string) $name, $search, 0, 'UTF-8')) {
            $matched[] = $name;
        }
    }

    return $matched;
}

function cbdc_options_get_distinct_names($site_id, $search = '')
{
    $lean = cbdc_options_get_lean_rows($site_id);
    return cbdc_options_match_names($lean['sizes'], sanitize_text_field((string) $search));
}

function cbdc_options_count_raw($site_id)
{
    $lean = cbdc_options_get_lean_rows($site_id);
    return count($lean['sizes']);
}

function cbdc_options_count_filtered($site_id, $search, $autoloaded = false)
{
    $lean = cbdc_options_get_lean_rows($site_id);
    $names = cbdc_options_match_names($lean['sizes'], sanitize_text_field((string) $search));

    if (!$autoloaded) {
        return count($names);
    }

    $count = 0;

    foreach ($names as $name) {
        if (isset($lean['autoload'][$name])) {
            $count++;
        }
    }

    return $count;
}

function cbdc_options_count_by_names($site_id, array $option_names, $search = '', $autoloaded = false)
{
    if (empty($option_names)) {
        return 0;
    }

    $lean = cbdc_options_get_lean_rows($site_id);
    $search = sanitize_text_field((string) $search);
    $count = 0;

    foreach ($option_names as $name) {
        $name = (string) $name;

        if (!isset($lean['sizes'][$name])) {
            continue;
        }

        if ('' !== $search && false === mb_stripos($name, $search, 0, 'UTF-8')) {
            continue;
        }

        if ($autoloaded && !isset($lean['autoload'][$name])) {
            continue;
        }

        $count++;
    }

    return $count;
}

function cbdc_options_autoload_bytes($site_id)
{
    $lean = cbdc_options_get_lean_rows($site_id);
    return (int) $lean['autoload_bytes'];
}

function cbdc_options_sort_names(array $names, array $lean, $orderby, $order)
{
    $direction = 'desc' === strtolower((string) $order) ? -1 : 1;

    if ('size_bytes' === $orderby) {
        usort($names, static function ($a, $b) use ($lean, $direction) {
            $va = isset($lean['sizes'][$a]) ? (int) $lean['sizes'][$a] : 0;
            $vb = isset($lean['sizes'][$b]) ? (int) $lean['sizes'][$b] : 0;

            if ($va === $vb) {
                return strnatcasecmp((string) $a, (string) $b);
            }

            return $direction * ($va <=> $vb);
        });

        return $names;
    }

    usort($names, static function ($a, $b) use ($direction) {
        return $direction * strnatcasecmp((string) $a, (string) $b);
    });

    return $names;
}

function cbdc_options_build_rows(array $names, array $lean)
{
    $rows = [];

    foreach ($names as $name) {
        if (!isset($lean['sizes'][$name])) {
            continue;
        }

        $rows[] = [
            'option_name' => (string) $name,
            'val_len' => (int) $lean['sizes'][$name],
            'autoload' => isset($lean['autoload'][$name]) ? 'yes' : 'no',
        ];
    }

    return $rows;
}

function cbdc_options_fetch_page($site_id, $limit, $offset, $orderby, $order, $search, $autoloaded = false)
{
    $lean = cbdc_options_get_lean_rows($site_id);
    $names = cbdc_options_match_names($lean['sizes'], sanitize_text_field((string) $search));

    if ($autoloaded) {
        $names = array_values(
            array_filter($names, static function ($name) use ($lean) {
                return isset($lean['autoload'][$name]);
            })
        );
    }

    $names = cbdc_options_sort_names($names, $lean, $orderby, $order);
    $names = array_slice($names, max(0, (int) $offset), max(1, (int) $limit));

    return cbdc_options_build_rows($names, $lean);
}

function cbdc_options_fetch_page_by_names($site_id, $limit, $offset, $orderby, $order, array $option_names, $search = '', $autoloaded = false)
{
    if (empty($option_names)) {
        return [];
    }

    $lean = cbdc_options_get_lean_rows($site_id);
    $search = sanitize_text_field((string) $search);
    $names = [];

    foreach ($option_names as $name) {
        $name = (string) $name;

        if (!isset($lean['sizes'][$name])) {
            continue;
        }

        if ('' !== $search && false === mb_stripos($name, $search, 0, 'UTF-8')) {
            continue;
        }

        if ($autoloaded && !isset($lean['autoload'][$name])) {
            continue;
        }

        $names[] = $name;
    }

    $names = cbdc_options_sort_names($names, $lean, $orderby, $order);
    $names = array_slice($names, max(0, (int) $offset), max(1, (int) $limit));

    return cbdc_options_build_rows($names, $lean);
}

function cbdc_options_resolve_origin_details($name)
{
    static $memo = [];

    if (array_key_exists($name, $memo)) {
        return $memo[$name];
    }

    $raw_value = '';

    if (0 === strpos($name, 'edd_sl_')) {
        $option_val = get_option($name, '');

        if (is_string($option_val)) {
            $raw_value = $option_val;
        } elseif (is_array($option_val) || is_object($option_val)) {
            $raw_value = wp_json_encode($option_val);
        }
    }

    $det = function_exists('cbdc_guess_origin_details') ? cbdc_guess_origin_details($name, 'option', $raw_value) : [];
    $origins_matched = isset($det['origins']) ? (array) $det['origins'] : [];
    $patterns_all = isset($det['patterns']) ? (array) $det['patterns'] : [];

    if (cbdc_widget_origin_is_generic($name, $patterns_all) && !in_array(cbdc_widget_option_id_base($name), cbdc_widget_core_id_bases(), true)) {
        $origins_matched = [];
        $patterns_all = [];
    }

    if (function_exists('cbdc_filter_active_origins')) {
        $origins_matched = cbdc_filter_active_origins($origins_matched, ['needle' => $name, 'type' => 'option', 'origins_matched' => $origins_matched]);
    }

    $origins_matched = array_values(array_unique(array_filter($origins_matched)));
    $origin = !empty($origins_matched) ? (string) $origins_matched[0] : 'Unknown';
    $pattern = !empty($patterns_all) ? (string) $patterns_all[0] : '';

    $installed = false;

    if (function_exists('cbdc_is_origin_installed')) {
        foreach ($origins_matched as $o) {
            if (
                cbdc_is_origin_installed($o, [
                    'needle' => $name,
                    'type' => 'option',
                    'origins_matched' => $origins_matched,
                ])
            ) {
                $installed = true;
                break;
            }
        }
    }

    $result = compact('origin', 'pattern', 'origins_matched', 'patterns_all', 'installed');
    $memo[$name] = $result;

    return $result;
}

function cbdc_options_classify_names($site_id, $search = '')
{
    $site_id = (int) $site_id;
    $search = sanitize_text_field((string) $search);
    $cache_suffix = 'classified_' . $site_id . '_' . md5($search);
    $cached = cbdc_options_cache_get($cache_suffix);

    if (false !== $cached && is_array($cached) && isset($cached['used'], $cached['not-used'], $cached['unknown'])) {
        return $cached;
    }

    $buckets = [
        'used' => [],
        'not-used' => [],
        'unknown' => [],
    ];

    foreach (cbdc_options_get_distinct_names($site_id, $search) as $option_name) {
        $det = cbdc_options_resolve_origin_details($option_name);
        $origins_matched = $det['origins_matched'];
        $is_unknown = empty($origins_matched) || (1 === count($origins_matched) && 'Unknown' === $det['origin']);

        if ($is_unknown) {
            $buckets['unknown'][] = $option_name;
            continue;
        }

        $buckets[$det['installed'] ? 'used' : 'not-used'][] = $option_name;
    }

    cbdc_options_cache_set($cache_suffix, $buckets);

    return $buckets;
}

function cbdc_options_enrich_rows(array $raw_rows, $site_id)
{
    $enriched = [];

    foreach ($raw_rows as $row) {
        $name = isset($row['option_name']) ? (string) $row['option_name'] : '';
        $val_len = isset($row['val_len']) ? (int) $row['val_len'] : 0;
        $autoload = isset($row['autoload']) ? (string) $row['autoload'] : '';

        if ('' === $name) {
            continue;
        }

        $det = cbdc_options_resolve_origin_details($name);

        $enriched[] = [
            'name' => $name,
            'size_bytes' => $val_len,
            'size_kb' => round($val_len / 1024, 3),
            'autoload' => $autoload,
            'origin' => $det['origin'],
            'pattern' => $det['pattern'],
            'origins_matched' => $det['origins_matched'],
            'patterns_matched' => $det['patterns_all'],
            'installed' => $det['installed'] ? 1 : 0,
            'site_id' => (int) $site_id,
        ];
    }

    return $enriched;
}

function cbdc_get_options_summary_data()
{
    $cached = cbdc_options_cache_get('summary');

    if (false !== $cached && is_array($cached)) {
        return $cached;
    }

    global $wpdb;

    $total_count = 0;
    $total_bytes = 0;
    $autoload_count = 0;
    $autoload_bytes = 0;
    $autoload_values = cbdc_options_autoload_true_values();
    $autoload_placeholders = implode(',', array_fill(0, count($autoload_values), '%s'));

    foreach (cbdc_get_target_site_ids() as $site_id) {
        cbdc_options_switch($site_id);

        $sql =
            'SELECT COUNT(*) AS cnt,
COALESCE(SUM(LENGTH(option_value)),0) AS total_bytes,
SUM(CASE WHEN autoload IN (' .
            $autoload_placeholders .
            ') THEN 1 ELSE 0 END) AS al_count,
SUM(CASE WHEN autoload IN (' .
            $autoload_placeholders .
            ') THEN LENGTH(option_value) ELSE 0 END) AS al_bytes
FROM ' .
            $wpdb->options .
            ' WHERE ' .
            cbdc_options_transient_where();

        $row = $wpdb->get_row($wpdb->prepare($sql, array_merge($autoload_values, $autoload_values)), ARRAY_A);
        $wpdb->flush();

        cbdc_options_restore();

        if ($row) {
            $total_count += (int) $row['cnt'];
            $total_bytes += (int) $row['total_bytes'];
            $autoload_count += (int) $row['al_count'];
            $autoload_bytes += (int) $row['al_bytes'];
        }
    }

    $summary = [
        'count' => $total_count,
        'total_bytes' => $total_bytes,
        'total_kb' => round($total_bytes / 1024, 3),
        'autoload_count' => $autoload_count,
        'autoload_bytes' => $autoload_bytes,
        'autoload_kb' => round($autoload_bytes / 1024, 3),
    ];

    cbdc_options_cache_set('summary', $summary);

    return $summary;
}

function cbdc_get_options_count()
{
    $s = cbdc_get_options_summary_data();
    return isset($s['count']) ? (int) $s['count'] : 0;
}

function cbdc_get_options_summary()
{
    return cbdc_get_options_summary_data();
}

function cbdc_get_options_info()
{
    $all = [];

    foreach (cbdc_get_target_site_ids() as $site_id) {
        $lean = cbdc_options_get_lean_rows($site_id);
        $names = cbdc_options_sort_names(array_keys($lean['sizes']), $lean, 'name', 'asc');

        foreach (array_chunk($names, CBDC_OPTIONS_DB_CHUNK) as $chunk) {
            foreach (cbdc_options_enrich_rows(cbdc_options_build_rows($chunk, $lean), $site_id) as $row) {
                $all[] = $row;
            }
        }
    }

    return $all;
}

function cbdc_options_group_by_site($options_with_site, $enforce_protection = true)
{
    $by_site = [];
    $skipped = 0;

    foreach ((array) $options_with_site as $opt) {
        $site = isset($opt['site_id']) ? cbdc_options_resolve_site_id($opt['site_id']) : (int) get_current_blog_id();
        $name = isset($opt['name']) ? (string) $opt['name'] : '';

        if ($site <= 0) {
            $skipped++;
            cbdc_options_log(sprintf('option skipped, site not permitted: %s', $name));
            continue;
        }

        if ('' === $name || !cbdc_options_is_valid_name($name)) {
            $skipped++;
            continue;
        }

        if ($enforce_protection && cbdc_is_protected_option($name, $site)) {
            $skipped++;
            cbdc_options_log(sprintf('protected option skipped: %s (site %d)', $name, $site));
            continue;
        }

        $by_site[$site][$name] = true;
    }

    if ($skipped > 0) {
        cbdc_options_state('protected', (int) cbdc_options_state('protected') + $skipped);
    }

    $result = [];

    foreach ($by_site as $site => $names) {
        $result[$site] = array_keys($names);
    }

    return $result;
}

function cbdc_options_apply_operation_cap(array $by_site)
{
    $max = (int) apply_filters('cbdc_max_options_per_operation', CBDC_MAX_OPTIONS_PER_OPERATION);

    if ($max <= 0) {
        cbdc_options_state('skipped', 0);
        return $by_site;
    }

    $total = 0;
    foreach ($by_site as $names) {
        $total += count($names);
    }

    if ($total <= $max) {
        cbdc_options_state('skipped', 0);
        return $by_site;
    }

    $capped = [];
    $budget = $max;

    foreach ($by_site as $site => $names) {
        if ($budget <= 0) {
            break;
        }

        $slice = array_slice($names, 0, $budget);
        $capped[$site] = $slice;
        $budget -= count($slice);
    }

    cbdc_options_state('skipped', $total - $max);
    cbdc_options_log(sprintf('operation capped: %d of %d options skipped', $total - $max, $total));

    return $capped;
}

function cbdc_options_purge_object_cache(array $names)
{
    foreach ($names as $name) {
        wp_cache_delete((string) $name, 'options');
        wp_cache_delete((string) $name, 'notoptions');
    }

    wp_cache_delete('alloptions', 'options');
}

function cbdc_options_run_chunked($site_id, array $names, callable $operation)
{
    $batch_size = max(1, (int) apply_filters('cbdc_options_batch_size', CBDC_OPTIONS_BATCH_SIZE));
    $delay = max(0, (int) apply_filters('cbdc_options_batch_delay', CBDC_OPTIONS_BATCH_DELAY));
    $chunks = array_chunk($names, $batch_size);
    $last = count($chunks) - 1;
    $affected = 0;

    foreach ($chunks as $position => $chunk) {
        $result = $operation($chunk);

        if (false !== $result && $result > 0) {
            $affected += (int) $result;
        }

        if ($delay > 0 && $position < $last) {
            sleep($delay);
        }
    }

    return $affected;
}

function cbdc_delete_options($options_with_site)
{
    if (empty($options_with_site)) {
        return 0;
    }

    $by_site = cbdc_options_apply_operation_cap(cbdc_options_group_by_site($options_with_site));

    if (empty($by_site)) {
        return 0;
    }

    global $wpdb;

    $deleted = 0;

    foreach ($by_site as $site_id => $names) {
        if (empty($names)) {
            continue;
        }

        cbdc_options_switch($site_id);

        $deleted += cbdc_options_run_chunked($site_id, $names, static function ($chunk) use ($wpdb) {
            $placeholders = implode(',', array_fill(0, count($chunk), '%s'));
            return $wpdb->query($wpdb->prepare('DELETE FROM ' . $wpdb->options . ' WHERE option_name IN (' . $placeholders . ')', $chunk));
        });

        cbdc_options_purge_object_cache($names);
        cbdc_options_restore();
    }

    if ($deleted > 0) {
        cbdc_flush_options_cache();
    }

    return $deleted;
}

function cbdc_update_option_autoload($options_with_site, $autoload)
{
    $autoload_map = ['yes' => 'yes', 'on' => 'yes', 'auto-on' => 'yes', 'auto' => 'yes', 'no' => 'no', 'off' => 'no', 'auto-off' => 'no'];
    $autoload = strtolower(trim((string) $autoload));

    if (!array_key_exists($autoload, $autoload_map)) {
        return 0;
    }

    if (empty($options_with_site)) {
        return 0;
    }

    $autoload_value = cbdc_get_autoload_db_value($autoload_map[$autoload]);
    $by_site = cbdc_options_apply_operation_cap(cbdc_options_group_by_site($options_with_site, false));

    if (empty($by_site)) {
        return 0;
    }

    global $wpdb;

    $updated = 0;

    foreach ($by_site as $site_id => $names) {
        if (empty($names)) {
            continue;
        }

        cbdc_options_switch($site_id);

        $updated += cbdc_options_run_chunked($site_id, $names, static function ($chunk) use ($wpdb, $autoload_value) {
            $placeholders = implode(',', array_fill(0, count($chunk), '%s'));
            $params = array_merge([$autoload_value], $chunk);
            return $wpdb->query($wpdb->prepare('UPDATE ' . $wpdb->options . ' SET autoload = %s WHERE option_name IN (' . $placeholders . ')', $params));
        });

        cbdc_options_purge_object_cache($names);
        cbdc_options_restore();
    }

    if ($updated > 0) {
        cbdc_flush_options_cache();
    }

    return $updated;
}

function cbdc_options_notice_map()
{
    return [
        'protected_option' => ['notice notice-error', __('That option is protected by WordPress or by the plugin and cannot be deleted.', 'codingbunny-database-cleaner')],
        'site_denied' => ['notice notice-error', __('You do not have permission to manage options for that site.', 'codingbunny-database-cleaner')],
    ];
}

function cbdc_options_admin_notices()
{
    if (!current_user_can('manage_options')) {
        return;
    }

    $notice = isset($_GET['cbdc_options_notice']) ? sanitize_key(wp_unslash($_GET['cbdc_options_notice'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
    $skipped = isset($_GET['cbdc_options_skipped']) ? absint(wp_unslash($_GET['cbdc_options_skipped'])) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
    $protected = isset($_GET['cbdc_options_protected']) ? absint(wp_unslash($_GET['cbdc_options_protected'])) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended

    $map = cbdc_options_notice_map();

    if ('' !== $notice && isset($map[$notice])) {
        echo '<div class="notice ' . esc_attr($map[$notice][0]) . ' is-dismissible"><p>' . esc_html($map[$notice][1]) . '</p></div>';
    }

    $parts = [];

    if ($skipped > 0) {
        $parts[] = sprintf(
            /* translators: %s: Number of options that were not processed */
            _n('%s option was skipped because of the per-operation limit.', '%s options were skipped because of the per-operation limit.', $skipped, 'codingbunny-database-cleaner'),
            number_format_i18n($skipped)
        );
    }

    if ($protected > 0) {
        $parts[] = sprintf(
            /* translators: %s: Number of protected options */
            _n('%s option was skipped because it is protected.', '%s options were skipped because they are protected.', $protected, 'codingbunny-database-cleaner'),
            number_format_i18n($protected)
        );
    }

    if (!empty($parts)) {
        echo '<div class="notice notice-warning is-dismissible"><p>' . esc_html(implode(' ', $parts)) . '</p></div>';
    }
}

if (is_admin()) {
    add_action('admin_notices', 'cbdc_options_admin_notices');
}

trait CBDC_Admin_Options
{
    protected function get_options_admin_post_url()
    {
        return admin_url('admin-post.php');
    }

    protected function get_options_action_url($action, array $extra = [])
    {
        return add_query_arg(array_merge(['action' => $action], $extra), $this->get_options_admin_post_url());
    }

    protected function resolve_options_site_ids($site_id_filter = 'all')
    {
        $site_ids = cbdc_get_target_site_ids();

        if ('all' === (string) $site_id_filter) {
            return $site_ids;
        }

        $sid = cbdc_options_resolve_site_id($site_id_filter);

        return $sid > 0 && in_array($sid, $site_ids, true) ? [$sid] : $site_ids;
    }

    protected function resolve_option_origins(array $row)
    {
        $origins = isset($row['origins_matched']) ? (array) $row['origins_matched'] : [];

        if (empty($origins) && isset($row['origin'])) {
            $origins = [(string) $row['origin']];
        }

        return array_values(array_unique(array_filter($origins)));
    }

    protected function is_any_option_origin_installed(array $origins, array $row)
    {
        if (isset($row['installed'])) {
            return (bool) $row['installed'];
        }

        if (!function_exists('cbdc_is_origin_installed')) {
            return false;
        }

        $name = isset($row['name']) ? (string) $row['name'] : '';

        foreach ($origins as $origin) {
            if (
                cbdc_is_origin_installed($origin, [
                    'needle' => $name,
                    'type' => 'option',
                    'origins_matched' => $origins,
                ])
            ) {
                return true;
            }
        }

        return false;
    }

    protected function is_option_origin_unknown(array $origins)
    {
        return empty($origins) || (1 === count($origins) && 'Unknown' === (string) $origins[0]);
    }

    protected function is_option_deletable_row(array $origins, array $row)
    {
        $name = isset($row['name']) ? (string) $row['name'] : '';
        $site_id = isset($row['site_id']) ? absint($row['site_id']) : (int) get_current_blog_id();

        if ('' === $name || cbdc_is_protected_option($name, $site_id)) {
            return false;
        }

        if ($this->is_any_option_origin_installed($origins, $row)) {
            return false;
        }

        foreach ($origins as $origin) {
            foreach (['core', 'wordpress', 'wordpress core'] as $reserved) {
                if (0 === strcasecmp(trim((string) $origin), $reserved)) {
                    return false;
                }
            }
        }

        return true;
    }

    protected function get_autoload_status($autoload_bytes)
    {
        if ($autoload_bytes >= CBDC_AUTOLOAD_CRITICAL_BYTES) {
            return [
                'class' => 'cbdc-autoload-critical',
                'icon' => '❌',
                'message' => __('Critical: autoload data exceeds 3 MB. This is likely causing slow TTFB and high initial query load.', 'codingbunny-database-cleaner'),
            ];
        }

        if ($autoload_bytes >= CBDC_AUTOLOAD_WARN_BYTES) {
            return [
                'class' => 'cbdc-autoload-warning',
                'icon' => '⚠️',
                'message' => __('Warning: autoload data is between 1–3 MB. Check for plugins saving large or unnecessary autoloaded data.', 'codingbunny-database-cleaner'),
            ];
        }

        return [
            'class' => 'cbdc-autoload-ok',
            'icon' => '✅',
            'message' => __('Autoload size is optimal (under 1 MB).', 'codingbunny-database-cleaner'),
        ];
    }

    protected function get_options_tab_counts($site_id_filter = 'all', $search = '')
    {
        $search = sanitize_text_field((string) $search);
        $cache_suffix = 'tabcounts_' . md5((string) $site_id_filter . '|' . $search . '|' . (int) get_current_blog_id());
        $cached = cbdc_options_cache_get($cache_suffix);

        if (false !== $cached && is_array($cached)) {
            return $cached;
        }

        $counts = ['all' => 0, 'used' => 0, 'not-used' => 0, 'unknown' => 0, 'autoloaded' => 0];

        foreach ($this->resolve_options_site_ids($site_id_filter) as $site_id) {
            $counts['all'] += cbdc_options_count_filtered($site_id, $search, false);
            $counts['autoloaded'] += cbdc_options_count_filtered($site_id, $search, true);

            $buckets = cbdc_options_classify_names($site_id, $search);
            $counts['used'] += count($buckets['used']);
            $counts['not-used'] += count($buckets['not-used']);
            $counts['unknown'] += count($buckets['unknown']);
        }

        cbdc_options_cache_set($cache_suffix, $counts);

        return $counts;
    }

    protected function get_unused_options_count()
    {
        $cache_suffix = 'unused_deletable_' . (int) get_current_blog_id();
        $cached = cbdc_options_cache_get($cache_suffix);

        if (is_array($cached) && isset($cached['count'])) {
            return (int) $cached['count'];
        }

        $count = count($this->collect_deletable_unused_options());

        cbdc_options_cache_set($cache_suffix, ['count' => $count]);

        return $count;
    }

    protected function collect_deletable_unused_options()
    {
        $result = [];

        foreach (cbdc_get_target_site_ids() as $site_id) {
            $lean = cbdc_options_get_lean_rows($site_id);
            $buckets = cbdc_options_classify_names($site_id, '');

            foreach (array_chunk($buckets['not-used'], CBDC_OPTIONS_DB_CHUNK) as $chunk) {
                $raw = cbdc_options_build_rows($chunk, $lean);

                foreach (cbdc_options_enrich_rows($raw, $site_id) as $row) {
                    if ($this->is_option_deletable_row($this->resolve_option_origins($row), $row)) {
                        $result[] = $row;
                    }
                }
            }
        }

        return $result;
    }

    protected function filter_deletable_options(array $items)
    {
        if (empty($items)) {
            return [];
        }

        $by_site = [];

        foreach ($items as $item) {
            $site_id = cbdc_options_resolve_site_id(isset($item['site_id']) ? $item['site_id'] : 0);
            $name = isset($item['name']) ? (string) $item['name'] : '';

            if ($site_id > 0 && '' !== $name) {
                $by_site[$site_id][$name] = true;
            }
        }

        $allowed_sites = cbdc_get_target_site_ids();
        $allowed = [];

        foreach ($by_site as $site_id => $names) {
            if (!in_array((int) $site_id, $allowed_sites, true)) {
                continue;
            }

            $lean = cbdc_options_get_lean_rows($site_id);
            $raw = cbdc_options_build_rows(array_keys($names), $lean);

            foreach (cbdc_options_enrich_rows($raw, $site_id) as $row) {
                if ($this->is_option_deletable_row($this->resolve_option_origins($row), $row)) {
                    $allowed[] = [
                        'name' => $row['name'],
                        'site_id' => absint($row['site_id']),
                    ];
                }
            }
        }

        return $allowed;
    }

    protected function find_option_row($option_name, $site_id = null)
    {
        $option_name = (string) $option_name;

        if ('' === $option_name) {
            return false;
        }

        $target_sites = null === $site_id ? cbdc_get_target_site_ids() : [cbdc_options_resolve_site_id($site_id)];

        foreach ($target_sites as $sid) {
            $sid = (int) $sid;

            if ($sid <= 0) {
                continue;
            }

            $lean = cbdc_options_get_lean_rows($sid);

            if (!isset($lean['sizes'][$option_name])) {
                continue;
            }

            $enriched = cbdc_options_enrich_rows(cbdc_options_build_rows([$option_name], $lean), $sid);

            if (!empty($enriched)) {
                return $enriched[0];
            }
        }

        return false;
    }

    protected function get_site_filter_options()
    {
        if (!is_multisite() || !cbdc_options_user_can_read_network()) {
            return [];
        }

        $allowed = cbdc_get_target_site_ids();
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

    protected function print_sortable_header_options($col, $label, $orderby, $order, $status, $site_id_filter)
    {
        unset($site_id_filter);
        $this->print_sortable_header($col, $label, $orderby, $order, 'options', $status);
    }

    protected function enqueue_options_inline_script()
    {
        if (wp_script_is('cbdc-options-screen', 'enqueued')) {
            return;
        }

        wp_register_script('cbdc-options-screen', false, [], CBDC_PLUGIN_VERSION, true);
        wp_enqueue_script('cbdc-options-screen');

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
        var screen = document.querySelector(".cbdc-options-screen");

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

        screen.addEventListener("change", function (event) {
            var select = event.target;

            if (!select || !select.classList || !select.classList.contains("cbdc-autoload-select")) {
                return;
            }

            var form = document.getElementById("cbdc-form-options-autoload");

            if (!form) {
                return;
            }

            var nameField = document.getElementById("cbdc-autoload-option-name");
            var siteField = document.getElementById("cbdc-autoload-site-id");
            var valueField = document.getElementById("cbdc-autoload-value");

            if (!nameField || !siteField || !valueField) {
                return;
            }

            nameField.value = select.getAttribute("data-cbdc-option") || "";
            siteField.value = select.getAttribute("data-cbdc-site") || "";
            valueField.value = select.value;
            form.submit();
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

        wp_add_inline_script('cbdc-options-screen', $script);
    }

    protected function print_options_hidden_forms()
    {
        $post_url = esc_url($this->get_options_admin_post_url());

        echo '<form method="post" action="' . $post_url . '" id="cbdc-form-options-bulk" style="display:none;">'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
        echo '<input type="hidden" name="action" value="cbdc_delete_options_bulk" />';
        wp_nonce_field('cbdc_delete_options_bulk', 'cbdc_nonce_bulk');
        echo '</form>';

        echo '<form method="post" action="' . $post_url . '" id="cbdc-form-option-delete" style="display:none;">'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
        wp_nonce_field('cbdc_delete_option', 'cbdc_nonce');
        echo '</form>';

        echo '<form method="post" action="' . $post_url . '" id="cbdc-form-options-autoload" style="display:none;">'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
        echo '<input type="hidden" name="action" value="cbdc_set_autoload_single" />';
        wp_nonce_field('cbdc_set_autoload_single', 'cbdc_nonce');
        echo '<input type="hidden" name="option_name" id="cbdc-autoload-option-name" value="" />';
        echo '<input type="hidden" name="site_id" id="cbdc-autoload-site-id" value="" />';
        echo '<input type="hidden" name="autoload" id="cbdc-autoload-value" value="" />';
        echo '</form>';
    }

    protected function get_options_page_rows($site_ids, $filter, $search, $orderby, $order, $offset, $per_page, $autoloaded)
    {
        if (1 === count($site_ids)) {
            $site_id = (int) $site_ids[0];

            if (in_array($filter, ['used', 'not-used', 'unknown'], true)) {
                $buckets = cbdc_options_classify_names($site_id, $search);
                $raw = cbdc_options_fetch_page_by_names($site_id, $per_page, $offset, $orderby, $order, $buckets[$filter], $search, $autoloaded);
            } else {
                $raw = cbdc_options_fetch_page($site_id, $per_page, $offset, $orderby, $order, $search, $autoloaded);
            }

            return cbdc_options_enrich_rows($raw, $site_id);
        }

        if (function_exists('wp_raise_memory_limit')) {
            wp_raise_memory_limit('admin');
        }

        $tuples = [];

        foreach ($site_ids as $site_id) {
            $site_id = (int) $site_id;
            $lean = cbdc_options_get_lean_rows($site_id);

            if (in_array($filter, ['used', 'not-used', 'unknown'], true)) {
                $buckets = cbdc_options_classify_names($site_id, $search);
                $names = $buckets[$filter];
            } else {
                $names = cbdc_options_match_names($lean['sizes'], $search);
            }

            foreach ($names as $name) {
                if (!isset($lean['sizes'][$name])) {
                    continue;
                }

                if ('' !== $search && false === mb_stripos((string) $name, $search, 0, 'UTF-8')) {
                    continue;
                }

                if ($autoloaded && !isset($lean['autoload'][$name])) {
                    continue;
                }

                $tuples[] = [$site_id, (string) $name, (int) $lean['sizes'][$name], isset($lean['autoload'][$name]) ? 'yes' : 'no'];
            }
        }

        $direction = 'desc' === strtolower((string) $order) ? -1 : 1;
        $by_size = 'size_bytes' === $orderby;

        usort($tuples, static function ($a, $b) use ($direction, $by_size) {
            if ($by_size) {
                if ($a[2] === $b[2]) {
                    return strnatcasecmp($a[1], $b[1]);
                }

                return $direction * ($a[2] <=> $b[2]);
            }

            return $direction * strnatcasecmp($a[1], $b[1]);
        });

        $slice = array_slice($tuples, max(0, (int) $offset), max(1, (int) $per_page));
        unset($tuples);

        $rows = [];

        foreach ($slice as $tuple) {
            $enriched = cbdc_options_enrich_rows([['option_name' => $tuple[1], 'val_len' => $tuple[2], 'autoload' => $tuple[3]]], $tuple[0]);

            if (!empty($enriched)) {
                $rows[] = $enriched[0];
            }
        }

        return $rows;
    }

    protected function render_options_page($orderby, $order, $paged, $status)
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Access denied.', 'codingbunny-database-cleaner'));
        }

        $allowed_cols = ['name', 'size_bytes'];
        $allowed_filters = ['all', 'used', 'not-used', 'unknown', 'autoloaded'];

        // phpcs:disable WordPress.Security.NonceVerification.Recommended
        $orderby = isset($_GET['orderby']) ? sanitize_text_field(wp_unslash($_GET['orderby'])) : ($orderby ?: 'name');
        $order = isset($_GET['order']) ? sanitize_text_field(wp_unslash($_GET['order'])) : ($order ?: 'asc');
        $filter = isset($_GET['status']) ? sanitize_text_field(wp_unslash($_GET['status'])) : ($status ?: 'all');
        $paged = isset($_GET['paged']) ? absint(wp_unslash($_GET['paged'])) : max(1, (int) $paged);
        $search = isset($_GET['cbdc_search']) ? sanitize_text_field(wp_unslash($_GET['cbdc_search'])) : '';
        $site_id_filter = isset($_GET['cbdc_site_id']) ? sanitize_text_field(wp_unslash($_GET['cbdc_site_id'])) : 'all';
        // phpcs:enable WordPress.Security.NonceVerification.Recommended

        $orderby = in_array($orderby, $allowed_cols, true) ? $orderby : 'name';
        $order = 'desc' === strtolower($order) ? 'desc' : 'asc';
        $filter = in_array($filter, $allowed_filters, true) ? $filter : 'all';
        $paged = max(1, $paged);
        $per_page = max(1, (int) apply_filters('cbdc_options_per_page', CBDC_OPTIONS_PER_PAGE_DEFAULT));
        $autoloaded = 'autoloaded' === $filter;

        if ('all' !== $site_id_filter) {
            $resolved_filter = cbdc_options_resolve_site_id($site_id_filter);
            $site_id_filter = $resolved_filter > 0 ? (string) $resolved_filter : 'all';
        }

        $site_ids = $this->resolve_options_site_ids($site_id_filter);

        $counts = $this->get_options_tab_counts($site_id_filter, $search);

        $autoload_bytes = 0;
        foreach ($site_ids as $site_id) {
            $autoload_bytes += cbdc_options_autoload_bytes($site_id);
        }

        $total_rows = isset($counts[$filter]) ? (int) $counts[$filter] : 0;
        $pages = max(1, (int) ceil($total_rows / $per_page));
        $paged = min($paged, $pages);
        $offset = ($paged - 1) * $per_page;

        $page_rows = $this->get_options_page_rows($site_ids, $filter, $search, $orderby, $order, $offset, $per_page, $autoloaded);

        $count_unused = $this->get_unused_options_count();
        $site_opts = $this->get_site_filter_options();
        $autoload_status = $this->get_autoload_status($autoload_bytes);

        $this->enqueue_options_inline_script();

        echo '<div class="cbdc-options-screen">';

        echo '<details class="cbdc-info">';
        echo '<summary class="cbdc-info__summary">';
        echo esc_html__('About Options', 'codingbunny-database-cleaner');
        echo '</summary>';
        echo '<div class="cbdc-info__content">';
        echo '<h4>' . esc_html__('What are WordPress Options?', 'codingbunny-database-cleaner') . '</h4>';
        echo '<p>' .
            esc_html__(
                'The options system is the control center for your website configuration. Stored in the wp_options table, it holds essential global settings such as your site URL, active theme configurations, plugin preferences, and core security settings.',
                'codingbunny-database-cleaner'
            ) .
            '</p>';
        echo '<h4>' . esc_html__('How do they impact your database?', 'codingbunny-database-cleaner') . '</h4>';
        echo '<p>' .
            esc_html__(
                'Many options are configured to "autoload," meaning WordPress pulls them into memory on every single page load. When old plugins leave behind massive, unused configuration settings, this autoloaded data swells. A bloated wp_options table forces your server to waste memory and processing power, drastically slowing down response times for both visitors and the admin dashboard.',
                'codingbunny-database-cleaner'
            ) .
            '</p>';
        echo '</div>';
        echo '</details>';

        $this->render_tab_summary_notice('options');

        $filter_options = [
            'all' => __('All options', 'codingbunny-database-cleaner'),
            'not-used' => __('Unused options', 'codingbunny-database-cleaner'),
            'autoloaded' => __('Autoloaded options', 'codingbunny-database-cleaner'),
            'unknown' => __('Unknown origin', 'codingbunny-database-cleaner'),
        ];

        $redirect_base = add_query_arg(
            array_filter([
                'page' => 'codingbunny-database-cleaner',
                'tab' => 'options',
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
                'tab' => 'options',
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
        echo '<span>' . esc_html__('Filter Options', 'codingbunny-database-cleaner') . '</span>';
        echo '<select id="cbdc-as-status-filter" data-redirect-base="' . esc_attr($redirect_base) . '">';
        foreach ($filter_options as $val => $label) {
            $count = isset($counts[$val]) ? (int) $counts[$val] : 0;
            echo '<option value="' . esc_attr($val) . '"' . selected($filter, $val, false) . '>' . esc_html($label) . ' (' . esc_html(number_format_i18n($count)) . ')</option>';
        }
        echo '</select>';
        echo '</label>';

        echo '<label class="cbdc-toolbar-label" style="display:flex;flex-direction:column;gap:4px;">';
        echo '<span>' . esc_html__('Search Options', 'codingbunny-database-cleaner') . '</span>';
        echo '<input type="search" id="cbdc-search-input" class="cbdc-search-input" value="' . esc_attr($search) . '" placeholder="' . esc_attr__('Search by name…', 'codingbunny-database-cleaner') . '" autocomplete="off" />';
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

        echo '</div>';

        $this->print_options_hidden_forms();

        echo '<div class="cbdc-top-actions-pagination-wrapper" style="display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;margin-bottom:1em;">';
        echo '<div style="display:flex;flex-wrap:wrap;align-items:center;gap:8px;">';

        printf(
            '<button type="submit" id="cbdc-bulk-delete-selected-options" form="cbdc-form-options-bulk" name="cbdc-bulk-action" value="delete_selected" class="button button-small button-link-delete" title="%1$s" disabled data-cbdc-confirm="%2$s"><span class="dashicons dashicons-trash" aria-hidden="true"></span> %3$s <span id="cbdc-bulk-selected-options-count" class="cbdc-bulk-selected-count" style="margin-left:6px;display:none;"></span></button>',
            esc_attr__('Delete selected options', 'codingbunny-database-cleaner'),
            esc_attr__('Are you sure you want to delete the selected options?', 'codingbunny-database-cleaner'),
            esc_html__('Delete selected options', 'codingbunny-database-cleaner')
        );

        printf(
            '<button type="submit" form="cbdc-form-options-bulk" name="cbdc-bulk-action" value="delete_unused" class="button button-small button-link-delete"%1$s%2$s><span class="dashicons dashicons-trash" aria-hidden="true"></span> %3$s</button>',
            $count_unused > 0 ? '' : ' disabled',
            $count_unused > 0 ? ' data-cbdc-confirm="' . esc_attr__('Delete all unused options? This cannot be undone.', 'codingbunny-database-cleaner') . '"' : '',
            esc_html(
                sprintf(
                    /* translators: %d: Number of unused options */
                    __('Delete unused options (%d)', 'codingbunny-database-cleaner'),
                    $count_unused
                )
            )
        );

        echo '<span class="cbdc-autoload-info ' . esc_attr($autoload_status['class']) . '" title="' . esc_attr($autoload_status['message']) . '">';
        echo '<span class="dashicons dashicons-database" style="vertical-align:middle;margin-right:4px;" aria-hidden="true"></span>';
        echo esc_html__('Autoload size: ', 'codingbunny-database-cleaner') . esc_html(cbdc_format_size($autoload_bytes));
        echo ' <span class="cbdc-autoload-status-icon">' . esc_html($autoload_status['icon']) . '</span>';
        echo '</span>';

        echo '</div>';
        echo '<div class="cbdc-top-pagination-right" style="margin-left:auto;">';
        $this->print_pagination($paged, $pages, 'options', $orderby, $order, $filter);
        echo '</div>';
        echo '</div>';

        $colspan = is_multisite() ? 7 : 6;

        echo '<table class="widefat cbdc-table" cellspacing="0"><thead><tr>';
        $this->print_bulk_checkbox_column_header('cbdc-bulk-check-all-options');
        $this->print_sortable_header('name', __('Option name', 'codingbunny-database-cleaner'), $orderby, $order, 'options', $filter);
        $this->print_sortable_header('size_bytes', __('Size', 'codingbunny-database-cleaner'), $orderby, $order, 'options', $filter);
        echo '<th>' . esc_html__('Autoload', 'codingbunny-database-cleaner') . '</th>';
        echo '<th>' . esc_html__('Origin', 'codingbunny-database-cleaner') . '</th>';
        if (is_multisite()) {
            echo '<th>' . esc_html__('Site', 'codingbunny-database-cleaner') . '</th>';
        }
        echo '<th>' . esc_html__('Actions', 'codingbunny-database-cleaner') . '</th>';
        echo '</tr></thead><tbody>';

        if (empty($page_rows)) {
            echo '<tr><td colspan="' . esc_attr($colspan) . '">' . esc_html__('No options found.', 'codingbunny-database-cleaner') . '</td></tr>';
        } else {
            foreach ($page_rows as $row) {
                $this->render_option_row($row);
            }
        }

        echo '</tbody></table>';

        echo '<div class="cbdc-bottom-pagination" style="margin-top:0.5em;text-align:right;">';
        $this->print_pagination($paged, $pages, 'options', $orderby, $order, $filter);
        echo '</div>';

        echo '</div>';
    }

    protected function render_option_row(array $row)
    {
        $name = isset($row['name']) ? (string) $row['name'] : '';
        $size_bytes = isset($row['size_bytes']) ? (int) $row['size_bytes'] : 0;
        $autoload_cur = cbdc_options_is_autoloaded(isset($row['autoload']) ? $row['autoload'] : '') ? 'yes' : 'no';
        $site_id = isset($row['site_id']) ? absint($row['site_id']) : (int) get_current_blog_id();
        $origins = $this->resolve_option_origins($row);
        $is_deletable = $this->is_option_deletable_row($origins, $row);

        $allowed_kses = ['span' => ['class' => [], 'title' => []], 'br' => []];

        echo '<tr>';

        if ($is_deletable) {
            echo '<td style="text-align:center;"><input type="checkbox" class="cbdc-bulk-check-item-options" name="items[]" value="' . esc_attr($site_id . '|' . $name) . '" form="cbdc-form-options-bulk" /></td>';
        } else {
            echo '<td style="text-align:center;"></td>';
        }

        echo '<td class="cbdc-mono"><a href="#" class="cbdc-preview-trigger" data-entity="option" data-key="' . esc_attr($name) . '" data-site-id="' . esc_attr((string) $site_id) . '">' . esc_html($name) . '</a></td>';
        echo '<td>' . esc_html(cbdc_format_size($size_bytes)) . '</td>';

        echo '<td>';
        echo '<select class="cbdc-autoload-select" data-cbdc-option="' . esc_attr($name) . '" data-cbdc-site="' . esc_attr((string) $site_id) . '" aria-label="' . esc_attr__('Autoload', 'codingbunny-database-cleaner') . '">';
        echo '<option value="yes"' . selected($autoload_cur, 'yes', false) . '>' . esc_html__('AUTO', 'codingbunny-database-cleaner') . '</option>';
        echo '<option value="no"' . selected($autoload_cur, 'no', false) . '>' . esc_html__('OFF', 'codingbunny-database-cleaner') . '</option>';
        echo '</select>';
        echo '</td>';

        echo '<td>' . wp_kses($this->render_option_origin_badges($row, $name, $origins), $allowed_kses) . '</td>';

        if (is_multisite()) {
            echo '<td>' . esc_html(number_format_i18n($site_id)) . '</td>';
        }

        echo '<td><div class="cbdc-actions-group">';
        $this->render_option_row_delete_action($name, $is_deletable, $site_id);
        echo '</div></td>';
        echo '</tr>';
    }

    protected function render_option_origin_badges(array $row, $name, array $origins)
    {
        $allowed_kses = ['span' => ['class' => [], 'title' => []], 'br' => []];
        $html = [];

        if (empty($origins)) {
            $oclass = method_exists($this, 'get_origin_class') ? $this->get_origin_class('Unknown', false) : '';
            $html[] = '<span class="' . esc_attr($oclass) . '">' . esc_html__('Unknown', 'codingbunny-database-cleaner') . '</span>';
        } else {
            $patterns = isset($row['patterns_matched']) && is_array($row['patterns_matched']) ? array_values(array_filter($row['patterns_matched'])) : [];
            $pattern_text = !empty($patterns) ? implode(', ', $patterns) : '';
            $any_installed = $this->is_any_option_origin_installed($origins, $row);

            foreach ($origins as $origin) {
                $origin_label = (string) $origin;
                $installed =
                    $any_installed && function_exists('cbdc_is_origin_installed')
                        ? cbdc_is_origin_installed($origin, [
                            'needle' => $name,
                            'type' => 'option',
                            'origins_matched' => $origins,
                        ])
                        : false;
                $origin_class = method_exists($this, 'get_origin_class') ? $this->get_origin_class($origin_label, $installed) : '';
                $badge_class = $installed ? 'cbdc-origin-badge-installed' : 'cbdc-origin-badge-not-installed';
                $title_attr = $pattern_text
                    ? sprintf(
                        /* translators: %s: Comma separated list of matched patterns */
                        __('Patterns: %s', 'codingbunny-database-cleaner'),
                        $pattern_text
                    )
                    : '';
                $html[] = '<span class="' . esc_attr($origin_class) . '" title="' . esc_attr($title_attr) . '"><span class="' . esc_attr($badge_class) . '"></span> ' . esc_html($origin_label) . '</span>';
            }
        }

        return wp_kses(implode('<br/>', $html), $allowed_kses);
    }

    protected function render_option_row_delete_action($name, $is_deletable, $site_id)
    {
        if (!$is_deletable) {
            echo '<button type="button" class="button button-small button-link-delete" disabled><span class="dashicons dashicons-trash" aria-hidden="true"></span> ' . esc_html__('Delete', 'codingbunny-database-cleaner') . '</button>';
            return;
        }

        printf(
            '<button type="submit" form="cbdc-form-option-delete" formaction="%1$s" class="button button-small button-link-delete" data-cbdc-confirm="%2$s"><span class="dashicons dashicons-trash" aria-hidden="true"></span> %3$s</button>',
            esc_url($this->get_options_action_url('cbdc_delete_option', ['option_name' => $name, 'site_id' => absint($site_id)])),
            esc_attr__('Confirm option deletion?', 'codingbunny-database-cleaner'),
            esc_html__('Delete', 'codingbunny-database-cleaner')
        );
    }

    protected function redirect_options_result($notice, $options_notice = '')
    {
        $args = ['page' => 'codingbunny-database-cleaner', 'tab' => 'options'];

        if ('' !== $notice) {
            $args['cbdc_notice'] = $notice;
        }

        if ('' !== $options_notice) {
            $args['cbdc_options_notice'] = $options_notice;
        }

        $skipped = (int) cbdc_options_state('skipped');
        $protected = (int) cbdc_options_state('protected');

        if ($skipped > 0) {
            $args['cbdc_options_skipped'] = $skipped;
        }

        if ($protected > 0) {
            $args['cbdc_options_protected'] = $protected;
        }

        wp_safe_redirect(add_query_arg($args, admin_url('admin.php')));
        exit();
    }

    protected function redirect_options_invalid()
    {
        wp_safe_redirect($this->get_admin_redirect_url('options', 'invalid_request'));
        exit();
    }

    protected function parse_posted_option_items()
    {
        $items_raw = isset($_POST['items']) ? array_map('wp_unslash', (array) $_POST['items']) : []; // phpcs:ignore WordPress.Security.NonceVerification.Missing
        $items = [];

        foreach ($items_raw as $value) {
            $value = (string) $value;
            $separator = strpos($value, '|');

            if (false === $separator) {
                continue;
            }

            $site_id = absint(substr($value, 0, $separator));
            $name = sanitize_text_field(substr($value, $separator + 1));

            if ('' === $name) {
                continue;
            }

            $items[] = ['name' => $name, 'site_id' => $site_id];
        }

        return $items;
    }

    public function handle_delete_option()
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Access denied.', 'codingbunny-database-cleaner'));
        }

        check_admin_referer('cbdc_delete_option', 'cbdc_nonce');

        // phpcs:disable WordPress.Security.NonceVerification.Recommended
        $option_name = isset($_REQUEST['option_name']) ? sanitize_text_field(wp_unslash($_REQUEST['option_name'])) : '';
        $site_id = isset($_REQUEST['site_id']) ? absint(wp_unslash($_REQUEST['site_id'])) : get_current_blog_id();
        // phpcs:enable WordPress.Security.NonceVerification.Recommended

        if ('' === $option_name || !cbdc_options_is_valid_name($option_name)) {
            $this->redirect_options_invalid();
        }

        $site_id = cbdc_options_resolve_site_id($site_id);

        if ($site_id <= 0) {
            $this->redirect_options_result('', 'site_denied');
        }

        if (cbdc_is_protected_option($option_name, $site_id)) {
            $this->redirect_options_result('', 'protected_option');
        }

        $row = $this->find_option_row($option_name, $site_id);

        if (!$row || !$this->is_option_deletable_row($this->resolve_option_origins($row), $row)) {
            $this->redirect_options_invalid();
        }

        cbdc_delete_options([['name' => $option_name, 'site_id' => $site_id]]);
        $this->flush_all_caches();

        $this->redirect_options_result('option_deleted');
    }

    public function handle_set_autoload_single()
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Access denied.', 'codingbunny-database-cleaner'));
        }

        check_admin_referer('cbdc_set_autoload_single', 'cbdc_nonce');

        $option_name = isset($_POST['option_name']) ? sanitize_text_field(wp_unslash($_POST['option_name'])) : '';
        $site_id = isset($_POST['site_id']) ? absint(wp_unslash($_POST['site_id'])) : get_current_blog_id();
        $autoload = isset($_POST['autoload']) ? sanitize_text_field(wp_unslash($_POST['autoload'])) : 'no';
        $autoload = in_array($autoload, ['yes', 'no', 'on', 'off', 'auto', 'auto-on', 'auto-off'], true) ? $autoload : 'no';

        if ('' === $option_name || !cbdc_options_is_valid_name($option_name)) {
            $this->redirect_options_invalid();
        }

        $site_id = cbdc_options_resolve_site_id($site_id);

        if ($site_id <= 0) {
            $this->redirect_options_result('', 'site_denied');
        }

        if (!$this->find_option_row($option_name, $site_id)) {
            $this->redirect_options_invalid();
        }

        cbdc_update_option_autoload([['name' => $option_name, 'site_id' => $site_id]], $autoload);
        $this->flush_all_caches();

        $this->redirect_options_result('autoload_updated');
    }

    public function handle_delete_options_bulk()
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Access denied.', 'codingbunny-database-cleaner'));
        }

        check_admin_referer('cbdc_delete_options_bulk', 'cbdc_nonce_bulk');

        $allowed = ['delete_selected', 'delete_unused'];
        $bulk_action = isset($_POST['cbdc-bulk-action']) ? sanitize_text_field(wp_unslash($_POST['cbdc-bulk-action'])) : 'delete_selected';

        if (!in_array($bulk_action, $allowed, true)) {
            $this->redirect_options_invalid();
        }

        if ('delete_unused' === $bulk_action) {
            $to_delete = [];

            foreach ($this->collect_deletable_unused_options() as $row) {
                $to_delete[] = [
                    'name' => isset($row['name']) ? (string) $row['name'] : '',
                    'site_id' => isset($row['site_id']) ? absint($row['site_id']) : (int) get_current_blog_id(),
                ];
            }
        } else {
            $to_delete = $this->parse_posted_option_items();
        }

        $to_delete = $this->filter_deletable_options($to_delete);

        if (empty($to_delete)) {
            $this->redirect_options_invalid();
        }

        cbdc_delete_options($to_delete);
        $this->flush_all_caches();

        $this->redirect_options_result('option_deleted');
    }
}