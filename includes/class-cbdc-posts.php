<?php
if (!defined('ABSPATH')) {
    exit();
}

defined('CBDC_POSTS_CACHE_TTL') || define('CBDC_POSTS_CACHE_TTL', 2 * MINUTE_IN_SECONDS);
defined('CBDC_POSTS_DELETE_BATCH') || define('CBDC_POSTS_DELETE_BATCH', 200);
defined('CBDC_POSTS_BATCH_DELAY') || define('CBDC_POSTS_BATCH_DELAY', 0);
defined('CBDC_POSTS_MAX_DELETES_PER_OPERATION') || define('CBDC_POSTS_MAX_DELETES_PER_OPERATION', 10000);
defined('CBDC_ENABLE_DB_OPERATIONS_LOG') || define('CBDC_ENABLE_DB_OPERATIONS_LOG', false);
defined('CBDC_POSTS_CACHE_KEY_PREFIX') || define('CBDC_POSTS_CACHE_KEY_PREFIX', 'cbdc_posts_');
defined('CBDC_POSTS_PER_PAGE_DEFAULT') || define('CBDC_POSTS_PER_PAGE_DEFAULT', 50);

function cbdc_posts_cache_key()
{
    $version = function_exists('cbdc_get_patterns_version') ? (string) cbdc_get_patterns_version() : '0';
    return CBDC_POSTS_CACHE_KEY_PREFIX . md5($version);
}

function cbdc_posts_cache_get($suffix)
{
    $key = cbdc_posts_cache_key() . '_' . sanitize_key((string) $suffix);
    $data = wp_cache_get($key, 'cbdc');
    return false !== $data ? $data : false;
}

function cbdc_posts_cache_set($suffix, $data)
{
    $key = cbdc_posts_cache_key() . '_' . sanitize_key((string) $suffix);
    wp_cache_set($key, $data, 'cbdc', CBDC_POSTS_CACHE_TTL);
}

function cbdc_flush_posts_cache()
{
    wp_cache_delete(cbdc_posts_cache_key() . '_rows', 'cbdc');
    wp_cache_flush_group('cbdc');
}

function cbdc_get_posts_site_ids()
{
    $cached = cbdc_posts_cache_get('site_ids');
    if (false !== $cached && is_array($cached)) {
        return $cached;
    }

    $site_ids = is_multisite() ? get_sites(['fields' => 'ids', 'number' => 0]) : [get_current_blog_id()];

    $site_ids = array_values(
        array_filter(array_map('intval', (array) $site_ids), static function ($id) {
            return $id > 0;
        })
    );

    cbdc_posts_cache_set('site_ids', $site_ids);
    return $site_ids;
}

function cbdc_posts_switch($site_id)
{
    if (is_multisite()) {
        switch_to_blog((int) $site_id);
    }
}

function cbdc_posts_restore()
{
    if (is_multisite()) {
        restore_current_blog();
    }
}

function cbdc_build_posts_data($search = '')
{
    global $wpdb;

    $search = sanitize_text_field((string) $search);
    $info = [];

    foreach (cbdc_get_posts_site_ids() as $site_id) {
        cbdc_posts_switch($site_id);

        if ('' !== $search) {
            $rows = $wpdb->get_results(
                $wpdb->prepare(
                    "SELECT p.ID, p.post_type, p.post_status, p.post_date,
						LENGTH(p.post_content)       AS val_len,
						SUBSTRING(p.post_title,1,81) AS title_preview
					 FROM {$wpdb->posts} p
					 WHERE p.post_title LIKE %s",
                    '%' . $wpdb->esc_like($search) . '%'
                ),
                ARRAY_A
            );
        } else {
            $rows = $wpdb->get_results(
                "SELECT p.ID, p.post_type, p.post_status, p.post_date,
					LENGTH(p.post_content)       AS val_len,
					SUBSTRING(p.post_title,1,81) AS title_preview
				 FROM {$wpdb->posts} p",
                ARRAY_A
            );
        }

        foreach ((array) $rows as $row) {
            $post_id = isset($row['ID']) ? (int) $row['ID'] : 0;
            $post_type = isset($row['post_type']) ? (string) $row['post_type'] : 'post';
            $post_status = isset($row['post_status']) ? (string) $row['post_status'] : 'publish';
            $post_date = isset($row['post_date']) ? (string) $row['post_date'] : '';
            $val_len = isset($row['val_len']) ? (int) $row['val_len'] : 0;
            $raw_preview = isset($row['title_preview']) ? (string) $row['title_preview'] : '';

            $is_revision = 'revision' === $post_type;
            $is_attachment = 'attachment' === $post_type;
            $is_auto_draft = 'auto-draft' === $post_status && !$is_revision && !$is_attachment;

            $preview = mb_strlen($raw_preview, 'UTF-8') > 80 ? mb_substr($raw_preview, 0, 80, 'UTF-8') . '…' : $raw_preview;

            $info[] = [
                'post_id' => $post_id,
                'title' => $preview,
                'post_type' => $post_type,
                'post_status' => $post_status,
                'post_date' => $post_date,
                'size_bytes' => $val_len,
                'is_revision' => $is_revision ? 1 : 0,
                'is_attachment' => $is_attachment ? 1 : 0,
                'is_auto_draft' => $is_auto_draft ? 1 : 0,
                'site_id' => $site_id,
            ];
        }

        cbdc_posts_restore();
    }

    $total_bytes = 0;
    $trash = 0;
    $revisions = 0;
    $auto_drafts = 0;

    foreach ($info as $r) {
        $total_bytes += isset($r['size_bytes']) ? (int) $r['size_bytes'] : 0;
        $post_status = isset($r['post_status']) ? (string) $r['post_status'] : '';
        if ('trash' === $post_status) {
            $trash++;
        }
        if (!empty($r['is_revision'])) {
            $revisions++;
        }
        if (!empty($r['is_auto_draft'])) {
            $auto_drafts++;
        }
    }

    return [
        'rows' => $info,
        'total' => count($info),
        'summary' => [
            'count' => count($info),
            'trash' => $trash,
            'revisions' => $revisions,
            'auto_drafts' => $auto_drafts,
            'total_bytes' => $total_bytes,
        ],
    ];
}

function cbdc_get_posts_payload($search = '')
{
    $search = sanitize_text_field((string) $search);
    $suffix = '' === $search ? 'rows' : 'rows_' . md5($search);

    $cached = cbdc_posts_cache_get($suffix);
    if (false !== $cached && is_array($cached)) {
        return $cached;
    }

    $data = cbdc_build_posts_data($search);
    cbdc_posts_cache_set($suffix, $data);
    return $data;
}

function cbdc_get_posts_info($search = '')
{
    $payload = cbdc_get_posts_payload($search);
    return isset($payload['rows']) && is_array($payload['rows']) ? $payload['rows'] : [];
}

function cbdc_get_posts_count()
{
    $payload = cbdc_get_posts_payload('');
    return isset($payload['total']) ? (int) $payload['total'] : 0;
}

function cbdc_get_posts_summary()
{
    $payload = cbdc_get_posts_payload('');
    return isset($payload['summary']) && is_array($payload['summary']) ? $payload['summary'] : [];
}

function cbdc_delete_posts_by_ids($post_ids_with_site)
{
    if (empty($post_ids_with_site)) {
        return 0;
    }

    $deleted = 0;
    $by_site = [];
    $max = (int) apply_filters('cbdc_posts_max_deletes_per_operation', CBDC_POSTS_MAX_DELETES_PER_OPERATION);
    $batch = max(1, (int) apply_filters('cbdc_posts_delete_batch', CBDC_POSTS_DELETE_BATCH));
    $delay = (int) apply_filters('cbdc_posts_batch_delay', CBDC_POSTS_BATCH_DELAY);

    foreach ((array) $post_ids_with_site as $row) {
        if (is_array($row) && isset($row['post_id'], $row['site_id'])) {
            $by_site[(int) $row['site_id']][] = (int) $row['post_id'];
        } else {
            $by_site[get_current_blog_id()][] = (int) $row;
        }
    }

    foreach ($by_site as $site_id => $ids) {
        cbdc_posts_switch($site_id);

        $ids = array_values(array_unique(array_filter($ids)));
        if (count($ids) > $max) {
            $ids = array_slice($ids, 0, $max);
        }

        foreach (array_chunk($ids, $batch) as $chunk) {
            foreach ($chunk as $id) {
                if (wp_delete_post((int) $id, true)) {
                    $deleted++;
                }
            }
            if ($delay > 0) {
                sleep($delay);
            }
        }

        cbdc_posts_restore();
    }

    if ($deleted > 0) {
        cbdc_flush_posts_cache();
    }

    return $deleted;
}

function cbdc_delete_posts_by_cleanup_type($type, $site_id_filter = 'all')
{
    global $wpdb;

    $allowed = ['revision', 'auto-draft', 'trash'];
    if (!in_array($type, $allowed, true)) {
        return 0;
    }

    $multisite = is_multisite();
    $site_ids = $multisite && 'all' !== $site_id_filter ? [(int) $site_id_filter] : cbdc_get_posts_site_ids();

    $deleted = 0;
    $max = (int) apply_filters('cbdc_posts_max_deletes_per_operation', CBDC_POSTS_MAX_DELETES_PER_OPERATION);
    $batch = max(1, (int) apply_filters('cbdc_posts_delete_batch', CBDC_POSTS_DELETE_BATCH));
    $delay = (int) apply_filters('cbdc_posts_batch_delay', CBDC_POSTS_BATCH_DELAY);

    foreach ($site_ids as $site_id) {
        cbdc_posts_switch($site_id);

        if ('revision' === $type) {
            $ids = $wpdb->get_col($wpdb->prepare("SELECT ID FROM {$wpdb->posts} WHERE post_type = %s", 'revision'));
        } elseif ('auto-draft' === $type) {
            $ids = $wpdb->get_col($wpdb->prepare("SELECT ID FROM {$wpdb->posts} WHERE post_status = %s AND post_type != %s AND post_type != %s", 'auto-draft', 'revision', 'attachment'));
        } else {
            $ids = $wpdb->get_col($wpdb->prepare("SELECT ID FROM {$wpdb->posts} WHERE post_status = %s", 'trash'));
        }

        if (!empty($ids)) {
            $ids = array_values(array_map('intval', $ids));
            if (count($ids) > $max) {
                $ids = array_slice($ids, 0, $max);
            }

            foreach (array_chunk($ids, $batch) as $chunk) {
                foreach ($chunk as $id) {
                    if ('revision' === $type) {
                        $result = wp_delete_post_revision((int) $id);
                        if ($result && !is_wp_error($result)) {
                            $deleted++;
                        }
                    } else {
                        if (wp_delete_post((int) $id, true)) {
                            $deleted++;
                        }
                    }
                }
                if ($delay > 0) {
                    sleep($delay);
                }
            }
        }

        cbdc_posts_restore();
    }

    if ($deleted > 0) {
        cbdc_flush_posts_cache();
    }

    return $deleted;
}

trait CBDC_Admin_Posts
{
    private static function cbdc_post_is_deletable($post_status, $post_type)
    {
        if ('revision' === $post_type) {
            return true;
        }
        if ('auto-draft' === $post_status && 'revision' !== $post_type && 'attachment' !== $post_type) {
            return true;
        }
        if ('trash' === $post_status) {
            return true;
        }
        return false;
    }

    protected function get_posts_tab_counts(array $all_rows, $site_id_filter = 'all')
    {
        $cache_suffix = 'tabcounts_' . md5($site_id_filter);
        $cached = cbdc_posts_cache_get($cache_suffix);
        if (false !== $cached && is_array($cached)) {
            return $cached;
        }

        $counts = ['all' => 0, 'trash' => 0, 'revision' => 0, 'auto_draft' => 0];

        foreach ($all_rows as $row) {
            if ('all' !== $site_id_filter && (string) $row['site_id'] !== (string) $site_id_filter) {
                continue;
            }
            $post_status = isset($row['post_status']) ? (string) $row['post_status'] : '';
            $counts['all']++;
            if ('trash' === $post_status) {
                $counts['trash']++;
            }
            if (!empty($row['is_revision'])) {
                $counts['revision']++;
            }
            if (!empty($row['is_auto_draft'])) {
                $counts['auto_draft']++;
            }
        }

        cbdc_posts_cache_set($cache_suffix, $counts);
        return $counts;
    }

    protected function get_site_filter_options_posts()
    {
        if (!is_multisite()) {
            return [];
        }

        $options = [];
        foreach (get_sites(['fields' => 'ids', 'number' => 0]) as $site_id) {
            $info = get_blog_details($site_id);
            $options[$site_id] = $info
                ? /* translators: 1: site ID, 2: site name */
                sprintf(__('Site %1$d — %2$s', 'codingbunny-database-cleaner'), $site_id, $info->blogname)
                : /* translators: %d: site ID */
                sprintf(__('Site %d', 'codingbunny-database-cleaner'), $site_id);
        }

        return $options;
    }

    protected function render_posts_page($orderby = '', $order = '', $paged = 0, $status = '')
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Access denied.', 'codingbunny-database-cleaner'));
        }

        $sortable_cols = ['post_id', 'title', 'post_type', 'post_status', 'post_date', 'size_bytes', 'site_id'];
        $allowed_filters = ['all', 'trash', 'revision', 'auto_draft'];

        $nonce_view_value = isset($_GET['cbdc_nonce_view']) ? sanitize_text_field(wp_unslash($_GET['cbdc_nonce_view'])) : '';

        if ($nonce_view_value && !wp_verify_nonce($nonce_view_value, 'cbdc_posts_view')) {
            wp_die(esc_html__('Security check failed.', 'codingbunny-database-cleaner'));
        }

        $orderby = isset($_GET['orderby']) ? sanitize_text_field(wp_unslash($_GET['orderby'])) : ($orderby ?: 'post_id');
        $order = isset($_GET['order']) ? sanitize_text_field(wp_unslash($_GET['order'])) : ($order ?: 'asc');
        $filter = isset($_GET['status']) ? sanitize_text_field(wp_unslash($_GET['status'])) : ($status ?: 'all');
        $paged = isset($_GET['paged']) ? absint(wp_unslash($_GET['paged'])) : ((int) $paged ?: 1);
        $search = isset($_GET['cbdc_search']) ? sanitize_text_field(wp_unslash($_GET['cbdc_search'])) : '';
        $raw_site_id_filter = isset($_GET['cbdc_site_id']) ? sanitize_text_field(wp_unslash($_GET['cbdc_site_id'])) : 'all';

        if ('all' !== $raw_site_id_filter && !$nonce_view_value) {
            wp_safe_redirect(
                add_query_arg(
                    [
                        'page' => 'codingbunny-database-cleaner',
                        'tab' => 'posts',
                        'cbdc_site_id' => $raw_site_id_filter,
                        'cbdc_nonce_view' => wp_create_nonce('cbdc_posts_view'),
                    ],
                    admin_url('admin.php')
                )
            );
            exit();
        }

        $site_id_filter = $raw_site_id_filter;
        $orderby = in_array($orderby, $sortable_cols, true) ? $orderby : 'post_id';
        $order = 'desc' === strtolower($order) ? 'desc' : 'asc';
        $filter = in_array($filter, $allowed_filters, true) ? $filter : 'all';
        $paged = max(1, $paged);
        $per_page = CBDC_POSTS_PER_PAGE_DEFAULT;

        $all_rows_raw = cbdc_get_posts_info('');
        $site_opts = $this->get_site_filter_options_posts();
        $counts = $this->get_posts_tab_counts($all_rows_raw, $site_id_filter);
        $rows = $all_rows_raw;

        if ('all' !== $site_id_filter) {
            $rows = array_values(
                array_filter($rows, static function ($row) use ($site_id_filter) {
                    return (string) $row['site_id'] === (string) $site_id_filter;
                })
            );
        }

        switch ($filter) {
            case 'trash':
                $rows = array_values(
                    array_filter($rows, static function ($r) {
                        return 'trash' === (isset($r['post_status']) ? (string) $r['post_status'] : '');
                    })
                );
                break;
            case 'revision':
                $rows = array_values(
                    array_filter($rows, static function ($r) {
                        return !empty($r['is_revision']);
                    })
                );
                break;
            case 'auto_draft':
                $rows = array_values(
                    array_filter($rows, static function ($r) {
                        return !empty($r['is_auto_draft']);
                    })
                );
                break;
        }

        if ('' !== $search) {
            $search_lc = mb_strtolower($search, 'UTF-8');
            $rows = array_values(
                array_filter($rows, static function ($r) use ($search_lc) {
                    $title = mb_strtolower(isset($r['title']) ? $r['title'] : '', 'UTF-8');
                    return false !== mb_strpos($title, $search_lc, 0, 'UTF-8');
                })
            );
        }

        usort($rows, static function ($a, $b) use ($orderby, $order) {
            if (in_array($orderby, ['post_id', 'size_bytes', 'site_id'], true)) {
                $cmp = intval(isset($a[$orderby]) ? $a[$orderby] : 0) <=> intval(isset($b[$orderby]) ? $b[$orderby] : 0);
            } else {
                $cmp = strcasecmp((string) (isset($a[$orderby]) ? $a[$orderby] : ''), (string) (isset($b[$orderby]) ? $b[$orderby] : ''));
            }
            return 'asc' === $order ? $cmp : -$cmp;
        });

        $total = count($rows);
        $pages = max(1, (int) ceil($total / $per_page));
        $paged = min($paged, $pages);
        $page_rows = array_slice($rows, ($paged - 1) * $per_page, $per_page);

        echo '<details class="cbdc-info">';
        echo '<summary class="cbdc-info__summary">';
        echo esc_html__('About Posts', 'codingbunny-database-cleaner');
        echo '</summary>';
        echo '<div class="cbdc-info__content">';
        echo '<h4>' . esc_html__('What are WordPress Posts?', 'codingbunny-database-cleaner') . '</h4>';
        echo '<p>' .
            esc_html__(
                'The wp_posts table is the core repository for your website content. Beyond standard blog posts and static pages, this table stores auto-drafts, trashed items, and post revisions, which WordPress automatically generates every time you save or update your content.',
                'codingbunny-database-cleaner'
            ) .
            '</p>';
        echo '<h4>' . esc_html__('How do they impact your database?', 'codingbunny-database-cleaner') . '</h4>';
        echo '<p>' .
            esc_html__(
                'While revisions are helpful for tracking edits, they accumulate rapidly. A single post can easily generate dozens of historical copies that stay in the database forever. Combined with old drafts and deleted items in the trash, this metadata-heavy data swells the wp_posts table, leading to inefficient search queries and slower content delivery.',
                'codingbunny-database-cleaner'
            ) .
            '</p>';
        echo '</div>';
        echo '</details>';
		
		$this->render_tab_summary_notice('posts');

        $filter_options = [
            'all' => __('All posts', 'codingbunny-database-cleaner'),
            'trash' => __('Trash', 'codingbunny-database-cleaner'),
            'revision' => __('Revisions', 'codingbunny-database-cleaner'),
            'auto_draft' => __('Auto Drafts', 'codingbunny-database-cleaner'),
        ];

        $redirect_base = add_query_arg(
            array_filter([
                'page' => 'codingbunny-database-cleaner',
                'tab' => 'posts',
                'orderby' => $orderby,
                'order' => $order,
                'paged' => 1,
                'cbdc_search' => '' !== $search ? $search : null,
                'cbdc_nonce_view' => wp_create_nonce('cbdc_posts_view'),
                'cbdc_site_id' => is_multisite() && 'all' !== $site_id_filter ? $site_id_filter : null,
            ]),
            admin_url('admin.php')
        );

        echo '<div class="cbdc-filters-search" style="display:flex;align-items:flex-end;gap:16px;flex-wrap:wrap;">';
        echo '<label class="cbdc-toolbar-label" style="display:flex;flex-direction:column;gap:4px;">';
        echo '<span>' . esc_html__('Filter Posts', 'codingbunny-database-cleaner') . '</span>';
        echo '<select id="cbdc-as-status-filter" data-redirect-base="' . esc_attr(esc_url($redirect_base)) . '">';
        foreach ($filter_options as $val => $label) {
            $count = isset($counts[$val]) ? (int) $counts[$val] : 0;
            echo '<option value="' . esc_attr($val) . '"' . selected($filter, $val, false) . '>' . esc_html($label) . ' (' . esc_html(number_format_i18n($count)) . ')</option>';
        }
        echo '</select>';
        echo '</label>';

        echo '<label class="cbdc-toolbar-label" style="display:flex;flex-direction:column;gap:4px;">';
        echo '<span>' . esc_html__('Search Posts', 'codingbunny-database-cleaner') . '</span>';
        echo '<input type="search" id="cbdc-search-input" class="cbdc-search-input"' . ' value="' . esc_attr($search) . '"' . ' placeholder="' . esc_attr__('Search by title…', 'codingbunny-database-cleaner') . '"' . ' autocomplete="off" />';
        echo '</label>';

        if (is_multisite() && !empty($site_opts)) {
            $base_url = add_query_arg(
                [
                    'status' => $filter,
                    'orderby' => $orderby,
                    'order' => $order,
                    'cbdc_nonce_view' => wp_create_nonce('cbdc_posts_view'),
                ],
                remove_query_arg('cbdc_site_id')
            );
            echo '<label class="cbdc-toolbar-label" style="display:flex;flex-direction:column;gap:4px;">';
            echo '<span>' . esc_html__('Filter by site:', 'codingbunny-database-cleaner') . '</span>';
            echo '<select id="cbdc-posts-site-filter" onchange="window.location=\'' . esc_js(esc_url_raw($base_url)) . '&cbdc_site_id=\'+this.value;">';
            echo '<option value="all"' . selected($site_id_filter, 'all', false) . '>' . esc_html__('All sites', 'codingbunny-database-cleaner') . '</option>';
            foreach ($site_opts as $sid => $label) {
                echo '<option value="' . esc_attr((string) $sid) . '"' . selected((string) $site_id_filter, (string) $sid, false) . '>' . esc_html($label) . '</option>';
            }
            echo '</select>';
            echo '</label>';
        }

        echo '<div style="display:flex;flex-direction:row;gap:16px;margin-left:auto;">';

        echo '<label class="cbdc-toolbar-label" style="display:flex;flex-direction:column;gap:4px;">';
        echo '<span>' . esc_html__('Auto Clean Revisions', 'codingbunny-database-cleaner') . '</span>';
        cbdc_auto_clean_render_select('post-revisions');
        echo '</label>';

        echo '<label class="cbdc-toolbar-label" style="display:flex;flex-direction:column;gap:4px;">';
        echo '<span>' . esc_html__('Auto Clean Auto Drafts', 'codingbunny-database-cleaner') . '</span>';
        cbdc_auto_clean_render_select('post-autodrafts');
        echo '</label>';

        echo '<label class="cbdc-toolbar-label" style="display:flex;flex-direction:column;gap:4px;">';
        echo '<span>' . esc_html__('Auto Clean Trash', 'codingbunny-database-cleaner') . '</span>';
        cbdc_auto_clean_render_select('post-trashed');
        echo '</label>';

        echo '</div>';
        echo '</div>';

        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" id="cbdc-form-posts-bulk" style="margin:0;">';
        echo '<input type="hidden" name="action" value="cbdc_delete_posts_bulk" />';
        wp_nonce_field('cbdc_delete_posts_bulk', 'cbdc_nonce_bulk');

        echo '<div class="cbdc-top-actions-pagination-wrapper" style="display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;margin-bottom:1em;">';
        echo '<div style="display:flex;flex-wrap:wrap;align-items:center;gap:8px;">';

        echo '<button type="submit" id="cbdc-bulk-delete-selected-posts" name="cbdc-bulk-action" value="delete_selected"' .
            ' class="button button-small button-link-delete"' .
            ' title="' .
            esc_attr__('Delete selected posts', 'codingbunny-database-cleaner') .
            '"' .
            ' disabled' .
            ' onclick="return confirm(\'' .
            esc_js(__('Are you sure you want to delete the selected posts?', 'codingbunny-database-cleaner')) .
            '\');">';
        echo '<span class="dashicons dashicons-trash"></span> ' . esc_html__('Delete selected posts', 'codingbunny-database-cleaner');
        echo ' <span id="cbdc-bulk-selected-posts-count" style="margin-left:2px;display:none;" class="cbdc-bulk-selected-count"></span>';
        echo '</button>';

        $this->render_posts_cleanup_button(
            'delete_revisions',
            $counts['revision'],
            /* translators: %d: Number of revisions to delete. */
            __('Delete revisions (%d)', 'codingbunny-database-cleaner'),
            __('Delete all post revisions? This action cannot be undone.', 'codingbunny-database-cleaner')
        );
        $this->render_posts_cleanup_button(
            'delete_auto_drafts',
            $counts['auto_draft'],
            /* translators: %d: Number of auto drafts to delete. */
            __('Delete auto drafts (%d)', 'codingbunny-database-cleaner'),
            __('Delete all auto drafts? This action cannot be undone.', 'codingbunny-database-cleaner')
        );
        $this->render_posts_cleanup_button(
            'delete_trash',
            $counts['trash'],
            /* translators: %d: Number of trashed posts to delete. */
            __('Delete trash (%d)', 'codingbunny-database-cleaner'),
            __('Delete all trashed posts? This action cannot be undone.', 'codingbunny-database-cleaner')
        );

        echo '</div>';
        echo '<div class="cbdc-top-pagination-right" style="margin-left:auto;">';
        $this->print_pagination($paged, $pages, 'posts', $orderby, $order, $filter);
        echo '</div>';
        echo '</div>';

        $colspan = is_multisite() ? 9 : 8;
        echo '<table class="widefat cbdc-table" cellspacing="0"><thead><tr>';
        $this->print_bulk_checkbox_column_header('cbdc-bulk-check-all-posts');
        $this->print_sortable_header('post_id', __('ID', 'codingbunny-database-cleaner'), $orderby, $order, 'posts', $filter);
        $this->print_sortable_header('title', __('Title', 'codingbunny-database-cleaner'), $orderby, $order, 'posts', $filter);
        $this->print_sortable_header('post_type', __('Type', 'codingbunny-database-cleaner'), $orderby, $order, 'posts', $filter);
        $this->print_sortable_header('post_status', __('Status', 'codingbunny-database-cleaner'), $orderby, $order, 'posts', $filter);
        $this->print_sortable_header('post_date', __('Date', 'codingbunny-database-cleaner'), $orderby, $order, 'posts', $filter);
        $this->print_sortable_header('size_bytes', __('Size', 'codingbunny-database-cleaner'), $orderby, $order, 'posts', $filter);
        if (is_multisite()) {
            $this->print_sortable_header('site_id', __('Site', 'codingbunny-database-cleaner'), $orderby, $order, 'posts', $filter);
        }
        echo '<th>' . esc_html__('Actions', 'codingbunny-database-cleaner') . '</th>';
        echo '</tr></thead><tbody>';

        if (empty($page_rows)) {
            echo '<tr><td colspan="' . esc_attr($colspan) . '">' . esc_html__('No posts found.', 'codingbunny-database-cleaner') . '</td></tr>';
        } else {
            foreach ($page_rows as $row) {
                $this->render_post_row($row);
            }
        }

        echo '</tbody></table>';
        echo '</form>';
        echo '<div class="cbdc-bottom-pagination" style="margin-top:0.5em;text-align:right;">';
        $this->print_pagination($paged, $pages, 'posts', $orderby, $order, $filter);
        echo '</div>';
    }

    private function render_posts_cleanup_button($action_value, $count, $label_tpl, $confirm_msg)
    {
        if ($count > 0) {
            echo '<button type="submit" name="cbdc-bulk-action" value="' . esc_attr($action_value) . '" class="button button-small button-link-delete"' . ' onclick="return confirm(\'' . esc_js($confirm_msg) . '\');">';
        } else {
            echo '<button type="submit" name="cbdc-bulk-action" value="' . esc_attr($action_value) . '" class="button button-small button-link-delete" disabled>';
        }
        echo '<span class="dashicons dashicons-trash"></span> ';
        echo esc_html(sprintf($label_tpl, (int) $count));
        echo '</button>';
    }

    protected function render_post_row(array $row)
    {
        $post_id = isset($row['post_id']) ? (int) $row['post_id'] : 0;
        $title = isset($row['title']) ? (string) $row['title'] : '';
        $post_type = isset($row['post_type']) ? (string) $row['post_type'] : 'post';
        $post_status = isset($row['post_status']) ? (string) $row['post_status'] : 'publish';
        $post_date = isset($row['post_date']) ? (string) $row['post_date'] : '';
        $size_bytes = isset($row['size_bytes']) ? (int) $row['size_bytes'] : 0;
        $site_id = isset($row['site_id']) ? $row['site_id'] : '';

        $is_deletable = self::cbdc_post_is_deletable($post_status, $post_type);
        $status_label = $this->cbdc_post_status_label($post_status, $post_type);
        $status_class = $is_deletable ? 'cbdc-origin-not-installed' : 'cbdc-origin-installed';
        $is_revision = !empty($row['is_revision']);
        $is_auto_draft = !empty($row['is_auto_draft']);

        if ($is_revision) {
            echo '<tr class="cbdc-row-revision">';
        } elseif ($is_auto_draft) {
            echo '<tr class="cbdc-row-auto-draft">';
        } else {
            echo '<tr>';
        }

        echo '<td style="text-align:center;">';
        if ($is_deletable) {
            echo '<input type="checkbox" class="cbdc-bulk-check-item-posts" name="items[]"' . ' value="' . esc_attr(wp_json_encode(['post_id' => $post_id, 'site_id' => $site_id])) . '"' . ' form="cbdc-form-posts-bulk" />';
        }
        echo '</td>';

        echo '<td>' . esc_html($post_id) . '</td>';
        echo '<td class="cbdc-mono">';
        if ('' === $title) {
            echo '<em>' . esc_html__('(no title)', 'codingbunny-database-cleaner') . '</em>';
        } else {
            echo esc_html($title);
        }
        echo '</td>';

        echo '<td>' . esc_html($post_type) . '</td>';
        echo '<td><span class="' . esc_attr($status_class) . '">' . esc_html($status_label) . '</span></td>';
        echo '<td>' . esc_html($post_date) . '</td>';
        echo '<td>' . esc_html(cbdc_format_size($size_bytes)) . '</td>';

        if (is_multisite()) {
            echo '<td>' . esc_html((string) $site_id) . '</td>';
        }

        echo '<td><div class="cbdc-actions-group">';
        if ($is_deletable) {
            $del_url = add_query_arg(
                [
                    'action' => 'cbdc_delete_post_single',
                    'post_id' => $post_id,
                    'site_id' => $site_id,
                    'cbdc_nonce' => wp_create_nonce('cbdc_delete_post_single_' . $post_id . '_' . $site_id),
                ],
                admin_url('admin-post.php')
            );
            echo '<a href="' .
                esc_url($del_url) .
                '" class="button button-small button-link-delete"' .
                ' onclick="return confirm(\'' .
                esc_js(__('Delete this post?', 'codingbunny-database-cleaner')) .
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

    private function cbdc_post_status_label($post_status, $post_type = '')
    {
        if ('inherit' === $post_status) {
            return 'attachment' === $post_type ? __('Attachment', 'codingbunny-database-cleaner') : __('Revision', 'codingbunny-database-cleaner');
        }
        switch ($post_status) {
            case 'publish':
                return __('Published', 'codingbunny-database-cleaner');
            case 'draft':
                return __('Draft', 'codingbunny-database-cleaner');
            case 'auto-draft':
                return __('Auto Draft', 'codingbunny-database-cleaner');
            case 'pending':
                return __('Pending', 'codingbunny-database-cleaner');
            case 'private':
                return __('Private', 'codingbunny-database-cleaner');
            case 'trash':
                return __('Trash', 'codingbunny-database-cleaner');
            case 'future':
                return __('Scheduled', 'codingbunny-database-cleaner');
            default:
                return $post_status;
        }
    }

    public function handle_delete_posts_bulk()
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Access denied.', 'codingbunny-database-cleaner'));
        }

        check_admin_referer('cbdc_delete_posts_bulk', 'cbdc_nonce_bulk');

        $allowed = ['delete_selected', 'delete_revisions', 'delete_auto_drafts', 'delete_trash'];
        $bulk_action = isset($_POST['cbdc-bulk-action']) ? sanitize_text_field(wp_unslash($_POST['cbdc-bulk-action'])) : '';

        if (!in_array($bulk_action, $allowed, true)) {
            wp_safe_redirect($this->get_admin_redirect_url('posts', 'invalid_request'));
            exit();
        }

        $site_id_filter = isset($_POST['cbdc_site_id']) ? sanitize_text_field(wp_unslash($_POST['cbdc_site_id'])) : 'all';

        if ('delete_revisions' === $bulk_action) {
            $deleted = cbdc_delete_posts_by_cleanup_type('revision', $site_id_filter);
            wp_safe_redirect($this->get_admin_redirect_url('posts', $deleted > 0 ? 'posts_deleted' : 'nothing_to_delete'));
            exit();
        }

        if ('delete_auto_drafts' === $bulk_action) {
            $deleted = cbdc_delete_posts_by_cleanup_type('auto-draft', $site_id_filter);
            wp_safe_redirect($this->get_admin_redirect_url('posts', $deleted > 0 ? 'posts_deleted' : 'nothing_to_delete'));
            exit();
        }

        if ('delete_trash' === $bulk_action) {
            $deleted = cbdc_delete_posts_by_cleanup_type('trash', $site_id_filter);
            wp_safe_redirect($this->get_admin_redirect_url('posts', $deleted > 0 ? 'posts_deleted' : 'nothing_to_delete'));
            exit();
        }

        $items_raw = isset($_POST['items']) ? array_map('sanitize_text_field', array_map('wp_unslash', (array) $_POST['items'])) : [];

        $to_delete = [];
        foreach ($items_raw as $json) {
            $decoded = json_decode((string) $json, true);
            if (is_array($decoded) && isset($decoded['post_id'], $decoded['site_id'])) {
                $to_delete[] = [
                    'post_id' => (int) $decoded['post_id'],
                    'site_id' => sanitize_text_field((string) $decoded['site_id']),
                ];
            }
        }

        if (empty($to_delete)) {
            wp_safe_redirect($this->get_admin_redirect_url('posts', 'invalid_request'));
            exit();
        }

        $deleted = cbdc_delete_posts_by_ids($to_delete);
        $this->flush_all_caches();
        wp_safe_redirect($this->get_admin_redirect_url('posts', $deleted > 0 ? 'posts_deleted' : 'nothing_to_delete'));
        exit();
    }

    public function handle_delete_post_single()
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Access denied.', 'codingbunny-database-cleaner'));
        }

        $post_id = isset($_GET['post_id']) ? absint(wp_unslash($_GET['post_id'])) : 0;
        $site_id = isset($_GET['site_id']) ? sanitize_text_field(wp_unslash($_GET['site_id'])) : (string) get_current_blog_id();

        if ($post_id <= 0) {
            wp_safe_redirect($this->get_admin_redirect_url('posts', 'invalid_request'));
            exit();
        }

        check_admin_referer('cbdc_delete_post_single_' . $post_id . '_' . $site_id, 'cbdc_nonce');

        $deleted = cbdc_delete_posts_by_ids([['post_id' => $post_id, 'site_id' => $site_id]]);
        $this->flush_all_caches();
        wp_safe_redirect($this->get_admin_redirect_url('posts', $deleted > 0 ? 'posts_deleted' : 'invalid_request'));
        exit();
    }

    public function handle_delete_revisions()
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Access denied.', 'codingbunny-database-cleaner'));
        }
        check_admin_referer('cbdc_delete_revisions', 'cbdc_nonce');
        $deleted = cbdc_delete_posts_by_cleanup_type('revision');
        $this->flush_all_caches();
        wp_safe_redirect($this->get_admin_redirect_url('posts', $deleted > 0 ? 'posts_deleted' : 'nothing_to_delete'));
        exit();
    }

    public function handle_delete_auto_drafts()
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Access denied.', 'codingbunny-database-cleaner'));
        }
        check_admin_referer('cbdc_delete_auto_drafts', 'cbdc_nonce');
        $deleted = cbdc_delete_posts_by_cleanup_type('auto-draft');
        $this->flush_all_caches();
        wp_safe_redirect($this->get_admin_redirect_url('posts', $deleted > 0 ? 'posts_deleted' : 'nothing_to_delete'));
        exit();
    }

    public function handle_delete_trash_posts()
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Access denied.', 'codingbunny-database-cleaner'));
        }
        check_admin_referer('cbdc_delete_trash_posts', 'cbdc_nonce');
        $deleted = cbdc_delete_posts_by_cleanup_type('trash');
        $this->flush_all_caches();
        wp_safe_redirect($this->get_admin_redirect_url('posts', $deleted > 0 ? 'posts_deleted' : 'nothing_to_delete'));
        exit();
    }
}