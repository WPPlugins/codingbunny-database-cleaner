<?php
if (!defined('ABSPATH')) {
    exit();
}

defined('CBDC_JET_MAP_TTL') || define('CBDC_JET_MAP_TTL', 3600);
defined('CBDC_JET_MAP_LIMIT') || define('CBDC_JET_MAP_LIMIT', 500);
defined('CBDC_JET_CACHE_VERSION_OPTION') || define('CBDC_JET_CACHE_VERSION_OPTION', 'cbdc_jet_cache_version');
defined('CBDC_JET_CACHE_KEY_PREFIX') || define('CBDC_JET_CACHE_KEY_PREFIX', 'cbdc_jet_');

function cbdc_jet_label()
{
    return (string) apply_filters('cbdc_jet_label', 'JetEngine');
}

function cbdc_jet_definition_tables()
{
    return (array) apply_filters('cbdc_jet_definition_tables', [
        'post_type' => 'jet_post_types',
        'taxonomy' => 'jet_taxonomies',
        'meta_box' => 'jet_meta_boxes',
    ]);
}

function cbdc_jet_map_limit()
{
    return max(1, (int) apply_filters('cbdc_jet_map_limit', CBDC_JET_MAP_LIMIT));
}

function cbdc_jet_cache_version()
{
    $version = (int) get_site_option(CBDC_JET_CACHE_VERSION_OPTION, 1);

    return $version > 0 ? $version : 1;
}

function cbdc_jet_cache_version_bump()
{
    update_site_option(CBDC_JET_CACHE_VERSION_OPTION, cbdc_jet_cache_version() + 1);
}

function cbdc_jet_cache_key($suffix)
{
    $version = function_exists('cbdc_get_origin_cache_version') ? cbdc_get_origin_cache_version() : '0';

    return 'jet_' . get_current_blog_id() . '_' . md5($version . '|' . cbdc_jet_cache_version() . '|' . (string) $suffix);
}

function cbdc_jet_cache_get($suffix)
{
    $key = cbdc_jet_cache_key($suffix);
    $data = wp_cache_get($key, 'cbdc');

    if (is_array($data)) {
        return $data;
    }

    if (!class_exists('CBDC_Cache_Bucket')) {
        return false;
    }

    $data = CBDC_Cache_Bucket::get(CBDC_JET_CACHE_KEY_PREFIX, $key);

    if (is_array($data)) {
        wp_cache_set($key, $data, 'cbdc', CBDC_JET_MAP_TTL);

        return $data;
    }

    return false;
}

function cbdc_jet_cache_set($suffix, array $data)
{
    $key = cbdc_jet_cache_key($suffix);

    wp_cache_set($key, $data, 'cbdc', CBDC_JET_MAP_TTL);

    if (class_exists('CBDC_Cache_Bucket')) {
        CBDC_Cache_Bucket::set(CBDC_JET_CACHE_KEY_PREFIX, $key, $data, CBDC_JET_MAP_TTL);
    }
}

function cbdc_jet_table_keywords()
{
    return (array) apply_filters('cbdc_jet_table_keywords', [
        'post_type' => ['post_type'],
        'taxonomy' => ['taxonom'],
        'meta_box' => ['meta_box', 'metabox'],
    ]);
}

function cbdc_jet_table_name($key)
{
    global $wpdb;

    $tables = cbdc_jet_definition_tables();

    if (!isset($tables[$key]) || !is_object($wpdb)) {
        return '';
    }

    $prefix = isset($wpdb->prefix) ? (string) $wpdb->prefix : '';
    $expected = $prefix . (string) $tables[$key];
    $found = cbdc_jet_tables();

    if (isset($found[$expected])) {
        return $expected;
    }

    $keywords = cbdc_jet_table_keywords();

    foreach (array_keys($found) as $name) {
        $name_lc = mb_strtolower((string) $name, 'UTF-8');

        if (0 !== strpos($name_lc, mb_strtolower($prefix . 'jet_', 'UTF-8'))) {
            continue;
        }

        foreach ((array) (isset($keywords[$key]) ? $keywords[$key] : []) as $keyword) {
            if (false !== strpos($name_lc, (string) $keyword)) {
                return (string) $name;
            }
        }
    }

    return $expected;
}

function cbdc_jet_tables()
{
    $cached = cbdc_jet_cache_get('tables');

    if (false !== $cached) {
        return $cached;
    }

    global $wpdb;

    $tables = [];

    if (is_object($wpdb) && method_exists($wpdb, 'get_col')) {
        $prefix = isset($wpdb->prefix) ? (string) $wpdb->prefix : '';
        $found = (array) $wpdb->get_col($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($prefix . 'jet_') . '%'));

        foreach ($found as $name) {
            $name = (string) $name;

            if ('' !== $name) {
                $tables[$name] = true;
            }
        }
    }

    cbdc_jet_cache_set('tables', $tables);

    return $tables;
}

function cbdc_jet_table_exists($table)
{
    $table = (string) $table;

    if ('' === $table) {
        return false;
    }

    $tables = cbdc_jet_tables();

    return isset($tables[$table]);
}

function cbdc_jet_present()
{
    static $present = null;

    if (null !== $present) {
        return $present;
    }

    $installed = function_exists('cbdc_collect_plugins_info') ? cbdc_collect_plugins_info() : ['names' => [], 'slugs' => []];

    foreach ((array) (isset($installed['slugs']) ? $installed['slugs'] : []) as $slug) {
        if ('jet-engine' === mb_strtolower((string) $slug, 'UTF-8')) {
            return $present = true;
        }
    }

    foreach (array_keys(cbdc_jet_definition_tables()) as $key) {
        if (cbdc_jet_table_exists(cbdc_jet_table_name($key))) {
            return $present = true;
        }
    }

    return $present = false;
}

function cbdc_jet_decode($value, $depth = 0)
{
    if (is_array($value)) {
        return $value;
    }

    if (!is_string($value) || '' === $value || $depth > 3) {
        return null;
    }

    $first = substr(ltrim($value), 0, 1);

    if (!in_array($first, ['[', '{', '"', 'a'], true) && false === strpos($value, '\\')) {
        return null;
    }

    $decoded = json_decode($value, true);

    if (is_array($decoded)) {
        return $decoded;
    }

    if (is_string($decoded) && $decoded !== $value) {
        return cbdc_jet_decode($decoded, $depth + 1);
    }

    if (0 === strpos($value, 'a:')) {
        $unserialized = @unserialize($value, ['allowed_classes' => false]); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged

        if (is_array($unserialized)) {
            return $unserialized;
        }
    }

    $unslashed = stripslashes($value);

    if ($unslashed !== $value) {
        return cbdc_jet_decode($unslashed, $depth + 1);
    }

    return null;
}

function cbdc_jet_known_object_types()
{
    return (array) apply_filters('cbdc_jet_known_object_types', ['post', 'user', 'tax', 'term', 'comment', 'option']);
}

function cbdc_jet_normalize_object_type($value)
{
    if (!is_string($value)) {
        return '';
    }

    $value = mb_strtolower(trim($value), 'UTF-8');

    return in_array($value, cbdc_jet_known_object_types(), true) ? $value : '';
}

function cbdc_jet_row_object_type(array $row)
{
    foreach ($row as $value) {
        $object_type = cbdc_jet_normalize_object_type($value);

        if ('' !== $object_type) {
            return $object_type;
        }
    }

    foreach ($row as $value) {
        $decoded = cbdc_jet_decode($value);

        if (!is_array($decoded) || !isset($decoded['object_type'])) {
            continue;
        }

        $object_type = cbdc_jet_normalize_object_type($decoded['object_type']);

        if ('' !== $object_type) {
            return $object_type;
        }
    }

    return '';
}

function cbdc_jet_collect_fields($data, array &$fields, $default_object_type = '', $depth = 0)
{
    if (!is_array($data) || $depth > 6) {
        return;
    }

    $name = isset($data['name']) && is_string($data['name']) ? mb_strtolower(trim($data['name']), 'UTF-8') : '';
    $markers = ['type', 'object_type', 'field_type'];
    $looks_like_field = '' !== $name;

    if ($looks_like_field) {
        $looks_like_field = false;

        foreach ($markers as $marker) {
            if (isset($data[$marker])) {
                $looks_like_field = true;
                break;
            }
        }
    }

    if ($looks_like_field) {
        $object_type = isset($data['object_type']) ? cbdc_jet_normalize_object_type($data['object_type']) : '';

        if ('' === $object_type) {
            $object_type = (string) $default_object_type;
        }

        if (!isset($fields[$name]) || '' === $object_type) {
            $fields[$name] = $object_type;
        }
    }

    foreach ($data as $value) {
        if (is_array($value)) {
            cbdc_jet_collect_fields($value, $fields, $default_object_type, $depth + 1);
            continue;
        }

        $nested = cbdc_jet_decode($value);

        if (is_array($nested)) {
            cbdc_jet_collect_fields($nested, $fields, $default_object_type, $depth + 1);
        }
    }
}

function cbdc_jet_table_default_object_type($key)
{
    $map = (array) apply_filters('cbdc_jet_table_default_object_type', [
        'post_type' => 'post',
        'taxonomy' => 'tax',
        'meta_box' => '',
    ]);

    return isset($map[$key]) ? (string) $map[$key] : '';
}

function cbdc_jet_read_table($key)
{
    $table = cbdc_jet_table_name($key);
    $result = ['slugs' => [], 'fields' => []];

    if ('' === $table || !cbdc_jet_table_exists($table)) {
        return $result;
    }

    global $wpdb;

    if (!is_object($wpdb) || !method_exists($wpdb, 'get_results')) {
        return $result;
    }

    $rows = (array) $wpdb->get_results($wpdb->prepare('SELECT * FROM ' . $table . ' LIMIT %d', cbdc_jet_map_limit()), ARRAY_A); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

    foreach ($rows as $row) {
        if (!is_array($row)) {
            continue;
        }

        $slug = isset($row['slug']) ? mb_strtolower(trim((string) $row['slug']), 'UTF-8') : '';

        if ('' !== $slug) {
            $result['slugs'][$slug] = true;
        }

        $default_object_type = cbdc_jet_table_default_object_type($key);

        if ('' === $default_object_type) {
            $default_object_type = cbdc_jet_row_object_type($row);
        }

        foreach ($row as $column => $value) {
            if ('slug' === $column || !is_string($value)) {
                continue;
            }

            $decoded = cbdc_jet_decode($value);

            if (null !== $decoded) {
                cbdc_jet_collect_fields($decoded, $result['fields'], $default_object_type);
            }
        }
    }

    return $result;
}

function cbdc_jet_definitions()
{
    $cached = cbdc_jet_cache_get('definitions');

    if (false !== $cached) {
        return $cached;
    }

    $definitions = ['post_types' => [], 'taxonomies' => [], 'fields' => []];

    if (cbdc_jet_present()) {
        $post_types = cbdc_jet_read_table('post_type');
        $taxonomies = cbdc_jet_read_table('taxonomy');
        $meta_boxes = cbdc_jet_read_table('meta_box');

        $definitions['post_types'] = $post_types['slugs'];
        $definitions['taxonomies'] = $taxonomies['slugs'];
        $definitions['fields'] = $post_types['fields'] + $taxonomies['fields'] + $meta_boxes['fields'];
    }

    cbdc_jet_cache_set('definitions', $definitions);

    return $definitions;
}

function cbdc_jet_field_object_types($type)
{
    $map = (array) apply_filters('cbdc_jet_field_object_types', [
        'postmeta' => ['post', ''],
        'usermeta' => ['user', ''],
        'termmeta' => ['tax', 'term', ''],
        'commentmeta' => ['comment', ''],
        'option' => ['option', ''],
    ]);

    return isset($map[$type]) ? (array) $map[$type] : [];
}

function cbdc_jet_field_is_managed($needle_lc, $type)
{
    $accepted = cbdc_jet_field_object_types((string) $type);

    if (empty($accepted)) {
        return false;
    }

    $definitions = cbdc_jet_definitions();

    if (!isset($definitions['fields'][$needle_lc])) {
        return false;
    }

    return in_array((string) $definitions['fields'][$needle_lc], $accepted, true);
}

function cbdc_jet_resolve_from_needle($needle, $type = '')
{
    $needle_lc = mb_strtolower(trim((string) $needle), 'UTF-8');
    $type = (string) $type;

    if ('' === $needle_lc || !cbdc_jet_present()) {
        return [];
    }

    $definitions = cbdc_jet_definitions();

    if ('posttype' === $type && isset($definitions['post_types'][$needle_lc])) {
        return ['origins' => [cbdc_jet_label()], 'patterns' => ['jet_post_types']];
    }

    if (('term_relationship' === $type || 'termmeta' === $type) && isset($definitions['taxonomies'][$needle_lc])) {
        return ['origins' => [cbdc_jet_label()], 'patterns' => ['jet_taxonomies']];
    }

    if (cbdc_jet_field_is_managed($needle_lc, $type)) {
        return ['origins' => [cbdc_jet_label()], 'patterns' => ['jet_meta_boxes']];
    }

    return [];
}

function cbdc_flush_jet_cache()
{
    cbdc_jet_cache_version_bump();

    if (class_exists('CBDC_Cache_Bucket')) {
        CBDC_Cache_Bucket::flush(CBDC_JET_CACHE_KEY_PREFIX);
    }
}

function cbdc_jet_register_cache_flusher(array $flushers)
{
    $flushers[] = 'cbdc_flush_jet_cache';

    return array_values(array_unique($flushers));
}

add_filter('cbdc_data_cache_flushers', 'cbdc_jet_register_cache_flusher');