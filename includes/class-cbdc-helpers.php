<?php
if (!defined('ABSPATH')) {
    exit();
}

trait CBDC_Admin_Helpers
{
    private function get_tab_meta_key_map()
    {
        return [
            'tables' => self::META_TABLES_STATE,
            'options' => self::META_OPTIONS_STATE,
            'postmeta' => self::META_POSTMETA_STATE,
            'usermeta' => self::META_USERMETA_STATE,
            'termmeta' => self::META_TERMMETA_STATE,
            'commentmeta' => self::META_COMMENTMETA_STATE,
            'transients' => self::META_TRANSIENTS_STATE,
            'cron' => self::META_CRON_STATE,
            'action-scheduler' => self::META_ACTION_SCHEDULER_STATE,
            'posttypes' => self::META_POSTTYPES_STATE,
            'posts' => self::META_POSTS_STATE,
            'comments' => self::META_COMMENTS_STATE,
            'term-relationships' => self::META_TERM_RELATIONSHIPS_STATE,
            'oembed' => self::META_OEMBED_STATE,
        ];
    }

    private function get_tab_state_defaults()
    {
        return [
            'tables' => ['orderby' => 'size_bytes', 'order' => 'desc', 'paged' => 1],
            'options' => ['orderby' => 'name', 'order' => 'asc', 'paged' => 1],
            'postmeta' => ['orderby' => 'meta_key', 'order' => 'asc', 'paged' => 1],
            'usermeta' => ['orderby' => 'meta_key', 'order' => 'asc', 'paged' => 1],
            'termmeta' => ['orderby' => 'meta_key', 'order' => 'asc', 'paged' => 1],
            'commentmeta' => ['orderby' => 'meta_key', 'order' => 'asc', 'paged' => 1],
            'transients' => ['orderby' => 'expiry', 'order' => 'asc', 'paged' => 1],
            'cron' => ['orderby' => 'timestamp', 'order' => 'asc', 'paged' => 1],
            'action-scheduler' => ['orderby' => 'date', 'order' => 'asc', 'paged' => 1],
            'posttypes' => ['orderby' => 'total', 'order' => 'desc', 'paged' => 1],
            'posts' => ['orderby' => 'post_id', 'order' => 'desc', 'paged' => 1],
            'comments' => ['orderby' => 'comment_id', 'order' => 'desc', 'paged' => 1],
            'term-relationships' => ['orderby' => 'object_id', 'order' => 'asc', 'paged' => 1],
            'oembed' => ['orderby' => 'meta_key', 'order' => 'asc', 'paged' => 1],
        ];
    }

    protected function get_persisted_state($tab)
    {
        $defaults = $this->get_tab_state_defaults();
        $default = isset($defaults[$tab]) ? $defaults[$tab] : $defaults['tables'];

        $meta_keys = $this->get_tab_meta_key_map();
        $key = isset($meta_keys[$tab]) ? $meta_keys[$tab] : self::META_TABLES_STATE;
        $meta = get_user_meta(get_current_user_id(), $key, true);

        if (!is_array($meta)) {
            return $default;
        }

        $state = array_merge($default, $meta);
        $state['orderby'] = sanitize_text_field((string) $state['orderby']);
        $state['order'] = sanitize_text_field((string) $state['order']);
        $state['paged'] = max(1, absint($state['paged']));

        return $state;
    }

    protected function set_persisted_state($tab, $state)
    {
        if (!is_array($state)) {
            return;
        }

        $meta_keys = $this->get_tab_meta_key_map();
        $key = isset($meta_keys[$tab]) ? $meta_keys[$tab] : self::META_TABLES_STATE;

        update_user_meta(get_current_user_id(), $key, [
            'orderby' => isset($state['orderby']) ? sanitize_text_field((string) $state['orderby']) : '',
            'order' => isset($state['order']) ? sanitize_text_field((string) $state['order']) : '',
            'paged' => isset($state['paged']) ? max(1, absint($state['paged'])) : 1,
        ]);
    }

    protected function flush_all_caches()
    {
        wp_cache_delete('cbdc_cleanup_summary', 'transient');
        wp_cache_delete('cbdc_cleanup_summary_by_tab', 'transient');

        $flush_functions = [
            'cbdc_flush_tables_cache',
            'cbdc_flush_options_cache',
            'cbdc_flush_transients_cache',
            'cbdc_flush_postmeta_cache',
            'cbdc_flush_usermeta_cache',
            'cbdc_flush_termmeta_cache',
            'cbdc_flush_commentmeta_cache',
            'cbdc_flush_cron_cache',
            'cbdc_flush_as_cache',
            'cbdc_flush_posttypes_cache',
            'cbdc_flush_posts_cache',
            'cbdc_flush_comments_cache',
            'cbdc_flush_term_relationships_cache',
            'cbdc_flush_oembed_cache',
        ];

        foreach ($flush_functions as $fn) {
            if (function_exists($fn)) {
                $fn();
            }
        }

        if ((bool) apply_filters('cbdc_run_analyze_after_flush', true)) {
            $this->run_analyze_tables();
        }
    }

    protected function run_analyze_tables()
    {
        global $wpdb;

        $prefix = $wpdb->esc_like($wpdb->prefix);

        $tables = $wpdb->get_col($wpdb->prepare('SHOW TABLES LIKE %s', $prefix . '%'));

        if (empty($tables)) {
            return;
        }

        $max = (int) apply_filters('cbdc_analyze_tables_max', 50);
        $tables = array_slice($tables, 0, $max);

        foreach ($tables as $table) {
            $wpdb->query($wpdb->prepare('ANALYZE TABLE %i', $table));
        }
    }

    protected function print_admin_notice($notice)
    {
        $map = [
            'table_deleted' => ['updated', __('Table deleted.', 'codingbunny-database-cleaner')],
            'option_deleted' => ['updated', __('Option deleted.', 'codingbunny-database-cleaner')],
            'autoload_updated' => ['updated', __('Autoload updated.', 'codingbunny-database-cleaner')],
            'table_optimized' => ['updated', __('Table optimized.', 'codingbunny-database-cleaner')],
            'table_converted' => ['updated', __('Table converted to InnoDB.', 'codingbunny-database-cleaner')],
            'postmeta_deleted' => ['updated', __('Post meta deleted.', 'codingbunny-database-cleaner')],
            'usermeta_deleted' => ['updated', __('User meta deleted.', 'codingbunny-database-cleaner')],
            'termmeta_deleted' => ['updated', __('Term meta deleted.', 'codingbunny-database-cleaner')],
            'commentmeta_deleted' => ['updated', __('Comment meta deleted.', 'codingbunny-database-cleaner')],
            'transients_deleted' => ['updated', __('Transients deleted.', 'codingbunny-database-cleaner')],
            'cron_deleted' => ['updated', __('Cron events deleted.', 'codingbunny-database-cleaner')],
            'as_deleted' => ['updated', __('Action Scheduler actions deleted.', 'codingbunny-database-cleaner')],
            'as_log_deleted' => ['updated', __('Action Scheduler logs deleted.', 'codingbunny-database-cleaner')],
            'posts_deleted' => ['updated', __('Posts deleted.', 'codingbunny-database-cleaner')],
            'comments_deleted' => ['updated', __('Comments deleted.', 'codingbunny-database-cleaner')],
            'tr_deleted' => ['updated', __('Term relationships deleted.', 'codingbunny-database-cleaner')],
            'oembed_deleted' => ['updated', __('oEmbed cache deleted.', 'codingbunny-database-cleaner')],
            'cache_flushed' => ['updated', __('Data refreshed successfully.', 'codingbunny-database-cleaner')],
            'enhanced_cleanup_done' => ['updated', __('Enhanced cleanup completed successfully. Your database has been optimized.', 'codingbunny-database-cleaner')],
            'nothing_to_delete' => ['notice notice-warning', __('Nothing to delete.', 'codingbunny-database-cleaner')],
            'invalid_request' => ['notice notice-error', __('Invalid request.', 'codingbunny-database-cleaner')],
        ];

        $entry = isset($map[$notice]) ? $map[$notice] : $map['invalid_request'];

        echo '<div class="notice ' . esc_attr($entry[0]) . ' is-dismissible"><p>' . esc_html($entry[1]) . '</p></div>';
    }

    protected function get_current_site_id_filter()
    {
        return isset($_GET['cbdc_site_id']) ? sanitize_text_field(wp_unslash($_GET['cbdc_site_id'])) : 'all';
    }

    protected function maybe_add_site_id_arg(array $args, $site_id_filter)
    {
        if (is_multisite() && 'all' !== (string) $site_id_filter) {
            $args['cbdc_site_id'] = $site_id_filter;
        }
        return $args;
    }

    protected function print_search_bar($tab, $orderby, $order, $filter)
    {
        $search = isset($_GET['cbdc_search']) ? sanitize_text_field(wp_unslash($_GET['cbdc_search'])) : '';
        $site_id_filter = $this->get_current_site_id_filter();

        $base_args = $this->maybe_add_site_id_arg(
            [
                'page' => 'codingbunny-database-cleaner',
                'tab' => $tab,
                'orderby' => $orderby,
                'order' => $order,
                'paged' => 1,
                'status' => $filter,
            ],
            $site_id_filter
        );

        $placeholder_map = [
            'tables' => __('Search by name…', 'codingbunny-database-cleaner'),
            'options' => __('Search by name…', 'codingbunny-database-cleaner'),
            'postmeta' => __('Search by meta key…', 'codingbunny-database-cleaner'),
            'usermeta' => __('Search by meta key…', 'codingbunny-database-cleaner'),
            'termmeta' => __('Search by meta key…', 'codingbunny-database-cleaner'),
            'commentmeta' => __('Search by meta key…', 'codingbunny-database-cleaner'),
            'transients' => __('Search by name…', 'codingbunny-database-cleaner'),
            'cron' => __('Search by hook…', 'codingbunny-database-cleaner'),
            'action-scheduler' => __('Search by hook…', 'codingbunny-database-cleaner'),
            'posttypes' => __('Search by post type…', 'codingbunny-database-cleaner'),
            'posts' => __('Search by title…', 'codingbunny-database-cleaner'),
            'comments' => __('Search by author…', 'codingbunny-database-cleaner'),
            'term-relationships' => __('Search by term or taxonomy…', 'codingbunny-database-cleaner'),
            'oembed' => __('Search by meta key…', 'codingbunny-database-cleaner'),
        ];

        $placeholder = isset($placeholder_map[$tab]) ? $placeholder_map[$tab] : __('Search…', 'codingbunny-database-cleaner');

        echo '<form method="get" action="' . esc_url(admin_url('admin.php')) . '" class="cbdc-search-form">';

        foreach ($base_args as $arg_name => $arg_value) {
            echo '<input type="hidden" name="' . esc_attr($arg_name) . '" value="' . esc_attr($arg_value) . '" />';
        }

        echo '<div class="cbdc-search-wrap">';

        printf('<input type="search" name="cbdc_search" id="cbdc-search-input" class="cbdc-search-input" value="%s" placeholder="%s" autocomplete="off" />', esc_attr($search), esc_attr($placeholder));

        echo '<button type="submit" class="button cbdc-search-btn">' . esc_html__('Search', 'codingbunny-database-cleaner') . '</button>';

        if ('' !== $search) {
            echo '<a href="' . esc_url(add_query_arg($base_args, admin_url('admin.php'))) . '" class="button cbdc-search-clear">' . esc_html__('Clear', 'codingbunny-database-cleaner') . '</a>';
        }

        echo '</div></form>';
    }

    protected function print_filter_links($filters, $counts, $current_filter, $tab, $orderby, $order)
    {
        $search = isset($_GET['cbdc_search']) ? sanitize_text_field(wp_unslash($_GET['cbdc_search'])) : '';
        $site_id_filter = $this->get_current_site_id_filter();

        echo '<div class="cbdc-filters" role="navigation" aria-label="' . esc_attr__('Filters', 'codingbunny-database-cleaner') . '">';

        foreach ($filters as $key => $data) {
            $classes = 'cbdc-filter-link ' . $data['class'];

            if ($current_filter === $key) {
                $classes .= ' is-active';
            }

            $args = [
                'page' => 'codingbunny-database-cleaner',
                'tab' => $tab,
                'orderby' => $orderby,
                'order' => $order,
                'paged' => 1,
                'status' => $key,
            ];

            if ('' !== $search) {
                $args['cbdc_search'] = $search;
            }

            $args = $this->maybe_add_site_id_arg($args, $site_id_filter);

            printf('<a class="%1$s" href="%2$s">%3$s <span class="cbdc-filter-count">(%4$d)</span></a>', esc_attr($classes), esc_url(add_query_arg($args, admin_url('admin.php'))), esc_html($data['label']), (int) ($counts[$key] ?? 0));
        }

        echo '</div>';
    }

    protected function print_sortable_header($col, $label, $orderby, $order, $tab, $status)
    {
        $is_active = $col === $orderby;
        $next_order = $is_active && 'asc' === $order ? 'desc' : 'asc';
        $search = isset($_GET['cbdc_search']) ? sanitize_text_field(wp_unslash($_GET['cbdc_search'])) : '';
        $site_id_filter = $this->get_current_site_id_filter();

        $icon = $is_active ? ('asc' === $order ? '&#9650;' : '&#9660;') : '<span class="cbdc-sort-icon-inactive">&#9650;&#9660;</span>';

        $args = [
            'page' => 'codingbunny-database-cleaner',
            'tab' => $tab,
            'orderby' => $col,
            'order' => $next_order,
            'paged' => 1,
            'status' => $status,
        ];

        if ('' !== $search) {
            $args['cbdc_search'] = $search;
        }

        $args = $this->maybe_add_site_id_arg($args, $site_id_filter);

        printf(
            '<th class="%s"><a class="cbdc-sort-link" href="%s">%s <span class="cbdc-sort-icon">%s</span></a></th>',
            esc_attr($is_active ? 'cbdc-col-sorted' : ''),
            esc_url(add_query_arg($args, admin_url('admin.php'))),
            esc_html($label),
            $icon
        );
    }

    protected function print_pagination($current, $total, $tab, $orderby, $order, $status)
    {
        if ($total < 2) {
            return;
        }

        $current = (int) $current;
        $total = (int) $total;
        $search = isset($_GET['cbdc_search']) ? sanitize_text_field(wp_unslash($_GET['cbdc_search'])) : '';
        $site_id_filter = $this->get_current_site_id_filter();

        $build_url = function ($page) use ($tab, $orderby, $order, $status, $search, $site_id_filter) {
            $args = [
                'page' => 'codingbunny-database-cleaner',
                'tab' => $tab,
                'orderby' => $orderby,
                'order' => $order,
                'paged' => $page,
                'status' => $status,
            ];

            if ('' !== $search) {
                $args['cbdc_search'] = $search;
            }

            return add_query_arg($this->maybe_add_site_id_arg($args, $site_id_filter), admin_url('admin.php'));
        };

        $window = 2;
        $pages = [1, $total];

        for ($i = max(2, $current - $window); $i <= min($total - 1, $current + $window); $i++) {
            $pages[] = $i;
        }

        $pages = array_unique($pages);
        sort($pages);

        echo '<nav class="cbdc-pagination" role="navigation" aria-label="' . esc_attr__('Pagination', 'codingbunny-database-cleaner') . '">';

        if ($current > 1) {
            printf('<a href="%s" class="cbdc-page-link cbdc-page-prev" aria-label="%s">&#8592;</a>', esc_url($build_url($current - 1)), esc_attr__('Previous page', 'codingbunny-database-cleaner'));
        } else {
            echo '<span class="cbdc-page-link cbdc-page-disabled" aria-disabled="true">&#8592;</span>';
        }

        $prev_page = null;

        foreach ($pages as $page) {
            if (null !== $prev_page && $page - $prev_page > 1) {
                echo '<span class="cbdc-page-gap">&hellip;</span>';
            }

            if ($page === $current) {
                printf('<span class="current" aria-current="page">%d</span>', (int) $page);
            } else {
                printf('<a href="%s" class="cbdc-page-link">%d</a>', esc_url($build_url($page)), (int) $page);
            }

            $prev_page = $page;
        }

        if ($current < $total) {
            printf('<a href="%s" class="cbdc-page-link cbdc-page-next" aria-label="%s">&#8594;</a>', esc_url($build_url($current + 1)), esc_attr__('Next page', 'codingbunny-database-cleaner'));
        } else {
            echo '<span class="cbdc-page-link cbdc-page-disabled" aria-disabled="true">&#8594;</span>';
        }

        $hidden_fields = [
            'page' => 'codingbunny-database-cleaner',
            'tab' => $tab,
            'orderby' => $orderby,
            'order' => $order,
            'status' => $status,
        ];

        if ('' !== $search) {
            $hidden_fields['cbdc_search'] = $search;
        }

        if (is_multisite() && 'all' !== $site_id_filter) {
            $hidden_fields['cbdc_site_id'] = $site_id_filter;
        }

        echo '<form method="get" action="' . esc_url(admin_url('admin.php')) . '" class="cbdc-page-jump">';

        foreach ($hidden_fields as $field_name => $field_value) {
            echo '<input type="hidden" name="' . esc_attr($field_name) . '" value="' . esc_attr($field_value) . '" />';
        }

        printf(
            '<label class="cbdc-page-jump-label">%s<input type="number" name="paged" class="cbdc-page-jump-input" value="%d" min="1" max="%d" /></label>',
            esc_html__('Go to page:', 'codingbunny-database-cleaner'),
            (int) $current,
            (int) $total
        );

        echo '<button type="submit" class="button button-small cbdc-page-jump-btn">' . esc_html__('Go', 'codingbunny-database-cleaner') . '</button>';
        echo '</form>';
        echo '</nav>';
    }

    protected function get_origin_class($origin, $installed)
    {
        $class = 'cbdc-origin-text';
        $origin_norm = trim((string) $origin);

        if ('Unknown' === $origin_norm) {
            $class .= ' cbdc-origin-unknown';
        } elseif ($installed) {
            $class .= ' cbdc-origin-installed';
        } else {
            $class .= ' cbdc-origin-not-installed';
        }

        if (0 === strcasecmp($origin_norm, 'WordPress core') || 0 === strcasecmp($origin_norm, 'WordPress')) {
            $class .= ' cbdc-origin-wordpress-core';
        }

        if (0 === strcasecmp($origin_norm, 'WooCommerce')) {
            $class .= ' cbdc-origin-woocommerce';
        }

        return $class;
    }

    protected function get_engine_class($engine)
    {
        $upper = strtoupper(trim((string) $engine));
        $class = 'cbdc-engine-badge';

        if ('INNODB' === $upper) {
            $class .= ' cbdc-engine-innodb';
        } elseif ('MYISAM' === $upper) {
            $class .= ' cbdc-engine-myisam';
        } else {
            $class .= ' cbdc-engine-other';
        }

        return $class;
    }

    protected function get_admin_redirect_url($tab, $notice)
    {
        return add_query_arg(
            [
                'page' => 'codingbunny-database-cleaner',
                'tab' => $tab,
                'cbdc_notice' => $notice,
            ],
            admin_url('admin.php')
        );
    }

    protected function sanitize_string($value)
    {
        return sanitize_text_field(wp_unslash($value));
    }

    protected function sanitize_items_post()
    {
        $items_raw = isset($_POST['items']) ? (array) wp_unslash($_POST['items']) : [];
        return array_values(array_unique(array_filter(array_map('sanitize_text_field', $items_raw))));
    }

    protected function print_bulk_checkbox_column_header($id = 'cbdc-bulk-check-all', $width = '30')
    {
        echo '<th style="width:' . esc_attr($width) . 'px;text-align:center;"><input type="checkbox" id="' . esc_attr($id) . '" /></th>';
    }

    protected function print_bulk_checkbox_column_cell($item_value, $name = 'items[]', $class = 'cbdc-bulk-item')
    {
        echo '<td style="text-align:center;"><input type="checkbox" class="' . esc_attr($class) . '" name="' . esc_attr($name) . '" value="' . esc_attr($item_value) . '" /></td>';
    }

    protected function print_bulk_action_button($label, $confirm = '', $css_class = 'button button-small button-link-delete')
    {
        if ($confirm) {
            printf('<button type="submit" class="%s" onclick="return confirm(\'%s\');">%s</button>', esc_attr($css_class), esc_js($confirm), esc_html($label));
        } else {
            printf('<button type="submit" class="%s">%s</button>', esc_attr($css_class), esc_html($label));
        }
    }
    public function render_admin_notices()
    {
        $notice = isset($_GET['cbdc_notice']) ? sanitize_text_field(wp_unslash($_GET['cbdc_notice'])) : '';
        if ('' === $notice) {
            return;
        }
        $this->print_admin_notice($notice);
    }
}