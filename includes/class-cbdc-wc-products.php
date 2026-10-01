<?php
if (!defined('ABSPATH')) {
    exit();
}

defined('CBDC_WCP_PER_PAGE_DEFAULT') || define('CBDC_WCP_PER_PAGE_DEFAULT', 50);
defined('CBDC_WCP_DELETE_BATCH') || define('CBDC_WCP_DELETE_BATCH', 100);
defined('CBDC_WCP_PREVIEW_ROWS') || define('CBDC_WCP_PREVIEW_ROWS', 20);

function cbdc_wcp_available()
{
    return function_exists('cbdc_wc_section_available') && cbdc_wc_section_available();
}

function cbdc_wcp_groups()
{
    if (!cbdc_wcp_available()) {
        return [];
    }

    $post_size = 'LENGTH(p.post_title) + LENGTH(p.post_content) + LENGTH(p.post_excerpt)';
    $comment_size = 'LENGTH(c.comment_content) + LENGTH(c.comment_author) + LENGTH(c.comment_author_email)';

    $groups = [];

    if (function_exists('cbdc_wc_residue_mode') && cbdc_wc_residue_mode()) {
        $groups['leftover_products'] = cbdc_wcp_leftover_group();
    }

    $groups['trashed'] = [
        'label' => __('Trashed products', 'codingbunny-database-cleaner'),
        'kind' => 'post',
        'from' => '{posts} p',
        'where' => 'p.post_type IN (\'product\', \'product_variation\') AND p.post_status = \'trash\'',
        'id' => 'p.ID',
        'name' => 'p.post_title',
        'size' => $post_size,
        'date' => 'p.post_modified',
        'search' => 'p.post_title',
        'post_types' => ['product', 'product_variation'],
    ];
    $groups['auto_drafts'] = [
        'label' => __('Auto-draft products', 'codingbunny-database-cleaner'),
        'kind' => 'post',
        'from' => '{posts} p',
        'where' => 'p.post_type IN (\'product\', \'product_variation\') AND p.post_status = \'auto-draft\'',
        'id' => 'p.ID',
        'name' => 'p.post_title',
        'size' => $post_size,
        'date' => 'p.post_modified',
        'search' => 'p.post_title',
        'post_types' => ['product', 'product_variation'],
    ];
    $groups['revisions'] = [
        'label' => __('Product revisions', 'codingbunny-database-cleaner'),
        'kind' => 'post',
        'from' => '{posts} p INNER JOIN {posts} parent ON parent.ID = p.post_parent AND parent.post_type = \'product\'',
        'where' => 'p.post_type = \'revision\'',
        'id' => 'p.ID',
        'name' => 'p.post_title',
        'size' => $post_size,
        'date' => 'p.post_modified',
        'search' => 'p.post_title',
        'post_types' => ['revision'],
    ];
    $groups['variations_orphan'] = [
        'label' => __('Orphaned product variations', 'codingbunny-database-cleaner'),
        'kind' => 'post',
        'from' => '{posts} p LEFT JOIN {posts} parent ON parent.ID = p.post_parent AND parent.post_type = \'product\'',
        'where' => 'p.post_type = \'product_variation\' AND parent.ID IS NULL',
        'id' => 'p.ID',
        'name' => 'p.post_title',
        'size' => $post_size,
        'date' => 'p.post_modified',
        'search' => 'p.post_title',
        'post_types' => ['product_variation'],
    ];
    $groups['attribute_terms_orphan'] = [
        'label' => __('Unused product attributes', 'codingbunny-database-cleaner'),
        'kind' => 'attribute_term',
        'from' =>
            '(SELECT tt.term_id AS uid, t.name AS uname, LENGTH(t.name) + LENGTH(t.slug) AS usize, tt.taxonomy AS utax FROM {term_taxonomy} tt INNER JOIN {terms} t ON t.term_id = tt.term_id LEFT JOIN {term_relationships} tr ON tr.term_taxonomy_id = tt.term_taxonomy_id WHERE tt.taxonomy LIKE \'pa\\_%\' AND tr.object_id IS NULL{unused_attributes}) cbdc_ua',
        'where' => '1 = 1',
        'id' => 'cbdc_ua.uid',
        'name' => 'cbdc_ua.uname',
        'size' => 'cbdc_ua.usize',
        'search' => 'cbdc_ua.uname',
        'taxonomy' => 'cbdc_ua.utax',
        'table' => 'attribute_taxonomies',
        'id_column' => 'attribute_id',
    ];
    $groups['relationships_orphan'] = cbdc_wcp_relationships_group();
    $groups['meta_orphan'] = cbdc_wcp_meta_orphan_group();
    if (!isset($groups['leftover_products'])) {
        $groups['missing_data'] = cbdc_wcp_missing_data_group();
    }

    return (array) apply_filters('cbdc_wcp_groups', $groups);
}

function cbdc_wcp_unused_attributes_sql()
{
    if (!cbdc_wc_table_exists('attribute_taxonomies')) {
        return '';
    }

    return ' UNION ALL SELECT (0 - CAST(at.attribute_id AS SIGNED)) AS uid, at.attribute_label AS uname, LENGTH(at.attribute_label) + LENGTH(at.attribute_name) AS usize, CONCAT(\'pa_\', at.attribute_name) AS utax FROM {attribute_taxonomies} at LEFT JOIN {term_taxonomy} cbdc_att ON cbdc_att.taxonomy = CONCAT(\'pa_\', at.attribute_name) WHERE cbdc_att.term_taxonomy_id IS NULL';
}

function cbdc_wcp_product_meta_keys()
{
    return (array) apply_filters('cbdc_wcp_product_meta_keys', [
        '_sku',
        '_price',
        '_regular_price',
        '_sale_price',
        '_stock_status',
        '_manage_stock',
        '_backorders',
        '_tax_status',
        '_tax_class',
        '_product_version',
        '_product_attributes',
        '_product_image_gallery',
        '_virtual',
        '_downloadable',
        '_sold_individually',
        '_variation_description',
        '_wc_average_rating',
        '_wc_review_count',
        'total_sales',
    ]);
}

function cbdc_wcp_product_meta_owner_sql($column)
{
    $keys = [];

    foreach (cbdc_wcp_product_meta_keys() as $key) {
        $clean = preg_replace('/[^A-Za-z0-9_\-]/', '', (string) $key);

        if ('' !== $clean) {
            $keys[] = "'" . $clean . "'";
        }
    }

    if (empty($keys)) {
        return '1 = 0';
    }

    return 'EXISTS (SELECT 1 FROM {postmeta} cbdc_pk WHERE cbdc_pk.post_id = ' . $column . ' AND cbdc_pk.meta_key IN (' . implode(', ', array_unique($keys)) . '))';
}

function cbdc_wcp_meta_orphan_group()
{
    return [
        'label' => __('Orphaned product meta', 'codingbunny-database-cleaner'),
        'kind' => 'meta',
        'from' => '(SELECT pm.post_id AS object_id, COUNT(*) AS metas, SUM(LENGTH(pm.meta_key) + LENGTH(COALESCE(pm.meta_value, \'\'))) AS bytes FROM {postmeta} pm LEFT JOIN {posts} cbdc_mp ON cbdc_mp.ID = pm.post_id WHERE cbdc_mp.ID IS NULL AND ' . cbdc_wcp_product_meta_owner_sql('pm.post_id') . ' GROUP BY pm.post_id) cbdc_pmo',
        'where' => '1 = 1',
        'id' => 'cbdc_pmo.object_id',
        'name' => 'CONCAT(\'#\', cbdc_pmo.object_id)',
        'size' => 'cbdc_pmo.bytes',
        'search' => 'CAST(cbdc_pmo.object_id AS CHAR)',
    ];
}

function cbdc_wcp_exclude_meta_from_postmeta($sql)
{
    if (!cbdc_wcp_available()) {
        return $sql;
    }

    global $wpdb;

    $clause = 'NOT ' . str_replace('{postmeta}', $wpdb->postmeta, cbdc_wcp_product_meta_owner_sql('pm.post_id'));
    $sql = trim((string) $sql);

    return '' === $sql ? $clause : $sql . ' AND ' . $clause;
}
add_filter('cbdc_postmeta_orphan_exclusion_sql', 'cbdc_wcp_exclude_meta_from_postmeta');


function cbdc_wcp_delete_orphan_meta(array $object_ids)
{
    global $wpdb;

    $object_ids = array_values(array_unique(array_filter(array_map('intval', $object_ids))));
    $removed = 0;

    foreach (array_chunk($object_ids, max(1, (int) CBDC_WC_LOOKUP_CHUNK)) as $chunk) {
        foreach ($chunk as $object_id) {
            $affected = $wpdb->query(
                $wpdb->prepare('DELETE FROM ' . $wpdb->postmeta . ' WHERE post_id = %d AND NOT EXISTS (SELECT 1 FROM ' . $wpdb->posts . ' WHERE ID = %d)', $object_id, $object_id) // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
            ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

            if (is_numeric($affected) && (int) $affected > 0) {
                $removed++;
            }
        }
    }

    if ($removed > 0 && function_exists('cbdc_flush_postmeta_cache')) {
        cbdc_flush_postmeta_cache();
    }

    return $removed;
}

function cbdc_wcp_preview_meta($object_id)
{
    global $wpdb;

    $object_id = (int) $object_id;

    if ($object_id <= 0 || null !== $wpdb->get_var($wpdb->prepare('SELECT ID FROM ' . $wpdb->posts . ' WHERE ID = %d', $object_id))) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        return false;
    }

    $rows = (array) $wpdb->get_results(
        $wpdb->prepare('SELECT meta_id, meta_key, meta_value FROM ' . $wpdb->postmeta . ' WHERE post_id = %d ORDER BY meta_id ASC LIMIT 50', $object_id), // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
        ARRAY_A
    ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

    return empty($rows) ? false : ['post_id' => $object_id, 'meta' => $rows];
}

function cbdc_wcp_delete_attributes(array $attribute_ids)
{
    global $wpdb;

    $attribute_ids = array_values(array_unique(array_filter(array_map('absint', $attribute_ids))));

    if (empty($attribute_ids) || !cbdc_wc_table_exists('attribute_taxonomies')) {
        return 0;
    }

    $deleted = 0;

    foreach ($attribute_ids as $attribute_id) {
        if (function_exists('wc_delete_attribute')) {
            if (wc_delete_attribute($attribute_id)) {
                $deleted++;
            }

            continue;
        }

        $affected = $wpdb->query(
            $wpdb->prepare('DELETE FROM ' . cbdc_wc_quote_table(cbdc_wc_table('attribute_taxonomies')) . ' WHERE attribute_id = %d', $attribute_id) // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
        ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

        if (is_numeric($affected) && (int) $affected > 0) {
            $deleted++;
        }
    }

    if ($deleted > 0) {
        delete_transient('wc_attribute_taxonomies');

        if (function_exists('wp_cache_delete')) {
            wp_cache_delete('attributes', 'woocommerce-attributes');
        }
    }

    return $deleted;
}

function cbdc_wcp_taxonomies()
{
    return (array) apply_filters('cbdc_wcp_taxonomies', ['product_type', 'product_visibility', 'product_cat', 'product_tag', 'product_shipping_class', 'product_brand']);
}

function cbdc_wcp_taxonomy_prefixes()
{
    return (array) apply_filters('cbdc_wcp_taxonomy_prefixes', ['pa_']);
}

function cbdc_wcp_taxonomy_condition($column)
{
    $parts = [];
    $names = [];

    foreach (cbdc_wcp_taxonomies() as $taxonomy) {
        $clean = preg_replace('/[^A-Za-z0-9_\-]/', '', (string) $taxonomy);

        if ('' !== $clean) {
            $names[] = "'" . $clean . "'";
        }
    }

    if (!empty($names)) {
        $parts[] = $column . ' IN (' . implode(', ', $names) . ')';
    }

    foreach (cbdc_wcp_taxonomy_prefixes() as $prefix) {
        $clean = preg_replace('/[^A-Za-z0-9_\-]/', '', (string) $prefix);

        if ('' !== $clean) {
            $parts[] = 'SUBSTRING(' . $column . ', 1, ' . strlen($clean) . ") = '" . $clean . "'";
        }
    }

    return empty($parts) ? '1 = 0' : '(' . implode(' OR ', $parts) . ')';
}

function cbdc_wcp_relationships_group()
{
    $row_bytes = defined('CBDC_REL_ROW_BYTES') ? max(1, (int) CBDC_REL_ROW_BYTES) : 16;

    return [
        'label' => __('Orphaned product terms', 'codingbunny-database-cleaner'),
        'kind' => 'relationship',
        'from' => '(SELECT tr.object_id AS object_id, COUNT(*) AS rels FROM {term_relationships} tr INNER JOIN {term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id LEFT JOIN {posts} rp ON rp.ID = tr.object_id WHERE rp.ID IS NULL AND ' . cbdc_wcp_taxonomy_condition('tt.taxonomy') . ' GROUP BY tr.object_id) cbdc_rel',
        'where' => '1 = 1',
        'id' => 'cbdc_rel.object_id',
        'name' => 'CONCAT(\'#\', cbdc_rel.object_id)',
        'size' => 'cbdc_rel.rels * ' . $row_bytes,
        'search' => 'CAST(cbdc_rel.object_id AS CHAR)',
    ];
}

function cbdc_wcp_delete_relationships(array $object_ids)
{
    global $wpdb;

    $object_ids = array_values(array_unique(array_filter(array_map('intval', $object_ids))));

    if (empty($object_ids)) {
        return 0;
    }

    $removed_objects = 0;
    $touched = [];

    foreach (array_chunk($object_ids, max(1, (int) CBDC_WC_LOOKUP_CHUNK)) as $chunk) {
        $placeholders = implode(',', array_fill(0, count($chunk), '%d'));
        $rows = (array) $wpdb->get_results(
            $wpdb->prepare(
                'SELECT tr.object_id, tr.term_taxonomy_id, tt.taxonomy FROM ' . $wpdb->term_relationships . ' tr INNER JOIN ' . $wpdb->term_taxonomy . ' tt ON tt.term_taxonomy_id = tr.term_taxonomy_id LEFT JOIN ' . $wpdb->posts . ' rp ON rp.ID = tr.object_id WHERE rp.ID IS NULL AND ' . cbdc_wcp_taxonomy_condition('tt.taxonomy') . ' AND tr.object_id IN (' . $placeholders . ')', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
                $chunk
            ),
            ARRAY_A
        ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

        $by_object = [];

        foreach ($rows as $row) {
            $by_object[(int) $row['object_id']][] = (int) $row['term_taxonomy_id'];
            $touched[(string) $row['taxonomy']][(int) $row['term_taxonomy_id']] = true;
        }

        foreach ($by_object as $object_id => $tt_ids) {
            $affected = $wpdb->query(
                $wpdb->prepare('DELETE FROM ' . $wpdb->term_relationships . ' WHERE object_id = %d AND term_taxonomy_id IN (' . implode(',', array_fill(0, count($tt_ids), '%d')) . ')', array_merge([$object_id], $tt_ids)) // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
            ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

            if (is_numeric($affected) && (int) $affected > 0) {
                $removed_objects++;
            }
        }
    }

    foreach ($touched as $taxonomy => $tt_ids) {
        if (function_exists('taxonomy_exists') && function_exists('wp_update_term_count_now') && taxonomy_exists($taxonomy)) {
            wp_update_term_count_now(array_keys($tt_ids), $taxonomy);
        }
    }

    return $removed_objects;
}

function cbdc_wcp_preview_relationships($object_id)
{
    global $wpdb;

    $rows = (array) $wpdb->get_results(
        $wpdb->prepare(
            'SELECT tt.taxonomy, t.name, t.slug, tr.term_taxonomy_id FROM ' . $wpdb->term_relationships . ' tr INNER JOIN ' . $wpdb->term_taxonomy . ' tt ON tt.term_taxonomy_id = tr.term_taxonomy_id LEFT JOIN ' . $wpdb->terms . ' t ON t.term_id = tt.term_id WHERE tr.object_id = %d AND ' . cbdc_wcp_taxonomy_condition('tt.taxonomy') . ' LIMIT 50', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
            (int) $object_id
        ),
        ARRAY_A
    ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

    return empty($rows) ? false : ['object_id' => (int) $object_id, 'terms' => $rows];
}

function cbdc_wcp_exclude_from_relationships($taxonomies)
{
    return cbdc_wcp_available() ? array_values(array_unique(array_merge((array) $taxonomies, cbdc_wcp_taxonomies()))) : (array) $taxonomies;
}
add_filter('cbdc_term_relationships_excluded_taxonomies', 'cbdc_wcp_exclude_from_relationships');

function cbdc_wcp_exclude_prefixes_from_relationships($prefixes)
{
    return cbdc_wcp_available() ? array_values(array_unique(array_merge((array) $prefixes, cbdc_wcp_taxonomy_prefixes()))) : (array) $prefixes;
}
add_filter('cbdc_term_relationships_excluded_taxonomy_prefixes', 'cbdc_wcp_exclude_prefixes_from_relationships');

function cbdc_wcp_product_type_is($slugs)
{
    $slugs = array_map(static function ($slug) {
        return "'" . preg_replace('/[^a-z0-9_\-]/', '', strtolower((string) $slug)) . "'";
    }, (array) $slugs);

    return 'EXISTS (SELECT 1 FROM {term_relationships} cbdc_tr INNER JOIN {term_taxonomy} cbdc_tt ON cbdc_tt.term_taxonomy_id = cbdc_tr.term_taxonomy_id AND cbdc_tt.taxonomy = \'product_type\' INNER JOIN {terms} cbdc_t ON cbdc_t.term_id = cbdc_tt.term_id WHERE cbdc_tr.object_id = p.ID AND cbdc_t.slug IN (' . implode(', ', $slugs) . '))';
}

function cbdc_wcp_missing_data_group()
{
    $no_price = 'NOT EXISTS (SELECT 1 FROM {postmeta} cbdc_pr WHERE cbdc_pr.post_id = p.ID AND cbdc_pr.meta_key = \'_price\' AND cbdc_pr.meta_value <> \'\')';
    $no_variations = 'NOT EXISTS (SELECT 1 FROM {posts} cbdc_v WHERE cbdc_v.post_parent = p.ID AND cbdc_v.post_type = \'product_variation\' AND cbdc_v.post_status NOT IN (\'trash\', \'auto-draft\'))';

    $problems = [
        'TRIM(p.post_title) = \'\'',
        '(' . $no_price . ' AND NOT ' . cbdc_wcp_product_type_is(['grouped', 'variable']) . ')',
        '(' . cbdc_wcp_product_type_is(['variable']) . ' AND ' . $no_variations . ')',
    ];

    return [
        'label' => __('Products with missing data', 'codingbunny-database-cleaner'),
        'kind' => 'product',
        'from' => '{posts} p',
        'where' => 'p.post_type = \'product\' AND p.post_status IN (\'publish\', \'private\', \'draft\', \'pending\', \'future\') AND (' . implode(' OR ', $problems) . ')',
        'id' => 'p.ID',
        'name' => 'CASE WHEN TRIM(p.post_title) = \'\' THEN CONCAT(\'#\', p.ID) ELSE p.post_title END',
        'size' => 'LENGTH(p.post_title) + LENGTH(p.post_content) + LENGTH(p.post_excerpt)',
        'date' => 'p.post_modified',
        'search' => 'p.post_title',
        'post_types' => ['product'],
    ];
}

function cbdc_wcp_leftover_group()
{
    return [
        'label' => __('Products left by WooCommerce', 'codingbunny-database-cleaner'),
        'kind' => 'product',
        'from' => '{posts} p',
        'where' => 'p.post_type = \'product\' AND p.post_status NOT IN (\'trash\', \'auto-draft\')',
        'size' => 'LENGTH(p.post_title) + LENGTH(p.post_content) + LENGTH(p.post_excerpt) + (SELECT COALESCE(SUM(LENGTH(cbdc_lv.post_content) + LENGTH(cbdc_lv.post_title)), 0) FROM {posts} cbdc_lv WHERE cbdc_lv.post_parent = p.ID AND cbdc_lv.post_type = \'product_variation\')',
        'id' => 'p.ID',
        'name' => 'CASE WHEN TRIM(p.post_title) = \'\' THEN CONCAT(\'#\', p.ID) ELSE p.post_title END',
        'date' => 'p.post_modified',
        'search' => 'p.post_title',
        'post_types' => ['product'],
    ];
}

function cbdc_wcp_delete_products_raw(array $ids)
{
    global $wpdb;

    $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));

    if (empty($ids)) {
        return 0;
    }

    $children = [];

    foreach (array_chunk($ids, max(1, (int) CBDC_WC_LOOKUP_CHUNK)) as $chunk) {
        $found = (array) $wpdb->get_col(
            $wpdb->prepare('SELECT ID FROM ' . $wpdb->posts . ' WHERE post_type = %s AND post_parent IN (' . implode(',', array_fill(0, count($chunk), '%d')) . ')', array_merge(['product_variation'], $chunk)) // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
        ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $children = array_merge($children, array_map('intval', $found));
    }

    if (!empty($children)) {
        cbdc_wc_delete_posts($children, ['product_variation']);
    }

    return cbdc_wc_delete_posts($ids, ['product', 'product_variation']);
}

function cbdc_wcp_delete_products(array $ids)
{
    if (!function_exists('wc_get_product')) {
        return cbdc_wcp_delete_products_raw($ids);
    }

    $deleted = 0;
    $skipped = 0;

    foreach (array_values(array_unique(array_map('intval', $ids))) as $id) {
        $product = $id > 0 ? wc_get_product($id) : false;

        if (!$product || !method_exists($product, 'delete')) {
            $skipped++;
            continue;
        }

        if ($product->delete(true)) {
            $deleted++;
            continue;
        }

        $skipped++;
    }

    if ($skipped > 0) {
        cbdc_wc_state('skipped', (int) cbdc_wc_state('skipped') + $skipped);
    }

    return $deleted;
}

function cbdc_wcp_exclude_from_posts($types)
{
    $types = (array) $types;

    if (cbdc_wcp_available()) {
        foreach (['product', 'product_variation'] as $type) {
            if (!in_array($type, $types, true)) {
                $types[] = $type;
            }
        }
    }

    return $types;
}
add_filter('cbdc_posts_excluded_post_types', 'cbdc_wcp_exclude_from_posts');

function cbdc_wcp_keep_comments_in_comments_tab($post_types)
{
    return array_values(array_diff((array) $post_types, ['product', 'product_variation']));
}
add_filter('cbdc_comments_excluded_post_types', 'cbdc_wcp_keep_comments_in_comments_tab');

function cbdc_wcp_group_keys()
{
    return array_keys(cbdc_wcp_groups());
}

function cbdc_wcp_group($key)
{
    $groups = cbdc_wcp_groups();
    $key = (string) $key;

    return isset($groups[$key]) ? $groups[$key] : null;
}

function cbdc_wcp_deletable_groups()
{
    return (array) apply_filters('cbdc_wcp_deletable_groups', cbdc_wcp_group_keys());
}

function cbdc_wcp_group_is_deletable($key)
{
    return in_array((string) $key, cbdc_wcp_deletable_groups(), true);
}

function cbdc_wcp_shared_groups()
{
    return (array) apply_filters('cbdc_wcp_shared_groups', []);
}

function cbdc_wcp_group_is_shared($key)
{
    return in_array((string) $key, cbdc_wcp_shared_groups(), true);
}

function cbdc_wcp_review_groups()
{
    return (array) apply_filters('cbdc_wcp_review_groups', array_values(array_intersect(['missing_data'], cbdc_wcp_group_keys())));
}

function cbdc_wcp_group_is_review($key)
{
    return in_array((string) $key, cbdc_wcp_review_groups(), true);
}

function cbdc_wcp_summary_groups()
{
    return array_values(array_diff(cbdc_wcp_deletable_groups(), cbdc_wcp_shared_groups(), cbdc_wcp_review_groups()));
}

function cbdc_wcp_schedulable_groups()
{
    return array_values(array_diff(cbdc_wcp_deletable_groups(), cbdc_wcp_shared_groups()));
}

function cbdc_wcp_table_tokens()
{
    global $wpdb;

    $tokens = [
        '{posts}' => $wpdb->posts,
        '{postmeta}' => $wpdb->postmeta,
        '{comments}' => $wpdb->comments,
        '{commentmeta}' => $wpdb->commentmeta,
        '{terms}' => $wpdb->terms,
        '{term_taxonomy}' => $wpdb->term_taxonomy,
        '{term_relationships}' => $wpdb->term_relationships,
    ];

    foreach (array_keys(cbdc_wc_table_map()) as $key) {
        $tokens['{' . $key . '}'] = cbdc_wc_table($key);
    }

    return $tokens;
}

function cbdc_wcp_resolve_tables($sql)
{
    $sql = str_replace('{unused_attributes}', false !== strpos((string) $sql, '{unused_attributes}') ? cbdc_wcp_unused_attributes_sql() : '', (string) $sql);
    $tokens = cbdc_wcp_table_tokens();

    return str_replace(array_keys($tokens), array_values($tokens), (string) $sql);
}

function cbdc_wcp_group_available($group_key)
{
    $group = cbdc_wcp_group($group_key);

    if (!$group) {
        return false;
    }

    foreach ((array) (isset($group['tables']) ? $group['tables'] : []) as $table_key) {
        if (!cbdc_wc_table_exists($table_key)) {
            return false;
        }
    }

    return true;
}

function cbdc_wcp_search_where($group, $search)
{
    global $wpdb;

    $search = sanitize_text_field((string) $search);

    if ('' === $search || empty($group['search'])) {
        return ['sql' => '', 'params' => []];
    }

    return ['sql' => ' AND ' . $group['search'] . ' LIKE %s', 'params' => ['%' . $wpdb->esc_like($search) . '%']];
}

function cbdc_wcp_count_group($group_key, $site_id, $search = '')
{
    $group = cbdc_wcp_group($group_key);

    if (!$group) {
        return 0;
    }

    $suffix = 'p_count_' . sanitize_key($group_key) . '_' . (int) $site_id . '_' . md5((string) $search);
    $cached = cbdc_wc_cache_get($suffix);

    if (false !== $cached) {
        return (int) $cached;
    }

    global $wpdb;

    $switched = cbdc_wc_switch($site_id);
    $count = 0;

    if (cbdc_wcp_group_available($group_key)) {
        $extra = cbdc_wcp_search_where($group, $search);
        $sql = 'SELECT COUNT(*) FROM ' . cbdc_wcp_resolve_tables($group['from']) . ' WHERE ' . cbdc_wcp_resolve_tables($group['where']) . $extra['sql'];
        $count = (int) (empty($extra['params'])
            ? $wpdb->get_var($sql) // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            : $wpdb->get_var($wpdb->prepare($sql, $extra['params']))); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
    }

    cbdc_wc_restore($switched);

    cbdc_wc_cache_set($suffix, $count, CBDC_WC_COUNTS_CACHE_TTL);

    return $count;
}

function cbdc_wcp_bytes_group($group_key, $site_id)
{
    $group = cbdc_wcp_group($group_key);

    if (!$group || empty($group['size'])) {
        return 0;
    }

    $suffix = 'p_bytes_' . sanitize_key($group_key) . '_' . (int) $site_id;
    $cached = cbdc_wc_cache_get($suffix);

    if (false !== $cached) {
        return (int) $cached;
    }

    global $wpdb;

    $switched = cbdc_wc_switch($site_id);
    $bytes = 0;

    if (cbdc_wcp_group_available($group_key)) {
        $sql = 'SELECT COALESCE(SUM(' . cbdc_wcp_resolve_tables($group['size']) . '), 0) FROM ' . cbdc_wcp_resolve_tables($group['from']) . ' WHERE ' . cbdc_wcp_resolve_tables($group['where']);
        $bytes = (int) $wpdb->get_var($sql); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
    }

    cbdc_wc_restore($switched);

    cbdc_wc_cache_set($suffix, $bytes, CBDC_WC_COUNTS_CACHE_TTL);

    return $bytes;
}

function cbdc_wcp_order_by($group, $orderby, $order)
{
    $order = 'asc' === strtolower((string) $order) ? 'ASC' : 'DESC';

    if ('name' === $orderby) {
        return ' ORDER BY ' . $group['name'] . ' ' . $order . ', ' . $group['id'] . ' ASC';
    }

    if ('date' === $orderby && !empty($group['date'])) {
        return ' ORDER BY ' . $group['date'] . ' ' . $order . ', ' . $group['id'] . ' ASC';
    }

    if ('size' === $orderby && !empty($group['size'])) {
        return ' ORDER BY ' . cbdc_wcp_resolve_tables($group['size']) . ' ' . $order . ', ' . $group['id'] . ' ASC';
    }

    return ' ORDER BY ' . $group['id'] . ' ' . $order;
}

function cbdc_wcp_fetch_page($group_key, $site_id, $per_page, $offset, $orderby = 'size', $order = 'desc', $search = '')
{
    $group = cbdc_wcp_group($group_key);

    if (!$group) {
        return [];
    }

    global $wpdb;

    $per_page = max(1, (int) $per_page);
    $offset = max(0, (int) $offset);

    $switched = cbdc_wc_switch($site_id);
    $rows = [];

    if (cbdc_wcp_group_available($group_key)) {
        $extra = cbdc_wcp_search_where($group, $search);

        $select = [$group['id'] . ' AS cbdc_id', $group['name'] . ' AS cbdc_name'];
        $select[] = (empty($group['size']) ? '0' : cbdc_wcp_resolve_tables($group['size'])) . ' AS cbdc_size';
        $select[] = (empty($group['date']) ? 'NULL' : $group['date']) . ' AS cbdc_date';
        $select[] = (empty($group['taxonomy']) ? 'NULL' : $group['taxonomy']) . ' AS cbdc_taxonomy';

        $sql =
            'SELECT ' . implode(', ', $select) .
            ' FROM ' . cbdc_wcp_resolve_tables($group['from']) .
            ' WHERE ' . cbdc_wcp_resolve_tables($group['where']) . $extra['sql'] .
            cbdc_wcp_order_by($group, $orderby, $order) .
            ' LIMIT %d OFFSET %d';

        $params = array_merge($extra['params'], [$per_page, $offset]);

        foreach ((array) $wpdb->get_results($wpdb->prepare($sql, $params), ARRAY_A) as $row) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            $row_kind = $group['kind'];

            if ('attribute_term' === $row_kind) {
                $row_kind = (int) $row['cbdc_id'] < 0 ? 'attribute' : 'term';
            }

            $rows[] = [
                'kind' => $row_kind,
                'group' => $group_key,
                'id' => (int) $row['cbdc_id'],
                'name' => (string) $row['cbdc_name'],
                'size_bytes' => (int) $row['cbdc_size'],
                'date' => (string) $row['cbdc_date'],
                'taxonomy' => (string) $row['cbdc_taxonomy'],
                'site_id' => (int) get_current_blog_id(),
            ];
        }
    }

    cbdc_wc_restore($switched);

    return $rows;
}

function cbdc_wcp_filter_ids($group_key, array $ids)
{
    $group = cbdc_wcp_group($group_key);

    if (!$group || empty($ids) || !cbdc_wcp_group_available($group_key)) {
        return [];
    }

    global $wpdb;

    $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
    $valid = [];

    foreach (array_chunk($ids, max(1, (int) CBDC_WC_LOOKUP_CHUNK)) as $chunk) {
        $placeholders = implode(',', array_fill(0, count($chunk), '%d'));
        $sql =
            'SELECT ' . $group['id'] . ' AS cbdc_id FROM ' . cbdc_wcp_resolve_tables($group['from']) .
            ' WHERE ' . cbdc_wcp_resolve_tables($group['where']) . ' AND ' . $group['id'] . ' IN (' . $placeholders . ')';

        foreach ((array) $wpdb->get_col($wpdb->prepare($sql, $chunk)) as $id) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            $valid[] = (int) $id;
        }
    }

    $rejected = count($ids) - count($valid);

    if ($rejected > 0) {
        cbdc_wc_state('skipped', (int) cbdc_wc_state('skipped') + $rejected);
    }

    return $valid;
}

function cbdc_wcp_term_taxonomies(array $term_ids)
{
    if (empty($term_ids)) {
        return [];
    }

    global $wpdb;

    $placeholders = implode(',', array_fill(0, count($term_ids), '%d'));
    $rows = (array) $wpdb->get_results(
        $wpdb->prepare('SELECT term_id, taxonomy FROM ' . $wpdb->term_taxonomy . ' WHERE term_id IN (' . $placeholders . ')', $term_ids), // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        ARRAY_A
    );

    $map = [];

    foreach ($rows as $row) {
        $term_id = (int) $row['term_id'];
        $taxonomy = (string) $row['taxonomy'];

        if (isset($map[$term_id]) && 0 !== strpos($taxonomy, 'pa_')) {
            continue;
        }

        $map[$term_id] = $taxonomy;
    }

    return $map;
}

function cbdc_wcp_delete_term_rows($term_id, $taxonomy)
{
    global $wpdb;

    $term_id = (int) $term_id;
    $taxonomy = (string) $taxonomy;

    if ($term_id <= 0 || '' === $taxonomy || !is_object($wpdb)) {
        return false;
    }

    $tt_id = (int) $wpdb->get_var($wpdb->prepare('SELECT term_taxonomy_id FROM ' . $wpdb->term_taxonomy . ' WHERE term_id = %d AND taxonomy = %s', $term_id, $taxonomy)); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

    if ($tt_id <= 0) {
        return false;
    }

    $wpdb->query($wpdb->prepare('DELETE FROM ' . $wpdb->term_relationships . ' WHERE term_taxonomy_id = %d', $tt_id)); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
    $removed = $wpdb->query($wpdb->prepare('DELETE FROM ' . $wpdb->term_taxonomy . ' WHERE term_taxonomy_id = %d', $tt_id)); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

    if (!is_numeric($removed) || (int) $removed <= 0) {
        return false;
    }

    $remaining = (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM ' . $wpdb->term_taxonomy . ' WHERE term_id = %d', $term_id)); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

    if (0 === $remaining) {
        $wpdb->query($wpdb->prepare('DELETE FROM ' . $wpdb->termmeta . ' WHERE term_id = %d', $term_id)); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $wpdb->query($wpdb->prepare('DELETE FROM ' . $wpdb->terms . ' WHERE term_id = %d', $term_id)); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
    }

    if (function_exists('wp_cache_delete')) {
        wp_cache_delete($term_id, 'terms');
        wp_cache_delete($term_id, 'term_meta');
        wp_cache_delete($tt_id, 'term_taxonomy');
    }

    if (function_exists('delete_option')) {
        delete_option($taxonomy . '_children');
    }

    return true;
}

function cbdc_wcp_taxonomy_is_registered($taxonomy)
{
    return function_exists('taxonomy_exists') ? (bool) taxonomy_exists((string) $taxonomy) : false;
}

function cbdc_wcp_delete_terms(array $term_ids)
{
    if (empty($term_ids)) {
        return 0;
    }

    $deleted = 0;
    $skipped = 0;

    foreach (cbdc_wcp_term_taxonomies($term_ids) as $term_id => $taxonomy) {
        if (0 !== strpos($taxonomy, 'pa_')) {
            $skipped++;
            continue;
        }

        if (cbdc_wcp_taxonomy_is_registered($taxonomy) && function_exists('wp_delete_term')) {
            $result = wp_delete_term($term_id, $taxonomy);

            if (true === $result) {
                $deleted++;
                continue;
            }
        }

        if (cbdc_wcp_delete_term_rows($term_id, $taxonomy)) {
            $deleted++;
            continue;
        }

        $skipped++;
    }

    if ($skipped > 0) {
        cbdc_wc_state('skipped', (int) cbdc_wc_state('skipped') + $skipped);
    }

    return $deleted;
}

function cbdc_wcp_delete_comments(array $comment_ids)
{
    if (empty($comment_ids) || !function_exists('wp_delete_comment')) {
        return 0;
    }

    $deleted = 0;

    foreach (array_values(array_unique(array_map('intval', $comment_ids))) as $comment_id) {
        if ($comment_id > 0 && wp_delete_comment($comment_id, true)) {
            $deleted++;
        }
    }

    return $deleted;
}

function cbdc_wcp_delete_rows($group_key, array $ids)
{
    $group = cbdc_wcp_group($group_key);

    if (!$group || empty($ids) || empty($group['table']) || empty($group['id_column'])) {
        return 0;
    }

    if (!cbdc_wc_table_exists($group['table'])) {
        return 0;
    }

    global $wpdb;

    $column = preg_replace('/[^A-Za-z0-9_]/', '', (string) $group['id_column']);

    if ($column !== (string) $group['id_column']) {
        return 0;
    }

    $table = cbdc_wc_quote_table(cbdc_wc_table($group['table']));
    $deleted = 0;

    foreach (array_chunk(array_values(array_unique(array_map('intval', $ids))), max(1, (int) CBDC_WC_LOOKUP_CHUNK)) as $chunk) {
        $placeholders = implode(',', array_fill(0, count($chunk), '%d'));

        $affected = $wpdb->query(
            $wpdb->prepare('DELETE FROM ' . $table . ' WHERE `' . $column . '` IN (' . $placeholders . ')', $chunk) // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
        ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

        if (is_numeric($affected)) {
            $deleted += (int) $affected;
        }
    }

    if ('attribute' === $group['kind'] && $deleted > 0) {
        delete_transient('wc_attribute_taxonomies');

        if (function_exists('wp_cache_delete')) {
            wp_cache_delete('attributes', 'woocommerce-attributes');
        }
    }

    return $deleted;
}

function cbdc_wcp_delete_ids($group_key, array $ids)
{
    $group = cbdc_wcp_group($group_key);

    if (!$group || !cbdc_wcp_group_is_deletable($group_key)) {
        return 0;
    }

    $valid = cbdc_wcp_filter_ids($group_key, $ids);

    if (empty($valid)) {
        return 0;
    }

    if ('product' === $group['kind']) {
        return cbdc_wcp_delete_products($valid);
    }

    if ('post' === $group['kind']) {
        return cbdc_wc_delete_posts($valid, (array) (isset($group['post_types']) ? $group['post_types'] : []));
    }

    if ('comment' === $group['kind']) {
        return cbdc_wcp_delete_comments($valid);
    }

    if ('relationship' === $group['kind']) {
        return cbdc_wcp_delete_relationships($valid);
    }

    if ('term' === $group['kind']) {
        return cbdc_wcp_delete_terms($valid);
    }

    if ('attribute_term' === $group['kind']) {
        $term_ids = [];
        $attribute_ids = [];

        foreach ($valid as $id) {
            if ($id > 0) {
                $term_ids[] = $id;
            } else {
                $attribute_ids[] = 0 - $id;
            }
        }

        return cbdc_wcp_delete_terms($term_ids) + cbdc_wcp_delete_attributes($attribute_ids);
    }

    if ('meta' === $group['kind']) {
        return cbdc_wcp_delete_orphan_meta($valid);
    }

    return cbdc_wcp_delete_rows($group_key, $valid);
}

function cbdc_wcp_delete_group($group_key, $site_id_filter = 'all')
{
    if (!cbdc_wcp_group_is_deletable($group_key)) {
        return 0;
    }

    $deleted = 0;
    $budget = cbdc_wc_delete_budget();

    foreach (cbdc_wc_target_site_ids($site_id_filter) as $site_id) {
        if ($deleted >= $budget) {
            break;
        }

        $switched = cbdc_wc_switch($site_id);

        $deleted += cbdc_wc_run_batched(
            static function ($take) use ($group_key) {
                return array_column(cbdc_wcp_fetch_page($group_key, get_current_blog_id(), $take, 0, 'id', 'asc', ''), 'id');
            },
            static function ($ids) use ($group_key) {
                return cbdc_wcp_delete_ids($group_key, $ids);
            },
            CBDC_WCP_DELETE_BATCH,
            $budget - $deleted
        );

        cbdc_wc_restore($switched);
    }

    if ($deleted > 0) {
        cbdc_flush_wc_cache();
        cbdc_wc_log(sprintf('deleted %d product entries for group %s', $deleted, $group_key));
    }

    return $deleted;
}

function cbdc_wcp_delete_items(array $items)
{
    $by_site = [];

    foreach ($items as $item) {
        if (!is_array($item) || empty($item['group'])) {
            continue;
        }

        if (!cbdc_wcp_group_is_deletable($item['group'])) {
            cbdc_wc_state('protected', (int) cbdc_wc_state('protected') + 1);
            continue;
        }

        $site_id = cbdc_wc_resolve_site_id(isset($item['site_id']) ? $item['site_id'] : 0);

        if ($site_id <= 0) {
            cbdc_wc_state('skipped', (int) cbdc_wc_state('skipped') + 1);
            continue;
        }

        $by_site[$site_id][(string) $item['group']][] = (int) (isset($item['id']) ? $item['id'] : 0);
    }

    $deleted = 0;

    foreach ($by_site as $site_id => $groups) {
        $switched = cbdc_wc_switch($site_id);

        foreach ($groups as $group_key => $ids) {
            $deleted += cbdc_wcp_delete_ids($group_key, $ids);
        }

        cbdc_wc_restore($switched);
    }

    if ($deleted > 0) {
        cbdc_flush_wc_cache();
    }

    return $deleted;
}

function cbdc_wcp_preview_target($row)
{
    if (!is_array($row) || empty($row['kind'])) {
        return null;
    }

    $map = [
        'post' => 'wcp_post',
        'product' => 'wcp_post',
        'relationship' => 'wcp_rel',
        'comment' => 'wcp_comment',
        'term' => 'wcp_term',
        'row' => 'wcp_row',
        'attribute' => 'wcp_row',
        'meta' => 'wcp_meta',
    ];

    if (!isset($map[$row['kind']])) {
        return null;
    }

    $entity = $map[$row['kind']];
    $key = 'wcp_row' === $entity ? (string) $row['group'] : (string) $row['name'];

    if ('' === $key) {
        $key = sprintf('#%d', (int) $row['id']);
    }

    return ['entity' => $entity, 'key' => $key, 'id' => abs((int) $row['id'])];
}

function cbdc_wcp_preview_post_types()
{
    return (array) apply_filters('cbdc_wcp_preview_post_types', ['product', 'product_variation', 'revision']);
}

function cbdc_wcp_preview_post($id)
{
    global $wpdb;

    $rows = (array) $wpdb->get_results(
        $wpdb->prepare(
            'SELECT ID, post_author, post_title, post_excerpt, post_status, post_type, post_parent, post_date_gmt, post_modified_gmt, post_content FROM ' .
                $wpdb->posts .
                ' WHERE ID = %d',
            (int) $id
        ), // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        ARRAY_A
    );

    if (empty($rows)) {
        return false;
    }

    $row = $rows[0];

    if (!in_array((string) $row['post_type'], cbdc_wcp_preview_post_types(), true)) {
        return false;
    }

    return $row;
}

function cbdc_wcp_preview_comment($id)
{
    global $wpdb;

    $rows = (array) $wpdb->get_results(
        $wpdb->prepare(
            'SELECT comment_ID, comment_post_ID, comment_author, comment_author_email, comment_date_gmt, comment_approved, comment_type, comment_content FROM ' .
                $wpdb->comments .
                ' WHERE comment_ID = %d',
            (int) $id
        ), // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        ARRAY_A
    );

    if (empty($rows)) {
        return false;
    }

    $on_product = 'product' === (string) $wpdb->get_var($wpdb->prepare('SELECT post_type FROM ' . $wpdb->posts . ' WHERE ID = %d', (int) $rows[0]['comment_post_ID'])); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

    if ('review' !== (string) $rows[0]['comment_type'] && !$on_product) {
        return false;
    }

    return $rows[0];
}

function cbdc_wcp_preview_term($id)
{
    global $wpdb;

    $rows = (array) $wpdb->get_results(
        $wpdb->prepare(
            'SELECT t.term_id, t.name, t.slug, tt.taxonomy, tt.description, tt.count FROM ' .
                $wpdb->terms .
                ' t INNER JOIN ' .
                $wpdb->term_taxonomy .
                ' tt ON tt.term_id = t.term_id WHERE t.term_id = %d',
            (int) $id
        ), // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        ARRAY_A
    );

    $out = [];

    foreach ($rows as $row) {
        if (0 === strpos((string) $row['taxonomy'], 'pa_')) {
            $out[] = $row;
        }
    }

    if (empty($out)) {
        return false;
    }

    return 1 === count($out) ? $out[0] : $out;
}

function cbdc_wcp_preview_row($group_key, $id)
{
    $group = cbdc_wcp_group($group_key);

    if (!$group || empty($group['table']) || empty($group['id_column']) || !cbdc_wc_table_exists($group['table'])) {
        return false;
    }

    $column = preg_replace('/[^A-Za-z0-9_]/', '', (string) $group['id_column']);

    if ($column !== (string) $group['id_column']) {
        return false;
    }

    global $wpdb;

    $table = cbdc_wc_quote_table(cbdc_wc_table($group['table']));
    $rows = (array) $wpdb->get_results(
        $wpdb->prepare('SELECT * FROM ' . $table . ' WHERE `' . $column . '` = %d LIMIT %d', (int) $id, (int) CBDC_WCP_PREVIEW_ROWS), // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        ARRAY_A
    );

    if (empty($rows)) {
        return false;
    }

    return 1 === count($rows) ? $rows[0] : $rows;
}

function cbdc_wcp_preview_resolve_value($value, $entity, $key, $id)
{
    if ('wcp_post' === $entity) {
        return cbdc_wcp_preview_post($id);
    }

    if ('wcp_comment' === $entity) {
        return cbdc_wcp_preview_comment($id);
    }

    if ('wcp_term' === $entity) {
        return cbdc_wcp_preview_term($id);
    }

    if ('wcp_rel' === $entity) {
        return cbdc_wcp_preview_relationships($id);
    }

    if ('wcp_meta' === $entity) {
        return cbdc_wcp_preview_meta($id);
    }

    if ('wcp_row' === $entity) {
        return cbdc_wcp_preview_row($key, $id);
    }

    return $value;
}
add_filter('cbdc_preview_resolve_value', 'cbdc_wcp_preview_resolve_value', 10, 4);

function cbdc_wcp_tab_counts($site_id_filter = 'all', $search = '')
{
    $counts = [];

    foreach (cbdc_wcp_group_keys() as $group_key) {
        $counts[$group_key] = 0;
    }

    $counts['all'] = 0;

    foreach (cbdc_wc_store_site_ids($site_id_filter) as $site_id) {
        foreach (cbdc_wcp_group_keys() as $group_key) {
            $counts[$group_key] += cbdc_wcp_count_group($group_key, $site_id, $search);
        }
    }

    foreach (cbdc_wcp_group_keys() as $group_key) {
        $counts['all'] += $counts[$group_key];
    }

    return $counts;
}

function cbdc_wcp_cleanup_summary($site_id_filter = 'all')
{
    $count = 0;
    $bytes = 0;

    foreach (cbdc_wc_store_site_ids($site_id_filter) as $site_id) {
        foreach (cbdc_wcp_summary_groups() as $group_key) {
            $count += cbdc_wcp_count_group($group_key, $site_id, '');
            $bytes += cbdc_wcp_bytes_group($group_key, $site_id);
        }
    }

    return ['count' => $count, 'bytes' => $bytes];
}

function cbdc_get_wc_products_summary()
{
    $summary = cbdc_wcp_cleanup_summary('all');
    $counts = cbdc_wcp_tab_counts('all', '');

    return [
        'total' => (int) $counts['all'],
        'count' => (int) $summary['count'],
        'bytes' => (int) $summary['bytes'],
        'orphan_variations' => (int) $counts['variations_orphan'],
        'trashed' => (int) $counts['trashed'],
    ];
}

trait CBDC_Admin_WC_Products
{
    protected function get_wc_products_tab_counts($site_id_filter = 'all', $search = '')
    {
        return cbdc_wcp_tab_counts($site_id_filter, $search);
    }

    protected function resolve_wc_products_filter($filter)
    {
        $filter = sanitize_key((string) $filter);
        $allowed = array_merge(['all'], cbdc_wcp_group_keys());

        return in_array($filter, $allowed, true) ? $filter : 'all';
    }

    protected function get_wc_products_page_rows($site_ids, $filter, $search, $orderby, $order, $offset, $per_page)
    {
        $groups = 'all' === $filter ? cbdc_wcp_group_keys() : [$filter];
        $rows = [];
        $remaining = $offset;

        foreach ($site_ids as $site_id) {
            foreach ($groups as $group_key) {
                if (count($rows) >= $per_page) {
                    break 2;
                }

                $count = cbdc_wcp_count_group($group_key, $site_id, $search);

                if ($count <= 0) {
                    continue;
                }

                if ($remaining >= $count) {
                    $remaining -= $count;
                    continue;
                }

                $need = $per_page - count($rows);

                foreach (cbdc_wcp_fetch_page($group_key, $site_id, $need, $remaining, $orderby, $order, $search) as $row) {
                    $rows[] = $row;
                }

                $remaining = 0;
            }
        }

        return $rows;
    }

    protected function get_wc_products_site_filter_options()
    {
        if (!is_multisite()) {
            return [];
        }

        $options = [];

        foreach (cbdc_wc_store_site_ids('all') as $site_id) {
            $options[(int) $site_id] = sprintf(
                /* translators: %d: site ID in the network. */
                __('Site %d', 'codingbunny-database-cleaner'),
                (int) $site_id
            );
        }

        return $options;
    }

    public function render_wc_products_page($orderby = '', $order = '', $paged = 1, $status = '')
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Access denied.', 'codingbunny-database-cleaner'));
        }

        echo '<div class="cbdc-wc-products-screen">';

        if (!cbdc_wcp_available()) {
            $this->render_wc_products_missing_notice();
            echo '</div>';

            return;
        }

        $filter = $this->resolve_wc_products_filter($status);
        $orderby = in_array($orderby, ['name', 'size', 'date'], true) ? $orderby : 'size';
        $order = 'asc' === strtolower((string) $order) ? 'asc' : 'desc';
        $paged = max(1, (int) $paged);
        $per_page = max(1, (int) apply_filters('cbdc_wcp_per_page', CBDC_WCP_PER_PAGE_DEFAULT));

        // phpcs:disable WordPress.Security.NonceVerification.Recommended
        $site_id_filter = isset($_GET['cbdc_site_id']) ? sanitize_text_field(wp_unslash($_GET['cbdc_site_id'])) : 'all';
        $search = isset($_GET['cbdc_search']) ? sanitize_text_field(wp_unslash($_GET['cbdc_search'])) : '';
        // phpcs:enable WordPress.Security.NonceVerification.Recommended

        $site_opts = $this->get_wc_products_site_filter_options();

        if ('all' !== $site_id_filter) {
            $candidate = absint($site_id_filter);
            $site_id_filter = $candidate > 0 && isset($site_opts[$candidate]) ? (string) $candidate : 'all';
        }

        $counts = $this->get_wc_products_tab_counts($site_id_filter, $search);
        $total = 'all' === $filter ? (int) $counts['all'] : (int) ($counts[$filter] ?? 0);
        $pages = max(1, (int) ceil($total / $per_page));
        $paged = min($paged, $pages);
        $offset = ($paged - 1) * $per_page;

        $site_ids = cbdc_wc_store_site_ids($site_id_filter);
        $rows = $this->get_wc_products_page_rows($site_ids, $filter, $search, $orderby, $order, $offset, $per_page);

        $this->enqueue_wc_products_inline_script();
        $this->print_wc_products_about();
        cbdc_wc_render_residue_notice();
        $this->render_tab_summary_notice('wc-products');

        $this->print_wc_products_toolbar($counts, $filter, $orderby, $order, $search, $site_opts, $site_id_filter);
        $this->print_wc_products_actions($counts, $filter);
        $this->print_wc_products_table($rows, $orderby, $order, $filter);
        $this->print_pagination($paged, $pages, 'wc-products', $orderby, $order, $filter);
        $this->print_wc_products_hidden_forms();

        echo '</div>';
    }

    protected function print_wc_products_about()
    {
        echo '<details class="cbdc-info">';
        echo '<summary class="cbdc-info__summary">';
        echo esc_html__('About WooCommerce Products', 'codingbunny-database-cleaner');
        echo '</summary>';
        echo '<div class="cbdc-info__content">';
        echo '<h4>' . esc_html__('What are product leftovers?', 'codingbunny-database-cleaner') . '</h4>';
        echo '<p>' .
            esc_html__(
                'When products are deleted, imported, or edited many times, WooCommerce can leave records behind: variations whose parent is gone, meta data of deleted products, and attribute terms nothing uses. Product reviews, including spam, trashed and orphaned ones, are managed in the Comments tab together with every other comment.',
                'codingbunny-database-cleaner'
            ) .
            '</p>';
        echo '<h4>' . esc_html__('Groups in this tab', 'codingbunny-database-cleaner') . '</h4>';
        echo '<ul style="list-style:disc;padding-left:1.5em;">';
        echo '<li><strong>' . esc_html__('Trashed products', 'codingbunny-database-cleaner') . '</strong> — ' . esc_html__('products and variations moved to the trash.', 'codingbunny-database-cleaner') . '</li>';
        echo '<li><strong>' . esc_html__('Auto-draft products', 'codingbunny-database-cleaner') . '</strong> — ' . esc_html__('empty drafts created automatically by the product editor and never saved.', 'codingbunny-database-cleaner') . '</li>';
        echo '<li><strong>' . esc_html__('Product revisions', 'codingbunny-database-cleaner') . '</strong> — ' . esc_html__('older versions of products saved by the editor.', 'codingbunny-database-cleaner') . '</li>';
        echo '<li><strong>' . esc_html__('Orphaned product variations', 'codingbunny-database-cleaner') . '</strong> — ' . esc_html__('variations whose parent product has been deleted. They can never be shown or bought again.', 'codingbunny-database-cleaner') . '</li>';
        echo '<li><strong>' . esc_html__('Unused product attributes', 'codingbunny-database-cleaner') . '</strong> — ' . esc_html__('values of global attributes, such as a colour or a size, that are not assigned to any product, and global attributes that have no values at all.', 'codingbunny-database-cleaner') . '</li>';
        echo '<li><strong>' . esc_html__('Orphaned product terms', 'codingbunny-database-cleaner') . '</strong> — ' . esc_html__('categories, tags, attributes and product types still assigned to products that no longer exist. Product taxonomies are managed only in this tab and are left out of the Term Relationships tab.', 'codingbunny-database-cleaner') . '</li>';
        echo '<li><strong>' . esc_html__('Orphaned product meta', 'codingbunny-database-cleaner') . '</strong> — ' . esc_html__('meta data of products that no longer exist. It is managed only in this tab and is left out of the Post Meta tab.', 'codingbunny-database-cleaner') . '</li>';
        echo '<li><strong>' . esc_html__('Products with missing data', 'codingbunny-database-cleaner') . '</strong> — ' . esc_html__('products without a title, simple products without a price and variable products without variations. They are real products, so they are listed for you to review and are never removed automatically; a variable product is deleted together with its variations.', 'codingbunny-database-cleaner') . '</li>';
        echo '</ul>';
        echo '<h4>' . esc_html__('How does this affect your database?', 'codingbunny-database-cleaner') . '</h4>';
        echo '<p>' .
            esc_html__(
                'Leftovers make the product tables larger and slow down the lookups WooCommerce runs on the shop and in the admin. Each entry is checked again right before it is deleted, so a product, a review or a term that is still in use is never removed.',
                'codingbunny-database-cleaner'
            ) .
            '</p>';
        echo '</div>';
        echo '</details>';
    }

    protected function render_wc_products_missing_notice()
    {
        echo '<div class="cbdc-ai-insight cbdc-ai-insight--info">';
        echo '<span class="cbdc-ai-insight__icon dashicons dashicons-info" aria-hidden="true"></span>';
        echo '<p class="cbdc-ai-insight__text">' . esc_html__('No WooCommerce data was found on this site, so there is nothing to clean up here.', 'codingbunny-database-cleaner') . '</p>';
        echo '</div>';
    }

    protected function print_wc_products_toolbar($counts, $filter, $orderby, $order, $search, $site_opts, $site_id_filter)
    {
        $redirect_base = add_query_arg(
            array_filter([
                'page' => 'codingbunny-database-cleaner',
                'tab' => 'wc-products',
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
                'tab' => 'wc-products',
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
        echo '<span>' . esc_html__('Filter entries', 'codingbunny-database-cleaner') . '</span>';
        echo '<select id="cbdc-as-status-filter" data-redirect-base="' . esc_attr($redirect_base) . '">';
        echo '<option value="all"' . selected($filter, 'all', false) . '>' . esc_html__('All', 'codingbunny-database-cleaner') . ' (' . esc_html(number_format_i18n((int) $counts['all'])) . ')</option>';

        foreach (cbdc_wcp_groups() as $group_key => $group) {
            printf(
                '<option value="%1$s"%2$s>%3$s (%4$s)</option>',
                esc_attr($group_key),
                selected($filter, $group_key, false),
                esc_html($group['label']),
                esc_html(number_format_i18n((int) ($counts[$group_key] ?? 0)))
            );
        }

        echo '</select>';
        echo '</label>';

        echo '<label class="cbdc-toolbar-label" style="display:flex;flex-direction:column;gap:4px;">';
        echo '<span>' . esc_html__('Search', 'codingbunny-database-cleaner') . '</span>';
        echo '<input type="search" id="cbdc-search-input" class="cbdc-search-input" value="' . esc_attr($search) . '" placeholder="' . esc_attr__('Search by name…', 'codingbunny-database-cleaner') . '" autocomplete="off" />';
        echo '</label>';

        if (!empty($site_opts)) {
            echo '<label class="cbdc-toolbar-label" style="display:flex;flex-direction:column;gap:4px;">';
            echo '<span>' . esc_html__('Filter by site:', 'codingbunny-database-cleaner') . '</span>';
            echo '<select id="cbdc-site-filter-wc-products" data-cbdc-redirect-base="' . esc_attr($site_redirect_base) . '">';
            echo '<option value="all"' . selected($site_id_filter, 'all', false) . '>' . esc_html__('All sites', 'codingbunny-database-cleaner') . '</option>';

            foreach ($site_opts as $sid => $label) {
                echo '<option value="' . esc_attr((string) $sid) . '"' . selected((string) $site_id_filter, (string) $sid, false) . '>' . esc_html($label) . '</option>';
            }

            echo '</select>';
            echo '</label>';
        }

        if (function_exists('cbdc_auto_clean_render_select')) {
            echo '<div style="display:flex;flex-direction:row;gap:16px;margin-left:auto;">';
            echo '<label class="cbdc-toolbar-label" style="display:flex;flex-direction:column;gap:4px;">';
            echo '<span title="' . esc_attr__('Deletes trashed products, auto-drafts, revisions and product leftovers. Products with missing data are never removed automatically.', 'codingbunny-database-cleaner') . '">' .
                esc_html__('Auto Clean', 'codingbunny-database-cleaner') .
                '</span>';
            cbdc_auto_clean_render_select('wc-products');
            echo '</label>';
            echo '</div>';
        }

        echo '</div>';
    }

    protected function print_wc_products_actions($counts, $filter)
    {
        $post_url = esc_url($this->get_wc_products_admin_post_url());

        echo '<div class="cbdc-actions-group" style="display:flex;gap:8px;flex-wrap:wrap;margin:12px 0;">';

        printf(
            '<button type="submit" id="cbdc-bulk-delete-selected-wc-products" form="cbdc-form-wc-products-bulk" name="cbdc-bulk-action" value="delete_selected" formaction="%1$s" class="button button-small button-link-delete" disabled data-cbdc-confirm="%2$s"><span class="dashicons dashicons-trash" aria-hidden="true"></span> %3$s<span id="cbdc-bulk-selected-wc-products-count" class="cbdc-bulk-selected-count" style="display:none;margin-left:6px;"></span></button>',
            $post_url,
            esc_attr__('Delete the selected entries? This cannot be undone.', 'codingbunny-database-cleaner'),
            esc_html__('Delete selected', 'codingbunny-database-cleaner')
        );

        foreach (cbdc_wcp_deletable_groups() as $group_key) {
            $group = cbdc_wcp_group($group_key);
            $count = (int) ($counts[$group_key] ?? 0);

            if (!$group || ($count <= 0 && $filter !== $group_key)) {
                continue;
            }

            printf(
                '<button type="submit" form="cbdc-form-wc-products-bulk" name="cbdc-bulk-action" value="%1$s" formaction="%2$s" class="button button-small button-link-delete"%3$s%4$s><span class="dashicons dashicons-trash" aria-hidden="true"></span> %5$s</button>',
                esc_attr('delete_group_' . $group_key),
                $post_url,
                $count > 0 ? '' : ' disabled',
                $count > 0 ? ' data-cbdc-confirm="' . esc_attr(sprintf(
                    /* translators: %s: name of the group being cleared. */
                    __('Delete everything in "%s"? This cannot be undone.', 'codingbunny-database-cleaner'),
                    $group['label']
                )) . '"' : '',
                esc_html(sprintf(
                    /* translators: 1: group label, 2: number of entries. */
                    __('Delete %1$s (%2$s)', 'codingbunny-database-cleaner'),
                    cbdc_wc_button_label($group['label']),
                    number_format_i18n($count)
                ))
            );
        }

        echo '</div>';
    }

    protected function print_wc_products_table($rows, $orderby, $order, $filter)
    {
        $groups = cbdc_wcp_groups();

        echo '<table class="widefat cbdc-table"><thead><tr>';
        $this->print_bulk_checkbox_column_header('cbdc-bulk-check-all-wc-products');
        $this->print_sortable_header('name', __('Name', 'codingbunny-database-cleaner'), $orderby, $order, 'wc-products', $filter);
        echo '<th>' . esc_html__('Group', 'codingbunny-database-cleaner') . '</th>';
        $this->print_sortable_header('size', __('Size', 'codingbunny-database-cleaner'), $orderby, $order, 'wc-products', $filter);
        $this->print_sortable_header('date', __('Date', 'codingbunny-database-cleaner'), $orderby, $order, 'wc-products', $filter);

        if (is_multisite()) {
            echo '<th>' . esc_html__('Site', 'codingbunny-database-cleaner') . '</th>';
        }

        echo '<th>' . esc_html__('Actions', 'codingbunny-database-cleaner') . '</th>';
        echo '</tr></thead><tbody>';

        if (empty($rows)) {
            $colspan = is_multisite() ? 7 : 6;
            echo '<tr><td colspan="' . (int) $colspan . '">' . esc_html__('Nothing to clean up here.', 'codingbunny-database-cleaner') . '</td></tr>';
        }

        foreach ($rows as $row) {
            $group = isset($groups[$row['group']]) ? $groups[$row['group']] : null;
            $deletable = cbdc_wcp_group_is_deletable($row['group']);
            $value = $row['site_id'] . '|' . $row['group'] . '|' . $row['id'];
            $name = '' !== $row['name'] ? $row['name'] : sprintf('#%d', (int) $row['id']);

            echo '<tr>';

            echo '<td style="text-align:center;">';

            if ($deletable) {
                printf(
                    '<input type="checkbox" class="cbdc-bulk-check-item-wc-products" name="items[]" value="%s" form="cbdc-form-wc-products-bulk" aria-label="%s" />',
                    esc_attr($value),
                    esc_attr__('Select entry', 'codingbunny-database-cleaner')
                );
            }

            echo '</td>';

            echo '<td class="cbdc-mono">';
            $this->print_wc_products_name_cell($row, $name);
            echo '</td>';
            echo '<td>' . esc_html($group ? $group['label'] : $row['group']) . '</td>';
            echo '<td>' . esc_html($row['size_bytes'] > 0 ? cbdc_format_size($row['size_bytes']) : '—') . '</td>';
            echo '<td>' . esc_html('' !== $row['date'] ? cbdc_wc_format_date($row['date']) : '—') . '</td>';

            if (is_multisite()) {
                echo '<td>' . esc_html(number_format_i18n((int) $row['site_id'])) . '</td>';
            }

            echo '<td><div class="cbdc-actions-group">';

            if ($deletable) {
                printf(
                    '<button type="submit" form="cbdc-form-wc-products-single" formaction="%1$s" name="item" value="%2$s" class="button button-small button-link-delete" data-cbdc-confirm="%3$s"><span class="dashicons dashicons-trash" aria-hidden="true"></span> %4$s</button>',
                    esc_url($this->get_wc_products_admin_post_url('cbdc_delete_wc_product_single')),
                    esc_attr($value),
                    esc_attr__('Delete this entry? This cannot be undone.', 'codingbunny-database-cleaner'),
                    esc_html__('Delete', 'codingbunny-database-cleaner')
                );
            } else {
                echo '<span class="cbdc-origin-text">' . esc_html__('Kept', 'codingbunny-database-cleaner') . '</span>';
            }

            echo '</div></td>';
            echo '</tr>';
        }

        echo '</tbody></table>';
    }

    protected function print_wc_products_name_cell($row, $name)
    {
        $label = $this->shorten_wc_products_name($name);
        $preview = cbdc_wcp_preview_target($row);

        if (null === $preview) {
            echo esc_html($label);

            return;
        }

        printf(
            '<a href="#" class="cbdc-preview-trigger" data-entity="%1$s" data-key="%2$s" data-id="%3$s" data-site-id="%4$s" title="%5$s">%6$s</a>',
            esc_attr($preview['entity']),
            esc_attr($preview['key']),
            esc_attr((string) $preview['id']),
            esc_attr((string) $row['site_id']),
            esc_attr__('Show the stored record', 'codingbunny-database-cleaner'),
            esc_html($label)
        );
    }

    protected function shorten_wc_products_name($name)
    {
        $name = (string) $name;

        if (mb_strlen($name) <= 64) {
            return $name;
        }

        return mb_substr($name, 0, 61) . '…';
    }

    protected function get_wc_products_admin_post_url($action = 'cbdc_delete_wc_products_bulk')
    {
        return add_query_arg('action', sanitize_key($action), admin_url('admin-post.php'));
    }

    protected function print_wc_products_hidden_forms()
    {
        $post_url = esc_url($this->get_wc_products_admin_post_url());

        echo '<form method="post" action="' . $post_url . '" id="cbdc-form-wc-products-bulk" style="display:none;">'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
        echo '<input type="hidden" name="action" value="cbdc_delete_wc_products_bulk" />';
        wp_nonce_field('cbdc_delete_wc_products_bulk', 'cbdc_nonce_bulk');
        echo '</form>';

        echo '<form method="post" action="' . $post_url . '" id="cbdc-form-wc-products-single" style="display:none;">'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
        wp_nonce_field('cbdc_delete_wc_product_single', 'cbdc_nonce');
        echo '</form>';
    }

    protected function enqueue_wc_products_inline_script()
    {
        if (wp_script_is('cbdc-wc-products-screen', 'enqueued')) {
            return;
        }

        wp_register_script('cbdc-wc-products-screen', false, [], CBDC_PLUGIN_VERSION, true);
        wp_enqueue_script('cbdc-wc-products-screen');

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
        var screen = document.querySelector(".cbdc-wc-products-screen");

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

        var checkAll = document.getElementById("cbdc-bulk-check-all-wc-products");
        var deleteButton = document.getElementById("cbdc-bulk-delete-selected-wc-products");
        var counter = document.getElementById("cbdc-bulk-selected-wc-products-count");

        function items() {
            return document.querySelectorAll(".cbdc-bulk-check-item-wc-products");
        }

        function refresh() {
            var list = items();
            var selected = 0;
            var i;

            for (i = 0; i < list.length; i++) {
                if (list[i].checked) {
                    selected++;
                }
            }

            if (deleteButton) {
                deleteButton.disabled = 0 === selected;
            }

            if (counter) {
                counter.textContent = selected > 0 ? "(" + selected + ")" : "";
                counter.style.display = selected > 0 ? "" : "none";
            }

            if (checkAll) {
                checkAll.checked = list.length > 0 && selected === list.length;
                checkAll.indeterminate = selected > 0 && selected < list.length;
            }
        }

        if (checkAll) {
            checkAll.addEventListener("change", function () {
                var list = items();
                var i;

                for (i = 0; i < list.length; i++) {
                    list[i].checked = checkAll.checked;
                }

                refresh();
            });
        }

        screen.addEventListener("change", function (event) {
            if (event.target && event.target.classList && event.target.classList.contains("cbdc-bulk-check-item-wc-products")) {
                refresh();
            }
        });

        refresh();

        var siteFilter = document.getElementById("cbdc-site-filter-wc-products");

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

        wp_add_inline_script('cbdc-wc-products-screen', $script);
    }

    protected function parse_wc_products_items(array $raw)
    {
        $items = [];

        foreach ($raw as $value) {
            $parts = explode('|', (string) $value, 3);

            if (count($parts) < 3) {
                continue;
            }

            $items[] = [
                'site_id' => absint($parts[0]),
                'group' => sanitize_key($parts[1]),
                'id' => (int) $parts[2],
            ];
        }

        return $items;
    }

    protected function redirect_wc_products_result($notice)
    {
        $args = ['page' => 'codingbunny-database-cleaner', 'tab' => 'wc-products'];

        if ('' !== $notice) {
            $args['cbdc_notice'] = $notice;
        }

        $skipped = (int) cbdc_wc_state('protected') + (int) cbdc_wc_state('skipped');

        if ($skipped > 0) {
            $args['cbdc_wc_skipped'] = $skipped;
        }

        wp_safe_redirect(add_query_arg($args, admin_url('admin.php')));
        exit();
    }

    public function handle_delete_wc_products_bulk()
    {
        if (!current_user_can(cbdc_wc_capability())) {
            wp_die(esc_html__('Access denied.', 'codingbunny-database-cleaner'));
        }

        check_admin_referer('cbdc_delete_wc_products_bulk', 'cbdc_nonce_bulk');

        cbdc_wc_reset_state();

        $bulk_action = isset($_POST['cbdc-bulk-action']) ? sanitize_text_field(wp_unslash($_POST['cbdc-bulk-action'])) : 'delete_selected';

        if (0 === strpos($bulk_action, 'delete_group_')) {
            $group_key = substr($bulk_action, strlen('delete_group_'));
            $deleted = cbdc_wcp_delete_group($group_key, 'all');
            $this->flush_all_caches();

            $this->redirect_wc_products_result($deleted > 0 ? 'wc_products_deleted' : 'nothing_to_delete');
        }

        if ('delete_selected' !== $bulk_action) {
            $this->redirect_wc_products_result('invalid_request');
        }

        $items = $this->parse_wc_products_items($this->sanitize_items_post());

        if (empty($items)) {
            $this->redirect_wc_products_result('invalid_request');
        }

        $deleted = cbdc_wcp_delete_items($items);
        $this->flush_all_caches();

        $this->redirect_wc_products_result($deleted > 0 ? 'wc_products_deleted' : 'nothing_to_delete');
    }

    public function handle_delete_wc_product_single()
    {
        if (!current_user_can(cbdc_wc_capability())) {
            wp_die(esc_html__('Access denied.', 'codingbunny-database-cleaner'));
        }

        check_admin_referer('cbdc_delete_wc_product_single', 'cbdc_nonce');

        cbdc_wc_reset_state();

        $raw = isset($_POST['item']) ? sanitize_text_field(wp_unslash($_POST['item'])) : '';
        $items = $this->parse_wc_products_items([$raw]);

        if (empty($items)) {
            $this->redirect_wc_products_result('invalid_request');
        }

        $deleted = cbdc_wcp_delete_items($items);
        $this->flush_all_caches();

        $this->redirect_wc_products_result($deleted > 0 ? 'wc_products_deleted' : 'nothing_to_delete');
    }
}