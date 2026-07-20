<?php
if (!defined('ABSPATH')) {
    exit();
}

class CBDC_Admin
{
    use CBDC_Admin_Helpers;
	use CBDC_Admin_Notice_Builder;
    use CBDC_Admin_Tables;
    use CBDC_Admin_Options;
    use CBDC_Admin_Postmeta;
    use CBDC_Admin_Usermeta;
    use CBDC_Admin_Transients;
    use CBDC_Admin_Cron;
    use CBDC_Admin_ActionScheduler;
    use CBDC_Admin_ActionScheduler_Logs;
    use CBDC_Admin_Posttypes;
    use CBDC_Admin_Posts;
    use CBDC_Admin_Comments;
    use CBDC_Admin_Termmeta;
    use CBDC_Admin_Commentmeta;
    use CBDC_Admin_Term_Relationships;
    use CBDC_Admin_OembedCache;
    use CBDC_Admin_Report;
    use CBDC_Admin_PrefixFinder;

    const META_TABLES_STATE = 'cbdc_tables_state';
    const META_OPTIONS_STATE = 'cbdc_options_state';
    const META_POSTMETA_STATE = 'cbdc_postmeta_state';
    const META_USERMETA_STATE = 'cbdc_usermeta_state';
    const META_TRANSIENTS_STATE = 'cbdc_transients_state';
    const META_CRON_STATE = 'cbdc_cron_state';
    const META_ACTION_SCHEDULER_STATE = 'cbdc_action_scheduler_state';
    const META_ACTION_SCHEDULER_LOGS_STATE = 'cbdc_action_scheduler_logs_state';
    const META_POSTTYPES_STATE = 'cbdc_posttypes_state';
    const META_POSTS_STATE = 'cbdc_posts_state';
    const META_COMMENTS_STATE = 'cbdc_comments_state';
    const META_TERMMETA_STATE = 'cbdc_termmeta_state';
    const META_COMMENTMETA_STATE = 'cbdc_commentmeta_state';
    const META_TERM_RELATIONSHIPS_STATE = 'cbdc_term_relationships_state';
    const META_OEMBED_STATE = 'cbdc_oembed_state';

    const VALID_TABS = ['tables', 'options', 'postmeta', 'usermeta', 'termmeta', 'commentmeta', 'transients', 'cron', 'action-scheduler', 'action-scheduler-logs', 'posts', 'comments', 'posttypes', 'term-relationships', 'oembed'];

    public function run(): void
    {
        add_action('admin_notices', [$this, 'render_admin_notices']);
        add_action('admin_menu', [$this, 'register_menu']);
        add_action('admin_menu', [$this, 'register_report_menu']);
        add_action('admin_enqueue_scripts', [$this, 'enqueue_assets']);

        add_action('admin_post_cbdc_submit_report', [$this, 'handle_submit_report']);

        add_action('admin_post_cbdc_delete_table', [$this, 'handle_delete_table']);
        add_action('admin_post_cbdc_optimize_table', [$this, 'handle_optimize_table']);
        add_action('admin_post_cbdc_delete_tables_bulk', [$this, 'handle_delete_tables_bulk']);
        add_action('admin_post_cbdc_convert_table_innodb', [$this, 'handle_convert_table_innodb']);
        add_action('admin_post_cbdc_convert_tables_innodb_bulk', [$this, 'handle_convert_tables_innodb_bulk']);
        add_action('admin_post_cbdc_optimize_tables_bulk', [$this, 'handle_optimize_tables_bulk']);
        add_action('admin_post_cbdc_repair_table', [$this, 'handle_repair_table']);
        add_action('admin_post_cbdc_repair_tables_bulk', [$this, 'handle_repair_tables_bulk']);

        add_action('admin_post_cbdc_delete_option', [$this, 'handle_delete_option']);
        add_action('admin_post_cbdc_set_autoload_single', [$this, 'handle_set_autoload_single']);
        add_action('admin_post_cbdc_delete_options_bulk', [$this, 'handle_delete_options_bulk']);

        add_action('admin_post_cbdc_delete_postmeta_bulk', [$this, 'handle_delete_postmeta_bulk']);
        add_action('admin_post_cbdc_delete_postmeta_single', [$this, 'handle_delete_postmeta_single']);
        add_action('admin_post_cbdc_delete_orphan_postmeta', [$this, 'handle_delete_orphan_postmeta']);

        add_action('admin_post_cbdc_delete_usermeta_bulk', [$this, 'handle_delete_usermeta_bulk']);
        add_action('admin_post_cbdc_delete_usermeta_single', [$this, 'handle_delete_usermeta_single']);
        add_action('admin_post_cbdc_delete_orphan_usermeta', [$this, 'handle_delete_orphan_usermeta']);

        add_action('admin_post_cbdc_delete_transients_bulk', [$this, 'handle_delete_transients_bulk']);
        add_action('admin_post_cbdc_delete_transient_single', [$this, 'handle_delete_transient_single']);
        add_action('admin_post_cbdc_delete_expired_transients', [$this, 'handle_delete_expired_transients']);

        add_action('admin_post_cbdc_delete_cron_bulk', [$this, 'handle_delete_cron_bulk']);
        add_action('admin_post_cbdc_delete_cron_single', [$this, 'handle_delete_cron_single']);

        add_action('admin_post_cbdc_delete_as_bulk', [$this, 'handle_delete_as_bulk']);
        add_action('admin_post_cbdc_delete_as_single', [$this, 'handle_delete_as_single']);

        add_action('admin_post_cbdc_delete_as_logs_bulk', [$this, 'handle_delete_as_logs_bulk']);
        add_action('admin_post_cbdc_delete_as_log_single', [$this, 'handle_delete_as_log_single']);

        add_action('admin_post_cbdc_delete_posttypes_bulk', [$this, 'handle_delete_posttypes_bulk']);
        add_action('admin_post_cbdc_delete_posts_by_type', [$this, 'handle_delete_posts_by_type']);
        add_action('admin_post_cbdc_delete_posts_by_status', [$this, 'handle_delete_posts_by_status']);
        add_action('admin_post_cbdc_delete_all_revisions', [$this, 'handle_delete_all_revisions']);
        add_action('admin_post_cbdc_delete_all_auto_drafts', [$this, 'handle_delete_all_auto_drafts']);
        add_action('admin_post_cbdc_delete_all_trashed_posts', [$this, 'handle_delete_all_trashed_posts']);

        add_action('admin_post_cbdc_delete_posts_bulk', [$this, 'handle_delete_posts_bulk']);
        add_action('admin_post_cbdc_delete_post_single', [$this, 'handle_delete_post_single']);
        add_action('admin_post_cbdc_delete_revisions', [$this, 'handle_delete_revisions']);
        add_action('admin_post_cbdc_delete_auto_drafts', [$this, 'handle_delete_auto_drafts']);
        add_action('admin_post_cbdc_delete_trash_posts', [$this, 'handle_delete_trash_posts']);

        add_action('admin_post_cbdc_delete_comments_bulk', [$this, 'handle_delete_comments_bulk']);
        add_action('admin_post_cbdc_delete_comment_single', [$this, 'handle_delete_comment_single']);
        add_action('admin_post_cbdc_delete_spam_comments', [$this, 'handle_delete_spam_comments']);
        add_action('admin_post_cbdc_delete_trash_comments', [$this, 'handle_delete_trash_comments']);
        add_action('admin_post_cbdc_delete_orphan_comments', [$this, 'handle_delete_orphan_comments']);

        add_action('admin_post_cbdc_delete_termmeta_bulk', [$this, 'handle_delete_termmeta_bulk']);
        add_action('admin_post_cbdc_delete_termmeta_single', [$this, 'handle_delete_termmeta_single']);
        add_action('admin_post_cbdc_delete_orphan_termmeta', [$this, 'handle_delete_orphan_termmeta']);

        add_action('admin_post_cbdc_delete_commentmeta_bulk', [$this, 'handle_delete_commentmeta_bulk']);
        add_action('admin_post_cbdc_delete_commentmeta_single', [$this, 'handle_delete_commentmeta_single']);
        add_action('admin_post_cbdc_delete_orphan_commentmeta', [$this, 'handle_delete_orphan_commentmeta']);

        add_action('admin_post_cbdc_delete_term_relationships_bulk', [$this, 'handle_delete_term_relationships_bulk']);
        add_action('admin_post_cbdc_delete_term_relationship_single', [$this, 'handle_delete_term_relationship_single']);

        add_action('admin_post_cbdc_delete_oembed_bulk', [$this, 'handle_delete_oembed_bulk']);
        add_action('admin_post_cbdc_delete_oembed_single', [$this, 'handle_delete_oembed_single']);

        add_action('admin_post_cbdc_enhanced_cleanup', [$this, 'handle_enhanced_cleanup']);

        $this->register_prefix_finder_hooks();
    }

    private function get_orphaned_meta_count_and_bytes(string $meta_table, string $meta_fk, string $parent_table, string $parent_pk): array
    {
        global $wpdb;
        $row = $wpdb->get_row("SELECT COUNT(*) AS cnt, COALESCE(SUM(LENGTH(meta_key) + LENGTH(meta_value)), 0) AS sz FROM {$meta_table} m LEFT JOIN {$parent_table} p ON p.{$parent_pk} = m.{$meta_fk} WHERE p.{$parent_pk} IS NULL");
        return [
            'count' => $row ? (int) $row->cnt : 0,
            'bytes' => $row ? (int) $row->sz : 0,
        ];
    }

    private function get_unused_meta_count_and_bytes(string $meta_table, array $keys): array
    {
        if (empty($keys)) {
            return ['count' => 0, 'bytes' => 0];
        }
        if (!in_array($meta_table, $this->allowed_meta_tables, true)) {
            return ['count' => 0, 'bytes' => 0];
        }

        global $wpdb;
        $placeholders = implode(',', array_fill(0, count($keys), '%s'));
        $query = "SELECT COUNT(*) AS cnt, COALESCE(SUM(LENGTH(meta_key) + LENGTH(meta_value)), 0) AS sz FROM `{$meta_table}` WHERE meta_key IN ({$placeholders})";
        $row = $wpdb->get_row($wpdb->prepare($query, ...array_values($keys)));
        return [
            'count' => $row ? (int) $row->cnt : 0,
            'bytes' => $row ? (int) $row->sz : 0,
        ];
    }

    private function get_postmeta_count_and_bytes(): array
    {
        $counts = $this->get_postmeta_tab_counts('all', '');
        $bytes = 0;
        global $wpdb;

        foreach (cbdc_get_postmeta_site_ids() as $site_id) {
            cbdc_postmeta_switch($site_id);
            $keys = cbdc_postmeta_classify_keys($site_id, '')['not-used'];
            if (!empty($keys)) {
                $placeholders = implode(',', array_fill(0, count($keys), '%s'));
                $bytes += (int) $wpdb->get_var($wpdb->prepare("SELECT COALESCE(SUM(LENGTH(meta_key) + LENGTH(meta_value)), 0) FROM {$wpdb->postmeta} WHERE meta_key IN ({$placeholders})", ...$keys));
            }
            $orphaned_ids = cbdc_postmeta_get_orphaned_meta_ids($site_id, '');
            if (!empty($orphaned_ids)) {
                $placeholders = implode(',', array_fill(0, count($orphaned_ids), '%d'));
                $bytes += (int) $wpdb->get_var($wpdb->prepare("SELECT COALESCE(SUM(LENGTH(meta_key) + LENGTH(meta_value)), 0) FROM {$wpdb->postmeta} WHERE meta_id IN ({$placeholders})", ...$orphaned_ids));
            }
            cbdc_postmeta_restore();
        }

        return [
            'count' => (int) ($counts['orphaned'] ?? 0) + (int) ($counts['not-used'] ?? 0),
            'bytes' => $bytes,
        ];
    }

    private function get_usermeta_count_and_bytes(): array
    {
        $counts = $this->get_usermeta_tab_counts('');
        $bytes = 0;
        global $wpdb;

        $keys = cbdc_usermeta_classify_keys('')['not-used'];
        if (!empty($keys)) {
            $placeholders = implode(',', array_fill(0, count($keys), '%s'));
            $bytes += (int) $wpdb->get_var($wpdb->prepare("SELECT COALESCE(SUM(LENGTH(meta_key) + LENGTH(meta_value)), 0) FROM {$wpdb->usermeta} WHERE meta_key IN ({$placeholders})", ...$keys));
        }
        $orphaned_ids = cbdc_usermeta_get_orphaned_meta_ids('');
        if (!empty($orphaned_ids)) {
            $placeholders = implode(',', array_fill(0, count($orphaned_ids), '%d'));
            $bytes += (int) $wpdb->get_var($wpdb->prepare("SELECT COALESCE(SUM(LENGTH(meta_key) + LENGTH(meta_value)), 0) FROM {$wpdb->usermeta} WHERE umeta_id IN ({$placeholders})", ...$orphaned_ids));
        }

        return [
            'count' => (int) ($counts['orphaned'] ?? 0) + (int) ($counts['not-used'] ?? 0),
            'bytes' => $bytes,
        ];
    }

    private function get_termmeta_count_and_bytes(): array
    {
        $counts = $this->get_termmeta_tab_counts('all', '');
        $bytes = 0;
        global $wpdb;

        foreach (cbdc_get_termmeta_site_ids() as $site_id) {
            cbdc_termmeta_switch($site_id);
            $keys = cbdc_termmeta_classify_keys($site_id, '')['not-used'];
            if (!empty($keys)) {
                $placeholders = implode(',', array_fill(0, count($keys), '%s'));
                $bytes += (int) $wpdb->get_var($wpdb->prepare("SELECT COALESCE(SUM(LENGTH(meta_key) + LENGTH(meta_value)), 0) FROM {$wpdb->termmeta} WHERE meta_key IN ({$placeholders})", ...$keys));
            }
            $orphaned_ids = cbdc_termmeta_get_orphaned_meta_ids($site_id, '');
            if (!empty($orphaned_ids)) {
                $placeholders = implode(',', array_fill(0, count($orphaned_ids), '%d'));
                $bytes += (int) $wpdb->get_var($wpdb->prepare("SELECT COALESCE(SUM(LENGTH(meta_key) + LENGTH(meta_value)), 0) FROM {$wpdb->termmeta} WHERE meta_id IN ({$placeholders})", ...$orphaned_ids));
            }
            cbdc_termmeta_restore();
        }

        return [
            'count' => (int) ($counts['orphaned'] ?? 0) + (int) ($counts['not-used'] ?? 0),
            'bytes' => $bytes,
        ];
    }

    private function get_commentmeta_count_and_bytes(): array
    {
        $counts = $this->get_commentmeta_tab_counts('all', '');
        $bytes = 0;
        global $wpdb;

        foreach (cbdc_get_commentmeta_site_ids() as $site_id) {
            cbdc_commentmeta_switch($site_id);
            $keys = cbdc_commentmeta_classify_keys($site_id, '')['not-used'];
            if (!empty($keys)) {
                $placeholders = implode(',', array_fill(0, count($keys), '%s'));
                $bytes += (int) $wpdb->get_var($wpdb->prepare("SELECT COALESCE(SUM(LENGTH(meta_key) + LENGTH(meta_value)), 0) FROM {$wpdb->commentmeta} WHERE meta_key IN ({$placeholders})", ...$keys));
            }
            $orphaned_ids = cbdc_commentmeta_get_orphaned_meta_ids($site_id, '');
            if (!empty($orphaned_ids)) {
                $placeholders = implode(',', array_fill(0, count($orphaned_ids), '%d'));
                $bytes += (int) $wpdb->get_var($wpdb->prepare("SELECT COALESCE(SUM(LENGTH(meta_key) + LENGTH(meta_value)), 0) FROM {$wpdb->commentmeta} WHERE meta_id IN ({$placeholders})", ...$orphaned_ids));
            }
            cbdc_commentmeta_restore();
        }

        return [
            'count' => (int) ($counts['orphaned'] ?? 0) + (int) ($counts['not-used'] ?? 0),
            'bytes' => $bytes,
        ];
    }

    private function get_oembed_count_and_bytes(): array
    {
        global $wpdb;
        $row = $wpdb->get_row(
            $wpdb->prepare(
                "SELECT COUNT(*) AS cnt, COALESCE(SUM(LENGTH(meta_key) + LENGTH(meta_value)), 0) AS sz
				 FROM {$wpdb->postmeta}
				 WHERE meta_key LIKE %s",
                $wpdb->esc_like(CBDC_OE_META_KEY_PREFIX) . '%'
            )
        );
        return [
            'count' => $row ? (int) $row->cnt : 0,
            'bytes' => $row ? (int) $row->sz : 0,
        ];
    }

    private function get_expired_transients_count_and_bytes(): array
    {
        $now = time();

        if (function_exists('cbdc_get_transients_info')) {
            $count = 0;
            $bytes = 0;
            foreach ((array) cbdc_get_transients_info() as $row) {
                $expiry = isset($row['expiry']) ? (int) $row['expiry'] : 0;
                if ($expiry > 0 && $expiry < $now) {
                    $count++;
                    $bytes += isset($row['size_bytes']) ? (int) $row['size_bytes'] : 0;
                }
            }
            return ['count' => $count, 'bytes' => $bytes];
        }

        global $wpdb;
        $row = $wpdb->get_row(
            $wpdb->prepare(
                "SELECT COUNT(*) AS cnt, COALESCE(SUM(LENGTH(option_name) + LENGTH(option_value)), 0) AS sz
				 FROM {$wpdb->options}
				 WHERE option_name LIKE %s
				 AND option_value + 0 < UNIX_TIMESTAMP()",
                $wpdb->esc_like('_transient_timeout_') . '%'
            )
        );

        return [
            'count' => $row ? (int) $row->cnt : 0,
            'bytes' => $row ? (int) $row->sz : 0,
        ];
    }

    private function get_transients_cleanup_count_and_bytes(): array
    {
        $now = time();
        $count = 0;
        $bytes = 0;

        if (function_exists('cbdc_get_transients_info')) {
            foreach ((array) cbdc_get_transients_info('') as $row) {
                $expiry = isset($row['expiry']) ? (int) $row['expiry'] : 0;
                $expired = $expiry > 0 && $expiry < $now;
                $installed = !empty($row['installed']);
                $origin = isset($row['origin']) ? (string) $row['origin'] : 'Unknown';
                $is_unused = !$installed && 'Unknown' !== $origin && !in_array($origin, ['Core', 'WordPress', 'WordPress core'], true);

                if ($expired || $is_unused) {
                    $count++;
                    $bytes += isset($row['size_bytes']) ? (int) $row['size_bytes'] : 0;
                }
            }

            return ['count' => $count, 'bytes' => $bytes];
        }

        return $this->get_expired_transients_count_and_bytes();
    }

    private function get_unused_tables_count_and_bytes(): array
    {
        $unused_names = $this->collect_deletable_unused_tables();
        $count = count($unused_names);

        if (0 === $count) {
            return ['count' => 0, 'bytes' => 0];
        }

        $bytes = 0;
        foreach (cbdc_get_tables_info() as $row) {
            if (in_array(isset($row['name']) ? $row['name'] : '', $unused_names, true)) {
                $bytes += isset($row['size_bytes']) ? (int) $row['size_bytes'] : 0;
            }
        }

        return ['count' => $count, 'bytes' => $bytes];
    }

    private function get_term_relationships_count_and_bytes(): array
    {
        $count = $this->get_unused_term_relationships_count() + $this->get_orphaned_term_relationships_count();
        return [
            'count' => $count,
            'bytes' => $count * CBDC_REL_ROW_BYTES,
        ];
    }

    private function get_as_cleanup_count_and_bytes(): array
    {
        if (!cbdc_as_available()) {
            return ['count' => 0, 'bytes' => 0];
        }

        $counts = cbdc_as_get_counts();

        return [
            'count' => (int) ($counts['complete'] ?? 0) + (int) ($counts['failed'] ?? 0) + (int) ($counts['canceled'] ?? 0),
            'bytes' => cbdc_as_get_deletable_size_bytes(),
        ];
    }

    private function get_as_logs_cleanup_count_and_bytes(): array
    {
        if (!cbdc_as_logs_available()) {
            return ['count' => 0, 'bytes' => 0];
        }

        $summary = cbdc_get_as_log_summary();
        $sizes = function_exists('cbdc_as_log_get_tab_sizes') ? cbdc_as_log_get_tab_sizes('') : [];

        return [
            'count' => (int) ($summary['deletable'] ?? 0),
            'bytes' => (int) ($sizes['all'] ?? 0),
        ];
    }

    private function get_full_cleanup_summary(): array
    {
        $tabs = [];

        $tabs['tables'] = $this->get_unused_tables_count_and_bytes();

        $options_rows = (array) $this->collect_deletable_unused_options();
        $options_bytes = 0;
        foreach ($options_rows as $row) {
            $options_bytes += isset($row['size_bytes']) ? (int) $row['size_bytes'] : 0;
        }
        $tabs['options'] = ['count' => count($options_rows), 'bytes' => $options_bytes];

        $cron_rows = (array) $this->collect_deletable_unused_cron();
        $cron_bytes = 0;
        foreach ($cron_rows as $row) {
            $cron_bytes += isset($row['size_bytes']) ? (int) $row['size_bytes'] : 0;
        }
        $tabs['cron'] = ['count' => count($cron_rows), 'bytes' => $cron_bytes];

        $posttypes_rows = (array) $this->collect_deletable_unused_posttypes();
        $posttypes_bytes = 0;
        foreach ($posttypes_rows as $row) {
            $posttypes_bytes += isset($row['size_bytes']) ? (int) $row['size_bytes'] : 0;
        }
        $tabs['posttypes'] = ['count' => count($posttypes_rows), 'bytes' => $posttypes_bytes];

        $tabs['transients'] = $this->get_transients_cleanup_count_and_bytes();
        $tabs['postmeta'] = $this->get_postmeta_count_and_bytes();
        $tabs['usermeta'] = $this->get_usermeta_count_and_bytes();
        $tabs['termmeta'] = $this->get_termmeta_count_and_bytes();
        $tabs['commentmeta'] = $this->get_commentmeta_count_and_bytes();
        $tabs['term-relationships'] = $this->get_term_relationships_count_and_bytes();
        $tabs['oembed'] = $this->get_oembed_count_and_bytes();
        $tabs['action-scheduler'] = $this->get_as_cleanup_count_and_bytes();
        $tabs['action-scheduler-logs'] = $this->get_as_logs_cleanup_count_and_bytes();

        $pt_summary = function_exists('cbdc_get_posttypes_summary') ? cbdc_get_posttypes_summary() : [];
        $tabs['posts'] = [
            'count' => (isset($pt_summary['revisions']) ? (int) $pt_summary['revisions'] : 0) + (isset($pt_summary['auto_drafts']) ? (int) $pt_summary['auto_drafts'] : 0) + (isset($pt_summary['trashed']) ? (int) $pt_summary['trashed'] : 0),
            'bytes' =>
                (isset($pt_summary['revisions_size']) ? (int) $pt_summary['revisions_size'] : 0) +
                (isset($pt_summary['auto_drafts_size']) ? (int) $pt_summary['auto_drafts_size'] : 0) +
                (isset($pt_summary['trashed_size']) ? (int) $pt_summary['trashed_size'] : 0),
        ];

        $c_summary = function_exists('cbdc_get_comments_summary') ? cbdc_get_comments_summary() : [];
        $tabs['comments'] = [
            'count' =>
                (isset($c_summary['spam']) ? (int) $c_summary['spam'] : 0) +
                (isset($c_summary['trash']) ? (int) $c_summary['trash'] : 0) +
                (isset($c_summary['pingbacks']) ? (int) $c_summary['pingbacks'] : 0) +
                (isset($c_summary['trackbacks']) ? (int) $c_summary['trackbacks'] : 0),
            'bytes' => isset($c_summary['orphan_bytes']) ? (int) $c_summary['orphan_bytes'] : 0,
        ];

        return $tabs;
    }

    private function flush_enhanced_cleanup_caches(): void
    {
        wp_cache_delete('cbdc_dbsize_single', 'transient');
        wp_cache_delete('cbdc_db_server_info', 'transient');

        if (is_multisite()) {
            wp_cache_delete('cbdc_dbsize_' . get_current_blog_id(), 'transient');
        }

        $this->flush_all_caches();
    }

    public function handle_enhanced_cleanup(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Access denied.', 'codingbunny-database-cleaner'));
        }

        check_admin_referer('cbdc_enhanced_cleanup');

        global $wpdb;

        $deletable_tables = $this->collect_deletable_unused_tables();
        if (!empty($deletable_tables) && function_exists('cbdc_delete_tables')) {
            cbdc_delete_tables($deletable_tables);
        }

        $deletable_options = $this->collect_deletable_unused_options();
        if (!empty($deletable_options) && function_exists('cbdc_delete_options')) {
            cbdc_delete_options($deletable_options);
        }

        $deletable_postmeta = $this->collect_deletable_unused_postmeta();
        if (!empty($deletable_postmeta) && function_exists('cbdc_delete_postmeta_by_ids')) {
            $ids = $this->filter_deletable_postmeta_ids($deletable_postmeta);
            if (!empty($ids)) {
                cbdc_delete_postmeta_by_ids($ids);
            }
        } else {
            $wpdb->query(
                "DELETE pm
				 FROM {$wpdb->postmeta} pm
				 LEFT JOIN {$wpdb->posts} p ON p.ID = pm.post_id
				 WHERE p.ID IS NULL"
            );
        }

        $deletable_usermeta = $this->collect_deletable_unused_usermeta();
        if (!empty($deletable_usermeta) && function_exists('cbdc_delete_usermeta_by_ids')) {
            $ids = $this->filter_deletable_usermeta_ids($deletable_usermeta);
            if (!empty($ids)) {
                cbdc_delete_usermeta_by_ids($ids);
            }
        } else {
            $wpdb->query(
                "DELETE um
				 FROM {$wpdb->usermeta} um
				 LEFT JOIN {$wpdb->users} u ON u.ID = um.user_id
				 WHERE u.ID IS NULL"
            );
        }

        $deletable_termmeta = $this->collect_deletable_unused_termmeta();
        if (!empty($deletable_termmeta) && function_exists('cbdc_delete_termmeta_by_ids')) {
            $ids = $this->filter_deletable_termmeta_ids($deletable_termmeta);
            if (!empty($ids)) {
                cbdc_delete_termmeta_by_ids($ids);
            }
        } else {
            $wpdb->query(
                "DELETE tm
				 FROM {$wpdb->termmeta} tm
				 LEFT JOIN {$wpdb->terms} t ON t.term_id = tm.term_id
				 WHERE t.term_id IS NULL"
            );
        }

        $deletable_commentmeta = $this->collect_deletable_unused_commentmeta();
        if (!empty($deletable_commentmeta) && function_exists('cbdc_delete_commentmeta_by_ids')) {
            $ids = $this->filter_deletable_commentmeta_ids($deletable_commentmeta);
            if (!empty($ids)) {
                cbdc_delete_commentmeta_by_ids($ids);
            }
        } else {
            $wpdb->query(
                "DELETE cm
				 FROM {$wpdb->commentmeta} cm
				 LEFT JOIN {$wpdb->comments} c ON c.comment_ID = cm.comment_id
				 WHERE c.comment_ID IS NULL"
            );
        }

        $unused_tr = $this->collect_deletable_unused_term_relationships();
        if (!empty($unused_tr)) {
            $pairs = $this->filter_deletable_term_relationship_pairs($unused_tr);
            if (!empty($pairs)) {
                cbdc_delete_term_relationships_by_ids($pairs);
            }
        }

        $deletable_cron = $this->collect_deletable_unused_cron();
        if (!empty($deletable_cron) && function_exists('cbdc_delete_cron_events')) {
            $filtered_cron = $this->filter_deletable_cron_items($deletable_cron);
            if (!empty($filtered_cron)) {
                cbdc_delete_cron_events($filtered_cron);
            }
        }

        if (cbdc_as_available()) {
            foreach (['complete', 'failed', 'canceled'] as $as_status) {
                $as_ids = cbdc_collect_as_ids_by_status($as_status);
                if (!empty($as_ids)) {
                    cbdc_delete_as_actions($as_ids, $as_status);
                }
            }
        }

        if (cbdc_as_logs_available()) {
            $log_ids = [];
            foreach (['complete', 'failed', 'canceled'] as $as_status) {
                $log_ids = array_merge($log_ids, cbdc_as_log_collect_ids_by_action_status($as_status));
            }
            $log_ids = array_merge($log_ids, cbdc_as_log_collect_orphan_ids());
            $log_ids = array_values(array_unique($log_ids));
            if (!empty($log_ids)) {
                cbdc_delete_as_logs_by_ids($log_ids);
            }
        }

        $deletable_posttypes = $this->collect_deletable_unused_posttypes();
        if (!empty($deletable_posttypes)) {
            $orphan_slugs = array_filter(array_column($deletable_posttypes, 'slug'));
            foreach ($orphan_slugs as $slug) {
                $slug = sanitize_key((string) $slug);
                if ('' === $slug) {
                    continue;
                }
                $wpdb->query(
                    $wpdb->prepare(
                        "DELETE pm
						 FROM {$wpdb->postmeta} pm
						 INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
						 WHERE p.post_type = %s",
                        $slug
                    )
                );
                $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->posts} WHERE post_type = %s", $slug));
            }
        }

        if (function_exists('cbdc_delete_posts_by_cleanup_type')) {
            cbdc_delete_posts_by_cleanup_type('revision');
            cbdc_delete_posts_by_cleanup_type('auto-draft');
            cbdc_delete_posts_by_cleanup_type('trash');
        } else {
            $wpdb->query("DELETE FROM {$wpdb->posts} WHERE post_type = 'revision'");
            $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->posts} WHERE post_status = %s", 'auto-draft'));
            $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->posts} WHERE post_status = %s", 'trash'));
        }

        if (function_exists('cbdc_get_transients_info')) {
            $now = time();
            foreach ((array) cbdc_get_transients_info('') as $row) {
                $expiry = isset($row['expiry']) ? (int) $row['expiry'] : 0;
                $expired = $expiry > 0 && $expiry < $now;
                $installed = !empty($row['installed']);
                $origin = isset($row['origin']) ? (string) $row['origin'] : 'Unknown';
                $is_unused = !$installed && 'Unknown' !== $origin && !in_array($origin, ['Core', 'WordPress', 'WordPress core'], true);

                if (($expired || $is_unused) && !empty($row['name'])) {
                    delete_transient((string) $row['name']);
                }
            }
        } elseif (function_exists('cbdc_delete_expired_transients')) {
            cbdc_delete_expired_transients();
        } else {
            $expired_timeout_keys = $wpdb->get_col(
                $wpdb->prepare(
                    "SELECT option_name
					 FROM {$wpdb->options}
					 WHERE option_name LIKE %s
					 AND option_value + 0 < UNIX_TIMESTAMP()",
                    $wpdb->esc_like('_transient_timeout_') . '%'
                )
            );
            if (!empty($expired_timeout_keys)) {
                foreach ($expired_timeout_keys as $timeout_key) {
                    $transient_name = str_replace('_transient_timeout_', '', (string) $timeout_key);
                    delete_transient($transient_name);
                }
            }
        }

        $wpdb->query(
            $wpdb->prepare(
                "DELETE cm
				 FROM {$wpdb->commentmeta} cm
				 INNER JOIN {$wpdb->comments} c ON c.comment_ID = cm.comment_id
				 WHERE c.comment_approved IN ( %s, %s )",
                'trash',
                'spam'
            )
        );
        $wpdb->query(
            $wpdb->prepare(
                "DELETE FROM {$wpdb->comments}
				 WHERE comment_approved IN ( %s, %s )",
                'trash',
                'spam'
            )
        );

        if (function_exists('cbdc_delete_comments_by_type')) {
            cbdc_delete_comments_by_type('pingback');
            cbdc_delete_comments_by_type('trackback');
        } else {
            $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->comments} WHERE comment_type = %s", 'pingback'));
            $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->comments} WHERE comment_type = %s", 'trackback'));
        }

        $all_oembed = $this->collect_all_oembed();
        if (!empty($all_oembed) && function_exists('cbdc_delete_oembed_by_ids')) {
            $oembed_ids = array_map(static function ($row) {
                return ['meta_id' => (int) $row['meta_id'], 'site_id' => $row['site_id']];
            }, $all_oembed);
            cbdc_delete_oembed_by_ids($oembed_ids);
        }

        $this->flush_enhanced_cleanup_caches();

        wp_safe_redirect(add_query_arg('cbdc_notice', 'enhanced_cleanup_done', admin_url('admin.php?page=codingbunny-database-cleaner')));
        exit();
    }

    public function register_menu(): void
    {
        add_menu_page(__('CodingBunny Database Cleaner', 'codingbunny-database-cleaner'), __('DB Cleaner', 'codingbunny-database-cleaner'), 'manage_options', 'codingbunny-database-cleaner', [$this, 'render_page'], 'dashicons-database', 81);
    }

    public function enqueue_assets($hook): void
    {
        $this->enqueue_prefix_finder_assets($hook);

        if (false === strpos($hook, 'codingbunny-database-cleaner') && false === strpos($hook, 'cbdc-report-match') && false === strpos($hook, 'cbdc-prefix-finder')) {
            return;
        }

        $css_file = CBDC_PLUGIN_DIR . 'assets/css/admin.css';
        $js_file = CBDC_PLUGIN_DIR . 'assets/js/admin.js';
        $preview_file = CBDC_PLUGIN_DIR . 'assets/js/cbdc-value-preview.js';
        $trm_file = CBDC_PLUGIN_DIR . 'assets/js/cbdc-value-preview-table.js';

        $css_ver = file_exists($css_file) ? filemtime($css_file) : CBDC_PLUGIN_VERSION;
        $js_ver = file_exists($js_file) ? filemtime($js_file) : CBDC_PLUGIN_VERSION;
        $preview_ver = file_exists($preview_file) ? filemtime($preview_file) : CBDC_PLUGIN_VERSION;
        $trm_ver = file_exists($trm_file) ? filemtime($trm_file) : CBDC_PLUGIN_VERSION;

        wp_enqueue_style('cbdc-admin', CBDC_PLUGIN_URL . 'assets/css/admin.css', [], $css_ver);
        wp_enqueue_script('cbdc-admin', CBDC_PLUGIN_URL . 'assets/js/admin.js', [], $js_ver, true);
        wp_enqueue_script('cbdc-value-preview', CBDC_PLUGIN_URL . 'assets/js/cbdc-value-preview.js', [], $preview_ver, true);
        wp_enqueue_script('cbdc-table-rows-modal', CBDC_PLUGIN_URL . 'assets/js/cbdc-value-preview-table.js', [], $trm_ver, true);
        wp_localize_script('cbdc-table-rows-modal', 'cbdcTableRows', [
            'nonce' => wp_create_nonce('cbdc_fetch_table_rows'),
            'ajaxUrl' => admin_url('admin-ajax.php'),
        ]);
    }

    public function render_page(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Access denied.', 'codingbunny-database-cleaner'));
        }

        $logo_file = CBDC_PLUGIN_DIR . 'assets/images/cbdc-logo.svg';
        $logo_url = file_exists($logo_file) ? CBDC_PLUGIN_URL . 'assets/images/cbdc-logo.svg' : '';

        $tab = isset($_GET['tab']) && in_array($_GET['tab'], self::VALID_TABS, true) ? sanitize_key($_GET['tab']) : 'tables';

        $state = $this->get_persisted_state($tab);

        $orderby_qs = isset($_GET['orderby']) ? sanitize_text_field(wp_unslash($_GET['orderby'])) : '';
        $order_qs = isset($_GET['order']) ? sanitize_text_field(wp_unslash($_GET['order'])) : '';
        $paged_qs = isset($_GET['paged']) ? max(1, absint(wp_unslash($_GET['paged']))) : 0;
        $status_qs = isset($_GET['status']) ? sanitize_text_field(wp_unslash($_GET['status'])) : '';

        $state_changed = false;

        if ('' !== $orderby_qs) {
            $state['orderby'] = $orderby_qs;
            $state_changed = true;
        }
        if ('' !== $order_qs) {
            $state['order'] = $order_qs;
            $state_changed = true;
        }
        if ($paged_qs > 0) {
            $state['paged'] = $paged_qs;
            $state_changed = true;
        }

        if ($state_changed) {
            $this->set_persisted_state($tab, $state);
        }

        $orderby = isset($state['orderby']) ? (string) $state['orderby'] : '';
        $order = isset($state['order']) ? (string) $state['order'] : '';
        $paged = isset($state['paged']) ? (int) $state['paged'] : 1;

        $notice = isset($_GET['cbdc_notice']) ? sanitize_text_field(wp_unslash($_GET['cbdc_notice'])) : '';

        $tabs_def = [
            'tables' => ['label' => __('Tables', 'codingbunny-database-cleaner'), 'icon' => 'dashicons-editor-table'],
            'options' => ['label' => __('Options', 'codingbunny-database-cleaner'), 'icon' => 'dashicons-admin-settings'],
            'posts' => ['label' => __('Posts', 'codingbunny-database-cleaner'), 'icon' => 'dashicons-admin-post'],
            'postmeta' => ['label' => __('Post Meta', 'codingbunny-database-cleaner'), 'icon' => 'dashicons-media-text'],
            'comments' => ['label' => __('Comments', 'codingbunny-database-cleaner'), 'icon' => 'dashicons-format-chat'],
            'commentmeta' => ['label' => __('Comment Meta', 'codingbunny-database-cleaner'), 'icon' => 'dashicons-admin-comments'],
            'usermeta' => ['label' => __('User Meta', 'codingbunny-database-cleaner'), 'icon' => 'dashicons-admin-users'],
            'termmeta' => ['label' => __('Term Meta', 'codingbunny-database-cleaner'), 'icon' => 'dashicons-tag'],
            'term-relationships' => ['label' => __('Term Relationships', 'codingbunny-database-cleaner'), 'icon' => 'dashicons-networking'],
            'posttypes' => ['label' => __('Post Types', 'codingbunny-database-cleaner'), 'icon' => 'dashicons-category'],
            'transients' => ['label' => __('Transients', 'codingbunny-database-cleaner'), 'icon' => 'dashicons-clock'],
            'cron' => ['label' => __('Cron Jobs', 'codingbunny-database-cleaner'), 'icon' => 'dashicons-calendar-alt'],
            'action-scheduler' => ['label' => __('Action Scheduler', 'codingbunny-database-cleaner'), 'icon' => 'dashicons-update'],
            'action-scheduler-logs' => ['label' => __('Action Scheduler Logs', 'codingbunny-database-cleaner'), 'icon' => 'dashicons-list-view'],
            'oembed' => ['label' => __('oEmbed Cache', 'codingbunny-database-cleaner'), 'icon' => 'dashicons-video-alt3'],
        ];

        global $wpdb;

        $cbdc_db_server = (string) $wpdb->get_var('SELECT VERSION()');

        if (is_multisite()) {
            $site_tables = array_values($wpdb->tables('blog', true, get_current_blog_id()));
            if (!empty($site_tables)) {
                $placeholders = implode(', ', array_fill(0, count($site_tables), '%s'));
                $query = "SELECT SUM(data_length + index_length) FROM information_schema.TABLES WHERE table_schema = %s AND table_name IN ({$placeholders})";
                $cbdc_total_bytes = (int) $wpdb->get_var($wpdb->prepare($query, array_merge([DB_NAME], $site_tables)));
            } else {
                $cbdc_total_bytes = 0;
            }
        } else {
            $cbdc_total_bytes = (int) $wpdb->get_var($wpdb->prepare('SELECT SUM(data_length + index_length) FROM information_schema.TABLES WHERE table_schema = %s', DB_NAME));
        }

        $full_summary = $this->get_full_cleanup_summary();
        $cleanup_summary_tabs = array_map(static function ($t) {
            return $t['count'];
        }, $full_summary);
        $cleanup_summary = [
            'count' => array_sum(array_column(array_values($full_summary), 'count')),
            'bytes' => array_sum(array_column(array_values($full_summary), 'bytes')),
        ];

        $has_auto_clean = function_exists('cbdc_auto_clean_get_schedule');

        echo '<div class="wrap cbdc-wrap">';
        ?>
		<h1 class="screen-reader-text"><?php esc_html_e('CodingBunny Database Cleaner', 'codingbunny-database-cleaner'); ?></h1>

		<div class="cbdc-header">
			<div class="cbdc-header-left">
				<?php if ($logo_url): ?>
					<img src="<?php echo esc_url($logo_url); ?>"
					     alt="<?php esc_attr_e('CodingBunny logo', 'codingbunny-database-cleaner'); ?>"
					     class="cbdc-logo"
					     role="img"
					     aria-label="<?php esc_attr_e('CodingBunny logo', 'codingbunny-database-cleaner'); ?>" />
				<?php else: ?>
					<div class="cbdc-logo-fallback" aria-hidden="false"><?php esc_html_e('CodingBunny', 'codingbunny-database-cleaner'); ?></div>
				<?php endif; ?>
				<div class="cbdc-title">
					<p>
						<?php esc_html_e('CodingBunny Database Cleaner', 'codingbunny-database-cleaner'); ?>
						<span class="cbdc-version">v<?php echo defined('CBDC_PLUGIN_VERSION') ? esc_html(CBDC_PLUGIN_VERSION) : ''; ?></span>
					</p>
				</div>
			</div>
			<div class="cbdc-header-right">
				<p class="cbdc-doc-block">
					<span class="cbdc-doc-text">
						<?php esc_html_e('Need help or have questions?', 'codingbunny-database-cleaner'); ?><br />
						<a class="cbdc-doc-text"
						   href="https://coding-bunny.com/doc-category/database-cleaner/"
						   target="_blank"
						   rel="noopener"><?php esc_html_e('Check our documentation.', 'codingbunny-database-cleaner'); ?></a>
					</span>
				</p>
			</div>
		</div>

		<div class="cbdc-layout">
			<nav class="cbdc-sidebar" aria-label="<?php esc_attr_e('Plugin sections', 'codingbunny-database-cleaner'); ?>">
				<div class="cbdc-db-size-badge" aria-label="<?php esc_attr_e('Database information', 'codingbunny-database-cleaner'); ?>">
					<ul class="cbdc-db-info-list">
						<li class="cbdc-db-info-row">
							<span class="dashicons dashicons-desktop" aria-hidden="true"></span>
							<span class="cbdc-db-info-content">
								<span class="cbdc-db-info-label"><?php esc_html_e('Server:', 'codingbunny-database-cleaner'); ?></span>
								<span class="cbdc-db-info-value"><?php echo esc_html($cbdc_db_server); ?></span>
							</span>
						</li>
						<li class="cbdc-db-info-row">
							<span class="dashicons dashicons-database" aria-hidden="true"></span>
							<span class="cbdc-db-info-content">
								<span class="cbdc-db-info-label"><?php esc_html_e('Name:', 'codingbunny-database-cleaner'); ?></span>
								<span class="cbdc-db-info-value"><?php echo esc_html(DB_NAME); ?></span>
							</span>
						</li>
						<li class="cbdc-db-info-row">
							<span class="dashicons dashicons-editor-code" aria-hidden="true"></span>
							<span class="cbdc-db-info-content">
								<span class="cbdc-db-info-label"><?php esc_html_e('Prefix:', 'codingbunny-database-cleaner'); ?></span>
								<span class="cbdc-db-info-value"><?php echo esc_html($wpdb->prefix); ?></span>
							</span>
						</li>
						<li class="cbdc-db-info-row">
							<span class="dashicons dashicons-chart-pie" aria-hidden="true"></span>
							<span class="cbdc-db-info-content">
								<span class="cbdc-db-info-label"><?php esc_html_e('Size:', 'codingbunny-database-cleaner'); ?></span>
								<span class="cbdc-db-info-value"><?php echo esc_html(size_format($cbdc_total_bytes, 2)); ?></span>
							</span>
						</li>
						<li class="cbdc-db-info-row cbdc-db-info-row--separator">
							<span class="dashicons dashicons-trash" aria-hidden="true"></span>
							<span class="cbdc-db-info-content">
								<span class="cbdc-db-info-label"><?php esc_html_e('Items to clean up:', 'codingbunny-database-cleaner'); ?></span>
								<span class="cbdc-db-info-value<?php echo $cleanup_summary['count'] > 0 ? ' cbdc-cleanup-count--has-items' : ''; ?>">
									<?php echo esc_html(number_format_i18n($cleanup_summary['count'])); ?>
								</span>
							</span>
						</li>
						<li class="cbdc-db-info-row">
							<span class="dashicons dashicons-chart-bar" aria-hidden="true"></span>
							<span class="cbdc-db-info-content">
								<span class="cbdc-db-info-label"><?php esc_html_e('You can save:', 'codingbunny-database-cleaner'); ?></span>
								<span class="cbdc-db-info-value"><?php echo esc_html($cleanup_summary['bytes'] > 0 ? '~ ' . size_format($cleanup_summary['bytes'], 2) : size_format(0, 2)); ?></span>
							</span>
						</li>
						<li class="cbdc-db-info-row">
							<?php if ($cleanup_summary['count'] > 0): ?>
								<form method="post"
								      action="<?php echo esc_url(admin_url('admin-post.php')); ?>"
								      class="cbdc-enhanced-cleanup-form"
								      data-confirm="<?php echo esc_attr__(
                  'This will permanently delete all unused tables, unused options, orphaned meta records, unused cron jobs, completed/failed/canceled Action Scheduler actions and logs, orphan post types, post revisions, auto drafts, trashed posts, expired transients, trashed comments, spam comments, pingbacks, trackbacks, unused term relationships, and all oEmbed caches. This action cannot be undone. Continue?',
                  'codingbunny-database-cleaner'
              ); ?>">
									<input type="hidden" name="action" value="cbdc_enhanced_cleanup" />
									<?php wp_nonce_field('cbdc_enhanced_cleanup'); ?>
									<button type="submit" class="cbdc-enhanced-cleanup-btn">
										<span class="dashicons dashicons-database-view" aria-hidden="true"></span>
										<?php esc_html_e('Full Database Cleanup', 'codingbunny-database-cleaner'); ?>
									</button>
								</form>
							<?php else: ?>
								<span class="dashicons dashicons-yes-alt cbdc-cleanup-all-clear-icon" aria-hidden="true"></span>
								<span class="cbdc-db-info-content">
									<span class="cbdc-db-info-value cbdc-cleanup-all-clear"><?php esc_html_e('Your database is clean!', 'codingbunny-database-cleaner'); ?></span>
								</span>
							<?php endif; ?>
						</li>
					</ul>
				</div>

				<?php foreach ($tabs_def as $slug => $def): ?>
					<?php
     $tab_count = isset($cleanup_summary_tabs[$slug]) ? (int) $cleanup_summary_tabs[$slug] : 0;
     $tab_bytes = isset($full_summary[$slug]['bytes']) ? (int) $full_summary[$slug]['bytes'] : 0;
     ?>
					<a class="cbdc-sidebar-item<?php echo $tab === $slug ? ' cbdc-sidebar-item--active' : ''; ?>"
					   href="<?php echo esc_url(admin_url('admin.php?page=codingbunny-database-cleaner&tab=' . $slug)); ?>"
					   aria-current="<?php echo $tab === $slug ? 'page' : 'false'; ?>">
						<span class="dashicons <?php echo esc_attr($def['icon']); ?>" aria-hidden="true"></span>
						<span class="cbdc-sidebar-label"><?php echo esc_html($def['label']); ?></span>
						<span class="cbdc-sidebar-badges">
							<?php if ($tab_count > 0): ?>
								<span class="cbdc-tab-count"
								      aria-label="<?php echo esc_attr(sprintf(__('%s items to clean up', 'codingbunny-database-cleaner'), number_format_i18n($tab_count))); ?>"><?php echo esc_html(number_format_i18n($tab_count)); ?></span>
							<?php endif; ?>
							<?php if ($tab_bytes > 0): ?>
								<span class="cbdc-tab-count"
								      aria-label="<?php echo esc_attr(sprintf(__('%s reclaimable', 'codingbunny-database-cleaner'), size_format($tab_bytes, 2))); ?>"><?php echo esc_html(size_format($tab_bytes, 2)); ?></span>
							<?php endif; ?>
							<?php
       $tab_auto_clean_active = false;
       if ($has_auto_clean) {
           if ('posts' === $slug) {
               $tab_auto_clean_active = 'off' !== cbdc_auto_clean_get_schedule('post-revisions') || 'off' !== cbdc_auto_clean_get_schedule('post-autodrafts') || 'off' !== cbdc_auto_clean_get_schedule('post-trashed');
           } elseif ('comments' === $slug) {
               $tab_auto_clean_active =
                   'off' !== cbdc_auto_clean_get_schedule('comments-spam') ||
                   'off' !== cbdc_auto_clean_get_schedule('comments-trashed') ||
                   'off' !== cbdc_auto_clean_get_schedule('comments-orphan') ||
                   'off' !== cbdc_auto_clean_get_schedule('comments-pingbacks') ||
                   'off' !== cbdc_auto_clean_get_schedule('comments-trackbacks');
           } elseif ('action-scheduler' === $slug) {
               $tab_auto_clean_active =
                   'off' !== cbdc_auto_clean_get_schedule('action-scheduler-complete') || 'off' !== cbdc_auto_clean_get_schedule('action-scheduler-failed') || 'off' !== cbdc_auto_clean_get_schedule('action-scheduler-canceled');
           } elseif ('action-scheduler-logs' === $slug) {
               $tab_auto_clean_active =
                   'off' !== cbdc_auto_clean_get_schedule('action-scheduler-logs-completed') ||
                   'off' !== cbdc_auto_clean_get_schedule('action-scheduler-logs-failed') ||
                   'off' !== cbdc_auto_clean_get_schedule('action-scheduler-logs-canceled');
           } else {
               $tab_auto_clean_active = 'off' !== cbdc_auto_clean_get_schedule($slug);
           }
       }
       ?>
							<?php if ($tab_auto_clean_active): ?>
								<span class="cbdc-tab-autoclean" aria-label="<?php esc_attr_e('Auto Clean active', 'codingbunny-database-cleaner'); ?>"></span>
							<?php endif; ?>
						</span>
					</a>
				<?php endforeach; ?>
			</nav>

			<div class="cbdc-content">
				<?php switch ($tab) {
        case 'options':
            $this->render_options_page($orderby, $order, $paged, $status_qs);
            break;
        case 'postmeta':
            $this->render_postmeta_page($orderby, $order, $paged);
            break;
        case 'usermeta':
            $this->render_usermeta_page($orderby, $order, $paged);
            break;
        case 'termmeta':
            $this->render_termmeta_page($orderby, $order, $paged);
            break;
        case 'commentmeta':
            $this->render_commentmeta_page($orderby, $order, $paged);
            break;
        case 'transients':
            $this->render_transients_page($orderby, $order, $paged, $status_qs);
            break;
        case 'cron':
            $this->render_cron_page($orderby, $order, $paged, $status_qs);
            break;
        case 'action-scheduler':
            $this->render_action_scheduler_page($status_qs ?: 'all', $paged);
            break;
        case 'action-scheduler-logs':
            $this->render_action_scheduler_logs_page($status_qs ?: 'all', $paged);
            break;
        case 'posttypes':
            $this->render_posttypes_page($orderby, $order, $paged, $status_qs);
            break;
        case 'posts':
            $this->render_posts_page($orderby, $order, $paged, $status_qs);
            break;
        case 'comments':
            $this->render_comments_page($orderby, $order, $paged, $status_qs);
            break;
        case 'term-relationships':
            $this->render_term_relationships_page($orderby, $order, $paged, $status_qs);
            break;
        case 'oembed':
            $this->render_oembed_page($orderby, $order, $paged, $status_qs);
            break;
        default:
            $this->render_tables_page($orderby, $order, $paged, $status_qs);
            break;
    } ?>
			</div>
		</div>
		<?php cbdc_render_value_preview_modal(); ?>
		<?php cbdc_render_table_rows_modal(); ?>
		<?php echo '</div>';
    }
}