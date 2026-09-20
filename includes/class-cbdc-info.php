<?php
if (!defined('ABSPATH')) {
    exit();
}

if (!defined('CBDC_INSIGHT_TRANSIENT')) {
    define('CBDC_INSIGHT_TRANSIENT', 'cbdc_insight_cache_v2');
}

if (!defined('CBDC_INSIGHT_TTL')) {
    define('CBDC_INSIGHT_TTL', 300);
}

if (!defined('CBDC_INSIGHT_MAX_ENTRIES')) {
    define('CBDC_INSIGHT_MAX_ENTRIES', 40);
}

if (!defined('CBDC_INSIGHT_OFFENDER_MAX_ROWS')) {
    define('CBDC_INSIGHT_OFFENDER_MAX_ROWS', 500000);
}

trait CBDC_Admin_Notice_Builder
{
    private static $cbdc_insight_bucket = null;
    private static $cbdc_insight_dirty = false;

    protected function get_tab_summary_builder($tab)
    {
        $aliases = [
            'action-scheduler-logs' => 'as_logs',
            'as-logs' => 'as_logs',
            'action_scheduler_logs' => 'as_logs',
        ];

        $tab = (string) $tab;
        $slug = isset($aliases[$tab]) ? $aliases[$tab] : str_replace('-', '_', $tab);
        $builder = 'build_tab_summary_message_' . $slug;

        return method_exists($this, $builder) ? $builder : '';
    }

    private function load_insight_bucket()
    {
        if (null !== self::$cbdc_insight_bucket) {
            return;
        }

        $stored = get_site_transient(CBDC_INSIGHT_TRANSIENT);
        self::$cbdc_insight_bucket = is_array($stored) ? $stored : [];
    }

    protected function is_time_sensitive_insight($tab)
    {
        $tabs = (array) apply_filters('cbdc_time_sensitive_insight_tabs', ['transients', 'oembed']);

        return in_array((string) $tab, array_map('strval', $tabs), true);
    }

    protected function get_insight_cache_key($tab)
    {
        $locale = function_exists('determine_locale') ? determine_locale() : get_locale();
        $signature = function_exists('cbdc_data_cache_signature') ? (string) cbdc_data_cache_signature() : '';
        $window = $this->is_time_sensitive_insight($tab) ? (int) floor(time() / max(1, (int) apply_filters('cbdc_insight_time_window', MINUTE_IN_SECONDS))) : 0;

        return md5((string) $tab . '|' . (int) get_current_user_id() . '|' . (string) $locale . '|' . (is_multisite() ? (int) get_current_blog_id() : 0) . '|' . $signature . '|' . $window);
    }

    protected function get_cached_insight($tab)
    {
        if (!(bool) apply_filters('cbdc_insight_cache_enabled', true, $tab)) {
            return false;
        }

        $this->load_insight_bucket();

        $key = $this->get_insight_cache_key($tab);

        if (!isset(self::$cbdc_insight_bucket[$key]) || !is_array(self::$cbdc_insight_bucket[$key])) {
            return false;
        }

        $entry = self::$cbdc_insight_bucket[$key];

        if (!array_key_exists('d', $entry) || !isset($entry['e'])) {
            return false;
        }

        if ((int) $entry['e'] < time()) {
            unset(self::$cbdc_insight_bucket[$key]);
            self::$cbdc_insight_dirty = true;

            return false;
        }

        return $entry['d'];
    }

    protected function set_cached_insight($tab, $message)
    {
        if (!(bool) apply_filters('cbdc_insight_cache_enabled', true, $tab)) {
            return;
        }

        $this->load_insight_bucket();

        $key = $this->get_insight_cache_key($tab);
        $ttl = max(30, (int) apply_filters('cbdc_insight_cache_ttl', CBDC_INSIGHT_TTL, $tab));

        unset(self::$cbdc_insight_bucket[$key]);

        self::$cbdc_insight_bucket[$key] = [
            'd' => $message,
            'e' => time() + $ttl,
        ];

        $max = max(1, (int) CBDC_INSIGHT_MAX_ENTRIES);

        while (count(self::$cbdc_insight_bucket) > $max) {
            array_shift(self::$cbdc_insight_bucket);
        }

        self::$cbdc_insight_dirty = true;

        $this->schedule_insight_flush();
    }

    private function schedule_insight_flush()
    {
        static $hooked = false;

        if ($hooked) {
            return;
        }

        $hooked = true;

        add_action('shutdown', [$this, 'persist_insight_cache'], 20);
    }

    public function persist_insight_cache()
    {
        if (!self::$cbdc_insight_dirty || null === self::$cbdc_insight_bucket) {
            return;
        }

        self::$cbdc_insight_dirty = false;

        set_site_transient(CBDC_INSIGHT_TRANSIENT, self::$cbdc_insight_bucket, DAY_IN_SECONDS);
    }

    protected function render_tab_summary_notice($tab)
    {
        $builder = $this->get_tab_summary_builder($tab);

        if ('' === $builder) {
            return;
        }

        $message = $this->get_cached_insight($tab);

        if (false === $message) {
            $message = $this->{$builder}();
            $this->set_cached_insight($tab, is_array($message) ? $message : []);
        }

        if (empty($message) || empty($message['text'])) {
            return;
        }

        $tone = isset($message['tone']) ? sanitize_key((string) $message['tone']) : 'info';

        echo '<div class="cbdc-ai-insight cbdc-ai-insight--' . esc_attr($tone) . '" data-tab="' . esc_attr($tab) . '">';
        echo '<span class="cbdc-ai-insight__icon dashicons dashicons-format-status" aria-hidden="true"></span>';
        echo '<p class="cbdc-ai-insight__text">' . wp_kses($message['text'], ['strong' => [], 'em' => [], 'a' => ['href' => [], 'rel' => [], 'target' => []]]) . '</p>';
        echo '</div>';
    }

    protected function get_current_user_display_name()
    {
        $user = wp_get_current_user();

        if (!$user || 0 === (int) $user->ID) {
            return '';
        }

        if (!empty($user->first_name)) {
            return sanitize_text_field($user->first_name);
        }

        if (!empty($user->display_name)) {
            return sanitize_text_field($user->display_name);
        }

        return '';
    }

    protected function build_user_greeting()
    {
        $name = $this->get_current_user_display_name();

        return '' !== $name ? $name : __('there', 'codingbunny-database-cleaner');
    }

    protected function build_clean_section_message($noun)
    {
        return [
            'text' => sprintf(
                /* translators: 1: user name, 2: type of records, e.g. "tables". */
                __('Hey %1$s, this section is already clean. There are no %2$s to remove here.', 'codingbunny-database-cleaner'),
                $this->build_user_greeting(),
                $noun
            ),
            'tone' => 'clean',
        ];
    }

    protected function build_intro_sentence($total, $noun)
    {
        return sprintf(
            /* translators: 1: user name, 2: formatted number of records, 3: type of records, e.g. "tables". */
            __('Hey %1$s, I found <strong>%2$s %3$s</strong> in the database.', 'codingbunny-database-cleaner'),
            $this->build_user_greeting(),
            number_format_i18n($total),
            $noun
        );
    }

    protected function build_count_sentence($count, $singular_msg, $plural_msg)
    {
        $count = (int) $count;

        if ($count <= 0) {
            return '';
        }

        // phpcs:ignore WordPress.WP.I18n.NonSingularStringLiteralSingular, WordPress.WP.I18n.NonSingularStringLiteralPlural
        return sprintf(_n($singular_msg, $plural_msg, $count, 'codingbunny-database-cleaner'), number_format_i18n($count));
    }

    protected function build_plural_sentence($count, $text)
    {
        $count = (int) $count;

        if ($count <= 0 || '' === (string) $text) {
            return '';
        }

        return sprintf((string) $text, number_format_i18n($count));
    }

    protected function build_top_offender_sentence($top_offender, $total = 0)
    {
        if (!is_array($top_offender) || empty($top_offender['label']) || (int) ($top_offender['count'] ?? 0) <= 0) {
            return '';
        }

        $total = (int) $total;
        $share = $total > 0 ? (int) round(((int) $top_offender['count'] / $total) * 100) : 0;

        if ($share >= 25) {
            return sprintf(
                /* translators: 1: name of the plugin or meta key, 2: percentage share. */
                __('<strong>%1$s</strong> accounts for the largest share, about %2$s%%, so that is the best place to start.', 'codingbunny-database-cleaner'),
                esc_html((string) $top_offender['label']),
                number_format_i18n($share)
            );
        }

        return sprintf(
            /* translators: %s: name of the plugin or meta key. */
            __('<strong>%1$s</strong> accounts for the largest share, while everything else is well within a normal range.', 'codingbunny-database-cleaner'),
            esc_html((string) $top_offender['label'])
        );
    }

    protected function resolve_top_offender($fn, $table_key, $total)
    {
        if (function_exists($fn)) {
            $offender = $fn();

            return is_array($offender) ? $offender : null;
        }

        return $this->build_meta_key_top_offender($table_key, $total);
    }

    protected function build_meta_key_top_offender($table_key, $total)
    {
        if (!(bool) apply_filters('cbdc_insight_top_offender_enabled', true, $table_key)) {
            return null;
        }

        $ceiling = (int) apply_filters('cbdc_insight_top_offender_max_rows', CBDC_INSIGHT_OFFENDER_MAX_ROWS, $table_key);

        if ($ceiling > 0 && (int) $total > $ceiling) {
            return null;
        }

        global $wpdb;

        $tables = [
            'postmeta' => $wpdb->postmeta,
            'usermeta' => $wpdb->usermeta,
            'termmeta' => $wpdb->termmeta,
            'commentmeta' => $wpdb->commentmeta,
        ];

        if (!isset($tables[$table_key])) {
            return null;
        }

        $row = $wpdb->get_row('SELECT meta_key AS mk, COUNT(*) AS c FROM ' . $tables[$table_key] . ' GROUP BY meta_key ORDER BY c DESC LIMIT 1'); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

        if (!$row || '' === (string) $row->mk) {
            return null;
        }

        return [
            'label' => (string) $row->mk,
            'count' => (int) $row->c,
        ];
    }

    protected function build_tab_summary_message_tables()
    {
        if (!method_exists($this, 'get_tables_tab_counts')) {
            return null;
        }

        $counts = $this->get_tables_tab_counts('all');

        $total = isset($counts['all']) ? (int) $counts['all'] : 0;
        $not_used = isset($counts['not-used']) ? (int) $counts['not-used'] : 0;
        $optimizable = isset($counts['optimizable']) ? (int) $counts['optimizable'] : 0;
        $repairable = isset($counts['repairable']) ? (int) $counts['repairable'] : 0;
        $convertible = isset($counts['not-innodb']) ? (int) $counts['not-innodb'] : 0;
        $unknown = isset($counts['unknown']) ? (int) $counts['unknown'] : 0;

        if (0 === $total) {
            return $this->build_clean_section_message(__('tables', 'codingbunny-database-cleaner'));
        }

        $parts = [$this->build_intro_sentence($total, __('tables', 'codingbunny-database-cleaner'))];

        $parts[] = $this->build_plural_sentence(
            $not_used,
            _n(
                '<strong>%1$s table</strong> is no longer used by any active plugin or theme and can be deleted with confidence.',
                '<strong>%1$s tables</strong> are no longer used by any active plugin or theme and can be deleted with confidence.',
                $not_used,
                'codingbunny-database-cleaner'
            )
        );

        $parts[] = $this->build_plural_sentence(
            $optimizable,
            _n(
                '<strong>%1$s table</strong> has overhead and can be optimized from the <strong>Tables requiring optimization</strong> filter.',
                '<strong>%1$s tables</strong> have overhead and can be optimized from the <strong>Tables requiring optimization</strong> filter.',
                $optimizable,
                'codingbunny-database-cleaner'
            )
        );

        $parts[] = $this->build_plural_sentence(
            $repairable,
            _n(
                '<strong>%1$s table</strong> failed the integrity check and should be repaired — use the <strong>Tables requiring repair</strong> filter.',
                '<strong>%1$s tables</strong> failed the integrity check and should be repaired — use the <strong>Tables requiring repair</strong> filter.',
                $repairable,
                'codingbunny-database-cleaner'
            )
        );

        $parts[] = $this->build_plural_sentence(
            $convertible,
            _n(
                '<strong>%1$s table</strong> is still using a legacy engine and can be converted to InnoDB for better performance and reliability.',
                '<strong>%1$s tables</strong> are still using a legacy engine and can be converted to InnoDB for better performance and reliability.',
                $convertible,
                'codingbunny-database-cleaner'
            )
        );

        $parts[] = $this->build_plural_sentence(
            $unknown,
            _n(
                '<strong>%1$s table</strong> did not match a plugin or theme I recognize. It is likely safe, but worth a quick check before deleting it.',
                '<strong>%1$s tables</strong> did not match a plugin or theme I recognize. They are likely safe, but worth a quick check before deleting them.',
                $unknown,
                'codingbunny-database-cleaner'
            )
        );

        $has_actionable = $not_used + $optimizable + $repairable + $convertible > 0;

        return [
            'text' => implode(' ', array_filter($parts)),
            'tone' => $has_actionable ? 'warning' : 'clean',
        ];
    }

    protected function build_tab_summary_message_options()
    {
        if (!function_exists('cbdc_get_options_summary')) {
            return null;
        }

        $summary = cbdc_get_options_summary();
        $counts = method_exists($this, 'get_options_tab_counts') ? $this->get_options_tab_counts('all', '') : [];

        $total = isset($summary['count']) ? (int) $summary['count'] : 0;
        $not_used = isset($counts['not-used']) ? (int) $counts['not-used'] : 0;

        if (0 === $total) {
            return $this->build_clean_section_message(__('options', 'codingbunny-database-cleaner'));
        }

        $parts = [$this->build_intro_sentence($total, __('options', 'codingbunny-database-cleaner'))];

        $parts[] = $this->build_plural_sentence(
            $not_used,
            _n(
                '<strong>%1$s option</strong> is confirmed safe to delete, as it is no longer used by any active plugin or theme.',
                '<strong>%1$s options</strong> are confirmed safe to delete, as they are no longer used by any active plugin or theme.',
                $not_used,
                'codingbunny-database-cleaner'
            )
        );

        $top_offender = function_exists('cbdc_get_options_top_offender') ? cbdc_get_options_top_offender() : null;
        $parts[] = $this->build_top_offender_sentence($top_offender, $total);

        $autoload_bytes = isset($summary['autoload_bytes']) ? (int) $summary['autoload_bytes'] : 0;
        $tone = $not_used > 0 ? 'warning' : 'clean';

        if (defined('CBDC_AUTOLOAD_CRITICAL_BYTES') && $autoload_bytes >= CBDC_AUTOLOAD_CRITICAL_BYTES) {
            $parts[] = sprintf(
                /* translators: %s: formatted size of the autoloaded options. */
                __('Autoload data is critically high at <strong>%1$s</strong> and may be slowing down every page load.', 'codingbunny-database-cleaner'),
                cbdc_format_size($autoload_bytes)
            );
            $tone = 'warning';
        } elseif (defined('CBDC_AUTOLOAD_WARN_BYTES') && $autoload_bytes >= CBDC_AUTOLOAD_WARN_BYTES) {
            $parts[] = sprintf(
                /* translators: %s: formatted size of the autoloaded options. */
                __('Autoload data is also worth checking: <strong>%1$s</strong> is loaded on every request.', 'codingbunny-database-cleaner'),
                cbdc_format_size($autoload_bytes)
            );
            $tone = 'warning';
        } elseif ($autoload_bytes > 0) {
            $parts[] = __('Autoload is also in good shape, so there is nothing urgent to fix there.', 'codingbunny-database-cleaner');
        }

        return [
            'text' => implode(' ', array_filter($parts)),
            'tone' => $tone,
        ];
    }

    protected function build_tab_summary_message_postmeta()
    {
        if (!function_exists('cbdc_get_postmeta_summary')) {
            return null;
        }

        $summary = cbdc_get_postmeta_summary();
        $total = isset($summary['total']) ? (int) $summary['total'] : 0;
        $orphaned = isset($summary['orphaned']) ? (int) $summary['orphaned'] : 0;

        return $this->build_orphan_style_message(
            $summary,
            __('postmeta rows', 'codingbunny-database-cleaner'),
            _n(
                '<strong>%1$s postmeta row</strong> is orphaned, meaning its parent post no longer exists, and can be deleted safely.',
                '<strong>%1$s postmeta rows</strong> are orphaned, meaning their parent posts no longer exist, and can be deleted safely.',
                max(1, $orphaned),
                'codingbunny-database-cleaner'
            ),
            '',
            $this->resolve_top_offender('cbdc_get_postmeta_top_offender', 'postmeta', $total)
        );
    }

    protected function build_tab_summary_message_usermeta()
    {
        if (!function_exists('cbdc_get_usermeta_summary')) {
            return null;
        }

        $summary = cbdc_get_usermeta_summary();
        $total = isset($summary['total']) ? (int) $summary['total'] : 0;
        $orphaned = isset($summary['orphaned']) ? (int) $summary['orphaned'] : 0;

        return $this->build_orphan_style_message(
            $summary,
            __('usermeta rows', 'codingbunny-database-cleaner'),
            _n(
                '<strong>%1$s usermeta row</strong> is orphaned, meaning its parent user no longer exists, and can be deleted safely.',
                '<strong>%1$s usermeta rows</strong> are orphaned, meaning their parent users no longer exist, and can be deleted safely.',
                max(1, $orphaned),
                'codingbunny-database-cleaner'
            ),
            '',
            $this->resolve_top_offender('cbdc_get_usermeta_top_offender', 'usermeta', $total)
        );
    }

    protected function build_tab_summary_message_termmeta()
    {
        if (!function_exists('cbdc_get_termmeta_summary')) {
            return null;
        }

        $summary = cbdc_get_termmeta_summary();
        $total = isset($summary['total']) ? (int) $summary['total'] : 0;
        $orphaned = isset($summary['orphaned']) ? (int) $summary['orphaned'] : 0;

        return $this->build_orphan_style_message(
            $summary,
            __('termmeta rows', 'codingbunny-database-cleaner'),
            _n(
                '<strong>%1$s termmeta row</strong> is orphaned, meaning its parent term no longer exists, and can be deleted safely.',
                '<strong>%1$s termmeta rows</strong> are orphaned, meaning their parent terms no longer exist, and can be deleted safely.',
                max(1, $orphaned),
                'codingbunny-database-cleaner'
            ),
            '',
            $this->resolve_top_offender('cbdc_get_termmeta_top_offender', 'termmeta', $total)
        );
    }

    protected function build_tab_summary_message_commentmeta()
    {
        if (!function_exists('cbdc_get_commentmeta_summary')) {
            return null;
        }

        $summary = cbdc_get_commentmeta_summary();
        $total = isset($summary['total']) ? (int) $summary['total'] : 0;
        $orphaned = isset($summary['orphaned']) ? (int) $summary['orphaned'] : 0;

        return $this->build_orphan_style_message(
            $summary,
            __('commentmeta rows', 'codingbunny-database-cleaner'),
            _n(
                '<strong>%1$s commentmeta row</strong> is orphaned, meaning its parent comment no longer exists, and can be deleted safely.',
                '<strong>%1$s commentmeta rows</strong> are orphaned, meaning their parent comments no longer exist, and can be deleted safely.',
                max(1, $orphaned),
                'codingbunny-database-cleaner'
            ),
            '',
            $this->resolve_top_offender('cbdc_get_commentmeta_top_offender', 'commentmeta', $total)
        );
    }

    protected function build_orphan_style_message($summary, $noun, $orphan_singular, $orphan_plural, $top_offender)
    {
        $total = isset($summary['total']) ? (int) $summary['total'] : 0;
        $orphaned = isset($summary['orphaned']) ? (int) $summary['orphaned'] : 0;

        if (0 === $total) {
            return $this->build_clean_section_message($noun);
        }

        $parts = [$this->build_intro_sentence($total, $noun)];

        if ($orphaned > 0) {
            if ('' === (string) $orphan_plural) {
                $parts[] = $this->build_plural_sentence($orphaned, $orphan_singular);
            } else {
                $parts[] = $this->build_count_sentence($orphaned, $orphan_singular, $orphan_plural);
            }
        } else {
            $parts[] = __('All of them are still tied to an existing parent, so nothing needs to be deleted right now.', 'codingbunny-database-cleaner');
        }

        $parts[] = $this->build_top_offender_sentence($top_offender, $total);

        return [
            'text' => implode(' ', array_filter($parts)),
            'tone' => $orphaned > 0 ? 'warning' : 'clean',
        ];
    }

    protected function build_tab_summary_message_transients()
    {
        if (!function_exists('cbdc_get_transients_payload')) {
            return null;
        }

        $payload = cbdc_get_transients_payload('');
        $rows = isset($payload['rows']) && is_array($payload['rows']) ? $payload['rows'] : [];
        $total = isset($payload['total']) ? (int) $payload['total'] : count($rows);

        if (0 === $total) {
            return $this->build_clean_section_message(__('transients', 'codingbunny-database-cleaner'));
        }

        $now = time();
        $expired = 0;
        $unused = 0;
        $unknown = 0;
        $origin_counts = [];

        foreach ($rows as $row) {
            $expiry = isset($row['expiry']) ? (int) $row['expiry'] : 0;
            $installed = !empty($row['installed']);
            $origin = isset($row['origin']) ? (string) $row['origin'] : 'Unknown';

            if ($expiry > 0 && $expiry < $now) {
                $expired++;
            }

            if (!$installed && 'Unknown' !== $origin) {
                $unused++;
            }

            if ('Unknown' === $origin) {
                $unknown++;
            } else {
                $origin_counts[$origin] = (isset($origin_counts[$origin]) ? $origin_counts[$origin] : 0) + 1;
            }
        }

        $parts = [
            $this->build_intro_sentence($total, __('transients', 'codingbunny-database-cleaner')),
            __('They can be cleared safely when no longer needed, and expired transients are especially good candidates for cleanup.', 'codingbunny-database-cleaner'),
        ];

        $parts[] = $this->build_plural_sentence(
            $expired,
            _n('<strong>%1$s transient</strong> is expired.', '<strong>%1$s transients</strong> are expired.', $expired, 'codingbunny-database-cleaner')
        );

        $parts[] = $this->build_plural_sentence(
            $unused,
            _n('<strong>%1$s transient</strong> appears unused.', '<strong>%1$s transients</strong> appear unused.', $unused, 'codingbunny-database-cleaner')
        );

        $parts[] = $this->build_plural_sentence(
            $unknown,
            _n('<strong>%1$s transient</strong> has an unknown origin.', '<strong>%1$s transients</strong> have an unknown origin.', $unknown, 'codingbunny-database-cleaner')
        );

        if (!empty($origin_counts)) {
            arsort($origin_counts);
            $top_origin = (string) key($origin_counts);

            $parts[] = sprintf(
                /* translators: %s: name of the plugin that owns most transients. */
                __('<strong>%1$s</strong> accounts for the largest share of these transients.', 'codingbunny-database-cleaner'),
                esc_html($top_origin)
            );
        }

        $has_actionable = $expired + $unused > 0;

        return [
            'text' => implode(' ', array_filter($parts)),
            'tone' => $has_actionable ? 'warning' : 'clean',
        ];
    }

    protected function build_tab_summary_message_cron()
    {
        if (!function_exists('cbdc_get_cron_info') || !method_exists($this, 'get_cron_tab_counts')) {
            return null;
        }

        $rows_all = cbdc_get_cron_info('');
        $counts = $this->get_cron_tab_counts($rows_all, 'all');

        $total = isset($counts['all']) ? (int) $counts['all'] : 0;
        $not_used = isset($counts['not-used']) ? (int) $counts['not-used'] : 0;
        $unknown = isset($counts['unknown']) ? (int) $counts['unknown'] : 0;

        if (0 === $total) {
            return $this->build_clean_section_message(__('cron events', 'codingbunny-database-cleaner'));
        }

        $parts = [$this->build_intro_sentence($total, __('scheduled cron events', 'codingbunny-database-cleaner'))];

        if ($not_used > 0) {
            $parts[] = $this->build_plural_sentence(
                $not_used,
                _n(
                    '<strong>%1$s cron event</strong> belongs to a plugin that is no longer active and can be removed safely.',
                    '<strong>%1$s cron events</strong> belong to plugins that are no longer active and can be removed safely.',
                    $not_used,
                    'codingbunny-database-cleaner'
                )
            );
        } else {
            $parts[] = __('All of them belong to plugins that are still active, so nothing needs to be removed right now.', 'codingbunny-database-cleaner');
        }

        $parts[] = $this->build_plural_sentence(
            $unknown,
            _n(
                '<strong>%1$s event</strong> did not match a plugin I recognize. It is likely safe, but worth a quick check before deleting it.',
                '<strong>%1$s events</strong> did not match a plugin I recognize. They are likely safe, but worth a quick check before deleting them.',
                $unknown,
                'codingbunny-database-cleaner'
            )
        );

        return [
            'text' => implode(' ', array_filter($parts)),
            'tone' => $not_used > 0 ? 'warning' : 'clean',
        ];
    }

    protected function build_tab_summary_message_action_scheduler()
    {
        if (!function_exists('cbdc_get_as_summary')) {
            return null;
        }

        $summary = cbdc_get_as_summary();
        $total = isset($summary['total']) ? (int) $summary['total'] : 0;
        $complete = (int) (isset($summary['complete']) ? $summary['complete'] : 0);
        $failed = (int) (isset($summary['failed']) ? $summary['failed'] : 0);
        $canceled = (int) (isset($summary['canceled']) ? $summary['canceled'] : 0);
        $unknown = function_exists('cbdc_as_count_unknown_origin') ? (int) cbdc_as_count_unknown_origin('') : 0;

        if (0 === $total) {
            return $this->build_clean_section_message(__('Action Scheduler actions', 'codingbunny-database-cleaner'));
        }

        $parts = [$this->build_intro_sentence($total, __('Action Scheduler actions', 'codingbunny-database-cleaner'))];

        $parts[] = $this->build_plural_sentence(
            $complete,
            _n(
                '<strong>%1$s action</strong> has already completed and can be deleted safely.',
                '<strong>%1$s actions</strong> have already completed and can be deleted safely.',
                $complete,
                'codingbunny-database-cleaner'
            )
        );

        $parts[] = $this->build_plural_sentence(
            $failed,
            _n(
                '<strong>%1$s action</strong> failed and can be removed if you do not need to investigate it further.',
                '<strong>%1$s actions</strong> failed and can be removed if you do not need to investigate them further.',
                $failed,
                'codingbunny-database-cleaner'
            )
        );

        $parts[] = $this->build_plural_sentence(
            $canceled,
            _n(
                '<strong>%1$s action</strong> was canceled and can be cleared safely.',
                '<strong>%1$s actions</strong> were canceled and can be cleared safely.',
                $canceled,
                'codingbunny-database-cleaner'
            )
        );

        $parts[] = $this->build_plural_sentence(
            $unknown,
            _n(
                '<strong>%1$s action</strong> did not match a plugin I recognize. It is likely safe, but worth a quick check before deleting it.',
                '<strong>%1$s actions</strong> did not match a plugin I recognize. They are likely safe, but worth a quick check before deleting them.',
                $unknown,
                'codingbunny-database-cleaner'
            )
        );

        $top_offender = function_exists('cbdc_get_as_top_offender') ? cbdc_get_as_top_offender() : null;
        $parts[] = $this->build_top_offender_sentence($top_offender, $total);

        $deletable = $complete + $failed + $canceled;

        return [
            'text' => implode(' ', array_filter($parts)),
            'tone' => $deletable > 0 ? 'warning' : 'clean',
        ];
    }

    protected function build_tab_summary_message_as_logs()
    {
        if (!function_exists('cbdc_get_as_log_summary')) {
            return null;
        }

        $summary = cbdc_get_as_log_summary();
        $total = isset($summary['total']) ? (int) $summary['total'] : 0;
        $deletable = isset($summary['deletable']) ? (int) $summary['deletable'] : 0;

        if (0 === $total) {
            return $this->build_clean_section_message(__('Action Scheduler logs', 'codingbunny-database-cleaner'));
        }

        $parts = [
            $this->build_intro_sentence($total, __('Action Scheduler log entries', 'codingbunny-database-cleaner')),
            __('Completed, failed, canceled, and orphan logs can be removed safely.', 'codingbunny-database-cleaner'),
        ];

        if ($deletable > 0) {
            $parts[] = $this->build_plural_sentence(
                $deletable,
                _n(
                    '<strong>%1$s log entry</strong> falls into one of those categories and is ready to be cleared.',
                    '<strong>%1$s log entries</strong> fall into one of those categories and are ready to be cleared.',
                    $deletable,
                    'codingbunny-database-cleaner'
                )
            );
        } else {
            $parts[] = __('None of the current entries match those categories yet, so there is nothing urgent to clear right now.', 'codingbunny-database-cleaner');
        }

        return [
            'text' => implode(' ', array_filter($parts)),
            'tone' => $deletable > 0 ? 'warning' : 'clean',
        ];
    }

    protected function build_tab_summary_message_posttypes()
    {
        if (!function_exists('cbdc_get_posttypes_info') || !method_exists($this, 'get_posttypes_tab_counts')) {
            return null;
        }

        $rows_all = cbdc_get_posttypes_info('');
        $counts = $this->get_posttypes_tab_counts($rows_all, 'all');

        $total = isset($counts['all']) ? (int) $counts['all'] : 0;
        $not_used = isset($counts['not-used']) ? (int) $counts['not-used'] : 0;
        $unknown = isset($counts['unknown']) ? (int) $counts['unknown'] : 0;

        if (0 === $total) {
            return $this->build_clean_section_message(__('post types', 'codingbunny-database-cleaner'));
        }

        $parts = [$this->build_intro_sentence($total, __('post types', 'codingbunny-database-cleaner'))];

        if ($not_used > 0) {
            $parts[] = $this->build_plural_sentence(
                $not_used,
                _n(
                    '<strong>%1$s post type</strong> is no longer used by any active plugin or theme and can be cleaned up with confidence.',
                    '<strong>%1$s post types</strong> are no longer used by any active plugin or theme and can be cleaned up with confidence.',
                    $not_used,
                    'codingbunny-database-cleaner'
                )
            );
        } else {
            $parts[] = __('All of them are still tied to an active plugin or theme, so there is nothing urgent to clean up here.', 'codingbunny-database-cleaner');
        }

        $parts[] = $this->build_plural_sentence(
            $unknown,
            _n(
                '<strong>%1$s post type</strong> did not match a plugin or theme I recognize. It is likely safe, but worth a quick check before deleting it.',
                '<strong>%1$s post types</strong> did not match a plugin or theme I recognize. They are likely safe, but worth a quick check before deleting them.',
                $unknown,
                'codingbunny-database-cleaner'
            )
        );

        return [
            'text' => implode(' ', array_filter($parts)),
            'tone' => $not_used > 0 ? 'warning' : 'clean',
        ];
    }

    protected function build_tab_summary_message_posts()
    {
        if (!function_exists('cbdc_get_posts_summary')) {
            return null;
        }

        $summary = cbdc_get_posts_summary();
        $total = isset($summary['count']) ? (int) $summary['count'] : 0;
        $trashed = isset($summary['trash']) ? (int) $summary['trash'] : 0;
        $revisions = isset($summary['revisions']) ? (int) $summary['revisions'] : 0;
        $auto_drafts = isset($summary['auto_drafts']) ? (int) $summary['auto_drafts'] : 0;

        if (0 === $total) {
            return $this->build_clean_section_message(__('posts', 'codingbunny-database-cleaner'));
        }

        $parts = [$this->build_intro_sentence($total, __('posts', 'codingbunny-database-cleaner'))];

        if ($revisions > 0) {
            $parts[] = $this->build_plural_sentence(
                $revisions,
                _n(
                    '<strong>%1$s revision</strong> is stored in the database and can be removed safely.',
                    '<strong>%1$s revisions</strong> are stored in the database and can be removed safely.',
                    $revisions,
                    'codingbunny-database-cleaner'
                )
            );
        } else {
            $parts[] = __('There are no revisions right now, so there is nothing urgent to remove there.', 'codingbunny-database-cleaner');
        }

        if ($auto_drafts > 0) {
            $parts[] = $this->build_plural_sentence(
                $auto_drafts,
                _n(
                    '<strong>%1$s auto draft</strong> is still stored in the database and can be deleted safely.',
                    '<strong>%1$s auto drafts</strong> are still stored in the database and can be deleted safely.',
                    $auto_drafts,
                    'codingbunny-database-cleaner'
                )
            );
        } else {
            $parts[] = __('There are no auto drafts right now, so that area is already clean.', 'codingbunny-database-cleaner');
        }

        if ($trashed > 0) {
            $parts[] = $this->build_plural_sentence(
                $trashed,
                _n(
                    '<strong>%1$s post</strong> is sitting in the trash and can be permanently deleted to free up space.',
                    '<strong>%1$s posts</strong> are sitting in the trash and can be permanently deleted to free up space.',
                    $trashed,
                    'codingbunny-database-cleaner'
                )
            );
        } else {
            $parts[] = __('None of them are in the trash right now, so there is nothing urgent to clean up here.', 'codingbunny-database-cleaner');
        }

        $has_actionable = $revisions + $auto_drafts + $trashed > 0;

        return [
            'text' => implode(' ', array_filter($parts)),
            'tone' => $has_actionable ? 'warning' : 'clean',
        ];
    }

    protected function build_tab_summary_message_term_relationships()
    {
        if (!function_exists('cbdc_get_term_relationships_summary')) {
            return null;
        }

        $summary = cbdc_get_term_relationships_summary();
        $orphaned = isset($summary['orphaned']) ? (int) $summary['orphaned'] : 0;

        return $this->build_orphan_style_message(
            $summary,
            __('term relationships', 'codingbunny-database-cleaner'),
            _n(
                '<strong>%1$s term relationship</strong> points to an object or term that no longer exists and can be deleted safely.',
                '<strong>%1$s term relationships</strong> point to objects or terms that no longer exist and can be deleted safely.',
                max(1, $orphaned),
                'codingbunny-database-cleaner'
            ),
            '',
            null
        );
    }

    protected function build_tab_summary_message_oembed()
    {
        if (!function_exists('cbdc_get_oembed_summary')) {
            return null;
        }

        $summary = cbdc_get_oembed_summary();
        $total = isset($summary['total']) ? (int) $summary['total'] : 0;

        if (0 === $total) {
            return $this->build_clean_section_message(__('oEmbed cache entries', 'codingbunny-database-cleaner'));
        }

        $parts = [
            $this->build_intro_sentence($total, __('oEmbed cache entries', 'codingbunny-database-cleaner')),
            __('It can be cleared safely at any time, and WordPress will recreate it automatically when needed.', 'codingbunny-database-cleaner'),
        ];

        $expired = isset($summary['expired']) ? (int) $summary['expired'] : 0;

        $parts[] = $this->build_plural_sentence(
            $expired,
            _n(
                '<strong>%1$s entry</strong> has already expired and is the safest one to clear first.',
                '<strong>%1$s entries</strong> have already expired and are the safest ones to clear first.',
                $expired,
                'codingbunny-database-cleaner'
            )
        );

        return [
            'text' => implode(' ', array_filter($parts)),
            'tone' => $expired > 0 ? 'warning' : 'info',
        ];
    }

    protected function build_tab_summary_message_comments()
    {
        if (!function_exists('cbdc_get_comments_summary')) {
            return null;
        }

        $summary = cbdc_get_comments_summary();
        $total = isset($summary['count']) ? (int) $summary['count'] : 0;
        $spam = isset($summary['spam']) ? (int) $summary['spam'] : 0;
        $trash = isset($summary['trash']) ? (int) $summary['trash'] : 0;
        $orphans = isset($summary['orphans']) ? (int) $summary['orphans'] : 0;
        $pingbacks = isset($summary['pingbacks']) ? (int) $summary['pingbacks'] : 0;
        $trackbacks = isset($summary['trackbacks']) ? (int) $summary['trackbacks'] : 0;

        if (0 === $total) {
            return $this->build_clean_section_message(__('comments', 'codingbunny-database-cleaner'));
        }

        $parts = [
            $this->build_intro_sentence($total, __('comments', 'codingbunny-database-cleaner')),
            __('Spam, trash, orphaned comments, pingbacks, and trackbacks are usually safe to remove.', 'codingbunny-database-cleaner'),
        ];

        $parts[] = $this->build_plural_sentence(
            $spam,
            _n('<strong>%1$s comment</strong> is marked as spam.', '<strong>%1$s comments</strong> are marked as spam.', $spam, 'codingbunny-database-cleaner')
        );

        $parts[] = $this->build_plural_sentence(
            $trash,
            _n('<strong>%1$s comment</strong> is sitting in the trash.', '<strong>%1$s comments</strong> are sitting in the trash.', $trash, 'codingbunny-database-cleaner')
        );

        $parts[] = $this->build_plural_sentence(
            $orphans,
            _n(
                '<strong>%1$s comment</strong> is orphaned, meaning its parent post no longer exists.',
                '<strong>%1$s comments</strong> are orphaned, meaning their parent posts no longer exist.',
                $orphans,
                'codingbunny-database-cleaner'
            )
        );

        $parts[] = $this->build_plural_sentence(
            $pingbacks,
            _n('<strong>%1$s pingback</strong> was found.', '<strong>%1$s pingbacks</strong> were found.', $pingbacks, 'codingbunny-database-cleaner')
        );

        $parts[] = $this->build_plural_sentence(
            $trackbacks,
            _n('<strong>%1$s trackback</strong> was found.', '<strong>%1$s trackbacks</strong> were found.', $trackbacks, 'codingbunny-database-cleaner')
        );

        $has_actionable = $spam + $trash + $orphans + $pingbacks + $trackbacks > 0;

        return [
            'text' => implode(' ', array_filter($parts)),
            'tone' => $has_actionable ? 'warning' : 'clean',
        ];
    }
}
