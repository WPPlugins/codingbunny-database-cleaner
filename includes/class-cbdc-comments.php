<?php
if (!defined('ABSPATH')) {
    exit();
}

defined('CBDC_COMMENTS_CACHE_TTL') || define('CBDC_COMMENTS_CACHE_TTL', 2 * MINUTE_IN_SECONDS);
defined('CBDC_COMMENTS_DELETE_BATCH') || define('CBDC_COMMENTS_DELETE_BATCH', 200);
defined('CBDC_COMMENTS_BATCH_DELAY') || define('CBDC_COMMENTS_BATCH_DELAY', 0);
defined('CBDC_COMMENTS_MAX_DELETES_PER_OPERATION') || define('CBDC_COMMENTS_MAX_DELETES_PER_OPERATION', 10000);
defined('CBDC_ENABLE_DB_OPERATIONS_LOG') || define('CBDC_ENABLE_DB_OPERATIONS_LOG', false);
defined('CBDC_COMMENTS_CACHE_KEY_PREFIX') || define('CBDC_COMMENTS_CACHE_KEY_PREFIX', 'cbdc_comments_');
defined('CBDC_COMMENTS_PER_PAGE_DEFAULT') || define('CBDC_COMMENTS_PER_PAGE_DEFAULT', 50);

function cbdc_comments_cache_key()
{
    $version = function_exists('cbdc_get_patterns_version') ? (string) cbdc_get_patterns_version() : '0';
    return CBDC_COMMENTS_CACHE_KEY_PREFIX . md5($version);
}

function cbdc_comments_cache_get($suffix)
{
    $key = cbdc_comments_cache_key() . '_' . sanitize_key((string) $suffix);
    $data = wp_cache_get($key, 'cbdc');
    return false !== $data ? $data : false;
}

function cbdc_comments_cache_set($suffix, $data)
{
    $key = cbdc_comments_cache_key() . '_' . sanitize_key((string) $suffix);
    wp_cache_set($key, $data, 'cbdc', CBDC_COMMENTS_CACHE_TTL);
}

function cbdc_flush_comments_cache()
{
    wp_cache_delete(cbdc_comments_cache_key() . '_rows', 'cbdc');
    wp_cache_flush_group('cbdc');
}

function cbdc_get_comments_site_ids()
{
    $cached = cbdc_comments_cache_get('site_ids');
    if (false !== $cached && is_array($cached)) {
        return $cached;
    }

    $site_ids = is_multisite() ? get_sites(['fields' => 'ids', 'number' => 0]) : [get_current_blog_id()];

    $site_ids = array_values(
        array_filter(array_map('intval', (array) $site_ids), static function ($id) {
            return $id > 0;
        })
    );

    cbdc_comments_cache_set('site_ids', $site_ids);
    return $site_ids;
}

function cbdc_comments_switch($site_id)
{
    if (is_multisite()) {
        switch_to_blog((int) $site_id);
    }
}

function cbdc_comments_restore()
{
    if (is_multisite()) {
        restore_current_blog();
    }
}

function cbdc_build_comments_data($search = '')
{
    global $wpdb;

    $search = sanitize_text_field((string) $search);
    $rows = [];

    foreach (cbdc_get_comments_site_ids() as $site_id) {
        cbdc_comments_switch($site_id);

        if ('' !== $search) {
            $like = '%' . $wpdb->esc_like($search) . '%';
            $db_rows = $wpdb->get_results(
                $wpdb->prepare(
                    "SELECT c.comment_ID, c.comment_post_ID, c.comment_author,
						c.comment_type, c.comment_approved,
						LENGTH(c.comment_content)         AS val_len,
						SUBSTRING(c.comment_content,1,81) AS content_preview,
						CASE WHEN p.ID IS NOT NULL THEN 1 ELSE 0 END AS post_exists
					 FROM {$wpdb->comments} c
					 LEFT JOIN {$wpdb->posts} p ON c.comment_post_ID = p.ID
					 WHERE c.comment_author LIKE %s",
                    $like
                ),
                ARRAY_A
            );
        } else {
            $db_rows = $wpdb->get_results(
                "SELECT c.comment_ID, c.comment_post_ID, c.comment_author,
					c.comment_type, c.comment_approved,
					LENGTH(c.comment_content)         AS val_len,
					SUBSTRING(c.comment_content,1,81) AS content_preview,
					CASE WHEN p.ID IS NOT NULL THEN 1 ELSE 0 END AS post_exists
				 FROM {$wpdb->comments} c
				 LEFT JOIN {$wpdb->posts} p ON c.comment_post_ID = p.ID",
                ARRAY_A
            );
        }

        foreach ((array) $db_rows as $row) {
            $comment_id = isset($row['comment_ID']) ? (int) $row['comment_ID'] : 0;
            $post_id = isset($row['comment_post_ID']) ? (int) $row['comment_post_ID'] : 0;
            $author = isset($row['comment_author']) ? (string) $row['comment_author'] : '';
            $type = isset($row['comment_type']) ? (string) $row['comment_type'] : 'comment';
            $approved = isset($row['comment_approved']) ? (string) $row['comment_approved'] : '1';
            $val_len = isset($row['val_len']) ? (int) $row['val_len'] : 0;
            $raw_preview = isset($row['content_preview']) ? (string) $row['content_preview'] : '';
            $orphan = empty($row['post_exists']);

            $preview = mb_strlen($raw_preview, 'UTF-8') > 80 ? mb_substr($raw_preview, 0, 80, 'UTF-8') . '…' : $raw_preview;

            $rows[] = [
                'comment_id' => $comment_id,
                'post_id' => $post_id,
                'author' => $author,
                'type' => '' === $type ? 'comment' : $type,
                'approved' => $approved,
                'value' => $preview,
                'size_bytes' => $val_len,
                'orphan' => $orphan ? 1 : 0,
                'site_id' => $site_id,
            ];
        }

        cbdc_comments_restore();
    }

    $total_bytes = 0;
    $spam = 0;
    $trash = 0;
    $unapproved = 0;
    $orphans = 0;
    $orphan_bytes = 0;
    $pingbacks = 0;
    $trackbacks = 0;

    foreach ($rows as $r) {
        $size = isset($r['size_bytes']) ? (int) $r['size_bytes'] : 0;
        $approved = isset($r['approved']) ? (string) $r['approved'] : '1';
        $rtype = isset($r['type']) ? (string) $r['type'] : '';
        $total_bytes += $size;
        if ('spam' === $approved) {
            $spam++;
        } elseif ('trash' === $approved) {
            $trash++;
        } elseif ('0' === $approved) {
            $unapproved++;
        }
        if (!empty($r['orphan'])) {
            $orphans++;
            $orphan_bytes += $size;
        }
        if ('pingback' === $rtype) {
            $pingbacks++;
        }
        if ('trackback' === $rtype) {
            $trackbacks++;
        }
    }

    return [
        'rows' => $rows,
        'summary' => [
            'count' => count($rows),
            'spam' => $spam,
            'trash' => $trash,
            'unapproved' => $unapproved,
            'orphans' => $orphans,
            'orphan_bytes' => $orphan_bytes,
            'pingbacks' => $pingbacks,
            'trackbacks' => $trackbacks,
            'total_bytes' => $total_bytes,
        ],
    ];
}

function cbdc_get_comments_payload($search = '')
{
    $search = sanitize_text_field((string) $search);
    $suffix = '' === $search ? 'rows' : 'rows_' . md5($search);

    $cached = cbdc_comments_cache_get($suffix);
    if (false !== $cached && is_array($cached)) {
        return $cached;
    }

    $data = cbdc_build_comments_data($search);
    cbdc_comments_cache_set($suffix, $data);
    return $data;
}

function cbdc_get_comments_info($search = '')
{
    $payload = cbdc_get_comments_payload($search);
    return isset($payload['rows']) && is_array($payload['rows']) ? $payload['rows'] : [];
}

function cbdc_get_comments_count()
{
    $payload = cbdc_get_comments_payload('');
    return isset($payload['summary']['count']) ? (int) $payload['summary']['count'] : 0;
}

function cbdc_get_comments_summary()
{
    $payload = cbdc_get_comments_payload('');
    return isset($payload['summary']) && is_array($payload['summary']) ? $payload['summary'] : [];
}

function cbdc_delete_comments_by_ids($comment_ids_with_site)
{
    if (empty($comment_ids_with_site)) {
        return 0;
    }

    $deleted = 0;
    $by_site = [];
    $max = (int) apply_filters('cbdc_comments_max_deletes_per_operation', CBDC_COMMENTS_MAX_DELETES_PER_OPERATION);
    $batch = max(1, (int) apply_filters('cbdc_comments_delete_batch', CBDC_COMMENTS_DELETE_BATCH));
    $delay = (int) apply_filters('cbdc_comments_batch_delay', CBDC_COMMENTS_BATCH_DELAY);

    foreach ((array) $comment_ids_with_site as $row) {
        if (is_array($row) && isset($row['comment_id'], $row['site_id'])) {
            $by_site[(int) $row['site_id']][] = (int) $row['comment_id'];
        } else {
            $by_site[get_current_blog_id()][] = (int) $row;
        }
    }

    foreach ($by_site as $site_id => $ids) {
        cbdc_comments_switch($site_id);

        $ids = array_values(array_unique(array_filter($ids)));
        if (count($ids) > $max) {
            $ids = array_slice($ids, 0, $max);
        }

        foreach (array_chunk($ids, $batch) as $chunk) {
            foreach ($chunk as $id) {
                if (wp_delete_comment((int) $id, true)) {
                    $deleted++;
                }
            }
            if ($delay > 0) {
                sleep($delay);
            }
        }

        cbdc_comments_restore();
    }

    if ($deleted > 0) {
        cbdc_flush_comments_cache();
    }

    return $deleted;
}

function cbdc_delete_comments_by_status($status, $site_id_filter = 'all')
{
    global $wpdb;

    $allowed = ['spam', 'trash', '0'];
    if (!in_array($status, $allowed, true)) {
        return 0;
    }

    $multisite = is_multisite();
    $site_ids = $multisite && 'all' !== $site_id_filter ? [(int) $site_id_filter] : cbdc_get_comments_site_ids();

    $deleted = 0;
    $max = (int) apply_filters('cbdc_comments_max_deletes_per_operation', CBDC_COMMENTS_MAX_DELETES_PER_OPERATION);
    $batch = max(1, (int) apply_filters('cbdc_comments_delete_batch', CBDC_COMMENTS_DELETE_BATCH));
    $delay = (int) apply_filters('cbdc_comments_batch_delay', CBDC_COMMENTS_BATCH_DELAY);

    foreach ($site_ids as $site_id) {
        cbdc_comments_switch($site_id);

        $ids = $wpdb->get_col($wpdb->prepare("SELECT comment_ID FROM {$wpdb->comments} WHERE comment_approved = %s", $status));

        if (!empty($ids)) {
            $ids = array_values(array_map('intval', $ids));
            if (count($ids) > $max) {
                $ids = array_slice($ids, 0, $max);
            }
            foreach (array_chunk($ids, $batch) as $chunk) {
                foreach ($chunk as $id) {
                    if (wp_delete_comment((int) $id, true)) {
                        $deleted++;
                    }
                }
                if ($delay > 0) {
                    sleep($delay);
                }
            }
        }

        cbdc_comments_restore();
    }

    if ($deleted > 0) {
        cbdc_flush_comments_cache();
    }

    return $deleted;
}

function cbdc_delete_orphan_comments($site_id_filter = 'all')
{
    global $wpdb;

    $multisite = is_multisite();
    $site_ids = $multisite && 'all' !== $site_id_filter ? [(int) $site_id_filter] : cbdc_get_comments_site_ids();

    $deleted = 0;
    $max = (int) apply_filters('cbdc_comments_max_deletes_per_operation', CBDC_COMMENTS_MAX_DELETES_PER_OPERATION);
    $batch = max(1, (int) apply_filters('cbdc_comments_delete_batch', CBDC_COMMENTS_DELETE_BATCH));
    $delay = (int) apply_filters('cbdc_comments_batch_delay', CBDC_COMMENTS_BATCH_DELAY);

    foreach ($site_ids as $site_id) {
        cbdc_comments_switch($site_id);

        $ids = $wpdb->get_col(
            "SELECT c.comment_ID
			 FROM {$wpdb->comments} c
			 LEFT JOIN {$wpdb->posts} p ON c.comment_post_ID = p.ID
			 WHERE p.ID IS NULL"
        );

        if (!empty($ids)) {
            $ids = array_values(array_map('intval', $ids));
            if (count($ids) > $max) {
                $ids = array_slice($ids, 0, $max);
            }
            foreach (array_chunk($ids, $batch) as $chunk) {
                foreach ($chunk as $id) {
                    if (wp_delete_comment((int) $id, true)) {
                        $deleted++;
                    }
                }
                if ($delay > 0) {
                    sleep($delay);
                }
            }
        }

        cbdc_comments_restore();
    }

    if ($deleted > 0) {
        cbdc_flush_comments_cache();
    }

    return $deleted;
}

function cbdc_delete_comments_by_type($type, $site_id_filter = 'all')
{
    global $wpdb;

    $allowed = ['pingback', 'trackback'];
    if (!in_array($type, $allowed, true)) {
        return 0;
    }

    $multisite = is_multisite();
    $site_ids = $multisite && 'all' !== $site_id_filter ? [(int) $site_id_filter] : cbdc_get_comments_site_ids();

    $deleted = 0;
    $max = (int) apply_filters('cbdc_comments_max_deletes_per_operation', CBDC_COMMENTS_MAX_DELETES_PER_OPERATION);
    $batch = max(1, (int) apply_filters('cbdc_comments_delete_batch', CBDC_COMMENTS_DELETE_BATCH));
    $delay = (int) apply_filters('cbdc_comments_batch_delay', CBDC_COMMENTS_BATCH_DELAY);

    foreach ($site_ids as $site_id) {
        cbdc_comments_switch($site_id);

        $ids = $wpdb->get_col($wpdb->prepare("SELECT comment_ID FROM {$wpdb->comments} WHERE comment_type = %s", $type));

        if (!empty($ids)) {
            $ids = array_values(array_map('intval', $ids));
            if (count($ids) > $max) {
                $ids = array_slice($ids, 0, $max);
            }
            foreach (array_chunk($ids, $batch) as $chunk) {
                foreach ($chunk as $id) {
                    if (wp_delete_comment((int) $id, true)) {
                        $deleted++;
                    }
                }
                if ($delay > 0) {
                    sleep($delay);
                }
            }
        }

        cbdc_comments_restore();
    }

    if ($deleted > 0) {
        cbdc_flush_comments_cache();
    }

    return $deleted;
}

trait CBDC_Admin_Comments
{
    protected function get_comments_tab_counts(array $all_rows, $site_id_filter = 'all')
    {
        $cache_suffix = 'tabcounts_' . md5($site_id_filter);
        $cached = cbdc_comments_cache_get($cache_suffix);
        if (false !== $cached && is_array($cached)) {
            return $cached;
        }

        $counts = [
            'all' => 0,
            'approved' => 0,
            'unapproved' => 0,
            'spam' => 0,
            'trash' => 0,
            'orphan' => 0,
            'pingback' => 0,
            'trackback' => 0,
        ];

        foreach ($all_rows as $row) {
            if ('all' !== $site_id_filter && (string) $row['site_id'] !== (string) $site_id_filter) {
                continue;
            }
            $approved = isset($row['approved']) ? (string) $row['approved'] : '1';
            $rtype = isset($row['type']) ? (string) $row['type'] : '';
            $counts['all']++;
            if ('1' === $approved) {
                $counts['approved']++;
            } elseif ('0' === $approved) {
                $counts['unapproved']++;
            } elseif ('spam' === $approved) {
                $counts['spam']++;
            } elseif ('trash' === $approved) {
                $counts['trash']++;
            }
            if (!empty($row['orphan'])) {
                $counts['orphan']++;
            }
            if ('pingback' === $rtype) {
                $counts['pingback']++;
            }
            if ('trackback' === $rtype) {
                $counts['trackback']++;
            }
        }

        cbdc_comments_cache_set($cache_suffix, $counts);
        return $counts;
    }

    protected function get_site_filter_options_comments()
    {
        if (!is_multisite()) {
            return [];
        }

        $options = [];
        foreach (get_sites(['fields' => 'ids', 'number' => 0]) as $site_id) {
            $info = get_blog_details($site_id);
            $options[$site_id] = $info ? sprintf(__('Site %1$d — %2$s', 'codingbunny-database-cleaner'), $site_id, $info->blogname) : sprintf(__('Site %d', 'codingbunny-database-cleaner'), $site_id);
        }

        return $options;
    }

    protected function render_comments_page($orderby = '', $order = '', $paged = 0, $status = '')
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Access denied.', 'codingbunny-database-cleaner'));
        }

        $sortable_cols = ['comment_id', 'post_id', 'author', 'type', 'approved', 'size_bytes', 'site_id'];
        $allowed_filters = ['all', 'approved', 'unapproved', 'spam', 'trash', 'orphan', 'pingback', 'trackback'];

        $nonce_view_value = isset($_GET['cbdc_nonce_view']) ? sanitize_text_field(wp_unslash($_GET['cbdc_nonce_view'])) : '';

        if ($nonce_view_value && !wp_verify_nonce($nonce_view_value, 'cbdc_comments_view')) {
            wp_die(esc_html__('Security check failed.', 'codingbunny-database-cleaner'));
        }

        $orderby = isset($_GET['orderby']) ? sanitize_text_field(wp_unslash($_GET['orderby'])) : ($orderby ?: 'comment_id');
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
                        'tab' => 'comments',
                        'cbdc_site_id' => $raw_site_id_filter,
                        'cbdc_nonce_view' => wp_create_nonce('cbdc_comments_view'),
                    ],
                    admin_url('admin.php')
                )
            );
            exit();
        }

        $site_id_filter = $raw_site_id_filter;
        $orderby = in_array($orderby, $sortable_cols, true) ? $orderby : 'comment_id';
        $order = 'desc' === strtolower($order) ? 'desc' : 'asc';
        $filter = in_array($filter, $allowed_filters, true) ? $filter : 'all';
        $paged = max(1, $paged);
        $per_page = CBDC_COMMENTS_PER_PAGE_DEFAULT;

        $all_rows_raw = cbdc_get_comments_info('');
        $site_opts = $this->get_site_filter_options_comments();
        $counts = $this->get_comments_tab_counts($all_rows_raw, $site_id_filter);
        $rows = $all_rows_raw;

        if ('all' !== $site_id_filter) {
            $rows = array_values(
                array_filter($rows, static function ($row) use ($site_id_filter) {
                    return (string) $row['site_id'] === (string) $site_id_filter;
                })
            );
        }

        switch ($filter) {
            case 'approved':
                $rows = array_values(
                    array_filter($rows, static function ($r) {
                        return '1' === (isset($r['approved']) ? (string) $r['approved'] : '');
                    })
                );
                break;
            case 'unapproved':
                $rows = array_values(
                    array_filter($rows, static function ($r) {
                        return '0' === (isset($r['approved']) ? (string) $r['approved'] : '');
                    })
                );
                break;
            case 'spam':
                $rows = array_values(
                    array_filter($rows, static function ($r) {
                        return 'spam' === (isset($r['approved']) ? (string) $r['approved'] : '');
                    })
                );
                break;
            case 'trash':
                $rows = array_values(
                    array_filter($rows, static function ($r) {
                        return 'trash' === (isset($r['approved']) ? (string) $r['approved'] : '');
                    })
                );
                break;
            case 'orphan':
                $rows = array_values(
                    array_filter($rows, static function ($r) {
                        return !empty($r['orphan']);
                    })
                );
                break;
            case 'pingback':
                $rows = array_values(
                    array_filter($rows, static function ($r) {
                        return 'pingback' === (isset($r['type']) ? (string) $r['type'] : '');
                    })
                );
                break;
            case 'trackback':
                $rows = array_values(
                    array_filter($rows, static function ($r) {
                        return 'trackback' === (isset($r['type']) ? (string) $r['type'] : '');
                    })
                );
                break;
        }

        if ('' !== $search) {
            $search_lc = mb_strtolower($search, 'UTF-8');
            $rows = array_values(
                array_filter($rows, static function ($r) use ($search_lc) {
                    $author = mb_strtolower(isset($r['author']) ? $r['author'] : '', 'UTF-8');
                    return false !== mb_strpos($author, $search_lc, 0, 'UTF-8');
                })
            );
        }

        usort($rows, static function ($a, $b) use ($orderby, $order) {
            if (in_array($orderby, ['comment_id', 'post_id', 'size_bytes', 'site_id'], true)) {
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
        echo esc_html__('About Comments', 'codingbunny-database-cleaner');
        echo '</summary>';
        echo '<div class="cbdc-info__content">';
        echo '<h4>' . esc_html__('What are WordPress Comments?', 'codingbunny-database-cleaner') . '</h4>';
        echo '<p>' .
            esc_html__(
                'The wp_comments table stores all user interactions left on your site. This includes not only legitimate blog discussions and article replies, but also WooCommerce product reviews, pingbacks, trackbacks, and comments currently sitting in your moderation queue, spam folder, or trash.',
                'codingbunny-database-cleaner'
            ) .
            '</p>';
        echo '<h4>' . esc_html__('How do they impact your database?', 'codingbunny-database-cleaner') . '</h4>';
        echo '<p>' .
            esc_html__(
                'Spam bots can flood your website with thousands of fake comments in a very short time. Even if your anti-spam plugin catches them, keeping thousands of spam or trashed comments in the wp_comments table drastically increases your database size. This bloat slows down comment moderation dashboard loads and forces your server to work harder to render real user discussions.',
                'codingbunny-database-cleaner'
            ) .
            '</p>';
        echo '</div>';
        echo '</details>';
		
		$this->render_tab_summary_notice('comments');

        $filter_options = [
            'all' => __('All comments', 'codingbunny-database-cleaner'),
            'approved' => __('Approved', 'codingbunny-database-cleaner'),
            'unapproved' => __('Pending', 'codingbunny-database-cleaner'),
            'spam' => __('Spam', 'codingbunny-database-cleaner'),
            'trash' => __('Trash', 'codingbunny-database-cleaner'),
            'orphan' => __('Orphaned', 'codingbunny-database-cleaner'),
            'pingback' => __('Pingbacks', 'codingbunny-database-cleaner'),
            'trackback' => __('Trackbacks', 'codingbunny-database-cleaner'),
        ];

        $redirect_base = add_query_arg(
            array_filter([
                'page' => 'codingbunny-database-cleaner',
                'tab' => 'comments',
                'orderby' => $orderby,
                'order' => $order,
                'paged' => 1,
                'cbdc_search' => '' !== $search ? $search : null,
                'cbdc_nonce_view' => wp_create_nonce('cbdc_comments_view'),
                'cbdc_site_id' => is_multisite() && 'all' !== $site_id_filter ? $site_id_filter : null,
            ]),
            admin_url('admin.php')
        );

        echo '<div class="cbdc-filters-search" style="display:flex;align-items:flex-end;gap:16px;flex-wrap:wrap;">';
        echo '<label class="cbdc-toolbar-label" style="display:flex;flex-direction:column;gap:4px;">';
        echo '<span>' . esc_html__('Filter Comments', 'codingbunny-database-cleaner') . '</span>';
        echo '<select id="cbdc-as-status-filter" data-redirect-base="' . esc_attr(esc_url($redirect_base)) . '">';
        foreach ($filter_options as $val => $label) {
            $count = isset($counts[$val]) ? (int) $counts[$val] : 0;
            echo '<option value="' . esc_attr($val) . '"' . selected($filter, $val, false) . '>' . esc_html($label) . ' (' . esc_html(number_format_i18n($count)) . ')</option>';
        }
        echo '</select>';
        echo '</label>';

        echo '<label class="cbdc-toolbar-label" style="display:flex;flex-direction:column;gap:4px;">';
        echo '<span>' . esc_html__('Search Comments', 'codingbunny-database-cleaner') . '</span>';
        echo '<input type="search" id="cbdc-search-input" class="cbdc-search-input"' .
            ' value="' .
            esc_attr($search) .
            '"' .
            ' placeholder="' .
            esc_attr__('Search by author…', 'codingbunny-database-cleaner') .
            '"' .
            ' autocomplete="off" />';
        echo '</label>';

        if (is_multisite() && !empty($site_opts)) {
            $base_url = add_query_arg(
                [
                    'status' => $filter,
                    'orderby' => $orderby,
                    'order' => $order,
                    'cbdc_nonce_view' => wp_create_nonce('cbdc_comments_view'),
                ],
                remove_query_arg('cbdc_site_id')
            );
            echo '<label class="cbdc-toolbar-label" style="display:flex;flex-direction:column;gap:4px;">';
            echo '<span>' . esc_html__('Filter by site:', 'codingbunny-database-cleaner') . '</span>';
            echo '<select id="cbdc-comments-site-filter" onchange="window.location=\'' . esc_js(esc_url_raw($base_url)) . '&cbdc_site_id=\'+this.value;">';
            echo '<option value="all"' . selected($site_id_filter, 'all', false) . '>' . esc_html__('All sites', 'codingbunny-database-cleaner') . '</option>';
            foreach ($site_opts as $sid => $label) {
                echo '<option value="' . esc_attr((string) $sid) . '"' . selected((string) $site_id_filter, (string) $sid, false) . '>' . esc_html($label) . '</option>';
            }
            echo '</select>';
            echo '</label>';
        }

        echo '<div style="display:flex;flex-direction:row;gap:16px;margin-left:auto;">';

        echo '<label class="cbdc-toolbar-label" style="display:flex;flex-direction:column;gap:4px;">';
        echo '<span>' . esc_html__('Auto Clean Spam', 'codingbunny-database-cleaner') . '</span>';
        cbdc_auto_clean_render_select('comments-spam');
        echo '</label>';

        echo '<label class="cbdc-toolbar-label" style="display:flex;flex-direction:column;gap:4px;">';
        echo '<span>' . esc_html__('Auto Clean Trash', 'codingbunny-database-cleaner') . '</span>';
        cbdc_auto_clean_render_select('comments-trashed');
        echo '</label>';

        echo '<label class="cbdc-toolbar-label" style="display:flex;flex-direction:column;gap:4px;">';
        echo '<span>' . esc_html__('Auto Clean Orphans', 'codingbunny-database-cleaner') . '</span>';
        cbdc_auto_clean_render_select('comments-orphan');
        echo '</label>';

        echo '<label class="cbdc-toolbar-label" style="display:flex;flex-direction:column;gap:4px;">';
        echo '<span>' . esc_html__('Auto Clean Pingbacks', 'codingbunny-database-cleaner') . '</span>';
        cbdc_auto_clean_render_select('comments-pingbacks');
        echo '</label>';

        echo '<label class="cbdc-toolbar-label" style="display:flex;flex-direction:column;gap:4px;">';
        echo '<span>' . esc_html__('Auto Clean Trackbacks', 'codingbunny-database-cleaner') . '</span>';
        cbdc_auto_clean_render_select('comments-trackbacks');
        echo '</label>';

        echo '</div>';
        echo '</div>';

        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" id="cbdc-form-comments-bulk" style="margin:0;">';
        echo '<input type="hidden" name="action" value="cbdc_delete_comments_bulk" />';
        wp_nonce_field('cbdc_delete_comments_bulk', 'cbdc_nonce_bulk');

        echo '<div class="cbdc-top-actions-pagination-wrapper" style="display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;margin-bottom:1em;">';
        echo '<div style="display:flex;flex-wrap:wrap;align-items:center;gap:8px;">';

        echo '<button type="submit" id="cbdc-bulk-delete-selected-comments" name="cbdc-bulk-action" value="delete_selected"' .
            ' class="button button-small button-link-delete"' .
            ' title="' .
            esc_attr__('Delete selected comments', 'codingbunny-database-cleaner') .
            '"' .
            ' disabled' .
            ' onclick="return confirm(\'' .
            esc_js(__('Are you sure you want to delete the selected comments?', 'codingbunny-database-cleaner')) .
            '\');">';
        echo '<span class="dashicons dashicons-trash"></span> ' . esc_html__('Delete selected comments', 'codingbunny-database-cleaner');
        echo ' <span id="cbdc-bulk-selected-comments-count" style="margin-left:2px;display:none;" class="cbdc-bulk-selected-count"></span>';
        echo '</button>';

        $this->render_comments_status_button('delete_spam', $counts['spam'], __('Delete spam (%d)', 'codingbunny-database-cleaner'), __('Delete all spam comments? This action cannot be undone.', 'codingbunny-database-cleaner'));
        $this->render_comments_status_button('delete_trash', $counts['trash'], __('Delete trash (%d)', 'codingbunny-database-cleaner'), __('Delete all trashed comments? This action cannot be undone.', 'codingbunny-database-cleaner'));
        $this->render_comments_status_button('delete_orphan', $counts['orphan'], __('Delete orphan (%d)', 'codingbunny-database-cleaner'), __('Delete all orphaned comments? This action cannot be undone.', 'codingbunny-database-cleaner'));
        $this->render_comments_status_button('delete_pingbacks', $counts['pingback'], __('Delete pingbacks (%d)', 'codingbunny-database-cleaner'), __('Delete all pingbacks? This action cannot be undone.', 'codingbunny-database-cleaner'));
        $this->render_comments_status_button(
            'delete_trackbacks',
            $counts['trackback'],
            __('Delete trackbacks (%d)', 'codingbunny-database-cleaner'),
            __('Delete all trackbacks? This action cannot be undone.', 'codingbunny-database-cleaner')
        );

        echo '</div>';
        echo '<div class="cbdc-top-pagination-right" style="margin-left:auto;">';
        $this->print_pagination($paged, $pages, 'comments', $orderby, $order, $filter);
        echo '</div>';
        echo '</div>';

        $colspan = is_multisite() ? 9 : 8;
        echo '<table class="widefat cbdc-table" cellspacing="0"><thead><tr>';
        $this->print_bulk_checkbox_column_header('cbdc-bulk-check-all-comments');
        $this->print_sortable_header('comment_id', __('ID', 'codingbunny-database-cleaner'), $orderby, $order, 'comments', $filter);
        $this->print_sortable_header('post_id', __('Post ID', 'codingbunny-database-cleaner'), $orderby, $order, 'comments', $filter);
        $this->print_sortable_header('author', __('Author', 'codingbunny-database-cleaner'), $orderby, $order, 'comments', $filter);
        $this->print_sortable_header('type', __('Type', 'codingbunny-database-cleaner'), $orderby, $order, 'comments', $filter);
        $this->print_sortable_header('approved', __('Status', 'codingbunny-database-cleaner'), $orderby, $order, 'comments', $filter);
        $this->print_sortable_header('size_bytes', __('Size', 'codingbunny-database-cleaner'), $orderby, $order, 'comments', $filter);
        if (is_multisite()) {
            $this->print_sortable_header('site_id', __('Site', 'codingbunny-database-cleaner'), $orderby, $order, 'comments', $filter);
        }
        echo '<th>' . esc_html__('Actions', 'codingbunny-database-cleaner') . '</th>';
        echo '</tr></thead><tbody>';

        if (empty($page_rows)) {
            echo '<tr><td colspan="' . esc_attr($colspan) . '">' . esc_html__('No comments found.', 'codingbunny-database-cleaner') . '</td></tr>';
        } else {
            foreach ($page_rows as $row) {
                $this->render_comment_row($row);
            }
        }

        echo '</tbody></table>';
        echo '</form>';
        echo '<div class="cbdc-bottom-pagination" style="margin-top:0.5em;text-align:right;">';
        $this->print_pagination($paged, $pages, 'comments', $orderby, $order, $filter);
        echo '</div>';
    }

    private function render_comments_status_button($action_value, $count, $label_tpl, $confirm_msg)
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

    protected function render_comment_row(array $row)
    {
        $comment_id = isset($row['comment_id']) ? (int) $row['comment_id'] : 0;
        $post_id = isset($row['post_id']) ? (int) $row['post_id'] : 0;
        $author = isset($row['author']) ? (string) $row['author'] : '';
        $type = isset($row['type']) ? (string) $row['type'] : 'comment';
        $approved = isset($row['approved']) ? (string) $row['approved'] : '1';
        $size_bytes = isset($row['size_bytes']) ? (int) $row['size_bytes'] : 0;
        $site_id = isset($row['site_id']) ? $row['site_id'] : '';
        $orphan = !empty($row['orphan']);

        $status_label = $this->cbdc_comment_status_label($approved);
        $status_class = $this->cbdc_comment_status_class($approved);

        if ($orphan) {
            echo '<tr class="cbdc-row-orphan">';
        } else {
            echo '<tr>';
        }

        echo '<td style="text-align:center;"><input type="checkbox" class="cbdc-bulk-check-item-comments" name="items[]"' .
            ' value="' .
            esc_attr(wp_json_encode(['comment_id' => $comment_id, 'site_id' => $site_id])) .
            '"' .
            ' form="cbdc-form-comments-bulk" /></td>';

        echo '<td>' . esc_html($comment_id) . '</td>';

        echo '<td>';
        if ($orphan) {
            echo '<span class="cbdc-origin-not-installed">' . esc_html($post_id) . ' (' . esc_html__('orphan', 'codingbunny-database-cleaner') . ')</span>';
        } else {
            echo esc_html($post_id);
        }
        echo '</td>';

        echo '<td class="cbdc-mono">' . esc_html($author) . '</td>';
        echo '<td>' . esc_html($type) . '</td>';
        echo '<td><span class="' . esc_attr($status_class) . '">' . esc_html($status_label) . '</span></td>';
        echo '<td>' . esc_html(cbdc_format_size($size_bytes)) . '</td>';

        if (is_multisite()) {
            echo '<td>' . esc_html((string) $site_id) . '</td>';
        }

        $del_url = add_query_arg(
            [
                'action' => 'cbdc_delete_comment_single',
                'comment_id' => $comment_id,
                'site_id' => $site_id,
                'cbdc_nonce' => wp_create_nonce('cbdc_delete_comment_single_' . $comment_id . '_' . $site_id),
            ],
            admin_url('admin-post.php')
        );

        echo '<td><div class="cbdc-actions-group">';
        echo '<a href="' .
            esc_url($del_url) .
            '" class="button button-small button-link-delete"' .
            ' onclick="return confirm(\'' .
            esc_js(__('Delete this comment?', 'codingbunny-database-cleaner')) .
            '\');">' .
            '<span class="dashicons dashicons-trash"></span> ' .
            esc_html__('Delete', 'codingbunny-database-cleaner') .
            '</a>';
        echo '</div></td>';
        echo '</tr>';
    }

    private function cbdc_comment_status_label($approved)
    {
        switch ($approved) {
            case '1':
                return __('Approved', 'codingbunny-database-cleaner');
            case '0':
                return __('Pending', 'codingbunny-database-cleaner');
            case 'spam':
                return __('Spam', 'codingbunny-database-cleaner');
            case 'trash':
                return __('Trash', 'codingbunny-database-cleaner');
            default:
                return $approved;
        }
    }

    private function cbdc_comment_status_class($approved)
    {
        switch ($approved) {
            case '1':
                return 'cbdc-origin-installed';
            case '0':
                return 'cbdc-origin-unknown';
            case 'spam':
            case 'trash':
                return 'cbdc-origin-not-installed';
            default:
                return 'cbdc-origin-unknown';
        }
    }

    public function handle_delete_comments_bulk()
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Access denied.', 'codingbunny-database-cleaner'));
        }

        check_admin_referer('cbdc_delete_comments_bulk', 'cbdc_nonce_bulk');

        $allowed = ['delete_selected', 'delete_spam', 'delete_trash', 'delete_orphan', 'delete_pingbacks', 'delete_trackbacks'];
        $bulk_action = isset($_POST['cbdc-bulk-action']) ? sanitize_text_field(wp_unslash($_POST['cbdc-bulk-action'])) : '';

        if (!in_array($bulk_action, $allowed, true)) {
            wp_safe_redirect($this->get_admin_redirect_url('comments', 'invalid_request'));
            exit();
        }

        $site_id_filter = isset($_POST['cbdc_site_id']) ? sanitize_text_field(wp_unslash($_POST['cbdc_site_id'])) : 'all';

        if ('delete_spam' === $bulk_action) {
            $deleted = cbdc_delete_comments_by_status('spam', $site_id_filter);
            wp_safe_redirect($this->get_admin_redirect_url('comments', $deleted > 0 ? 'comments_deleted' : 'nothing_to_delete'));
            exit();
        }

        if ('delete_trash' === $bulk_action) {
            $deleted = cbdc_delete_comments_by_status('trash', $site_id_filter);
            wp_safe_redirect($this->get_admin_redirect_url('comments', $deleted > 0 ? 'comments_deleted' : 'nothing_to_delete'));
            exit();
        }

        if ('delete_orphan' === $bulk_action) {
            $deleted = cbdc_delete_orphan_comments($site_id_filter);
            wp_safe_redirect($this->get_admin_redirect_url('comments', $deleted > 0 ? 'comments_deleted' : 'nothing_to_delete'));
            exit();
        }

        if ('delete_pingbacks' === $bulk_action) {
            $deleted = cbdc_delete_comments_by_type('pingback', $site_id_filter);
            wp_safe_redirect($this->get_admin_redirect_url('comments', $deleted > 0 ? 'comments_deleted' : 'nothing_to_delete'));
            exit();
        }

        if ('delete_trackbacks' === $bulk_action) {
            $deleted = cbdc_delete_comments_by_type('trackback', $site_id_filter);
            wp_safe_redirect($this->get_admin_redirect_url('comments', $deleted > 0 ? 'comments_deleted' : 'nothing_to_delete'));
            exit();
        }

        $items_raw = isset($_POST['items']) ? array_map('sanitize_text_field', array_map('wp_unslash', (array) $_POST['items'])) : [];

        $to_delete = [];
        foreach ($items_raw as $json) {
            $decoded = json_decode((string) $json, true);
            if (is_array($decoded) && isset($decoded['comment_id'], $decoded['site_id'])) {
                $to_delete[] = [
                    'comment_id' => (int) $decoded['comment_id'],
                    'site_id' => sanitize_text_field((string) $decoded['site_id']),
                ];
            }
        }

        if (empty($to_delete)) {
            wp_safe_redirect($this->get_admin_redirect_url('comments', 'invalid_request'));
            exit();
        }

        $deleted = cbdc_delete_comments_by_ids($to_delete);
        $this->flush_all_caches();
        wp_safe_redirect($this->get_admin_redirect_url('comments', $deleted > 0 ? 'comments_deleted' : 'nothing_to_delete'));
        exit();
    }

    public function handle_delete_comment_single()
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Access denied.', 'codingbunny-database-cleaner'));
        }

        $comment_id = isset($_GET['comment_id']) ? absint(wp_unslash($_GET['comment_id'])) : 0;
        $site_id = isset($_GET['site_id']) ? sanitize_text_field(wp_unslash($_GET['site_id'])) : (string) get_current_blog_id();

        if ($comment_id <= 0) {
            wp_safe_redirect($this->get_admin_redirect_url('comments', 'invalid_request'));
            exit();
        }

        check_admin_referer('cbdc_delete_comment_single_' . $comment_id . '_' . $site_id, 'cbdc_nonce');

        $deleted = cbdc_delete_comments_by_ids([['comment_id' => $comment_id, 'site_id' => $site_id]]);
        $this->flush_all_caches();
        wp_safe_redirect($this->get_admin_redirect_url('comments', $deleted > 0 ? 'comments_deleted' : 'invalid_request'));
        exit();
    }

    public function handle_delete_spam_comments()
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Access denied.', 'codingbunny-database-cleaner'));
        }
        check_admin_referer('cbdc_delete_spam_comments', 'cbdc_nonce');
        $deleted = cbdc_delete_comments_by_status('spam');
        $this->flush_all_caches();
        wp_safe_redirect($this->get_admin_redirect_url('comments', $deleted > 0 ? 'comments_deleted' : 'nothing_to_delete'));
        exit();
    }

    public function handle_delete_trash_comments()
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Access denied.', 'codingbunny-database-cleaner'));
        }
        check_admin_referer('cbdc_delete_trash_comments', 'cbdc_nonce');
        $deleted = cbdc_delete_comments_by_status('trash');
        $this->flush_all_caches();
        wp_safe_redirect($this->get_admin_redirect_url('comments', $deleted > 0 ? 'comments_deleted' : 'nothing_to_delete'));
        exit();
    }

    public function handle_delete_orphan_comments()
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Access denied.', 'codingbunny-database-cleaner'));
        }
        check_admin_referer('cbdc_delete_orphan_comments', 'cbdc_nonce');
        $deleted = cbdc_delete_orphan_comments();
        $this->flush_all_caches();
        wp_safe_redirect($this->get_admin_redirect_url('comments', $deleted > 0 ? 'comments_deleted' : 'nothing_to_delete'));
        exit();
    }
}