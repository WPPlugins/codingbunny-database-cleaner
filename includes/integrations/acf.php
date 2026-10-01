<?php
if (!defined('ABSPATH')) {
    exit();
}

defined('CBDC_ACF_MAP_TTL') || define('CBDC_ACF_MAP_TTL', 3600);
defined('CBDC_ACF_MAP_LIMIT') || define('CBDC_ACF_MAP_LIMIT', 2000);
defined('CBDC_ACF_CACHE_VERSION_OPTION') || define('CBDC_ACF_CACHE_VERSION_OPTION', 'cbdc_acf_cache_version');
defined('CBDC_ACF_CACHE_KEY_PREFIX') || define('CBDC_ACF_CACHE_KEY_PREFIX', 'cbdc_acf_');

function cbdc_acf_internal_post_types()
{
    return (array) apply_filters('cbdc_acf_internal_post_types', [
        'acf-field-group' => 'field group',
        'acf-field' => 'field',
        'acf-post-type' => 'post type',
        'acf-taxonomy' => 'taxonomy',
        'acf-ui-options-page' => 'options page',
    ]);
}

function cbdc_acf_plugin_names()
{
    $names = ['secure custom fields' => 'Secure Custom Fields', 'advanced custom fields' => 'Advanced Custom Fields'];

    return (array) apply_filters('cbdc_acf_plugin_names', $names);
}

function cbdc_acf_label_from_names(array $names)
{
    foreach (cbdc_acf_plugin_names() as $needle => $display) {
        foreach ($names as $name) {
            if (false !== mb_strpos(mb_strtolower((string) $name, 'UTF-8'), (string) $needle, 0, 'UTF-8')) {
                return (string) $display;
            }
        }
    }

    if (class_exists('ACF') || function_exists('acf_get_field_groups')) {
        return 'Advanced Custom Fields';
    }

    return '';
}

function cbdc_acf_label()
{
    static $label = null;

    if (null !== $label) {
        return $label;
    }

    $installed = function_exists('cbdc_collect_plugins_info') ? cbdc_collect_plugins_info() : ['names' => []];
    $names = isset($installed['names']) ? (array) $installed['names'] : [];

    return $label = (string) apply_filters('cbdc_acf_label', cbdc_acf_label_from_names($names));
}

function cbdc_acf_origin_label()
{
    $label = cbdc_acf_label();

    return '' !== $label ? $label : 'Advanced Custom Fields';
}

function cbdc_acf_reference_sources()
{
    global $wpdb;

    return (array) apply_filters('cbdc_acf_reference_sources', [
        'postmeta' => ['table' => $wpdb->postmeta, 'key' => 'meta_key', 'value' => 'meta_value'],
        'usermeta' => ['table' => $wpdb->usermeta, 'key' => 'meta_key', 'value' => 'meta_value'],
        'termmeta' => ['table' => $wpdb->termmeta, 'key' => 'meta_key', 'value' => 'meta_value'],
        'commentmeta' => ['table' => $wpdb->commentmeta, 'key' => 'meta_key', 'value' => 'meta_value'],
        'option' => ['table' => $wpdb->options, 'key' => 'option_name', 'value' => 'option_value'],
    ]);
}

function cbdc_acf_source_for_type($type)
{
    $type = (string) $type;
    $map = (array) apply_filters('cbdc_acf_type_source_map', [
        'postmeta' => 'postmeta',
        'usermeta' => 'usermeta',
        'termmeta' => 'termmeta',
        'commentmeta' => 'commentmeta',
        'option' => 'option',
        'transient' => 'option',
    ]);

    return isset($map[$type]) ? (string) $map[$type] : '';
}

function cbdc_acf_cache_version()
{
    $version = (int) get_site_option(CBDC_ACF_CACHE_VERSION_OPTION, 1);

    return $version > 0 ? $version : 1;
}

function cbdc_acf_cache_version_bump()
{
    update_site_option(CBDC_ACF_CACHE_VERSION_OPTION, cbdc_acf_cache_version() + 1);
}

function cbdc_acf_cache_key($suffix)
{
    $version = function_exists('cbdc_get_origin_cache_version') ? cbdc_get_origin_cache_version() : '0';

    return 'acf_' . get_current_blog_id() . '_' . md5($version . '|' . cbdc_acf_cache_version() . '|' . (string) $suffix);
}

function cbdc_acf_cache_get($suffix)
{
    $key = cbdc_acf_cache_key($suffix);
    $data = wp_cache_get($key, 'cbdc');

    if (is_array($data)) {
        return $data;
    }

    if (!class_exists('CBDC_Cache_Bucket')) {
        return false;
    }

    $data = CBDC_Cache_Bucket::get(CBDC_ACF_CACHE_KEY_PREFIX, $key);

    if (is_array($data)) {
        wp_cache_set($key, $data, 'cbdc', CBDC_ACF_MAP_TTL);

        return $data;
    }

    return false;
}

function cbdc_acf_cache_set($suffix, array $data)
{
    $key = cbdc_acf_cache_key($suffix);

    wp_cache_set($key, $data, 'cbdc', CBDC_ACF_MAP_TTL);

    if (class_exists('CBDC_Cache_Bucket')) {
        CBDC_Cache_Bucket::set(CBDC_ACF_CACHE_KEY_PREFIX, $key, $data, CBDC_ACF_MAP_TTL);
    }
}

function cbdc_acf_map_limit()
{
    return max(1, (int) apply_filters('cbdc_acf_map_limit', CBDC_ACF_MAP_LIMIT));
}

function cbdc_acf_defined_fields()
{
    $cached = cbdc_acf_cache_get('defined');

    if (false !== $cached) {
        return $cached;
    }

    global $wpdb;

    $map = ['names' => [], 'keys' => []];

    if (is_object($wpdb) && method_exists($wpdb, 'get_results')) {
        $rows = (array) $wpdb->get_results(
            $wpdb->prepare(
                'SELECT post_name, post_excerpt FROM ' . $wpdb->posts . ' WHERE post_type = %s AND post_name <> %s LIMIT %d', // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
                'acf-field',
                '',
                cbdc_acf_map_limit()
            ),
            ARRAY_A
        );

        foreach ($rows as $row) {
            $key = mb_strtolower(trim((string) (isset($row['post_name']) ? $row['post_name'] : '')), 'UTF-8');
            $name = mb_strtolower(trim((string) (isset($row['post_excerpt']) ? $row['post_excerpt'] : '')), 'UTF-8');

            if ('' !== $key) {
                $map['keys'][$key] = true;
            }

            if ('' !== $name) {
                $map['names'][$name] = '' !== $key ? $key : true;
            }
        }
    }

    cbdc_acf_cache_set('defined', $map);

    return $map;
}

function cbdc_acf_present()
{
    static $present = null;

    if (null !== $present) {
        return $present;
    }

    if ('' !== cbdc_acf_label()) {
        return $present = true;
    }

    $defined = cbdc_acf_defined_fields();

    return $present = !empty($defined['names']) || !empty($defined['keys']);
}

function cbdc_acf_reference_map($source)
{
    $source = (string) $source;
    $sources = cbdc_acf_reference_sources();

    if (!isset($sources[$source]) || !cbdc_acf_present()) {
        return [];
    }

    $cached = cbdc_acf_cache_get('ref_' . $source);

    if (false !== $cached) {
        return $cached;
    }

    global $wpdb;

    $map = [];
    $definition = $sources[$source];
    $table = (string) (isset($definition['table']) ? $definition['table'] : '');
    $key_column = preg_replace('/[^A-Za-z0-9_]/', '', (string) (isset($definition['key']) ? $definition['key'] : ''));
    $value_column = preg_replace('/[^A-Za-z0-9_]/', '', (string) (isset($definition['value']) ? $definition['value'] : ''));

    if ('' !== $table && '' !== $key_column && '' !== $value_column && is_object($wpdb) && method_exists($wpdb, 'get_col')) {
        $rows = (array) $wpdb->get_col(
            $wpdb->prepare(
                'SELECT DISTINCT ' . $key_column . ' FROM ' . $table . ' WHERE ' . $key_column . ' LIKE %s AND ' . $value_column . ' LIKE %s LIMIT %d', // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
                $wpdb->esc_like('_') . '%',
                $wpdb->esc_like('field_') . '%',
                cbdc_acf_map_limit()
            )
        );

        foreach ($rows as $reference) {
            $reference = mb_strtolower(trim((string) $reference), 'UTF-8');

            if ('' === $reference || '_' === $reference) {
                continue;
            }

            $map[$reference] = true;
            $map[substr($reference, 1)] = true;
        }
    }

    cbdc_acf_cache_set('ref_' . $source, $map);

    return $map;
}

function cbdc_acf_option_value_name($needle_lc)
{
    $needle_lc = (string) $needle_lc;

    foreach (['options_', '_options_'] as $prefix) {
        if (0 === strpos($needle_lc, $prefix)) {
            return substr($needle_lc, strlen($prefix));
        }
    }

    return '';
}

function cbdc_acf_meta_is_managed($needle_lc, $type)
{
    $needle_lc = mb_strtolower(trim((string) $needle_lc), 'UTF-8');

    if ('' === $needle_lc) {
        return false;
    }

    $source = cbdc_acf_source_for_type($type);

    if ('' === $source) {
        return false;
    }

    $candidates = [$needle_lc];

    if (0 === strpos($needle_lc, '_')) {
        $candidates[] = substr($needle_lc, 1);
    }

    $option_name = 'option' === $source ? cbdc_acf_option_value_name($needle_lc) : '';

    if ('' !== $option_name) {
        $candidates[] = $option_name;
    }

    $references = cbdc_acf_reference_map($source);

    foreach ($candidates as $candidate) {
        if ('' !== $candidate && isset($references[$candidate])) {
            return true;
        }
    }

    $defined = cbdc_acf_defined_fields();

    foreach ($candidates as $candidate) {
        if ('' !== $candidate && isset($defined['names'][$candidate])) {
            return true;
        }
    }

    return false;
}

function cbdc_acf_registered_objects($post_type, $arg_key)
{
    $suffix = 'objects_' . sanitize_key($post_type) . '_' . sanitize_key($arg_key);
    $cached = cbdc_acf_cache_get($suffix);

    if (false !== $cached) {
        return $cached;
    }

    global $wpdb;

    $map = [];

    if (is_object($wpdb) && method_exists($wpdb, 'get_results')) {
        $rows = (array) $wpdb->get_results(
            $wpdb->prepare(
                'SELECT post_title, post_content FROM ' . $wpdb->posts . ' WHERE post_type = %s LIMIT %d', // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
                (string) $post_type,
                cbdc_acf_map_limit()
            ),
            ARRAY_A
        );

        foreach ($rows as $row) {
            $args = maybe_unserialize((string) (isset($row['post_content']) ? $row['post_content'] : ''));

            if (!is_array($args)) {
                $args = json_decode((string) (isset($row['post_content']) ? $row['post_content'] : ''), true);
            }

            if (!is_array($args) || empty($args[$arg_key])) {
                continue;
            }

            $slug = mb_strtolower(trim((string) $args[$arg_key]), 'UTF-8');

            if ('' === $slug) {
                continue;
            }

            $map[$slug] = (string) (isset($row['post_title']) ? $row['post_title'] : '');
        }
    }

    cbdc_acf_cache_set($suffix, $map);

    return $map;
}

function cbdc_acf_registered_post_types()
{
    return cbdc_acf_registered_objects('acf-post-type', 'post_type');
}

function cbdc_acf_registered_taxonomies()
{
    return cbdc_acf_registered_objects('acf-taxonomy', 'taxonomy');
}

function cbdc_acf_resolve_from_needle($needle, $type = '')
{
    $needle_lc = mb_strtolower(trim((string) $needle), 'UTF-8');
    $type = (string) $type;

    if ('' === $needle_lc) {
        return [];
    }

    $internal = cbdc_acf_internal_post_types();

    if (isset($internal[$needle_lc])) {
        return ['origins' => [cbdc_acf_origin_label()], 'patterns' => [$needle_lc]];
    }

    if ('posttype' === $type) {
        $post_types = cbdc_acf_registered_post_types();

        if (isset($post_types[$needle_lc])) {
            return ['origins' => [cbdc_acf_origin_label()], 'patterns' => ['acf-post-type']];
        }
    }

    if ('term_relationship' === $type || 'termmeta' === $type) {
        $taxonomies = cbdc_acf_registered_taxonomies();

        if (isset($taxonomies[$needle_lc])) {
            return ['origins' => [cbdc_acf_origin_label()], 'patterns' => ['acf-taxonomy']];
        }
    }

    if (cbdc_acf_meta_is_managed($needle_lc, $type)) {
        return ['origins' => [cbdc_acf_origin_label()], 'patterns' => [0 === strpos($needle_lc, '_') ? 'acf-field-reference' : 'acf-field']];
    }

    return [];
}

function cbdc_acf_dangling_reference_sql($alias = 'pm')
{
    global $wpdb;

    $alias = preg_replace('/[^A-Za-z0-9_]/', '', (string) $alias);

    if ('' === $alias) {
        $alias = 'pm';
    }

    return $alias .
        '.meta_key LIKE \'\\_%\' AND ' .
        $alias .
        '.meta_value LIKE \'field\\_%\' AND NOT EXISTS ( SELECT 1 FROM ' .
        $wpdb->postmeta .
        ' cbdc_acf_v WHERE cbdc_acf_v.post_id = ' .
        $alias .
        '.post_id AND cbdc_acf_v.meta_key = SUBSTRING(' .
        $alias .
        '.meta_key, 2) )';
}

function cbdc_flush_acf_cache()
{
    cbdc_acf_cache_version_bump();

    if (class_exists('CBDC_Cache_Bucket')) {
        CBDC_Cache_Bucket::flush(CBDC_ACF_CACHE_KEY_PREFIX);
    }
}

function cbdc_acf_register_cache_flusher(array $flushers)
{
    $flushers[] = 'cbdc_flush_acf_cache';

    return array_values(array_unique($flushers));
}

add_filter('cbdc_data_cache_flushers', 'cbdc_acf_register_cache_flusher');
