<?php
if (!defined('ABSPATH')) {
    exit();
}

if (!defined('CBDC_SUMMARY_TRANSIENT')) {
    define('CBDC_SUMMARY_TRANSIENT', 'cbdc_cleanup_summary_v2');
}

if (!defined('CBDC_SUMMARY_TTL')) {
    define('CBDC_SUMMARY_TTL', 120);
}

if (!defined('CBDC_DBINFO_TRANSIENT')) {
    define('CBDC_DBINFO_TRANSIENT', 'cbdc_db_info_v2');
}

if (!defined('CBDC_DBINFO_TTL')) {
    define('CBDC_DBINFO_TTL', 900);
}

if (!defined('CBDC_ENHANCED_TIME_BUDGET')) {
    define('CBDC_ENHANCED_TIME_BUDGET', 20);
}

if (!defined('CBDC_ADMIN_KEYS_CHUNK')) {
    define('CBDC_ADMIN_KEYS_CHUNK', 200);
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

    private $allowed_meta_tables = [];

    private $enhanced_deadline = 0.0;

    public function run(): void
    {
        add_action('admin_notices', [$this, 'render_admin_notices']);
        add_action('admin_menu', [$this, 'register_menu']);
        add_action('admin_menu', [$this, 'register_report_menu']);
        add_action('admin_enqueue_scripts', [$this, 'enqueue_assets']);

        add_action('admin_post_cbdc_submit_report', [$this, 'handle_submit_report']);

        foreach ($this->get_admin_post_actions() as $action => $method) {
            if (method_exists($this, $method)) {
                add_action('admin_post_' . $action, [$this, $method]);
            }
        }

        $this->register_prefix_finder_hooks();
    }

    protected function get_admin_post_actions(): array
    {
        return [
            'cbdc_delete_table' => 'handle_delete_table',
            'cbdc_optimize_table' => 'handle_optimize_table',
            'cbdc_delete_tables_bulk' => 'handle_delete_tables_bulk',
            'cbdc_convert_table_innodb' => 'handle_convert_table_innodb',
            'cbdc_convert_tables_innodb_bulk' => 'handle_convert_tables_innodb_bulk',
            'cbdc_optimize_tables_bulk' => 'handle_optimize_tables_bulk',
            'cbdc_repair_table' => 'handle_repair_table',
            'cbdc_repair_tables_bulk' => 'handle_repair_tables_bulk',

            'cbdc_delete_option' => 'handle_delete_option',
            'cbdc_set_autoload_single' => 'handle_set_autoload_single',
            'cbdc_delete_options_bulk' => 'handle_delete_options_bulk',

            'cbdc_delete_postmeta_bulk' => 'handle_delete_postmeta_bulk',
            'cbdc_delete_postmeta_single' => 'handle_delete_postmeta_single',
            'cbdc_delete_orphan_postmeta' => 'handle_delete_orphan_postmeta',

            'cbdc_delete_usermeta_bulk' => 'handle_delete_usermeta_bulk',
            'cbdc_delete_usermeta_single' => 'handle_delete_usermeta_single',
            'cbdc_delete_orphan_usermeta' => 'handle_delete_orphan_usermeta',

            'cbdc_delete_transients_bulk' => 'handle_delete_transients_bulk',
            'cbdc_delete_transient_single' => 'handle_delete_transient_single',
            'cbdc_delete_expired_transients' => 'handle_delete_expired_transients',

            'cbdc_delete_cron_bulk' => 'handle_delete_cron_bulk',
            'cbdc_delete_cron_single' => 'handle_delete_cron_single',

            'cbdc_delete_as_bulk' => 'handle_delete_as_bulk',
            'cbdc_delete_as_single' => 'handle_delete_as_single',

            'cbdc_delete_as_logs_bulk' => 'handle_delete_as_logs_bulk',
            'cbdc_delete_as_log_single' => 'handle_delete_as_log_single',

            'cbdc_delete_posttypes_bulk' => 'handle_delete_posttypes_bulk',
            'cbdc_delete_posts_by_type' => 'handle_delete_posts_by_type',
            'cbdc_delete_posts_by_status' => 'handle_delete_posts_by_status',
            'cbdc_delete_all_revisions' => 'handle_delete_all_revisions',
            'cbdc_delete_all_auto_drafts' => 'handle_delete_all_auto_drafts',
            'cbdc_delete_all_trashed_posts' => 'handle_delete_all_trashed_posts',

            'cbdc_delete_posts_bulk' => 'handle_delete_posts_bulk',
            'cbdc_delete_post_single' => 'handle_delete_post_single',
            'cbdc_delete_revisions' => 'handle_delete_revisions',
            'cbdc_delete_auto_drafts' => 'handle_delete_auto_drafts',
            'cbdc_delete_trash_posts' => 'handle_delete_trash_posts',

            'cbdc_delete_comments_bulk' => 'handle_delete_comments_bulk',
            'cbdc_delete_comment_single' => 'handle_delete_comment_single',
            'cbdc_delete_spam_comments' => 'handle_delete_spam_comments',
            'cbdc_delete_trash_comments' => 'handle_delete_trash_comments',
            'cbdc_delete_orphan_comments' => 'handle_delete_orphan_comments',

            'cbdc_delete_termmeta_bulk' => 'handle_delete_termmeta_bulk',
            'cbdc_delete_termmeta_single' => 'handle_delete_termmeta_single',
            'cbdc_delete_orphan_termmeta' => 'handle_delete_orphan_termmeta',

            'cbdc_delete_commentmeta_bulk' => 'handle_delete_commentmeta_bulk',
            'cbdc_delete_commentmeta_single' => 'handle_delete_commentmeta_single',
            'cbdc_delete_orphan_commentmeta' => 'handle_delete_orphan_commentmeta',

            'cbdc_delete_term_relationships_bulk' => 'handle_delete_term_relationships_bulk',
            'cbdc_delete_term_relationship_single' => 'handle_delete_term_relationship_single',

            'cbdc_delete_oembed_bulk' => 'handle_delete_oembed_bulk',
            'cbdc_delete_oembed_single' => 'handle_delete_oembed_single',

            'cbdc_enhanced_cleanup' => 'handle_enhanced_cleanup',
        ];
    }

    protected function get_cleanup_capability(): string
    {
        return is_multisite() ? 'manage_network' : 'manage_options';
    }

    private function get_allowed_meta_tables(): array
    {
        global $wpdb;

        if (empty($this->allowed_meta_tables)) {
            $this->allowed_meta_tables = [$wpdb->postmeta, $wpdb->usermeta, $wpdb->termmeta, $wpdb->commentmeta];
        }

        return $this->allowed_meta_tables;
    }

    private function quote_table(string $table): string
    {
        return '`' . str_replace('`', '``', $table) . '`';
    }

    private function get_orphaned_meta_count_and_bytes(string $meta_table, string $meta_fk, string $parent_table, string $parent_pk): array
    {
        if (!in_array($meta_table, $this->get_allowed_meta_tables(), true)) {
            return ['count' => 0, 'bytes' => 0];
        }

        global $wpdb;

        $sql =
            'SELECT COUNT(*) AS cnt, COALESCE(SUM(LENGTH(m.meta_key) + LENGTH(m.meta_value)), 0) AS sz FROM ' .
            $this->quote_table($meta_table) .
            ' m LEFT JOIN ' .
            $this->quote_table($parent_table) .
            ' p ON p.`' .
            $parent_pk .
            '` = m.`' .
            $meta_fk .
            '` WHERE p.`' .
            $parent_pk .
            '` IS NULL';

        $row = $wpdb->get_row($sql); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

        return [
            'count' => $row ? (int) $row->cnt : 0,
            'bytes' => $row ? (int) $row->sz : 0,
        ];
    }

    private function get_unused_meta_count_and_bytes(string $meta_table, array $keys, string $meta_fk = '', string $parent_table = '', string $parent_pk = ''): array
    {
        if (empty($keys) || !in_array($meta_table, $this->get_allowed_meta_tables(), true)) {
            return ['count' => 0, 'bytes' => 0];
        }

        global $wpdb;

        $keys = array_values(array_unique(array_map('strval', $keys)));
        $count = 0;
        $bytes = 0;

        $join = '';

        if ('' !== $meta_fk && '' !== $parent_table && '' !== $parent_pk) {
            $join = ' INNER JOIN ' . $this->quote_table($parent_table) . ' p ON p.`' . $parent_pk . '` = m.`' . $meta_fk . '`';
        }

        foreach (array_chunk($keys, max(1, (int) CBDC_ADMIN_KEYS_CHUNK)) as $chunk) {
            $placeholders = implode(',', array_fill(0, count($chunk), '%s'));
            $sql =
                'SELECT COUNT(*) AS cnt, COALESCE(SUM(LENGTH(m.meta_key) + LENGTH(m.meta_value)), 0) AS sz FROM ' .
                $this->quote_table($meta_table) .
                ' m' .
                $join .
                ' WHERE m.meta_key IN (' .
                $placeholders .
                ')';

            $row = $wpdb->get_row($wpdb->prepare($sql, $chunk)); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

            if ($row) {
                $count += (int) $row->cnt;
                $bytes += (int) $row->sz;
            }
        }

        return ['count' => $count, 'bytes' => $bytes];
    }

    private function sum_meta_cleanup(array $site_ids, callable $switch, callable $restore, callable $keys_for_site, string $table_prop, string $meta_fk, string $parent_table_prop, string $parent_pk): array
    {
        global $wpdb;

        $count = 0;
        $bytes = 0;

        foreach ($site_ids as $site_id) {
            $site_id = (int) $site_id;

            $switch($site_id);

            $meta_table = (string) $wpdb->{$table_prop};
            $parent_table = (string) $wpdb->{$parent_table_prop};

            $this->allowed_meta_tables = [];

            $orphans = $this->get_orphaned_meta_count_and_bytes($meta_table, $meta_fk, $parent_table, $parent_pk);
            $unused = $this->get_unused_meta_count_and_bytes($meta_table, (array) $keys_for_site($site_id), $meta_fk, $parent_table, $parent_pk);

            $count += $orphans['count'] + $unused['count'];
            $bytes += $orphans['bytes'] + $unused['bytes'];

            $restore();
        }

        $this->allowed_meta_tables = [];

        return ['count' => $count, 'bytes' => $bytes];
    }

    private function get_postmeta_count_and_bytes(): array
    {
        if (!function_exists('cbdc_get_postmeta_site_ids')) {
            return ['count' => 0, 'bytes' => 0];
        }

        return $this->sum_meta_cleanup(
            cbdc_get_postmeta_site_ids(),
            'cbdc_postmeta_switch',
            'cbdc_postmeta_restore',
            static function ($site_id) {
                $buckets = cbdc_postmeta_classify_keys($site_id, '');

                return isset($buckets['not-used']) ? $buckets['not-used'] : [];
            },
            'postmeta',
            'post_id',
            'posts',
            'ID'
        );
    }

    private function get_usermeta_count_and_bytes(): array
    {
        if (!function_exists('cbdc_usermeta_classify_keys')) {
            return ['count' => 0, 'bytes' => 0];
        }

        global $wpdb;

        $this->allowed_meta_tables = [];

        $orphans = $this->get_orphaned_meta_count_and_bytes((string) $wpdb->usermeta, 'user_id', (string) $wpdb->users, 'ID');
        $buckets = cbdc_usermeta_classify_keys('');
        $keys = isset($buckets['not-used']) ? (array) $buckets['not-used'] : [];
        $unused = $this->get_unused_meta_count_and_bytes((string) $wpdb->usermeta, $keys, 'user_id', (string) $wpdb->users, 'ID');

        return [
            'count' => $orphans['count'] + $unused['count'],
            'bytes' => $orphans['bytes'] + $unused['bytes'],
        ];
    }

    private function get_termmeta_count_and_bytes(): array
    {
        if (!function_exists('cbdc_get_termmeta_site_ids')) {
            return ['count' => 0, 'bytes' => 0];
        }

        return $this->sum_meta_cleanup(
            cbdc_get_termmeta_site_ids(),
            'cbdc_termmeta_switch',
            'cbdc_termmeta_restore',
            static function ($site_id) {
                $buckets = cbdc_termmeta_classify_keys($site_id, '');

                return isset($buckets['not-used']) ? $buckets['not-used'] : [];
            },
            'termmeta',
            'term_id',
            'terms',
            'term_id'
        );
    }

    private function get_commentmeta_count_and_bytes(): array
    {
        if (!function_exists('cbdc_get_commentmeta_site_ids')) {
            return ['count' => 0, 'bytes' => 0];
        }

        return $this->sum_meta_cleanup(
            cbdc_get_commentmeta_site_ids(),
            'cbdc_commentmeta_switch',
            'cbdc_commentmeta_restore',
            static function ($site_id) {
                $buckets = cbdc_commentmeta_classify_keys($site_id, '');

                return isset($buckets['not-used']) ? $buckets['not-used'] : [];
            },
            'commentmeta',
            'comment_id',
            'comments',
            'comment_ID'
        );
    }

    private function get_oembed_count_and_bytes(): array
    {
        if (!defined('CBDC_OE_META_KEY_PREFIX')) {
            return ['count' => 0, 'bytes' => 0];
        }

        global $wpdb;

        $sites = function_exists('cbdc_get_oembed_site_ids') ? cbdc_get_oembed_site_ids() : [get_current_blog_id()];
        $count = 0;
        $bytes = 0;

        foreach ($sites as $site_id) {
            if (function_exists('cbdc_oembed_switch')) {
                cbdc_oembed_switch((int) $site_id);
            }

            $row = $wpdb->get_row(
                $wpdb->prepare(
                    'SELECT COUNT(*) AS cnt, COALESCE(SUM(LENGTH(meta_key) + LENGTH(meta_value)), 0) AS sz FROM ' . $wpdb->postmeta . ' WHERE meta_key LIKE %s', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
                    $wpdb->esc_like(CBDC_OE_META_KEY_PREFIX) . '%'
                )
            ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

            if ($row) {
                $count += (int) $row->cnt;
                $bytes += (int) $row->sz;
            }

            if (function_exists('cbdc_oembed_restore')) {
                cbdc_oembed_restore();
            }
        }

        return ['count' => $count, 'bytes' => $bytes];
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
                'SELECT COUNT(*) AS cnt, COALESCE(SUM(LENGTH(option_name) + LENGTH(option_value)), 0) AS sz FROM ' . $wpdb->options . ' WHERE option_name LIKE %s AND option_value + 0 < UNIX_TIMESTAMP()', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
                $wpdb->esc_like('_transient_timeout_') . '%'
            )
        ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

        return [
            'count' => $row ? (int) $row->cnt : 0,
            'bytes' => $row ? (int) $row->sz : 0,
        ];
    }

    private function is_transient_row_cleanable(array $row, int $now): bool
    {
        $expiry = isset($row['expiry']) ? (int) $row['expiry'] : 0;
        $expired = $expiry > 0 && $expiry < $now;
        $installed = !empty($row['installed']);
        $origin = isset($row['origin']) ? (string) $row['origin'] : 'Unknown';
        $is_unused = !$installed && 'Unknown' !== $origin && !in_array($origin, ['Core', 'WordPress', 'WordPress core'], true);

        return $expired || $is_unused;
    }

    private function get_transients_cleanup_count_and_bytes(): array
    {
        if (!function_exists('cbdc_get_transients_info')) {
            return $this->get_expired_transients_count_and_bytes();
        }

        $now = time();
        $count = 0;
        $bytes = 0;

        foreach ((array) cbdc_get_transients_info('') as $row) {
            if (!is_array($row) || !$this->is_transient_row_cleanable($row, $now)) {
                continue;
            }

            $count++;
            $bytes += isset($row['size_bytes']) ? (int) $row['size_bytes'] : 0;
        }

        return ['count' => $count, 'bytes' => $bytes];
    }

    private function get_unused_tables_count_and_bytes(): array
    {
        $unused_names = (array) $this->collect_deletable_unused_tables();
        $count = count($unused_names);

        if (0 === $count) {
            return ['count' => 0, 'bytes' => 0];
        }

        $lookup = array_flip(array_map('strval', $unused_names));
        $bytes = 0;

        foreach ((array) cbdc_get_tables_info() as $row) {
            $name = isset($row['name']) ? (string) $row['name'] : '';

            if ('' !== $name && isset($lookup[$name])) {
                $bytes += isset($row['size_bytes']) ? (int) $row['size_bytes'] : 0;
            }
        }

        return ['count' => $count, 'bytes' => $bytes];
    }

    private function get_term_relationships_count_and_bytes(): array
    {
        $count = (int) $this->get_unused_term_relationships_count() + (int) $this->get_orphaned_term_relationships_count();
        $row_bytes = defined('CBDC_REL_ROW_BYTES') ? (int) CBDC_REL_ROW_BYTES : 0;

        return [
            'count' => $count,
            'bytes' => $count * $row_bytes,
        ];
    }

    private function get_as_cleanup_count_and_bytes(): array
    {
        if (!function_exists('cbdc_as_available') || !cbdc_as_available()) {
            return ['count' => 0, 'bytes' => 0];
        }

        $counts = (array) cbdc_as_get_counts();

        return [
            'count' => (int) ($counts['complete'] ?? 0) + (int) ($counts['failed'] ?? 0) + (int) ($counts['canceled'] ?? 0),
            'bytes' => function_exists('cbdc_as_get_deletable_size_bytes') ? (int) cbdc_as_get_deletable_size_bytes() : 0,
        ];
    }

    private function get_as_logs_cleanup_count_and_bytes(): array
    {
        if (!function_exists('cbdc_as_logs_available') || !cbdc_as_logs_available()) {
            return ['count' => 0, 'bytes' => 0];
        }

        $summary = (array) cbdc_get_as_log_summary();
        $sizes = function_exists('cbdc_as_log_get_tab_sizes') ? (array) cbdc_as_log_get_tab_sizes('') : [];

        return [
            'count' => (int) ($summary['deletable'] ?? 0),
            'bytes' => (int) ($sizes['deletable'] ?? ($sizes['all'] ?? 0)),
        ];
    }

    private function get_posts_cleanup_count_and_bytes(): array
    {
        if (function_exists('cbdc_posts_count_cleanable')) {
            $row = (array) cbdc_posts_count_cleanable('all');

            return ['count' => (int) ($row['count'] ?? 0), 'bytes' => (int) ($row['bytes'] ?? 0)];
        }

        $summary = function_exists('cbdc_get_posts_summary') ? (array) cbdc_get_posts_summary() : [];

        return [
            'count' => (int) ($summary['revisions'] ?? 0) + (int) ($summary['auto_drafts'] ?? 0) + (int) ($summary['trash'] ?? 0),
            'bytes' => 0,
        ];
    }

    private function get_comments_cleanup_count_and_bytes(): array
    {
        if (function_exists('cbdc_comments_count_cleanable')) {
            $row = (array) cbdc_comments_count_cleanable('all');

            return ['count' => (int) ($row['count'] ?? 0), 'bytes' => (int) ($row['bytes'] ?? 0)];
        }

        $summary = function_exists('cbdc_get_comments_summary') ? (array) cbdc_get_comments_summary() : [];

        return [
            'count' => (int) ($summary['spam'] ?? 0) + (int) ($summary['trash'] ?? 0) + (int) ($summary['pingbacks'] ?? 0) + (int) ($summary['trackbacks'] ?? 0) + (int) ($summary['orphans'] ?? 0),
            'bytes' => (int) ($summary['orphan_bytes'] ?? 0),
        ];
    }

    private function sum_rows_bytes($rows): array
    {
        $rows = (array) $rows;
        $bytes = 0;

        foreach ($rows as $row) {
            $bytes += isset($row['size_bytes']) ? (int) $row['size_bytes'] : 0;
        }

        return ['count' => count($rows), 'bytes' => $bytes];
    }

    private function build_full_cleanup_summary(): array
    {
        $tabs = [];

        $tabs['tables'] = $this->get_unused_tables_count_and_bytes();
        $tabs['options'] = $this->sum_rows_bytes($this->collect_deletable_unused_options());
        $tabs['cron'] = $this->sum_rows_bytes($this->collect_deletable_unused_cron());
        $tabs['posttypes'] = $this->sum_rows_bytes($this->collect_deletable_unused_posttypes());
        $tabs['transients'] = $this->get_transients_cleanup_count_and_bytes();
        $tabs['postmeta'] = $this->get_postmeta_count_and_bytes();
        $tabs['usermeta'] = $this->get_usermeta_count_and_bytes();
        $tabs['termmeta'] = $this->get_termmeta_count_and_bytes();
        $tabs['commentmeta'] = $this->get_commentmeta_count_and_bytes();
        $tabs['term-relationships'] = $this->get_term_relationships_count_and_bytes();
        $tabs['oembed'] = $this->get_oembed_count_and_bytes();
        $tabs['action-scheduler'] = $this->get_as_cleanup_count_and_bytes();
        $tabs['action-scheduler-logs'] = $this->get_as_logs_cleanup_count_and_bytes();

        $tabs['posts'] = $this->get_posts_cleanup_count_and_bytes();
        $tabs['comments'] = $this->get_comments_cleanup_count_and_bytes();

        foreach ($tabs as $slug => $data) {
            $tabs[$slug] = [
                'count' => max(0, (int) ($data['count'] ?? 0)),
                'bytes' => max(0, (int) ($data['bytes'] ?? 0)),
            ];
        }

        return (array) apply_filters('cbdc_full_cleanup_summary', $tabs);
    }

    private function get_summary_cache_signature(): string
    {
        return function_exists('cbdc_data_cache_signature') ? (string) cbdc_data_cache_signature() : '';
    }

    protected function get_time_sensitive_summary_tabs(): array
    {
        return (array) apply_filters('cbdc_time_sensitive_summary_tabs', ['transients']);
    }

    private function refresh_time_sensitive_tabs(array $tabs): array
    {
        foreach ($this->get_time_sensitive_summary_tabs() as $slug) {
            $slug = (string) $slug;

            if ('transients' === $slug) {
                $tabs[$slug] = $this->get_transients_cleanup_count_and_bytes();
            }
        }

        return $tabs;
    }

    private function get_full_cleanup_summary(bool $force = false): array
    {
        $signature = $this->get_summary_cache_signature();
        $tabs = null;

        if (!$force) {
            $cached = get_site_transient(CBDC_SUMMARY_TRANSIENT);

            if (is_array($cached) && isset($cached['tabs'], $cached['sig']) && is_array($cached['tabs']) && (string) $cached['sig'] === $signature) {
                $tabs = $cached['tabs'];
            }
        }

        if (null === $tabs) {
            $tabs = $this->build_full_cleanup_summary();

            $ttl = max(30, (int) apply_filters('cbdc_cleanup_summary_ttl', CBDC_SUMMARY_TTL));
            set_site_transient(CBDC_SUMMARY_TRANSIENT, ['tabs' => $tabs, 'sig' => $signature, 'generated' => time()], $ttl);
        }

        return $this->refresh_time_sensitive_tabs($tabs);
    }

    private function flush_enhanced_cleanup_caches(): void
    {
        delete_transient('cbdc_dbsize_single');
        delete_transient('cbdc_db_server_info');
        delete_site_transient(CBDC_DBINFO_TRANSIENT);
        delete_site_transient(CBDC_SUMMARY_TRANSIENT);

        wp_cache_delete('cbdc_dbsize_single', 'transient');
        wp_cache_delete('cbdc_db_server_info', 'transient');

        if (is_multisite()) {
            delete_transient('cbdc_dbsize_' . get_current_blog_id());
            wp_cache_delete('cbdc_dbsize_' . get_current_blog_id(), 'transient');
        }

        $this->flush_all_caches();
    }

    private function enhanced_budget_exhausted(): bool
    {
        return $this->enhanced_deadline > 0 && microtime(true) >= $this->enhanced_deadline;
    }

    private function run_enhanced_step(callable $step): bool
    {
        if ($this->enhanced_budget_exhausted()) {
            return false;
        }

        $step();

        return true;
    }

    public function handle_enhanced_cleanup(): void
    {
        if (!current_user_can($this->get_cleanup_capability())) {
            wp_die(esc_html__('Access denied.', 'codingbunny-database-cleaner'));
        }

        check_admin_referer('cbdc_enhanced_cleanup');

        if (function_exists('wp_raise_memory_limit')) {
            wp_raise_memory_limit('admin');
        }

        $budget = max(0.0, (float) apply_filters('cbdc_enhanced_cleanup_time_budget', CBDC_ENHANCED_TIME_BUDGET));
        $this->enhanced_deadline = $budget > 0 ? microtime(true) + $budget : 0.0;

        $completed = true;

        $steps = [
            [$this, 'enhanced_cleanup_tables'],
            [$this, 'enhanced_cleanup_options'],
            [$this, 'enhanced_cleanup_postmeta'],
            [$this, 'enhanced_cleanup_usermeta'],
            [$this, 'enhanced_cleanup_termmeta'],
            [$this, 'enhanced_cleanup_commentmeta'],
            [$this, 'enhanced_cleanup_term_relationships'],
            [$this, 'enhanced_cleanup_cron'],
            [$this, 'enhanced_cleanup_action_scheduler'],
            [$this, 'enhanced_cleanup_action_scheduler_logs'],
            [$this, 'enhanced_cleanup_posttypes'],
            [$this, 'enhanced_cleanup_posts'],
            [$this, 'enhanced_cleanup_transients'],
            [$this, 'enhanced_cleanup_comments'],
            [$this, 'enhanced_cleanup_oembed'],
        ];

        foreach ($steps as $step) {
            if (!$this->run_enhanced_step($step)) {
                $completed = false;
                break;
            }
        }

        $this->enhanced_deadline = 0.0;
        $this->flush_enhanced_cleanup_caches();

        wp_safe_redirect(
            add_query_arg('cbdc_notice', $completed ? 'enhanced_cleanup_done' : 'enhanced_cleanup_partial', admin_url('admin.php?page=codingbunny-database-cleaner'))
        );
        exit();
    }

    protected function enhanced_cleanup_tables(): void
    {
        $deletable = (array) $this->collect_deletable_unused_tables();

        if (!empty($deletable) && function_exists('cbdc_delete_tables')) {
            cbdc_delete_tables($deletable);
        }
    }

    protected function enhanced_cleanup_options(): void
    {
        $deletable = (array) $this->collect_deletable_unused_options();

        if (!empty($deletable) && function_exists('cbdc_delete_options')) {
            cbdc_delete_options($deletable);
        }
    }

    private function enhanced_delete_meta(callable $collector, string $delete_fn, string $id_key): void
    {
        if (!function_exists($delete_fn)) {
            return;
        }

        $rows = (array) $collector();

        if (empty($rows)) {
            return;
        }

        $items = [];
        $seen = [];

        foreach ($rows as $row) {
            if (!is_array($row) || empty($row[$id_key])) {
                continue;
            }

            $id = (int) $row[$id_key];
            $site_id = isset($row['site_id']) ? (int) $row['site_id'] : 0;
            $key = $site_id . ':' . $id;

            if ($id <= 0 || isset($seen[$key])) {
                continue;
            }

            $seen[$key] = true;
            $items[] = [$id_key => $id, 'site_id' => $site_id];
        }

        if (!empty($items)) {
            $delete_fn($items);
        }
    }

    protected function enhanced_cleanup_postmeta(): void
    {
        $this->enhanced_delete_meta(
            function () {
                $rows = (array) $this->collect_deletable_unused_postmeta();

                if (method_exists($this, 'collect_deletable_orphaned_postmeta')) {
                    $rows = array_merge($rows, (array) $this->collect_deletable_orphaned_postmeta());
                }

                return $rows;
            },
            'cbdc_delete_postmeta_by_ids',
            'meta_id'
        );
    }

    protected function enhanced_cleanup_usermeta(): void
    {
        $this->enhanced_delete_meta(
            function () {
                $rows = (array) $this->collect_deletable_unused_usermeta();

                if (method_exists($this, 'collect_deletable_orphaned_usermeta')) {
                    $rows = array_merge($rows, (array) $this->collect_deletable_orphaned_usermeta());
                }

                return $rows;
            },
            'cbdc_delete_usermeta_by_ids',
            'umeta_id'
        );
    }

    protected function enhanced_cleanup_termmeta(): void
    {
        $this->enhanced_delete_meta(
            function () {
                $rows = (array) $this->collect_deletable_unused_termmeta();

                if (method_exists($this, 'collect_deletable_orphaned_termmeta')) {
                    $rows = array_merge($rows, (array) $this->collect_deletable_orphaned_termmeta());
                }

                return $rows;
            },
            'cbdc_delete_termmeta_by_ids',
            'meta_id'
        );
    }

    protected function enhanced_cleanup_commentmeta(): void
    {
        $this->enhanced_delete_meta(
            function () {
                $rows = (array) $this->collect_deletable_unused_commentmeta();

                if (method_exists($this, 'collect_deletable_orphaned_commentmeta')) {
                    $rows = array_merge($rows, (array) $this->collect_deletable_orphaned_commentmeta());
                }

                return $rows;
            },
            'cbdc_delete_commentmeta_by_ids',
            'meta_id'
        );
    }

    protected function enhanced_cleanup_term_relationships(): void
    {
        if (!function_exists('cbdc_delete_term_relationships_by_ids')) {
            return;
        }

        $unused = (array) $this->collect_deletable_unused_term_relationships();

        if (empty($unused)) {
            return;
        }

        $pairs = (array) $this->filter_deletable_term_relationship_pairs($unused);

        if (!empty($pairs)) {
            cbdc_delete_term_relationships_by_ids($pairs);
        }
    }

    protected function enhanced_cleanup_cron(): void
    {
        if (!function_exists('cbdc_delete_cron_events')) {
            return;
        }

        $deletable = (array) $this->collect_deletable_unused_cron();

        if (empty($deletable)) {
            return;
        }

        $filtered = (array) $this->filter_deletable_cron_items($deletable);

        if (!empty($filtered)) {
            cbdc_delete_cron_events($filtered);
        }
    }

    protected function enhanced_cleanup_action_scheduler(): void
    {
        if (!function_exists('cbdc_as_available') || !cbdc_as_available() || !function_exists('cbdc_delete_as_actions')) {
            return;
        }

        foreach (['complete', 'failed', 'canceled'] as $as_status) {
            if ($this->enhanced_budget_exhausted()) {
                return;
            }

            $as_ids = (array) cbdc_collect_as_ids_by_status($as_status);

            if (!empty($as_ids)) {
                cbdc_delete_as_actions($as_ids, $as_status);
            }
        }
    }

    protected function enhanced_cleanup_action_scheduler_logs(): void
    {
        if (!function_exists('cbdc_as_logs_available') || !cbdc_as_logs_available()) {
            return;
        }

        if (function_exists('cbdc_delete_as_logs_by_type')) {
            cbdc_delete_as_logs_by_type('deletable', 'all');

            return;
        }

        if (!function_exists('cbdc_delete_as_logs_by_ids')) {
            return;
        }

        $log_ids = [];

        foreach (['complete', 'failed', 'canceled'] as $as_status) {
            $log_ids = array_merge($log_ids, (array) cbdc_as_log_collect_ids_by_action_status($as_status));
        }

        $log_ids = array_merge($log_ids, (array) cbdc_as_log_collect_orphan_ids());
        $log_ids = array_values(array_unique($log_ids));

        if (!empty($log_ids)) {
            cbdc_delete_as_logs_by_ids($log_ids);
        }
    }

    protected function enhanced_cleanup_posttypes(): void
    {
        $deletable = (array) $this->collect_deletable_unused_posttypes();

        if (empty($deletable) || !method_exists($this, 'delete_posttype_items')) {
            return;
        }

        $items = [];

        foreach ($deletable as $row) {
            $slug = isset($row['slug']) ? sanitize_key((string) $row['slug']) : '';

            if ('' === $slug) {
                continue;
            }

            $items[] = ['slug' => $slug, 'site_id' => isset($row['site_id']) ? (int) $row['site_id'] : 0];
        }

        if (!empty($items)) {
            $this->delete_posttype_items($items);
        }
    }

    protected function enhanced_cleanup_posts(): void
    {
        if (!function_exists('cbdc_delete_posts_by_cleanup_type')) {
            return;
        }

        foreach (['revision', 'auto-draft', 'trash'] as $type) {
            if ($this->enhanced_budget_exhausted()) {
                return;
            }

            cbdc_delete_posts_by_cleanup_type($type, 'all');
        }
    }

    protected function enhanced_cleanup_transients(): void
    {
        if (function_exists('cbdc_get_transients_info') && function_exists('cbdc_delete_transients_by_name')) {
            $now = time();
            $items = [];

            foreach ((array) cbdc_get_transients_info('') as $row) {
                if (!is_array($row) || empty($row['name']) || !$this->is_transient_row_cleanable($row, $now)) {
                    continue;
                }

                $items[] = [
                    'name' => (string) $row['name'],
                    'type' => isset($row['type']) ? (string) $row['type'] : 'transient',
                    'site_id' => isset($row['site_id']) ? (int) $row['site_id'] : 0,
                ];
            }

            if (!empty($items)) {
                cbdc_delete_transients_by_name($items);
            }

            return;
        }

        if (function_exists('cbdc_delete_expired_transients')) {
            cbdc_delete_expired_transients();
        }
    }

    protected function enhanced_cleanup_comments(): void
    {
        if (function_exists('cbdc_comments_delete_by_filter')) {
            foreach (['spam', 'trash', 'orphan', 'pingback', 'trackback'] as $filter) {
                if ($this->enhanced_budget_exhausted()) {
                    return;
                }

                cbdc_comments_delete_by_filter($filter, 'all');
            }

            return;
        }

        if (function_exists('cbdc_delete_comments_by_status')) {
            cbdc_delete_comments_by_status('spam');
            cbdc_delete_comments_by_status('trash');
        }

        if (function_exists('cbdc_delete_comments_by_type')) {
            cbdc_delete_comments_by_type('pingback');
            cbdc_delete_comments_by_type('trackback');
        }

        if (function_exists('cbdc_delete_orphan_comments')) {
            cbdc_delete_orphan_comments();
        }
    }

    protected function enhanced_cleanup_oembed(): void
    {
        if (function_exists('cbdc_oembed_delete_by_filter')) {
            cbdc_oembed_delete_by_filter('all', 'all');

            return;
        }

        if (!function_exists('cbdc_delete_oembed_by_ids')) {
            return;
        }

        $all_oembed = (array) $this->collect_all_oembed();

        if (empty($all_oembed)) {
            return;
        }

        $ids = [];

        foreach ($all_oembed as $row) {
            if (!is_array($row) || empty($row['meta_id'])) {
                continue;
            }

            $ids[] = ['meta_id' => (int) $row['meta_id'], 'site_id' => isset($row['site_id']) ? (int) $row['site_id'] : 0];
        }

        if (!empty($ids)) {
            cbdc_delete_oembed_by_ids($ids);
        }
    }

    public function register_menu(): void
    {
        add_menu_page(
            __('CodingBunny Database Cleaner', 'codingbunny-database-cleaner'),
            __('DB Cleaner', 'codingbunny-database-cleaner'),
            'manage_options',
            'codingbunny-database-cleaner',
            [$this, 'render_page'],
            'dashicons-database',
            81
        );
    }

    protected function get_script_strings(): array
    {
        return [
            'autoloadUpdated' => __('Autoload updated.', 'codingbunny-database-cleaner'),
            'noResultsFound' => __('No results found.', 'codingbunny-database-cleaner'),
            'autoCleanSaveError' => __('The auto clean schedule could not be saved.', 'codingbunny-database-cleaner'),
            'previewLoading' => __('Loading…', 'codingbunny-database-cleaner'),
            'previewUnknownError' => __('Unknown error', 'codingbunny-database-cleaner'),
            'previewRequestFailed' => __('Request failed.', 'codingbunny-database-cleaner'),
            'previewErrorPrefix' => __('Error: ', 'codingbunny-database-cleaner'),
            'previewEmptyValue' => __('(empty)', 'codingbunny-database-cleaner'),
            'previewTypeLog' => __('log', 'codingbunny-database-cleaner'),
            'previewTypeUnknown' => '—',
            'trmRows' => __('rows', 'codingbunny-database-cleaner'),
            'trmNoRows' => __('0 rows', 'codingbunny-database-cleaner'),
            'trmUnknownError' => __('Unknown error.', 'codingbunny-database-cleaner'),
            'trmRequestFailed' => __('Request failed.', 'codingbunny-database-cleaner'),
            'trmMissingConfig' => __('The row viewer is not configured.', 'codingbunny-database-cleaner'),
            'trmNull' => 'NULL',
            'trmGoToPage' => __('Go to page:', 'codingbunny-database-cleaner'),
            'trmGo' => __('Go', 'codingbunny-database-cleaner'),
            'trmPreviousPage' => __('Previous page', 'codingbunny-database-cleaner'),
            'trmNextPage' => __('Next page', 'codingbunny-database-cleaner'),
        ];
    }

    private function asset_version(string $relative_path): string
    {
        $file = CBDC_PLUGIN_DIR . $relative_path;

        if (defined('SCRIPT_DEBUG') && SCRIPT_DEBUG && file_exists($file)) {
            return (string) filemtime($file);
        }

        return defined('CBDC_PLUGIN_VERSION') ? (string) CBDC_PLUGIN_VERSION : '1.0.0';
    }

    public function enqueue_assets($hook): void
    {
        $this->enqueue_prefix_finder_assets($hook);

        $hook = (string) $hook;

        if (false === strpos($hook, 'codingbunny-database-cleaner') && false === strpos($hook, 'cbdc-report-match') && false === strpos($hook, 'cbdc-prefix-finder')) {
            return;
        }

        $strings = $this->get_script_strings();

        wp_enqueue_style('cbdc-admin', CBDC_PLUGIN_URL . 'assets/css/admin.css', [], $this->asset_version('assets/css/admin.css'));

        wp_enqueue_script('cbdc-admin', CBDC_PLUGIN_URL . 'assets/js/admin.js', [], $this->asset_version('assets/js/admin.js'), true);
        wp_localize_script('cbdc-admin', 'cbdcData', $strings);

        wp_enqueue_script('cbdc-value-preview', CBDC_PLUGIN_URL . 'assets/js/cbdc-value-preview.js', [], $this->asset_version('assets/js/cbdc-value-preview.js'), true);
        wp_localize_script('cbdc-value-preview', 'cbdcValuePreview', [
            'nonce' => wp_create_nonce('cbdc_preview_value'),
            'ajaxUrl' => admin_url('admin-ajax.php'),
            'i18n' => $strings,
        ]);

        wp_enqueue_script('cbdc-table-rows-modal', CBDC_PLUGIN_URL . 'assets/js/cbdc-value-preview-table.js', [], $this->asset_version('assets/js/cbdc-value-preview-table.js'), true);
        wp_localize_script('cbdc-table-rows-modal', 'cbdcTableRows', [
            'nonce' => wp_create_nonce('cbdc_fetch_table_rows'),
            'ajaxUrl' => admin_url('admin-ajax.php'),
            'i18n' => $strings,
        ]);

        if (function_exists('wp_set_script_translations')) {
            wp_set_script_translations('cbdc-admin', 'codingbunny-database-cleaner', CBDC_PLUGIN_DIR . 'languages');
        }
    }

    private function get_db_info(): array
    {
        $cached = get_site_transient(CBDC_DBINFO_TRANSIENT);
        $blog_id = is_multisite() ? (int) get_current_blog_id() : 0;

        if (is_array($cached) && isset($cached[$blog_id]) && is_array($cached[$blog_id])) {
            return $cached[$blog_id];
        }

        global $wpdb;

        $server = (string) $wpdb->get_var('SELECT VERSION()'); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

        if (is_multisite()) {
            $site_tables = array_values($wpdb->tables('blog', true, get_current_blog_id()));

            if (!empty($site_tables)) {
                $placeholders = implode(', ', array_fill(0, count($site_tables), '%s'));
                $query = 'SELECT SUM(data_length + index_length) FROM information_schema.TABLES WHERE table_schema = %s AND table_name IN (' . $placeholders . ')';
                $total_bytes = (int) $wpdb->get_var($wpdb->prepare($query, array_merge([DB_NAME], $site_tables))); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            } else {
                $total_bytes = 0;
            }
        } else {
            $total_bytes = (int) $wpdb->get_var($wpdb->prepare('SELECT SUM(data_length + index_length) FROM information_schema.TABLES WHERE table_schema = %s', DB_NAME)); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        }

        $info = ['server' => $server, 'bytes' => $total_bytes];

        $cached = is_array($cached) ? $cached : [];
        $cached[$blog_id] = $info;

        set_site_transient(CBDC_DBINFO_TRANSIENT, $cached, max(60, (int) apply_filters('cbdc_db_info_ttl', CBDC_DBINFO_TTL)));

        return $info;
    }

    private function get_tabs_definition(): array
    {
        return [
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
    }

    private function get_auto_clean_map(): array
    {
        return [
            'posts' => ['post-revisions', 'post-autodrafts', 'post-trashed'],
            'comments' => ['comments-spam', 'comments-trashed', 'comments-orphan', 'comments-pingbacks', 'comments-trackbacks'],
            'action-scheduler' => ['action-scheduler-complete', 'action-scheduler-failed', 'action-scheduler-canceled'],
            'action-scheduler-logs' => ['action-scheduler-logs-completed', 'action-scheduler-logs-failed', 'action-scheduler-logs-canceled'],
        ];
    }

    private function is_auto_clean_active(string $slug): bool
    {
        if (!function_exists('cbdc_auto_clean_get_schedule')) {
            return false;
        }

        $map = $this->get_auto_clean_map();
        $types = isset($map[$slug]) ? $map[$slug] : [$slug];

        foreach ($types as $type) {
            if ('off' !== cbdc_auto_clean_get_schedule($type)) {
                return true;
            }
        }

        return false;
    }

    private function resolve_current_tab(): string
    {
        $tab = isset($_GET['tab']) ? sanitize_key(wp_unslash($_GET['tab'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended

        return in_array($tab, self::VALID_TABS, true) ? $tab : 'tables';
    }

    private function resolve_tab_state(string $tab): array
    {
        $state = $this->get_persisted_state($tab);

        // phpcs:disable WordPress.Security.NonceVerification.Recommended
        $orderby_qs = isset($_GET['orderby']) ? sanitize_key(wp_unslash($_GET['orderby'])) : '';
        $order_qs = isset($_GET['order']) ? sanitize_key(wp_unslash($_GET['order'])) : '';
        $paged_qs = isset($_GET['paged']) ? absint(wp_unslash($_GET['paged'])) : 0;
        // phpcs:enable WordPress.Security.NonceVerification.Recommended

        $changed = false;

        if ('' !== $orderby_qs) {
            $state['orderby'] = $orderby_qs;
            $changed = true;
        }

        if (in_array($order_qs, ['asc', 'desc'], true)) {
            $state['order'] = $order_qs;
            $changed = true;
        }

        if ($paged_qs > 0) {
            $state['paged'] = $paged_qs;
            $changed = true;
        }

        if ($changed) {
            $this->set_persisted_state($tab, $state);
            $state = $this->get_persisted_state($tab);
        }

        return $state;
    }

    private function render_tab_content(string $tab, string $orderby, string $order, int $paged, string $status): void
    {
        switch ($tab) {
            case 'options':
                $this->render_options_page($orderby, $order, $paged, $status);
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
                $this->render_transients_page($orderby, $order, $paged, $status);
                break;
            case 'cron':
                $this->render_cron_page($orderby, $order, $paged, $status);
                break;
            case 'action-scheduler':
                $this->render_action_scheduler_page('' !== $status ? $status : 'all', $paged);
                break;
            case 'action-scheduler-logs':
                $this->render_action_scheduler_logs_page('' !== $status ? $status : 'all', $paged);
                break;
            case 'posttypes':
                $this->render_posttypes_page($orderby, $order, $paged, $status);
                break;
            case 'posts':
                $this->render_posts_page($orderby, $order, $paged, $status);
                break;
            case 'comments':
                $this->render_comments_page($orderby, $order, $paged, $status);
                break;
            case 'term-relationships':
                $this->render_term_relationships_page($orderby, $order, $paged, $status);
                break;
            case 'oembed':
                $this->render_oembed_page($orderby, $order, $paged, $status);
                break;
            default:
                $this->render_tables_page($orderby, $order, $paged, $status);
                break;
        }
    }

    public function render_page(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Access denied.', 'codingbunny-database-cleaner'));
        }

        $logo_file = CBDC_PLUGIN_DIR . 'assets/images/cbdc-logo.svg';
        $logo_url = file_exists($logo_file) ? CBDC_PLUGIN_URL . 'assets/images/cbdc-logo.svg' : '';

        $tab = $this->resolve_current_tab();
        $state = $this->resolve_tab_state($tab);

        $orderby = (string) $state['orderby'];
        $order = (string) $state['order'];
        $paged = (int) $state['paged'];

        $status_qs = isset($_GET['status']) ? sanitize_text_field(wp_unslash($_GET['status'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended

        $tabs_def = $this->get_tabs_definition();

        global $wpdb;

        $db_info = $this->get_db_info();
        $cbdc_db_server = (string) $db_info['server'];
        $cbdc_total_bytes = (int) $db_info['bytes'];

        $full_summary = $this->get_full_cleanup_summary();

        $cleanup_summary = [
            'count' => array_sum(array_column(array_values($full_summary), 'count')),
            'bytes' => array_sum(array_column(array_values($full_summary), 'bytes')),
        ];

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
					<div class="cbdc-logo-fallback"><?php esc_html_e('CodingBunny', 'codingbunny-database-cleaner'); ?></div>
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
								<?php
        $confirm_text = __(
            'This will permanently delete all unused tables, unused options, orphaned meta records, unused cron jobs, completed/failed/canceled Action Scheduler actions and logs, orphan post types, post revisions, auto drafts, trashed posts, expired transients, trashed comments, spam comments, pingbacks, trackbacks, unused term relationships, and all oEmbed caches. This action cannot be undone. Continue?',
            'codingbunny-database-cleaner'
        );
        ?>
								<form method="post"
								      action="<?php echo esc_url(admin_url('admin-post.php')); ?>"
								      class="cbdc-enhanced-cleanup-form"
								      data-confirm="<?php echo esc_attr($confirm_text); ?>">
									<input type="hidden" name="action" value="cbdc_enhanced_cleanup" />
									<?php wp_nonce_field('cbdc_enhanced_cleanup'); ?>
									<button type="submit" class="cbdc-enhanced-cleanup-btn" data-cbdc-confirm="<?php echo esc_attr($confirm_text); ?>">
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
     $tab_count = isset($full_summary[$slug]['count']) ? (int) $full_summary[$slug]['count'] : 0;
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
								      aria-label="<?php echo esc_attr(
            sprintf(
                /* translators: %s: number of items that can be cleaned up. */
                __('%s items to clean up', 'codingbunny-database-cleaner'),
                number_format_i18n($tab_count)
            )
        ); ?>"><?php echo esc_html(number_format_i18n($tab_count)); ?></span>
							<?php endif; ?>
							<?php if ($tab_bytes > 0): ?>
								<span class="cbdc-tab-count"
								      aria-label="<?php echo esc_attr(
            sprintf(
                /* translators: %s: amount of disk space that can be reclaimed. */
                __('%s reclaimable', 'codingbunny-database-cleaner'),
                size_format($tab_bytes, 2)
            )
        ); ?>"><?php echo esc_html(size_format($tab_bytes, 2)); ?></span>
							<?php endif; ?>
							<?php if ($this->is_auto_clean_active((string) $slug)): ?>
								<span class="cbdc-tab-autoclean" aria-label="<?php esc_attr_e('Auto Clean active', 'codingbunny-database-cleaner'); ?>"></span>
							<?php endif; ?>
						</span>
					</a>
				<?php endforeach; ?>
			</nav>

			<div class="cbdc-content">
				<?php $this->render_tab_content($tab, $orderby, $order, $paged, $status_qs); ?>
			</div>
		</div>
		<?php cbdc_render_value_preview_modal(); ?>
		<?php cbdc_render_table_rows_modal(); ?>
		<?php echo '</div>';
    }
}
