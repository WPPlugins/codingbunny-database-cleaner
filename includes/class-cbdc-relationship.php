<?php
if (!defined('ABSPATH')) {
    exit();
}

defined('CBDC_REL_DB_CHUNK') || define('CBDC_REL_DB_CHUNK', 1000);
defined('CBDC_REL_CACHE_TTL') || define('CBDC_REL_CACHE_TTL', 10 * MINUTE_IN_SECONDS);
defined('CBDC_REL_DELETE_BATCH') || define('CBDC_REL_DELETE_BATCH', 200);
defined('CBDC_REL_BATCH_DELAY') || define('CBDC_REL_BATCH_DELAY', 0);
defined('CBDC_REL_MAX_IDS_PER_OPERATION') || define('CBDC_REL_MAX_IDS_PER_OPERATION', 10000);
defined('CBDC_REL_ROW_BYTES') || define('CBDC_REL_ROW_BYTES', 20);
defined('CBDC_MULTISITE_MAX_SITES') || define('CBDC_MULTISITE_MAX_SITES', 200);
defined('CBDC_REL_CACHE_KEY_PREFIX') || define('CBDC_REL_CACHE_KEY_PREFIX', 'cbdc_termrel_');
defined('CBDC_REL_PER_PAGE_DEFAULT') || define('CBDC_REL_PER_PAGE_DEFAULT', 50);

function cbdc_term_relationships_cache_key()
{
    $version = function_exists('cbdc_get_patterns_version') ? (string) cbdc_get_patterns_version() : '0';
    return CBDC_REL_CACHE_KEY_PREFIX . md5($version);
}

function cbdc_term_relationships_cache_get($suffix)
{
    $key = cbdc_term_relationships_cache_key() . '_' . sanitize_key((string) $suffix);
    $data = wp_cache_get($key, 'cbdc');
    return false !== $data ? $data : false;
}

function cbdc_term_relationships_cache_set($suffix, $data)
{
    $key = cbdc_term_relationships_cache_key() . '_' . sanitize_key((string) $suffix);
    wp_cache_set($key, $data, 'cbdc', CBDC_REL_CACHE_TTL);
}

function cbdc_flush_term_relationships_cache()
{
    wp_cache_delete(cbdc_term_relationships_cache_key() . '_site_ids', 'cbdc');
    wp_cache_flush_group('cbdc');
}

function cbdc_get_term_relationships_site_ids()
{
    $cached = cbdc_term_relationships_cache_get('site_ids');
    if (false !== $cached && is_array($cached)) {
        return $cached;
    }
    $site_ids = is_multisite() ? get_sites(['fields' => 'ids', 'number' => CBDC_MULTISITE_MAX_SITES]) : [get_current_blog_id()];
    $site_ids = array_values(
        array_filter(array_map('intval', (array) $site_ids), static function ($id) {
            return $id > 0;
        })
    );
    cbdc_term_relationships_cache_set('site_ids', $site_ids);
    return $site_ids;
}

function cbdc_term_relationships_switch($site_id)
{
    if (is_multisite()) {
        switch_to_blog((int) $site_id);
    }
}

function cbdc_term_relationships_restore()
{
    if (is_multisite()) {
        restore_current_blog();
    }
}

function cbdc_resolve_taxonomy_origin($taxonomy)
{
    static $origin_cache = [];

    $taxonomy = (string) $taxonomy;
    $cache_key = '' !== $taxonomy ? $taxonomy : '__empty__';

    if (isset($origin_cache[$cache_key])) {
        return $origin_cache[$cache_key];
    }

    $tax_obj = '' !== $taxonomy ? get_taxonomy($taxonomy) : false;

    if (false === $tax_obj) {
        $origin = 'Unknown';
        $installed = 0;
        $origins_matched = [];
        $patterns_matched = [];

        if ('' !== $taxonomy && function_exists('cbdc_guess_origin_details')) {
            $det = cbdc_guess_origin_details($taxonomy, 'term_relationship');
            $origins_matched = isset($det['origins']) ? (array) $det['origins'] : [];
            $patterns_matched = isset($det['patterns']) ? (array) $det['patterns'] : [];
            if (!empty($origins_matched)) {
                $origin = (string) $origins_matched[0];
            }
        }

        $origin_cache[$cache_key] = compact('origin', 'installed', 'origins_matched', 'patterns_matched');
        return $origin_cache[$cache_key];
    }

    if (!empty($tax_obj->_builtin)) {
        $origin_cache[$cache_key] = [
            'origin' => 'WordPress core',
            'installed' => 1,
            'origins_matched' => ['WordPress core'],
            'patterns_matched' => [],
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
            $pt_obj = get_post_type_object($post_type);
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
    ];
    return $origin_cache[$cache_key];
}

function cbdc_term_relationships_count_raw($site_id)
{
    global $wpdb;
    cbdc_term_relationships_switch($site_id);
    $n = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->term_relationships}");
    cbdc_term_relationships_restore();
    return $n;
}

function cbdc_term_relationships_get_distinct_taxonomies($site_id, $search = '')
{
    global $wpdb;
    cbdc_term_relationships_switch($site_id);

    if ('' !== $search) {
        $like = '%' . $wpdb->esc_like(sanitize_text_field($search)) . '%';
        $taxonomies = $wpdb->get_col(
            $wpdb->prepare(
                "SELECT DISTINCT tt.taxonomy
                 FROM {$wpdb->term_relationships} tr
                 LEFT JOIN {$wpdb->term_taxonomy} tt ON tr.term_taxonomy_id = tt.term_taxonomy_id
                 LEFT JOIN {$wpdb->terms} t ON tt.term_id = t.term_id
                 WHERE tt.taxonomy LIKE %s OR t.name LIKE %s OR t.slug LIKE %s",
                $like,
                $like,
                $like
            )
        );
    } else {
        $taxonomies = $wpdb->get_col(
            "SELECT DISTINCT tt.taxonomy
             FROM {$wpdb->term_relationships} tr
             LEFT JOIN {$wpdb->term_taxonomy} tt ON tr.term_taxonomy_id = tt.term_taxonomy_id"
        );
    }

    cbdc_term_relationships_restore();
    return array_filter((array) $taxonomies);
}

function cbdc_term_relationships_get_orphaned_pairs($site_id, $search = '')
{
    global $wpdb;
    $cache_suffix = 'orphaned_pairs_' . $site_id . '_' . md5($search);
    $cached = cbdc_term_relationships_cache_get($cache_suffix);
    if (false !== $cached && is_array($cached)) {
        return $cached;
    }
    cbdc_term_relationships_switch($site_id);
    if ('' !== $search) {
        $like = '%' . $wpdb->esc_like(sanitize_text_field($search)) . '%';
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT tr.object_id, tr.term_taxonomy_id
                 FROM {$wpdb->term_relationships} tr
                 LEFT JOIN {$wpdb->term_taxonomy} tt ON tr.term_taxonomy_id = tt.term_taxonomy_id
                 LEFT JOIN {$wpdb->terms} t ON tt.term_id = t.term_id
                 LEFT JOIN {$wpdb->posts} p ON tr.object_id = p.ID
                 WHERE (p.ID IS NULL OR tt.term_taxonomy_id IS NULL)
                   AND (tt.taxonomy LIKE %s OR t.name LIKE %s OR t.slug LIKE %s)",
                $like,
                $like,
                $like
            ),
            ARRAY_A
        );
    } else {
        $rows = $wpdb->get_results(
            "SELECT tr.object_id, tr.term_taxonomy_id
             FROM {$wpdb->term_relationships} tr
             LEFT JOIN {$wpdb->term_taxonomy} tt ON tr.term_taxonomy_id = tt.term_taxonomy_id
             LEFT JOIN {$wpdb->posts} p ON tr.object_id = p.ID
             WHERE p.ID IS NULL OR tt.term_taxonomy_id IS NULL",
            ARRAY_A
        );
    }
    cbdc_term_relationships_restore();
    $pairs = [];
    foreach ((array) $rows as $row) {
        $pairs[] = ['object_id' => (int) $row['object_id'], 'term_taxonomy_id' => (int) $row['term_taxonomy_id']];
    }
    cbdc_term_relationships_cache_set($cache_suffix, $pairs);
    return $pairs;
}

function cbdc_term_relationships_orphaned_pair_map($pairs)
{
    $map = [];
    foreach ($pairs as $p) {
        $map[$p['object_id'] . '_' . $p['term_taxonomy_id']] = true;
    }
    return $map;
}

function cbdc_term_relationships_classify_taxonomies($site_id, $search = '')
{
    $cache_suffix = 'classified_' . $site_id . '_' . md5($search);
    $cached = cbdc_term_relationships_cache_get($cache_suffix);
    if (false !== $cached && is_array($cached)) {
        return $cached;
    }

    $buckets = ['used' => [], 'unknown' => [], 'uninstalled' => []];

    foreach (cbdc_term_relationships_get_distinct_taxonomies($site_id, $search) as $taxonomy) {
        $od = cbdc_resolve_taxonomy_origin($taxonomy);
        if ('Unknown' === $od['origin'] && empty($od['origins_matched'])) {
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

    if ('' !== $search) {
        $like = '%' . $wpdb->esc_like(sanitize_text_field($search)) . '%';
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

    if ('' !== $search) {
        $like = '%' . $wpdb->esc_like(sanitize_text_field($search)) . '%';
        $parts[] = '(tt.taxonomy LIKE %s OR t.name LIKE %s OR t.slug LIKE %s)';
        $params = array_merge($params, [$like, $like, $like]);
    }

    if (!empty($taxonomies)) {
        $placeholders = implode(',', array_fill(0, count($taxonomies), '%s'));
        $parts[] = "tt.taxonomy IN ({$placeholders})";
        $params = array_merge($params, $taxonomies);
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

    if ('' !== $search) {
        $like = '%' . $wpdb->esc_like(sanitize_text_field($search)) . '%';
        $parts[] = '(tt.taxonomy LIKE %s OR t.name LIKE %s OR t.slug LIKE %s)';
        $params = array_merge($params, [$like, $like, $like]);
    }

    if (!empty($pairs)) {
        $pair_parts = [];
        foreach ($pairs as $p) {
            $pair_parts[] = '(tr.object_id = %d AND tr.term_taxonomy_id = %d)';
            $params[] = (int) $p['object_id'];
            $params[] = (int) $p['term_taxonomy_id'];
        }
        $parts[] = '(' . implode(' OR ', $pair_parts) . ')';
    } else {
        $parts[] = '1=0';
    }

    return ['sql' => implode(' AND ', $parts), 'params' => $params];
}

function cbdc_term_relationships_count_filtered($site_id, $search)
{
    global $wpdb;
    cbdc_term_relationships_switch($site_id);

    $w = cbdc_term_relationships_build_where($search);
    $sql = "SELECT COUNT(*)
            FROM {$wpdb->term_relationships} tr
            LEFT JOIN {$wpdb->term_taxonomy} tt ON tr.term_taxonomy_id = tt.term_taxonomy_id
            LEFT JOIN {$wpdb->terms} t ON tt.term_id = t.term_id
            WHERE {$w['sql']}";

    $n = empty($w['params']) ? (int) $wpdb->get_var($sql) : (int) $wpdb->get_var($wpdb->prepare($sql, ...$w['params']));

    cbdc_term_relationships_restore();
    return $n;
}

function cbdc_term_relationships_count_by_taxonomies($site_id, array $taxonomies, $search = '')
{
    global $wpdb;
    if (empty($taxonomies)) {
        return 0;
    }
    cbdc_term_relationships_switch($site_id);

    $w = cbdc_term_relationships_build_where_with_taxonomies($search, $taxonomies);
    $sql = "SELECT COUNT(*)
            FROM {$wpdb->term_relationships} tr
            LEFT JOIN {$wpdb->term_taxonomy} tt ON tr.term_taxonomy_id = tt.term_taxonomy_id
            LEFT JOIN {$wpdb->terms} t ON tt.term_id = t.term_id
            WHERE {$w['sql']}";

    $n = empty($w['params']) ? (int) $wpdb->get_var($sql) : (int) $wpdb->get_var($wpdb->prepare($sql, ...$w['params']));

    cbdc_term_relationships_restore();
    return $n;
}

function cbdc_term_relationships_count_unused_by_taxonomy($site_id, $search = '')
{
    global $wpdb;

    $unused_taxonomies = cbdc_term_relationships_get_unused_taxonomies($site_id, $search);

    cbdc_term_relationships_switch($site_id);

    if (!empty($unused_taxonomies)) {
        $placeholders = implode(',', array_fill(0, count($unused_taxonomies), '%s'));
        $tax_sql_args = $unused_taxonomies;

        if ('' !== $search) {
            $like = '%' . $wpdb->esc_like(sanitize_text_field($search)) . '%';
            $tax_filter = "(tt.taxonomy LIKE %s OR t.name LIKE %s OR t.slug LIKE %s) AND tt.taxonomy IN ({$placeholders})";
            $tax_sql_args = array_merge([$like, $like, $like], $unused_taxonomies);
        } else {
            $tax_filter = "tt.taxonomy IN ({$placeholders})";
        }

        $sql = "SELECT COUNT(*)
                FROM {$wpdb->term_relationships} tr
                LEFT JOIN {$wpdb->term_taxonomy} tt ON tr.term_taxonomy_id = tt.term_taxonomy_id
                LEFT JOIN {$wpdb->terms} t ON tt.term_id = t.term_id
                WHERE {$tax_filter}";

        $n = (int) $wpdb->get_var($wpdb->prepare($sql, ...$tax_sql_args));
    } else {
        $n = 0;
    }

    cbdc_term_relationships_restore();
    return $n;
}

function cbdc_term_relationships_resolve_order($orderby, $order)
{
    $allowed_cols = ['term_name', 'taxonomy', 'object_id', 'term_taxonomy_id'];
    $orderby = in_array($orderby, $allowed_cols, true) ? $orderby : 'term_name';
    $order_sql = 'desc' === strtolower($order) ? 'DESC' : 'ASC';

    if ('size_bytes' === $orderby) {
        return "1 {$order_sql}";
    }
    if ('term_name' === $orderby || 'taxonomy' === $orderby) {
        return "{$orderby} {$order_sql}";
    }
    return "tr.{$orderby} {$order_sql}";
}

function cbdc_tr_select_fragment()
{
    global $wpdb;
    return "SELECT tr.object_id,
                   tr.term_taxonomy_id,
                   tt.taxonomy,
                   t.name  AS term_name,
                   t.slug  AS term_slug,
                   p.ID    AS post_exists,
                   tt.term_taxonomy_id AS tt_exists
            FROM {$wpdb->term_relationships} tr
            LEFT JOIN {$wpdb->term_taxonomy} tt ON tr.term_taxonomy_id = tt.term_taxonomy_id
            LEFT JOIN {$wpdb->terms} t ON tt.term_id = t.term_id
            LEFT JOIN {$wpdb->posts} p ON tr.object_id = p.ID";
}

function cbdc_term_relationships_fetch_page($site_id, $limit, $offset, $orderby, $order, $search)
{
    global $wpdb;
    cbdc_term_relationships_switch($site_id);

    $col_order = cbdc_term_relationships_resolve_order($orderby, $order);
    $w = cbdc_term_relationships_build_where($search);
    $params = array_merge($w['params'], [(int) $limit, (int) $offset]);

    $sql = cbdc_tr_select_fragment() . " WHERE {$w['sql']} ORDER BY {$col_order} LIMIT %d OFFSET %d";
    $rows = (array) $wpdb->get_results($wpdb->prepare($sql, ...$params), ARRAY_A);

    cbdc_term_relationships_restore();
    return $rows;
}

function cbdc_term_relationships_fetch_page_by_taxonomies($site_id, $limit, $offset, $orderby, $order, array $taxonomies, $search = '')
{
    global $wpdb;
    if (empty($taxonomies)) {
        return [];
    }
    cbdc_term_relationships_switch($site_id);

    $col_order = cbdc_term_relationships_resolve_order($orderby, $order);
    $w = cbdc_term_relationships_build_where_with_taxonomies($search, $taxonomies);
    $params = array_merge($w['params'], [(int) $limit, (int) $offset]);

    $sql = cbdc_tr_select_fragment() . " WHERE {$w['sql']} ORDER BY {$col_order} LIMIT %d OFFSET %d";
    $rows = (array) $wpdb->get_results($wpdb->prepare($sql, ...$params), ARRAY_A);

    cbdc_term_relationships_restore();
    return $rows;
}

function cbdc_term_relationships_fetch_page_by_pairs($site_id, $limit, $offset, $orderby, $order, array $pairs, $search = '')
{
    global $wpdb;
    if (empty($pairs)) {
        return [];
    }
    cbdc_term_relationships_switch($site_id);

    $col_order = cbdc_term_relationships_resolve_order($orderby, $order);
    $chunk = array_slice($pairs, $offset, $limit);
    $w = cbdc_term_relationships_build_where_with_pairs($search, $chunk);
    $params = $w['params'];

    $sql = cbdc_tr_select_fragment() . " WHERE {$w['sql']} ORDER BY {$col_order}";
    $rows = (array) $wpdb->get_results($wpdb->prepare($sql, ...$params), ARRAY_A);

    cbdc_term_relationships_restore();
    return $rows;
}

function cbdc_term_relationships_fetch_unused_by_taxonomy_page($site_id, $limit, $offset, $orderby, $order, $search = '')
{
    global $wpdb;

    $unused_taxonomies = cbdc_term_relationships_get_unused_taxonomies($site_id, $search);

    cbdc_term_relationships_switch($site_id);

    $col_order = cbdc_term_relationships_resolve_order($orderby, $order);

    if (!empty($unused_taxonomies)) {
        $placeholders = implode(',', array_fill(0, count($unused_taxonomies), '%s'));

        if ('' !== $search) {
            $like = '%' . $wpdb->esc_like(sanitize_text_field($search)) . '%';
            $tax_filter = "(tt.taxonomy LIKE %s OR t.name LIKE %s OR t.slug LIKE %s) AND tt.taxonomy IN ({$placeholders})";
            $params = array_merge([$like, $like, $like], $unused_taxonomies, [(int) $limit, (int) $offset]);
        } else {
            $tax_filter = "tt.taxonomy IN ({$placeholders})";
            $params = array_merge($unused_taxonomies, [(int) $limit, (int) $offset]);
        }

        $sql = cbdc_tr_select_fragment() . " WHERE {$tax_filter} ORDER BY {$col_order} LIMIT %d OFFSET %d";
        $rows = (array) $wpdb->get_results($wpdb->prepare($sql, ...$params), ARRAY_A);
    } else {
        $rows = [];
    }

    cbdc_term_relationships_restore();
    return $rows;
}

function cbdc_term_relationships_enrich_rows(array $raw_rows, $site_id, array $orphaned_pair_map = [])
{
    $enriched = [];
    foreach ($raw_rows as $row) {
        $object_id = isset($row['object_id']) ? (int) $row['object_id'] : 0;
        $term_taxonomy_id = isset($row['term_taxonomy_id']) ? (int) $row['term_taxonomy_id'] : 0;
        $taxonomy = isset($row['taxonomy']) ? (string) $row['taxonomy'] : '';
        $term_name = isset($row['term_name']) ? (string) $row['term_name'] : '';
        $term_slug = isset($row['term_slug']) ? (string) $row['term_slug'] : '';
        $post_exists = !empty($row['post_exists']);
        $tt_exists = !empty($row['tt_exists']);

        $pair_key = $object_id . '_' . $term_taxonomy_id;
        $orphaned = isset($orphaned_pair_map[$pair_key]) ? 1 : (!$post_exists || !$tt_exists ? 1 : 0);

        $od = cbdc_resolve_taxonomy_origin($taxonomy);

        $origin_uninstalled = !$orphaned && empty($od['installed']) && 'WordPress core' !== $od['origin'];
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
            'origin_uninstalled' => $origin_uninstalled ? 1 : 0,
            'unused' => $unused,
            'size_bytes' => CBDC_REL_ROW_BYTES,
            'origin' => $od['origin'],
            'installed' => $od['installed'],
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
    if (false !== $cached && is_array($cached)) {
        return $cached;
    }
    $total = 0;
    foreach (cbdc_get_term_relationships_site_ids() as $site_id) {
        $total += cbdc_term_relationships_count_raw($site_id);
    }
    $summary = ['total' => $total];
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
        $orphaned_pairs = cbdc_term_relationships_get_orphaned_pairs($site_id);
        $orphaned_pair_map = cbdc_term_relationships_orphaned_pair_map($orphaned_pairs);
        $offset = 0;
        while ($offset < $total) {
            $raw = cbdc_term_relationships_fetch_page($site_id, CBDC_REL_DB_CHUNK, $offset, 'term_name', 'asc', '');
            if (empty($raw)) {
                break;
            }
            $all = array_merge($all, cbdc_term_relationships_enrich_rows($raw, $site_id, $orphaned_pair_map));
            $offset += CBDC_REL_DB_CHUNK;
        }
    }
    return $all;
}

function cbdc_delete_term_relationships_by_ids($pairs)
{
    if (empty($pairs)) {
        return 0;
    }
    global $wpdb;
    $multisite = is_multisite();
    $deleted = 0;
    $by_site = [];

    foreach ($pairs as $pair) {
        $site = isset($pair['site_id']) ? intval($pair['site_id']) : get_current_blog_id();
        $object_id = isset($pair['object_id']) ? intval($pair['object_id']) : 0;
        $term_taxonomy_id = isset($pair['term_taxonomy_id']) ? intval($pair['term_taxonomy_id']) : 0;
        if ($object_id <= 0 || $term_taxonomy_id <= 0) {
            continue;
        }
        $by_site[$site][] = compact('object_id', 'term_taxonomy_id');
    }

    foreach ($by_site as $site_id => $site_pairs) {
        if ($multisite) {
            switch_to_blog($site_id);
        }

        $unique = [];
        foreach ($site_pairs as $p) {
            $k = intval($p['object_id']) . '_' . intval($p['term_taxonomy_id']);
            $unique[$k] = ['object_id' => intval($p['object_id']), 'term_taxonomy_id' => intval($p['term_taxonomy_id'])];
        }
        $unique = array_values($unique);

        $max = (int) apply_filters('cbdc_rel_max_ids_per_operation', CBDC_REL_MAX_IDS_PER_OPERATION);
        if (count($unique) > $max) {
            $unique = array_slice($unique, 0, $max);
        }

        $batch = max(1, (int) apply_filters('cbdc_rel_delete_batch', CBDC_REL_DELETE_BATCH));
        $delay = (int) apply_filters('cbdc_rel_batch_delay', CBDC_REL_BATCH_DELAY);

        foreach (array_chunk($unique, $batch) as $chunk) {
            foreach ($chunk as $item) {
                $res = $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->term_relationships} WHERE object_id = %d AND term_taxonomy_id = %d", $item['object_id'], $item['term_taxonomy_id']));
                if (false !== $res) {
                    $deleted += (int) $res;
                }
            }
            if ($delay > 0) {
                sleep($delay);
            }
        }

        if ($multisite) {
            restore_current_blog();
        }
    }

    if ($deleted > 0) {
        cbdc_flush_term_relationships_cache();
    }
    return $deleted;
}

trait CBDC_Admin_Term_Relationships
{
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
        return !empty($row['unused']);
    }

    protected function get_term_relationships_tab_counts($site_id_filter = 'all', $search = '')
    {
        $cache_suffix = 'tabcounts_' . md5($site_id_filter . '|' . $search);
        $cached = cbdc_term_relationships_cache_get($cache_suffix);
        if (false !== $cached && is_array($cached)) {
            return $cached;
        }

        $site_ids = cbdc_get_term_relationships_site_ids();
        if ('all' !== (string) $site_id_filter) {
            $sid = absint($site_id_filter);
            $site_ids = $sid > 0 ? [$sid] : $site_ids;
        }

        $counts = ['all' => 0, 'used' => 0, 'not-used' => 0, 'unknown' => 0, 'orphaned' => 0];

        foreach ($site_ids as $site_id) {
            $all_count = cbdc_term_relationships_count_filtered($site_id, $search);
            $not_used_count = cbdc_term_relationships_count_unused_by_taxonomy($site_id, $search);
            $buckets = cbdc_term_relationships_classify_taxonomies($site_id, $search);
            $unknown_count = cbdc_term_relationships_count_by_taxonomies($site_id, $buckets['unknown'], $search);
            $orphaned_pairs = cbdc_term_relationships_get_orphaned_pairs($site_id, $search);

            $counts['all'] += $all_count;
            $counts['not-used'] += $not_used_count;
            $counts['unknown'] += $unknown_count;
            $counts['orphaned'] += count($orphaned_pairs);
            $counts['used'] += max(0, $all_count - $not_used_count - count($orphaned_pairs));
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
            $count += cbdc_term_relationships_count_unused_by_taxonomy($site_id);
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
            $pairs = cbdc_term_relationships_get_orphaned_pairs($site_id, '');
            $count += count($pairs);
        }
        cbdc_term_relationships_cache_set('orphaned_count', $count);
        return $count;
    }

    protected function collect_deletable_unused_term_relationships()
    {
        $result = [];
        foreach (cbdc_get_term_relationships_site_ids() as $site_id) {
            $total = cbdc_term_relationships_count_unused_by_taxonomy($site_id);
            $orphaned_pairs = cbdc_term_relationships_get_orphaned_pairs($site_id, '');
            $orphaned_pair_map = cbdc_term_relationships_orphaned_pair_map($orphaned_pairs);
            $offset = 0;
            while ($offset < $total) {
                $raw = cbdc_term_relationships_fetch_unused_by_taxonomy_page($site_id, CBDC_REL_DB_CHUNK, $offset, 'term_name', 'asc');
                if (empty($raw)) {
                    break;
                }
                foreach (cbdc_term_relationships_enrich_rows($raw, $site_id, $orphaned_pair_map) as $row) {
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
        foreach (cbdc_get_term_relationships_site_ids() as $site_id) {
            $orphaned_pairs = cbdc_term_relationships_get_orphaned_pairs($site_id, '');
            if (empty($orphaned_pairs)) {
                continue;
            }
            $orphaned_pair_map = cbdc_term_relationships_orphaned_pair_map($orphaned_pairs);
            $total = count($orphaned_pairs);
            $offset = 0;
            while ($offset < $total) {
                $raw = cbdc_term_relationships_fetch_page_by_pairs($site_id, CBDC_REL_DB_CHUNK, $offset, 'term_name', 'asc', $orphaned_pairs);
                if (empty($raw)) {
                    break;
                }
                foreach (cbdc_term_relationships_enrich_rows($raw, $site_id, $orphaned_pair_map) as $row) {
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
        $index = [];
        foreach ($items as $item) {
            $k = intval($item['object_id']) . '_' . intval($item['term_taxonomy_id']) . '_' . (string) $item['site_id'];
            $index[$k] = true;
        }

        $allowed = [];
        foreach (cbdc_get_term_relationships_site_ids() as $site_id) {
            $total = cbdc_term_relationships_count_raw($site_id);
            $orphaned_pairs = cbdc_term_relationships_get_orphaned_pairs($site_id, '');
            $orphaned_pair_map = cbdc_term_relationships_orphaned_pair_map($orphaned_pairs);
            $offset = 0;
            while ($offset < $total) {
                $raw = cbdc_term_relationships_fetch_page($site_id, CBDC_REL_DB_CHUNK, $offset, 'term_name', 'asc', '');
                if (empty($raw)) {
                    break;
                }
                foreach (cbdc_term_relationships_enrich_rows($raw, $site_id, $orphaned_pair_map) as $row) {
                    $k = intval($row['object_id']) . '_' . intval($row['term_taxonomy_id']) . '_' . (string) $row['site_id'];
                    if (isset($index[$k]) && $this->is_term_relationship_row_deletable($row)) {
                        $allowed[] = [
                            'object_id' => $row['object_id'],
                            'term_taxonomy_id' => $row['term_taxonomy_id'],
                            'site_id' => $row['site_id'],
                        ];
                    }
                }
                $offset += CBDC_REL_DB_CHUNK;
            }
        }
        return $allowed;
    }

    protected function find_term_relationship_row($object_id, $term_taxonomy_id, $site_id = null)
    {
        global $wpdb;
        $target_sites = is_null($site_id) ? cbdc_get_term_relationships_site_ids() : [absint($site_id)];

        foreach ($target_sites as $sid) {
            cbdc_term_relationships_switch($sid);
            $row = $wpdb->get_row(
                $wpdb->prepare(
                    "SELECT tr.object_id, tr.term_taxonomy_id,
                            tt.taxonomy,
                            t.name  AS term_name,
                            t.slug  AS term_slug,
                            p.ID    AS post_exists,
                            tt.term_taxonomy_id AS tt_exists
                     FROM {$wpdb->term_relationships} tr
                     LEFT JOIN {$wpdb->term_taxonomy} tt ON tr.term_taxonomy_id = tt.term_taxonomy_id
                     LEFT JOIN {$wpdb->terms} t ON tt.term_id = t.term_id
                     LEFT JOIN {$wpdb->posts} p ON tr.object_id = p.ID
                     WHERE tr.object_id = %d AND tr.term_taxonomy_id = %d",
                    (int) $object_id,
                    (int) $term_taxonomy_id
                ),
                ARRAY_A
            );
            cbdc_term_relationships_restore();
            if (!empty($row)) {
                $orphaned_pairs = cbdc_term_relationships_get_orphaned_pairs($sid, '');
                $orphaned_pair_map = cbdc_term_relationships_orphaned_pair_map($orphaned_pairs);
                $enriched = cbdc_term_relationships_enrich_rows([$row], $sid, $orphaned_pair_map);
                return !empty($enriched) ? $enriched[0] : false;
            }
        }
        return false;
    }

    protected function get_site_filter_options_term_relationships()
    {
        if (!is_multisite()) {
            return [];
        }
        $options = [];
        foreach (get_sites(['fields' => 'ids', 'number' => 0]) as $site_id) {
            $info = get_blog_details($site_id);
            $options[$site_id] = $info
                ? sprintf(
                    /* translators: 1: site numeric ID, 2: site name */
                    __('Site %1$d — %2$s', 'codingbunny-database-cleaner'),
                    $site_id,
                    $info->blogname
                )
                : sprintf(
                    /* translators: %d: site numeric ID */
                    __('Site %d', 'codingbunny-database-cleaner'),
                    $site_id
                );
        }
        return $options;
    }

    protected function render_term_relationships_page($orderby = '', $order = '', $paged = 0, $filter = '')
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Access denied.', 'codingbunny-database-cleaner'));
        }

        $sortable_cols = ['term_name', 'taxonomy', 'size_bytes', 'object_id', 'term_taxonomy_id'];
        $allowed_filters = ['all', 'used', 'not-used', 'unknown', 'orphaned'];
        $orderby = isset($_GET['orderby']) ? sanitize_text_field(wp_unslash($_GET['orderby'])) : ($orderby ?: 'term_name');
        $order = isset($_GET['order']) ? sanitize_text_field(wp_unslash($_GET['order'])) : ($order ?: 'asc');
        $filter = isset($_GET['status']) ? sanitize_text_field(wp_unslash($_GET['status'])) : ($filter ?: 'all');
        $paged = isset($_GET['paged']) ? absint(wp_unslash($_GET['paged'])) : ((int) $paged ?: 1);
        $search = isset($_GET['cbdc_search']) ? sanitize_text_field(wp_unslash($_GET['cbdc_search'])) : '';
        $site_id_filter = isset($_GET['cbdc_site_id']) ? sanitize_text_field(wp_unslash($_GET['cbdc_site_id'])) : 'all';

        $orderby = in_array($orderby, $sortable_cols, true) ? $orderby : 'term_name';
        $order = 'desc' === strtolower($order) ? 'desc' : 'asc';
        $filter = in_array($filter, $allowed_filters, true) ? $filter : 'all';
        $paged = max(1, $paged);

        $per_page = CBDC_REL_PER_PAGE_DEFAULT;

        $site_ids = cbdc_get_term_relationships_site_ids();
        if ('all' !== $site_id_filter) {
            $sid = absint($site_id_filter);
            $site_ids = $sid > 0 ? [$sid] : $site_ids;
        }

        $counts = $this->get_term_relationships_tab_counts($site_id_filter, $search);
        $total_rows = isset($counts[$filter]) ? (int) $counts[$filter] : 0;
        $pages = max(1, (int) ceil($total_rows / $per_page));
        $paged = min($paged, $pages);
        $offset = ($paged - 1) * $per_page;

        $page_rows = [];
        foreach ($site_ids as $site_id) {
            if (count($page_rows) >= $per_page) {
                break;
            }
            $needed = $per_page - count($page_rows);
            $orphaned_pairs = cbdc_term_relationships_get_orphaned_pairs($site_id, $search);
            $orphaned_pair_map = cbdc_term_relationships_orphaned_pair_map($orphaned_pairs);

            if ('orphaned' === $filter) {
                $raw = cbdc_term_relationships_fetch_page_by_pairs($site_id, $needed, $offset, $orderby, $order, $orphaned_pairs, $search);
            } elseif ('not-used' === $filter) {
                $raw = cbdc_term_relationships_fetch_unused_by_taxonomy_page($site_id, $needed, $offset, $orderby, $order, $search);
            } elseif ('unknown' === $filter) {
                $buckets = cbdc_term_relationships_classify_taxonomies($site_id, $search);
                $raw = cbdc_term_relationships_fetch_page_by_taxonomies($site_id, $needed, $offset, $orderby, $order, $buckets['unknown'], $search);
            } elseif ('used' === $filter) {
                $buckets = cbdc_term_relationships_classify_taxonomies($site_id, $search);
                $raw = cbdc_term_relationships_fetch_page_by_taxonomies($site_id, $needed, $offset, $orderby, $order, $buckets['used'], $search);
            } else {
                $raw = cbdc_term_relationships_fetch_page($site_id, $needed, $offset, $orderby, $order, $search);
            }

            $page_rows = array_merge($page_rows, cbdc_term_relationships_enrich_rows($raw, $site_id, $orphaned_pair_map));
        }

        $count_unused = $this->get_unused_term_relationships_count();
        $count_orphaned = $this->get_orphaned_term_relationships_count();
        $count_enhanced = $count_unused + $count_orphaned;
        $site_opts = $this->get_site_filter_options_term_relationships();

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
                'cbdc_search' => $search !== '' ? $search : null,
                'cbdc_site_id' => is_multisite() && 'all' !== $site_id_filter ? $site_id_filter : null,
            ]),
            admin_url('admin.php')
        );

        echo '<div class="cbdc-filters-search" style="display:flex;align-items:flex-end;gap:16px;flex-wrap:wrap;">';
        echo '<label class="cbdc-toolbar-label" style="display:flex;flex-direction:column;gap:4px;">';
        echo '<span>' . esc_html__('Filter Term Relationships', 'codingbunny-database-cleaner') . '</span>';
        echo '<select id="cbdc-as-status-filter" data-redirect-base="' . esc_attr($redirect_base) . '">';
        foreach ($filter_options as $val => $label) {
            $count = isset($counts[$val]) ? (int) $counts[$val] : 0;
            echo '<option value="' . esc_attr($val) . '"' . selected($filter, $val, false) . '>' . esc_html($label) . ' (' . esc_html(number_format_i18n((int) $count)) . ')</option>';
        }
        echo '</select>';
        echo '</label>';
        echo '<label class="cbdc-toolbar-label" style="display:flex;flex-direction:column;gap:4px;">';
        echo '<span>' . esc_html__('Search Term Relationships', 'codingbunny-database-cleaner') . '</span>';
        echo '<input type="search" id="cbdc-search-input" class="cbdc-search-input"' .
            ' value="' .
            esc_attr($search) .
            '"' .
            ' placeholder="' .
            esc_attr__('Search by term or taxonomy…', 'codingbunny-database-cleaner') .
            '"' .
            ' autocomplete="off" />';
        echo '</label>';
        if (is_multisite() && !empty($site_opts)) {
            $base_url = add_query_arg(['status' => $filter, 'orderby' => $orderby, 'order' => $order], remove_query_arg('cbdc_site_id'));
            echo '<label class="cbdc-toolbar-label" style="display:flex;flex-direction:column;gap:4px;">';
            echo '<span>' . esc_html__('Filter by site:', 'codingbunny-database-cleaner') . '</span>';
            echo '<select id="cbdc-site-filter-tr" onchange="window.location=\'' . esc_js($base_url) . '&cbdc_site_id=\'+this.value;">';
            echo '<option value="all"' . selected($site_id_filter, 'all', false) . '>' . esc_html__('All sites', 'codingbunny-database-cleaner') . '</option>';
            foreach ($site_opts as $sid => $label) {
                echo '<option value="' . esc_attr($sid) . '"' . selected((string) $site_id_filter, (string) $sid, false) . '>' . esc_html($label) . '</option>';
            }
            echo '</select>';
            echo '</label>';
        }
        echo '<label class="cbdc-toolbar-label" style="display:flex;flex-direction:column;gap:4px;margin-left:auto;">';
        echo '<span>' . esc_html__('Auto Clean', 'codingbunny-database-cleaner') . '</span>';
        cbdc_auto_clean_render_select('term-relationships');
        echo '</label>';
        echo '</div>';

        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" id="cbdc-form-term-relationships-bulk" style="margin:0;">';
        echo '<input type="hidden" name="action" value="cbdc_delete_term_relationships_bulk" />';
        wp_nonce_field('cbdc_delete_term_relationships_bulk', 'cbdc_nonce_bulk');

        echo '<div class="cbdc-top-actions-pagination-wrapper" style="display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;margin-bottom:1em;">';
        echo '<div style="display:flex;flex-wrap:wrap;align-items:center;gap:8px;">';

        echo '<button type="submit" id="cbdc-bulk-delete-selected-term-relationships" name="cbdc-bulk-action" value="delete_selected"' .
            ' class="button button-small button-link-delete"' .
            ' title="' .
            esc_attr__('Delete selected relationships', 'codingbunny-database-cleaner') .
            '"' .
            ' disabled' .
            ' onclick="return confirm(\'' .
            esc_js(__('Are you sure you want to delete the selected term relationships?', 'codingbunny-database-cleaner')) .
            '\');">';
        echo '<span class="dashicons dashicons-trash"></span> ' . esc_html__('Delete selected term relationships', 'codingbunny-database-cleaner');
        echo ' <span id="cbdc-bulk-selected-term-relationships-count" style="margin-left:2px;display:none;" class="cbdc-bulk-selected-count"></span>';
        echo '</button>';

        if ($count_enhanced > 0) {
            echo '<button type="submit" name="cbdc-bulk-action" value="delete_enhanced" class="button button-small button-link-delete"' .
                ' onclick="return confirm(\'' .
                esc_js(__('Delete all relationships? This will delete all unused and orphaned term relationships. This action cannot be undone.', 'codingbunny-database-cleaner')) .
                '\');">';
        } else {
            echo '<button type="submit" name="cbdc-bulk-action" value="delete_enhanced" class="button button-small button-link-delete" disabled>';
        }
        echo '<span class="dashicons dashicons-trash"></span> ';
        /* translators: %d: total number of unused and orphaned term relationships */
        echo esc_html(sprintf(__('Delete unused & orphaned term relationships (%d)', 'codingbunny-database-cleaner'), $count_enhanced));
        echo '</button>';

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
        echo '</form>';
        echo '<div class="cbdc-bottom-pagination" style="margin-top:0.5em;text-align:right;">';
        $this->print_pagination($paged, $pages, 'term-relationships', $orderby, $order, $filter);
        echo '</div>';
    }

    protected function render_term_relationships_row(array $row)
    {
        $allowed_html = [
            'span' => [
                'class' => [],
            ],
        ];

        $object_id = isset($row['object_id']) ? (int) $row['object_id'] : 0;
        $term_taxonomy_id = isset($row['term_taxonomy_id']) ? (int) $row['term_taxonomy_id'] : 0;
        $taxonomy = isset($row['taxonomy']) ? (string) $row['taxonomy'] : '';
        $term_name = isset($row['term_name']) ? (string) $row['term_name'] : '';
        $size_bytes = isset($row['size_bytes']) ? (int) $row['size_bytes'] : CBDC_REL_ROW_BYTES;
        $site_id = isset($row['site_id']) ? $row['site_id'] : get_current_blog_id();
        $is_orphaned = $this->is_term_relationship_row_orphaned($row);
        $origin_uninstalled = !empty($row['origin_uninstalled']);
        $installed = isset($row['installed']) ? (bool) $row['installed'] : false;
        $is_deletable = $this->is_term_relationship_row_deletable($row);
        $origins = $this->resolve_term_relationships_origins($row);

        $row_class = '';
        if ($is_orphaned) {
            $row_class = 'cbdc-row-orphaned';
        } elseif ($origin_uninstalled) {
            $row_class = 'cbdc-row-uninstalled';
        }
        echo $row_class ? '<tr class="' . esc_attr($row_class) . '">' : '<tr>';

        if ($is_deletable) {
            echo '<td style="text-align:center;"><input type="checkbox" class="cbdc-bulk-check-item-term-relationships" name="items[]"' .
                ' value="' .
                esc_attr(wp_json_encode(['object_id' => $object_id, 'term_taxonomy_id' => $term_taxonomy_id, 'site_id' => $site_id])) .
                '"' .
                ' form="cbdc-form-term-relationships-bulk" /></td>';
        } else {
            echo '<td style="text-align:center;"></td>';
        }

        echo '<td class="cbdc-mono">';
        echo '' !== $term_name ? esc_html($term_name) : '<em>' . esc_html__('Deleted term', 'codingbunny-database-cleaner') . '</em>';
        echo '</td>';

        echo '<td class="cbdc-mono">';
        echo '' !== $taxonomy ? esc_html($taxonomy) : '<em>' . esc_html__('n/a', 'codingbunny-database-cleaner') . '</em>';
        echo '</td>';

        echo '<td>' . esc_html(function_exists('cbdc_format_size') ? cbdc_format_size($size_bytes) : size_format($size_bytes, 2)) . '</td>';
        echo '<td>' . esc_html($object_id) . '</td>';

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
        echo '<td>' . wp_kses(implode('<br/>', $origin_html_arr), $allowed_html) . '</td>';

        if ($is_orphaned) {
            echo '<td><span class="cbdc-status-badge cbdc-status-orphaned">' . esc_html__('Orphaned', 'codingbunny-database-cleaner') . '</span></td>';
        } elseif ($origin_uninstalled) {
            echo '<td><span class="cbdc-status-badge cbdc-status-unused">' . esc_html__('Unused', 'codingbunny-database-cleaner') . '</span></td>';
        } elseif ($installed) {
            echo '<td><span class="cbdc-status-badge cbdc-status-used">' . esc_html__('In use', 'codingbunny-database-cleaner') . '</span></td>';
        } else {
            $is_unknown = $this->is_term_relationships_origin_unknown($origins);
            if ($is_unknown) {
                echo '<td><span class="cbdc-status-badge cbdc-status-unknown">' . esc_html__('Unknown', 'codingbunny-database-cleaner') . '</span></td>';
            } else {
                echo '<td><span class="cbdc-status-badge cbdc-status-used">' . esc_html__('In use', 'codingbunny-database-cleaner') . '</span></td>';
            }
        }

        if (is_multisite()) {
            echo '<td>' . esc_html((string) $site_id) . '</td>';
        }

        echo '<td><div class="cbdc-actions-group">';
        if ($is_deletable) {
            $del_url = add_query_arg(
                [
                    'action' => 'cbdc_delete_term_relationship_single',
                    'object_id' => $object_id,
                    'term_taxonomy_id' => $term_taxonomy_id,
                    'site_id' => $site_id,
                    'cbdc_nonce' => wp_create_nonce('cbdc_delete_tr_single_' . $object_id . '_' . $term_taxonomy_id . '_' . $site_id),
                ],
                admin_url('admin-post.php')
            );
            echo '<a href="' .
                esc_url($del_url) .
                '" class="button button-small button-link-delete"' .
                ' onclick="return confirm(\'' .
                esc_js(__('Confirm deletion of this term relationship?', 'codingbunny-database-cleaner')) .
                '\');">' .
                '<span class="dashicons dashicons-trash"></span> ' .
                esc_html__('Delete', 'codingbunny-database-cleaner') .
                '</a>';
        } else {
            echo '<button type="button" class="button button-small button-link-delete" disabled>' . '<span class="dashicons dashicons-trash"></span> ' . esc_html__('Delete', 'codingbunny-database-cleaner') . '</button>';
        }
        echo '</div></td>';
        echo '</tr>';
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
            wp_safe_redirect($this->get_admin_redirect_url('term-relationships', 'invalid_request'));
            exit();
        }

        $to_delete = [];

        if ('delete_enhanced' === $bulk_action) {
            $unused_rows = $this->collect_deletable_unused_term_relationships();
            $orphaned_rows = $this->collect_deletable_orphaned_term_relationships();
            $combined = array_merge($unused_rows, $orphaned_rows);
            $seen = [];
            foreach ($combined as $row) {
                $k = intval($row['object_id']) . '_' . intval($row['term_taxonomy_id']) . '_' . (string) $row['site_id'];
                if (!isset($seen[$k])) {
                    $seen[$k] = true;
                    $to_delete[] = [
                        'object_id' => (int) $row['object_id'],
                        'term_taxonomy_id' => (int) $row['term_taxonomy_id'],
                        'site_id' => sanitize_text_field((string) $row['site_id']),
                    ];
                }
            }
        } else {
            $items_raw = isset($_POST['items']) ? (array) $_POST['items'] : [];
            foreach ($items_raw as $json) {
                $decoded = json_decode(sanitize_text_field(wp_unslash((string) $json)), true);
                if (is_array($decoded) && isset($decoded['object_id'], $decoded['term_taxonomy_id'], $decoded['site_id'])) {
                    $to_delete[] = [
                        'object_id' => absint($decoded['object_id']),
                        'term_taxonomy_id' => absint($decoded['term_taxonomy_id']),
                        'site_id' => sanitize_text_field((string) $decoded['site_id']),
                    ];
                }
            }
        }

        $to_delete = array_values(
            array_filter($to_delete, static function ($item) {
                return (int) $item['object_id'] > 0 && (int) $item['term_taxonomy_id'] > 0;
            })
        );

        if ('delete_selected' === $bulk_action) {
            $to_delete = $this->filter_deletable_term_relationship_pairs($to_delete);
        }

        if (empty($to_delete)) {
            wp_safe_redirect($this->get_admin_redirect_url('term-relationships', 'invalid_request'));
            exit();
        }

        cbdc_delete_term_relationships_by_ids($to_delete);
        $this->flush_all_caches();
        wp_safe_redirect($this->get_admin_redirect_url('term-relationships', 'tr_deleted'));
        exit();
    }

    public function handle_delete_term_relationship_single()
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Access denied.', 'codingbunny-database-cleaner'));
        }
        $object_id = isset($_GET['object_id']) ? absint(wp_unslash($_GET['object_id'])) : 0;
        $term_taxonomy_id = isset($_GET['term_taxonomy_id']) ? absint(wp_unslash($_GET['term_taxonomy_id'])) : 0;
        $site_id = isset($_GET['site_id']) ? sanitize_text_field(wp_unslash($_GET['site_id'])) : (string) get_current_blog_id();

        check_admin_referer('cbdc_delete_tr_single_' . $object_id . '_' . $term_taxonomy_id . '_' . $site_id, 'cbdc_nonce');

        if ($object_id <= 0 || $term_taxonomy_id <= 0) {
            wp_safe_redirect($this->get_admin_redirect_url('term-relationships', 'invalid_request'));
            exit();
        }

        $row = $this->find_term_relationship_row($object_id, $term_taxonomy_id, $site_id);
        if (!$row || !$this->is_term_relationship_row_deletable($row)) {
            wp_safe_redirect($this->get_admin_redirect_url('term-relationships', 'invalid_request'));
            exit();
        }

        cbdc_delete_term_relationships_by_ids([
            [
                'object_id' => $object_id,
                'term_taxonomy_id' => $term_taxonomy_id,
                'site_id' => $site_id,
            ],
        ]);
        $this->flush_all_caches();
        wp_safe_redirect($this->get_admin_redirect_url('term-relationships', 'tr_deleted'));
        exit();
    }
}