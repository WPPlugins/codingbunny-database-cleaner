<?php
if (!defined('ABSPATH')) {
    exit();
}

defined('CBDC_PT_CACHE_TTL') || define('CBDC_PT_CACHE_TTL', 10 * MINUTE_IN_SECONDS);
defined('CBDC_PT_DELETE_BATCH') || define('CBDC_PT_DELETE_BATCH', 200);
defined('CBDC_PT_BATCH_DELAY') || define('CBDC_PT_BATCH_DELAY', 0);
defined('CBDC_PT_MAX_DELETES_PER_OPERATION') || define('CBDC_PT_MAX_DELETES_PER_OPERATION', 10000);
defined('CBDC_ENABLE_DB_OPERATIONS_LOG') || define('CBDC_ENABLE_DB_OPERATIONS_LOG', false);
defined('CBDC_MULTISITE_MAX_SITES') || define('CBDC_MULTISITE_MAX_SITES', 200);
defined('CBDC_PT_CACHE_KEY_PREFIX') || define('CBDC_PT_CACHE_KEY_PREFIX', 'cbdc_posttypes_');
defined('CBDC_PT_PER_PAGE_DEFAULT') || define('CBDC_PT_PER_PAGE_DEFAULT', 50);

function cbdc_posttypes_cache_key()
{
    $version = function_exists('cbdc_get_patterns_version') ? (string) cbdc_get_patterns_version() : '0';
    return CBDC_PT_CACHE_KEY_PREFIX . md5($version);
}

function cbdc_posttypes_cache_get($suffix)
{
    $key = cbdc_posttypes_cache_key() . '_' . sanitize_key((string) $suffix);
    $data = wp_cache_get($key, 'cbdc');
    return false !== $data ? $data : false;
}

function cbdc_posttypes_cache_set($suffix, $data)
{
    $key = cbdc_posttypes_cache_key() . '_' . sanitize_key((string) $suffix);
    wp_cache_set($key, $data, 'cbdc', CBDC_PT_CACHE_TTL);
}

function cbdc_flush_posttypes_cache()
{
    wp_cache_delete(cbdc_posttypes_cache_key() . '_rows', 'cbdc');
    wp_cache_flush_group('cbdc');
}

function cbdc_get_posttypes_site_ids()
{
    $cached = cbdc_posttypes_cache_get('site_ids');
    if (false !== $cached && is_array($cached)) {
        return $cached;
    }

    $site_ids = is_multisite() ? get_sites(['fields' => 'ids', 'number' => CBDC_MULTISITE_MAX_SITES]) : [get_current_blog_id()];

    $site_ids = array_values(
        array_filter(array_map('intval', (array) $site_ids), static function ($id) {
            return $id > 0;
        })
    );

    cbdc_posttypes_cache_set('site_ids', $site_ids);
    return $site_ids;
}

function cbdc_posttypes_switch($site_id)
{
    if (is_multisite()) {
        switch_to_blog((int) $site_id);
    }
}

function cbdc_posttypes_restore()
{
    if (is_multisite()) {
        restore_current_blog();
    }
}

function cbdc_build_posttypes_data($search = '')
{
    global $wpdb;

    $search = sanitize_text_field((string) $search);
    $excluded_statuses = ['auto-draft', 'inherit'];
    $excl_in = implode(', ', array_fill(0, count($excluded_statuses), '%s'));

    $excl_discovery = ['auto-draft'];
    $excl_in_discovery = implode(', ', array_fill(0, count($excl_discovery), '%s'));

    $info = [];
    $revisions = 0;
    $revisions_size = 0;
    $auto_drafts = 0;
    $auto_drafts_size = 0;
    $trashed = 0;
    $trashed_size = 0;

    foreach (cbdc_get_posttypes_site_ids() as $site_id) {
        cbdc_posttypes_switch($site_id);

        $post_types = get_post_types([], 'objects');
        $registered_slugs = array_keys((array) $post_types);

        foreach ((array) $post_types as $slug => $obj) {
            if ('' !== $search && false === mb_stripos((string) $slug, $search, 0, 'UTF-8')) {
                continue;
            }

            $built_in = (bool) $obj->_builtin;

            $excluded_for_type = 'attachment' === $slug ? ['auto-draft'] : $excluded_statuses;
            $excl_in_type = implode(', ', array_fill(0, count($excluded_for_type), '%s'));
            $total = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = %s AND post_status NOT IN ($excl_in_type)", array_merge([$slug], $excluded_for_type)));

            if ($built_in) {
                $origin = 'WordPress core';
                $installed = 1;
                $origins_matched = ['WordPress core'];
            } else {
                $det_all = function_exists('cbdc_guess_origin_details') ? cbdc_guess_origin_details($slug, 'posttype') : [];
                $origins_matched = isset($det_all['origins']) ? (array) $det_all['origins'] : [];

                if (function_exists('cbdc_filter_active_origins')) {
                    $origins_matched = cbdc_filter_active_origins($origins_matched, ['needle' => $slug, 'type' => 'posttype']);
                }

                $origin = !empty($origins_matched) ? (string) $origins_matched[0] : 'Unknown';
                $installed_any = false;
                foreach ($origins_matched as $om) {
                    if (function_exists('cbdc_is_origin_installed') && cbdc_is_origin_installed($om, ['needle' => $slug, 'type' => 'posttype', 'origins_matched' => $origins_matched])) {
                        $installed_any = true;
                        break;
                    }
                }
                $installed = $installed_any ? 1 : 0;
            }

            $info[] = [
                'slug' => $slug,
                'label' => (string) $obj->label,
                'public' => (bool) $obj->public,
                'show_ui' => (bool) $obj->show_ui,
                'built_in' => $built_in,
                'orphan' => false,
                'total' => $total,
                'origin' => $origin,
                'origins_matched' => $origins_matched,
                'installed' => $installed,
                'site_id' => $site_id,
            ];
        }

        $db_slugs = $wpdb->get_col($wpdb->prepare("SELECT DISTINCT post_type FROM {$wpdb->posts} WHERE post_type != '' AND post_status NOT IN ($excl_in_discovery)", $excl_discovery));

        foreach ((array) $db_slugs as $db_slug) {
            if (in_array($db_slug, $registered_slugs, true)) {
                continue;
            }
            if ('' !== $search && false === mb_stripos((string) $db_slug, $search, 0, 'UTF-8')) {
                continue;
            }

            $excluded_for_slug = 'attachment' === $db_slug ? ['auto-draft'] : $excluded_statuses;
            $excl_in_orphan = implode(', ', array_fill(0, count($excluded_for_slug), '%s'));
            $orphan_total = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = %s AND post_status NOT IN ($excl_in_orphan)", array_merge([$db_slug], $excluded_for_slug)));
            $det_all = function_exists('cbdc_guess_origin_details') ? cbdc_guess_origin_details($db_slug, 'posttype') : [];
            $origins_matched = isset($det_all['origins']) ? (array) $det_all['origins'] : [];

            if (function_exists('cbdc_filter_active_origins')) {
                $origins_matched = cbdc_filter_active_origins($origins_matched, ['needle' => $db_slug, 'type' => 'posttype']);
            }

            $origin = !empty($origins_matched) ? (string) $origins_matched[0] : 'Unknown';
            $installed_any = false;

            foreach ($origins_matched as $om) {
                if (function_exists('cbdc_is_origin_installed') && cbdc_is_origin_installed($om, ['needle' => $db_slug, 'type' => 'posttype', 'origins_matched' => $origins_matched])) {
                    $installed_any = true;
                    break;
                }
            }

            $info[] = [
                'slug' => $db_slug,
                'label' => $db_slug,
                'public' => false,
                'show_ui' => false,
                'built_in' => false,
                'orphan' => true,
                'total' => $orphan_total,
                'origin' => $origin,
                'origins_matched' => $origins_matched,
                'installed' => $installed_any ? 1 : 0,
                'site_id' => $site_id,
            ];
        }

        $revisions += (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'revision'");
        $revisions_size += (int) $wpdb->get_var("SELECT SUM(LENGTH(post_content) + LENGTH(post_title) + LENGTH(post_excerpt)) FROM {$wpdb->posts} WHERE post_type = 'revision'");
        $auto_drafts += (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_status = 'auto-draft'");
        $auto_drafts_size += (int) $wpdb->get_var("SELECT SUM(LENGTH(post_content) + LENGTH(post_title) + LENGTH(post_excerpt)) FROM {$wpdb->posts} WHERE post_status = 'auto-draft'");
        $trashed += (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_status = 'trash'");
        $trashed_size += (int) $wpdb->get_var("SELECT SUM(LENGTH(post_content) + LENGTH(post_title) + LENGTH(post_excerpt)) FROM {$wpdb->posts} WHERE post_status = 'trash'");

        cbdc_posttypes_restore();
    }

    $posts = 0;
    foreach ($info as $r) {
        if (isset($r['slug']) && 'revision' === $r['slug']) {
            continue;
        }
        $posts += isset($r['total']) ? (int) $r['total'] : 0;
    }

    return [
        'rows' => $info,
        'total' => count($info),
        'summary' => [
            'types' => count($info),
            'posts' => $posts,
            'revisions' => $revisions,
            'revisions_size' => $revisions_size,
            'auto_drafts' => $auto_drafts,
            'auto_drafts_size' => $auto_drafts_size,
            'trashed' => $trashed,
            'trashed_size' => $trashed_size,
        ],
    ];
}

function cbdc_get_posttypes_payload($search = '')
{
    $search = sanitize_text_field((string) $search);
    $suffix = '' === $search ? 'rows' : 'rows_' . md5($search);

    $cached = cbdc_posttypes_cache_get($suffix);
    if (false !== $cached && is_array($cached)) {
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

function cbdc_delete_posts_by_type_and_status($post_type, $status, $batch_size = 200, $site_id = null)
{
    global $wpdb;

    $post_type = sanitize_key($post_type);
    $status = sanitize_key($status);

    if ('' === $post_type || '' === $status) {
        return 0;
    }

    cbdc_posttypes_switch($site_id);

    $deleted = 0;
    $max = (int) apply_filters('cbdc_pt_max_deletes_per_operation', CBDC_PT_MAX_DELETES_PER_OPERATION);
    $batch = max(1, (int) apply_filters('cbdc_pt_delete_batch', $batch_size ?: CBDC_PT_DELETE_BATCH));
    $delay = (int) apply_filters('cbdc_pt_batch_delay', CBDC_PT_BATCH_DELAY);

    do {
        $ids = $wpdb->get_col($wpdb->prepare("SELECT ID FROM {$wpdb->posts} WHERE post_type = %s AND post_status = %s LIMIT %d", $post_type, $status, $batch));
        if (empty($ids)) {
            break;
        }
        foreach ((array) $ids as $id) {
            if (wp_delete_post((int) $id, true)) {
                $deleted++;
            }
            if ($max > 0 && $deleted >= $max) {
                break 2;
            }
        }
        if ($delay > 0) {
            sleep($delay);
        }
    } while (count($ids) === $batch);

    cbdc_posttypes_restore();

    if ($deleted > 0) {
        cbdc_flush_posttypes_cache();
    }

    return $deleted;
}

function cbdc_delete_all_posts_by_status($status, $batch_size = 200, $site_id = null)
{
    global $wpdb;

    $status = sanitize_key($status);
    if ('' === $status) {
        return 0;
    }

    cbdc_posttypes_switch($site_id);

    $deleted = 0;
    $max = (int) apply_filters('cbdc_pt_max_deletes_per_operation', CBDC_PT_MAX_DELETES_PER_OPERATION);
    $batch = max(1, (int) apply_filters('cbdc_pt_delete_batch', $batch_size ?: CBDC_PT_DELETE_BATCH));
    $delay = (int) apply_filters('cbdc_pt_batch_delay', CBDC_PT_BATCH_DELAY);

    do {
        $ids = $wpdb->get_col($wpdb->prepare("SELECT ID FROM {$wpdb->posts} WHERE post_status = %s LIMIT %d", $status, $batch));
        if (empty($ids)) {
            break;
        }
        foreach ((array) $ids as $id) {
            if (wp_delete_post((int) $id, true)) {
                $deleted++;
            }
            if ($max > 0 && $deleted >= $max) {
                break 2;
            }
        }
        if ($delay > 0) {
            sleep($delay);
        }
    } while (count($ids) === $batch);

    cbdc_posttypes_restore();

    if ($deleted > 0) {
        cbdc_flush_posttypes_cache();
    }

    return $deleted;
}

trait CBDC_Admin_Posttypes
{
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

    protected function is_posttype_row_deletable(array $row)
    {
        if (!empty($row['built_in'])) {
            return false;
        }

        $slug = isset($row['slug']) ? (string) $row['slug'] : '';
        if ('' !== $slug && cbdc_is_force_deletable($slug, 'posttype')) {
            return true;
        }

        return !empty($row['orphan']) || empty($row['installed']);
    }

    protected function get_posttypes_tab_counts(array $rows_all, $site_id_filter = 'all')
    {
        $cache_suffix = 'tabcounts_' . md5($site_id_filter);
        $cached = cbdc_posttypes_cache_get($cache_suffix);
        if (false !== $cached && is_array($cached)) {
            return $cached;
        }

        $counts = ['all' => 0, 'used' => 0, 'not-used' => 0, 'unknown' => 0];

        foreach ($rows_all as $row) {
            if ('all' !== $site_id_filter && (string) $row['site_id'] !== (string) $site_id_filter) {
                continue;
            }

            $origin = isset($row['origin']) ? (string) $row['origin'] : 'Unknown';
            $built_in = !empty($row['built_in']);
            $orphan = !empty($row['orphan']);
            $slug = isset($row['slug']) ? (string) $row['slug'] : '';
            $is_force = '' !== $slug && cbdc_is_force_deletable($slug, 'posttype');

            $counts['all']++;

            if ($built_in || (!empty($row['installed']) && !$orphan)) {
                $counts['used']++;
            } elseif (!$is_force) {
                if ($orphan || (empty($row['installed']) && 'Unknown' !== $origin)) {
                    $counts['not-used']++;
                }
                if ('Unknown' === $origin) {
                    $counts['unknown']++;
                }
            }
        }

        cbdc_posttypes_cache_set($cache_suffix, $counts);
        return $counts;
    }

    protected function get_unused_posttypes_count($site_id_filter = 'all')
    {
        $cached = cbdc_posttypes_cache_get('unused_count_' . md5($site_id_filter));
        if (false !== $cached) {
            return (int) $cached;
        }
        $count = count($this->collect_deletable_unused_posttypes($site_id_filter));
        cbdc_posttypes_cache_set('unused_count_' . md5($site_id_filter), $count);
        return $count;
    }

    protected function apply_posttypes_filter(array $rows_all, $filter, $site_id_filter = 'all')
    {
        $filtered = $rows_all;

        if ('all' !== $site_id_filter) {
            $filtered = array_values(
                array_filter($filtered, static function ($row) use ($site_id_filter) {
                    return (string) $row['site_id'] === (string) $site_id_filter;
                })
            );
        }

        switch ($filter) {
            case 'used':
                return array_values(
                    array_filter($filtered, static function ($r) {
                        return !empty($r['built_in']) || (!empty($r['installed']) && empty($r['orphan']));
                    })
                );

            case 'not-used':
                return array_values(
                    array_filter($filtered, static function ($r) {
                        $origin = isset($r['origin']) ? (string) $r['origin'] : 'Unknown';
                        $orphan = !empty($r['orphan']);
                        $slug = isset($r['slug']) ? (string) $r['slug'] : '';
                        if ('' !== $slug && cbdc_is_force_deletable($slug, 'posttype')) {
                            return false;
                        }
                        return empty($r['built_in']) && ($orphan || (empty($r['installed']) && 'Unknown' !== $origin));
                    })
                );

            case 'unknown':
                return array_values(
                    array_filter($filtered, static function ($r) {
                        $origin = isset($r['origin']) ? (string) $r['origin'] : 'Unknown';
                        return empty($r['built_in']) && 'Unknown' === $origin;
                    })
                );

            default:
                return array_values($filtered);
        }
    }

    protected function sort_posttypes(array $rows, $orderby, $order)
    {
        usort($rows, static function ($a, $b) use ($orderby, $order) {
            if (in_array($orderby, ['total', 'site_id'], true)) {
                $cmp = intval(isset($a[$orderby]) ? $a[$orderby] : 0) <=> intval(isset($b[$orderby]) ? $b[$orderby] : 0);
            } else {
                $cmp = strcasecmp((string) (isset($a[$orderby]) ? $a[$orderby] : ''), (string) (isset($b[$orderby]) ? $b[$orderby] : ''));
            }
            return 'asc' === $order ? $cmp : -$cmp;
        });
        return $rows;
    }

    protected function collect_deletable_unused_posttypes($site_id_filter = 'all')
    {
        $rows = [];
        foreach (cbdc_get_posttypes_info('') as $row) {
            if ('all' !== $site_id_filter && (string) $row['site_id'] !== (string) $site_id_filter) {
                continue;
            }
            $slug = isset($row['slug']) ? (string) $row['slug'] : '';
            if ('' !== $slug && cbdc_is_force_deletable($slug, 'posttype')) {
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
        $index = [];
        foreach ($items as $item) {
            $index[$item['slug'] . '_' . $item['site_id']] = true;
        }

        $allowed = [];
        foreach (cbdc_get_posttypes_info('') as $row) {
            $key = $row['slug'] . '_' . $row['site_id'];
            if (!isset($index[$key])) {
                continue;
            }
            if ($this->is_posttype_row_deletable($row)) {
                $allowed[] = ['slug' => $row['slug'], 'site_id' => $row['site_id']];
            }
        }
        return $allowed;
    }

    protected function find_posttype_row($slug, $site_id = null)
    {
        foreach (cbdc_get_posttypes_info('') as $row) {
            if ((string) $row['slug'] === (string) $slug && (is_null($site_id) || (string) $row['site_id'] === (string) $site_id)) {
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

        $options = [];
        foreach (get_sites(['fields' => 'ids', 'number' => 0]) as $site_id) {
            $site_id = (int) $site_id;
            $site_obj = get_site($site_id);
            $options[$site_id] = $site_obj ? sprintf('Site %d — %s', $site_id, $site_obj->blogname) : sprintf('Site %d', $site_id);
        }
        return $options;
    }

    protected function render_posttypes_page($orderby = '', $order = '', $paged = 0, $filter = '')
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Access denied.', 'codingbunny-database-cleaner'));
        }

        $sortable_cols = ['slug', 'total'];
        $allowed_filters = ['all', 'used', 'not-used', 'unknown'];
        $orderby = isset($_GET['orderby']) ? sanitize_text_field(wp_unslash($_GET['orderby'])) : ($orderby ?: 'slug');
        $order = isset($_GET['order']) ? sanitize_text_field(wp_unslash($_GET['order'])) : ($order ?: 'asc');
        $filter = isset($_GET['status']) ? sanitize_text_field(wp_unslash($_GET['status'])) : ($filter ?: 'all');
        $paged = isset($_GET['paged']) ? absint(wp_unslash($_GET['paged'])) : ((int) $paged ?: 1);
        $search = isset($_GET['cbdc_search']) ? sanitize_text_field(wp_unslash($_GET['cbdc_search'])) : '';
        $site_id_filter = isset($_GET['cbdc_site_id']) ? sanitize_text_field(wp_unslash($_GET['cbdc_site_id'])) : 'all';

        $orderby = in_array($orderby, $sortable_cols, true) ? $orderby : 'slug';
        $order = 'desc' === strtolower($order) ? 'desc' : 'asc';
        $filter = in_array($filter, $allowed_filters, true) ? $filter : 'all';
        $paged = max(1, $paged);

        $per_page = CBDC_PT_PER_PAGE_DEFAULT;

        $rows_all = cbdc_get_posttypes_info('');
        $counts = $this->get_posttypes_tab_counts($rows_all, $site_id_filter);
        $rows = $this->apply_posttypes_filter($rows_all, $filter, $site_id_filter);

        if ('' !== $search) {
            $search_lc = mb_strtolower($search, 'UTF-8');
            $rows = array_values(
                array_filter($rows, static function ($r) use ($search_lc) {
                    return false !== mb_strpos(mb_strtolower(isset($r['slug']) ? $r['slug'] : '', 'UTF-8'), $search_lc, 0, 'UTF-8');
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
        echo '<input type="search" id="cbdc-search-input" class="cbdc-search-input"' .
            ' value="' .
            esc_attr($search) .
            '"' .
            ' placeholder="' .
            esc_attr__('Search by post type…', 'codingbunny-database-cleaner') .
            '"' .
            ' autocomplete="off" />';
        echo '</label>';

        if (is_multisite() && !empty($site_opts)) {
            $base_url = add_query_arg(['status' => $filter, 'orderby' => $orderby, 'order' => $order], remove_query_arg('cbdc_site_id'));
            echo '<label class="cbdc-toolbar-label" style="display:flex;flex-direction:column;gap:4px;">';
            echo '<span>' . esc_html__('Filter by site:', 'codingbunny-database-cleaner') . '</span>';
            echo '<select id="cbdc-site-filter" onchange="window.location=\'' . esc_js($base_url) . '&cbdc_site_id=\'+this.value;">';
            echo '<option value="all"' . selected($site_id_filter, 'all', false) . '>' . esc_html__('All sites', 'codingbunny-database-cleaner') . '</option>';
            foreach ($site_opts as $sid => $slabel) {
                echo '<option value="' . esc_attr($sid) . '"' . selected((string) $site_id_filter, (string) $sid, false) . '>' . esc_html($slabel) . '</option>';
            }
            echo '</select>';
            echo '</label>';
        }

        echo '</div>';

        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" id="cbdc-form-posttypes-bulk" style="margin:0;">';
        echo '<input type="hidden" name="action" value="cbdc_delete_posttypes_bulk" />';
        wp_nonce_field('cbdc_delete_posttypes_bulk', 'cbdc_nonce_bulk');

        echo '<div class="cbdc-top-actions-pagination-wrapper" style="display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;margin-bottom:1em;">';
        echo '<div style="display:flex;flex-wrap:wrap;align-items:center;gap:8px;">';

        echo '<button type="submit" id="cbdc-bulk-delete-selected-posttype" name="cbdc-bulk-action" value="delete_selected"' .
            ' class="button button-small button-link-delete"' .
            ' title="' .
            esc_attr__('Delete selected post types', 'codingbunny-database-cleaner') .
            '"' .
            ' disabled' .
            ' onclick="return confirm(\'' .
            esc_js(__('Are you sure you want to delete the selected post types?', 'codingbunny-database-cleaner')) .
            '\');">';
        echo '<span class="dashicons dashicons-trash"></span> ' . esc_html__('Delete selected post types', 'codingbunny-database-cleaner');
        echo ' <span id="cbdc-bulk-selected-posttype-count" style="margin-left:2px;display:none;" class="cbdc-bulk-selected-count"></span>';
        echo '</button>';

        if ($count_unused > 0) {
            echo '<button type="submit" name="cbdc-bulk-action" value="delete_unused" class="button button-small button-link-delete"' .
                ' onclick="return confirm(\'' .
                esc_js(__('Delete all unused post types? This action cannot be undone.', 'codingbunny-database-cleaner')) .
                '\');">';
        } else {
            echo '<button type="submit" name="cbdc-bulk-action" value="delete_unused" class="button button-small button-link-delete" disabled>';
        }
        echo '<span class="dashicons dashicons-trash"></span> ';
        echo esc_html(sprintf(__('Delete unused post types (%d)', 'codingbunny-database-cleaner'), $count_unused));
        echo '</button>';

        echo '</div>';
        echo '<div class="cbdc-top-pagination-right" style="margin-left:auto;">';
        $this->print_pagination($paged, $pages, 'posttypes', $orderby, $order, $filter);
        echo '</div>';
        echo '</div>';

        $colspan = is_multisite() ? 7 : 6;
        echo '<table class="widefat cbdc-table" cellspacing="0"><thead><tr>';
        $this->print_bulk_checkbox_column_header('cbdc-bulk-check-all-posttype');
        $this->print_sortable_header('slug', __('Post type', 'codingbunny-database-cleaner'), $orderby, $order, 'posttypes', $filter);
        $this->print_sortable_header('total', __('Posts count', 'codingbunny-database-cleaner'), $orderby, $order, 'posttypes', $filter);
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
        echo '</form>';
        echo '<div class="cbdc-bottom-pagination" style="margin-top:0.5em;text-align:right;">';
        $this->print_pagination($paged, $pages, 'posttypes', $orderby, $order, $filter);
        echo '</div>';
    }

    protected function render_posttypes_row(array $row)
    {
        $slug = isset($row['slug']) ? (string) $row['slug'] : '';
        $total = isset($row['total']) ? (int) $row['total'] : 0;
        $site_id = isset($row['site_id']) ? $row['site_id'] : '';
        $public = !empty($row['public']);
        $built_in = !empty($row['built_in']);
        $orphan = !empty($row['orphan']);
        $is_deletable = $this->is_posttype_row_deletable($row);
        $origins = $this->resolve_posttypes_origins($row);

        $allowed_badge_tags = ['span' => ['class' => true]];

        echo $orphan ? '<tr class="cbdc-row-orphan">' : '<tr>';

        if ($is_deletable) {
            echo '<td style="text-align:center;"><input type="checkbox" class="cbdc-bulk-check-item-posttype" name="items[]"' .
                ' value="' .
                esc_attr(wp_json_encode(['slug' => $slug, 'site_id' => $site_id])) .
                '"' .
                ' form="cbdc-form-posttypes-bulk" /></td>';
        } else {
            echo '<td style="text-align:center;"></td>';
        }

        echo '<td class="cbdc-mono">' . esc_html($slug) . '</td>';
        echo '<td>' . esc_html(number_format_i18n($total)) . '</td>';

        echo '<td>';
        if ($orphan) {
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
                $o_installed = function_exists('cbdc_is_origin_installed') ? cbdc_is_origin_installed($o_label, ['needle' => $slug, 'type' => 'posttype', 'origins_matched' => $origins]) : false;
                $oclass = method_exists($this, 'get_origin_class') ? $this->get_origin_class($o_label, $o_installed) : '';
                $badge = $o_installed ? '<span class="cbdc-origin-badge-installed"></span>' : '<span class="cbdc-origin-badge-not-installed"></span>';
                $origin_html_arr[] = '<span class="' . esc_attr($oclass) . '">' . wp_kses($badge, $allowed_badge_tags) . ' ' . esc_html($o_label) . '</span>';
            }
        }

        echo '<td>';
        echo implode('<br/>', $origin_html_arr);
        echo '</td>';

        if (is_multisite()) {
            echo '<td>' . esc_html((string) $site_id) . '</td>';
        }

        echo '<td><div class="cbdc-actions-group">';
        if ($is_deletable && $total > 0) {
            $del_url = add_query_arg(
                [
                    'action' => 'cbdc_delete_posts_by_type',
                    'post_type' => $slug,
                    'site_id' => $site_id,
                    'cbdc_nonce' => wp_create_nonce('cbdc_delete_posts_by_type_' . $slug . '_' . $site_id),
                ],
                admin_url('admin-post.php')
            );
            $confirm_msg = sprintf(__('Delete all posts of type "%s"? This cannot be undone.', 'codingbunny-database-cleaner'), $slug);
            echo '<a href="' .
                esc_url($del_url) .
                '"' .
                ' class="button button-small button-link-delete"' .
                ' onclick="return confirm(\'' .
                esc_js($confirm_msg) .
                '\');">' .
                '<span class="dashicons dashicons-trash"></span> ' .
                esc_html__('Delete', 'codingbunny-database-cleaner') .
                ' (' .
                esc_html(number_format_i18n($total)) .
                ')' .
                '</a>';
        } else {
            echo '<button type="button" class="button button-small button-link-delete" disabled>' . '<span class="dashicons dashicons-trash"></span> ' . esc_html__('Delete', 'codingbunny-database-cleaner') . '</button>';
        }
        echo '</div></td>';
        echo '</tr>';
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
            wp_safe_redirect($this->get_admin_redirect_url('posttypes', 'invalid_request'));
            exit();
        }

        $to_delete = [];

        if ('delete_unused' === $bulk_action) {
            foreach ($this->collect_deletable_unused_posttypes() as $row) {
                $to_delete[] = ['slug' => $row['slug'], 'site_id' => $row['site_id']];
            }
        } else {
            $items_raw = isset($_POST['items']) ? array_map('sanitize_text_field', array_map('wp_unslash', (array) $_POST['items'])) : [];

            foreach ($items_raw as $json) {
                $decoded = json_decode((string) $json, true);
                if (is_array($decoded) && isset($decoded['slug'], $decoded['site_id'])) {
                    $to_delete[] = [
                        'slug' => sanitize_key($decoded['slug']),
                        'site_id' => sanitize_text_field((string) $decoded['site_id']),
                    ];
                }
            }
        }

        $to_delete = $this->filter_deletable_posttype_slugs($to_delete);

        if (empty($to_delete)) {
            wp_safe_redirect($this->get_admin_redirect_url('posttypes', 'invalid_request'));
            exit();
        }

        global $wpdb;
        $multisite = is_multisite();
        $deleted = 0;

        $indexed = [];
        foreach (cbdc_get_posttypes_info('') as $r) {
            $indexed[$r['slug'] . '_' . $r['site_id']] = $r;
        }

        foreach ($to_delete as $item) {
            $key = $item['slug'] . '_' . $item['site_id'];
            if (!isset($indexed[$key]) || !$this->is_posttype_row_deletable($indexed[$key])) {
                continue;
            }

            cbdc_posttypes_switch($item['site_id']);
            $statuses = $wpdb->get_col($wpdb->prepare("SELECT DISTINCT post_status FROM {$wpdb->posts} WHERE post_type = %s", $item['slug']));
            cbdc_posttypes_restore();

            foreach ((array) $statuses as $status) {
                $deleted += cbdc_delete_posts_by_type_and_status($item['slug'], $status, CBDC_PT_DELETE_BATCH, $multisite ? $item['site_id'] : null);
            }
        }

        $this->flush_all_caches();
        wp_safe_redirect($this->get_admin_redirect_url('posttypes', $deleted > 0 ? 'posts_deleted' : 'invalid_request'));
        exit();
    }

    public function handle_delete_posts_by_type()
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Access denied.', 'codingbunny-database-cleaner'));
        }

        $post_type = isset($_GET['post_type']) ? sanitize_key(wp_unslash($_GET['post_type'])) : '';
        $site_id = isset($_GET['site_id']) ? sanitize_text_field(wp_unslash($_GET['site_id'])) : (string) get_current_blog_id();

        if ('' === $post_type) {
            wp_safe_redirect($this->get_admin_redirect_url('posttypes', 'invalid_request'));
            exit();
        }

        check_admin_referer('cbdc_delete_posts_by_type_' . $post_type . '_' . $site_id, 'cbdc_nonce');

        $row = $this->find_posttype_row($post_type, $site_id);
        if (!$row || !$this->is_posttype_row_deletable($row)) {
            wp_safe_redirect($this->get_admin_redirect_url('posttypes', 'invalid_request'));
            exit();
        }

        global $wpdb;
        $multisite = is_multisite();

        cbdc_posttypes_switch($site_id);
        $statuses = $wpdb->get_col($wpdb->prepare("SELECT DISTINCT post_status FROM {$wpdb->posts} WHERE post_type = %s", $post_type));
        cbdc_posttypes_restore();

        $deleted = 0;
        foreach ((array) $statuses as $status) {
            $deleted += cbdc_delete_posts_by_type_and_status($post_type, $status, CBDC_PT_DELETE_BATCH, $multisite ? $site_id : null);
        }

        $this->flush_all_caches();
        wp_safe_redirect($this->get_admin_redirect_url('posttypes', $deleted > 0 ? 'posts_deleted' : 'invalid_request'));
        exit();
    }

    public function handle_delete_posts_by_status()
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Access denied.', 'codingbunny-database-cleaner'));
        }

        $post_type = isset($_GET['post_type']) ? sanitize_key(wp_unslash($_GET['post_type'])) : '';
        $post_status = isset($_GET['post_status']) ? sanitize_key(wp_unslash($_GET['post_status'])) : '';
        $site_id = isset($_GET['site_id']) ? sanitize_text_field(wp_unslash($_GET['site_id'])) : (string) get_current_blog_id();

        if ('' === $post_type || '' === $post_status) {
            wp_safe_redirect($this->get_admin_redirect_url('posttypes', 'invalid_request'));
            exit();
        }

        check_admin_referer('cbdc_delete_posts_by_status_' . $post_type . '_' . $post_status . '_' . $site_id, 'cbdc_nonce');

        $row = $this->find_posttype_row($post_type, $site_id);
        if (!$row || !$this->is_posttype_row_deletable($row)) {
            wp_safe_redirect($this->get_admin_redirect_url('posttypes', 'invalid_request'));
            exit();
        }

        $deleted = cbdc_delete_posts_by_type_and_status($post_type, $post_status, CBDC_PT_DELETE_BATCH, is_multisite() ? $site_id : null);

        $this->flush_all_caches();
        wp_safe_redirect($this->get_admin_redirect_url('posttypes', $deleted > 0 ? 'posts_deleted' : 'invalid_request'));
        exit();
    }

    public function handle_delete_all_revisions()
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Access denied.', 'codingbunny-database-cleaner'));
        }

        check_admin_referer('cbdc_delete_all_revisions', 'cbdc_nonce');

        global $wpdb;
        $deleted = 0;

        foreach (cbdc_get_posttypes_site_ids() as $site_id) {
            cbdc_posttypes_switch($site_id);
            $ids = $wpdb->get_col("SELECT ID FROM {$wpdb->posts} WHERE post_type = 'revision'");
            foreach ((array) $ids as $id) {
                if (wp_delete_post_revision((int) $id)) {
                    $deleted++;
                }
            }
            cbdc_posttypes_restore();
        }

        if ($deleted > 0) {
            cbdc_flush_posttypes_cache();
        }

        $this->flush_all_caches();
        wp_safe_redirect($this->get_admin_redirect_url('posttypes', $deleted > 0 ? 'posts_deleted' : 'invalid_request'));
        exit();
    }

    public function handle_delete_all_auto_drafts()
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Access denied.', 'codingbunny-database-cleaner'));
        }

        check_admin_referer('cbdc_delete_all_auto_drafts', 'cbdc_nonce');

        $multisite = is_multisite();
        $deleted = 0;

        foreach (cbdc_get_posttypes_site_ids() as $site_id) {
            $deleted += cbdc_delete_all_posts_by_status('auto-draft', CBDC_PT_DELETE_BATCH, $multisite ? $site_id : null);
        }

        $this->flush_all_caches();
        wp_safe_redirect($this->get_admin_redirect_url('posttypes', $deleted > 0 ? 'posts_deleted' : 'invalid_request'));
        exit();
    }

    public function handle_delete_all_trashed_posts()
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Access denied.', 'codingbunny-database-cleaner'));
        }

        check_admin_referer('cbdc_delete_all_trashed_posts', 'cbdc_nonce');

        $multisite = is_multisite();
        $deleted = 0;

        foreach (cbdc_get_posttypes_site_ids() as $site_id) {
            $deleted += cbdc_delete_all_posts_by_status('trash', CBDC_PT_DELETE_BATCH, $multisite ? $site_id : null);
        }

        $this->flush_all_caches();
        wp_safe_redirect($this->get_admin_redirect_url('posttypes', $deleted > 0 ? 'posts_deleted' : 'invalid_request'));
        exit();
    }
}