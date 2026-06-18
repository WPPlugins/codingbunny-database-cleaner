<?php
if (!defined('ABSPATH')) {
    exit();
}

trait CBDC_Admin_Notice_Builder
{
    protected function render_tab_summary_notice($tab)
    {
        $builder = 'build_tab_summary_message_' . str_replace('-', '_', $tab);

        if (!method_exists($this, $builder)) {
            return;
        }

        $message = $this->{$builder}();

        if (empty($message) || empty($message['text'])) {
            return;
        }

        $tone = isset($message['tone']) ? $message['tone'] : 'info';

        echo '<div class="cbdc-ai-insight cbdc-ai-insight--' . esc_attr($tone) . '" data-tab="' . esc_attr($tab) . '">';
        echo '<span class="cbdc-ai-insight__icon dashicons dashicons-format-status" aria-hidden="true"></span>';
        echo '<p class="cbdc-ai-insight__text">' . wp_kses($message['text'], ['strong' => [], 'a' => ['href' => []]]) . '</p>';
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
            'text' => sprintf(__('Hey %1$s, this section is already clean. There are no %2$s to remove here.', 'codingbunny-database-cleaner'), $this->build_user_greeting(), $noun),
            'tone' => 'clean',
        ];
    }

    protected function build_intro_sentence($total, $noun)
    {
        return sprintf(__('Hey %1$s, I found <strong>%2$s %3$s</strong> in the database.', 'codingbunny-database-cleaner'), $this->build_user_greeting(), number_format_i18n($total), $noun);
    }

    protected function build_count_sentence($count, $singular_msg, $plural_msg)
    {
        if ($count <= 0) {
            return '';
        }

        return sprintf(_n($singular_msg, $plural_msg, $count, 'codingbunny-database-cleaner'), number_format_i18n($count));
    }

    protected function build_top_offender_sentence($top_offender, $total = 0)
    {
        if (empty($top_offender['label']) || (int) ($top_offender['count'] ?? 0) <= 0) {
            return '';
        }

        $share = $total > 0 ? round(((int) $top_offender['count'] / $total) * 100) : 0;

        if ($share >= 25) {
            return sprintf(__('<strong>%1$s</strong> accounts for the largest share, about %2$s%%, so that is the best place to start.', 'codingbunny-database-cleaner'), esc_html($top_offender['label']), number_format_i18n($share));
        }

        return sprintf(__('<strong>%1$s</strong> accounts for the largest share, while everything else is well within a normal range.', 'codingbunny-database-cleaner'), esc_html($top_offender['label']));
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

        if ($not_used > 0) {
            $parts[] = $this->build_count_sentence(
                $not_used,
                '<strong>%1$s table</strong> is no longer used by any active plugin or theme and can be deleted with confidence.',
                '<strong>%1$s tables</strong> are no longer used by any active plugin or theme and can be deleted with confidence.'
            );
        }

        if ($optimizable > 0) {
            $parts[] = $this->build_count_sentence(
                $optimizable,
                '<strong>%1$s table</strong> has overhead and can be optimized from the <strong>Tables requiring optimization</strong> filter.',
                '<strong>%1$s tables</strong> have overhead and can be optimized from the <strong>Tables requiring optimization</strong> filter.'
            );
        }

        if ($repairable > 0) {
            $parts[] = $this->build_count_sentence(
                $repairable,
                '<strong>%1$s table</strong> failed the integrity check and should be repaired — use the <strong>Tables requiring repair</strong> filter.',
                '<strong>%1$s tables</strong> failed the integrity check and should be repaired — use the <strong>Tables requiring repair</strong> filter.'
            );
        }

        if ($convertible > 0) {
            $parts[] = $this->build_count_sentence(
                $convertible,
                '<strong>%1$s table</strong> is still using a legacy engine and can be converted to InnoDB for better performance and reliability.',
                '<strong>%1$s tables</strong> are still using a legacy engine and can be converted to InnoDB for better performance and reliability.'
            );
        }

        if ($unknown > 0) {
            $parts[] = $this->build_count_sentence(
                $unknown,
                '<strong>%1$s table</strong> did not match a plugin or theme I recognize. It is likely safe, but worth a quick check before deleting it.',
                '<strong>%1$s tables</strong> did not match a plugin or theme I recognize. They are likely safe, but worth a quick check before deleting them.'
            );
        }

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

        if ($not_used > 0) {
            $parts[] = $this->build_count_sentence(
                $not_used,
                '<strong>%1$s option</strong> is confirmed safe to delete, as it is no longer used by any active plugin or theme.',
                '<strong>%1$s options</strong> are confirmed safe to delete, as they are no longer used by any active plugin or theme.'
            );
        }

        $top_offender = function_exists('cbdc_get_options_top_offender') ? cbdc_get_options_top_offender() : null;
        $offender_sentence = $this->build_top_offender_sentence($top_offender, $total);

        if ('' !== $offender_sentence) {
            $parts[] = $offender_sentence;
        }

        $autoload_bytes = isset($summary['autoload_bytes']) ? (int) $summary['autoload_bytes'] : 0;
        $tone = $not_used > 0 ? 'warning' : 'clean';

        if ($autoload_bytes >= CBDC_AUTOLOAD_CRITICAL_BYTES) {
            $parts[] = sprintf(__('Autoload data is critically high at <strong>%1$s</strong> and may be slowing down every page load.', 'codingbunny-database-cleaner'), cbdc_format_size($autoload_bytes));
            $tone = 'warning';
        } elseif ($autoload_bytes >= CBDC_AUTOLOAD_WARN_BYTES) {
            $parts[] = sprintf(__('Autoload data is also worth checking: <strong>%1$s</strong> is loaded on every request.', 'codingbunny-database-cleaner'), cbdc_format_size($autoload_bytes));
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

        return $this->build_orphan_style_message(
            $summary,
            __('postmeta rows', 'codingbunny-database-cleaner'),
            '<strong>%1$s postmeta row</strong> is orphaned, meaning its parent post no longer exists, and can be deleted safely.',
            '<strong>%1$s postmeta rows</strong> are orphaned, meaning their parent posts no longer exist, and can be deleted safely.',
            function_exists('cbdc_get_postmeta_top_offender') ? cbdc_get_postmeta_top_offender() : null
        );
    }

    protected function build_tab_summary_message_usermeta()
    {
        if (!function_exists('cbdc_get_usermeta_summary')) {
            return null;
        }

        $summary = cbdc_get_usermeta_summary();

        return $this->build_orphan_style_message(
            $summary,
            __('usermeta rows', 'codingbunny-database-cleaner'),
            '<strong>%1$s usermeta row</strong> is orphaned, meaning its parent user no longer exists, and can be deleted safely.',
            '<strong>%1$s usermeta rows</strong> are orphaned, meaning their parent users no longer exist, and can be deleted safely.',
            function_exists('cbdc_get_usermeta_top_offender') ? cbdc_get_usermeta_top_offender() : null
        );
    }

    protected function build_tab_summary_message_termmeta()
    {
        if (!function_exists('cbdc_get_termmeta_summary')) {
            return null;
        }

        $summary = cbdc_get_termmeta_summary();

        return $this->build_orphan_style_message(
            $summary,
            __('termmeta rows', 'codingbunny-database-cleaner'),
            '<strong>%1$s termmeta row</strong> is orphaned, meaning its parent term no longer exists, and can be deleted safely.',
            '<strong>%1$s termmeta rows</strong> are orphaned, meaning their parent terms no longer exist, and can be deleted safely.',
            function_exists('cbdc_get_termmeta_top_offender') ? cbdc_get_termmeta_top_offender() : null
        );
    }

    protected function build_tab_summary_message_commentmeta()
    {
        if (!function_exists('cbdc_get_commentmeta_summary')) {
            return null;
        }

        $summary = cbdc_get_commentmeta_summary();

        return $this->build_orphan_style_message(
            $summary,
            __('commentmeta rows', 'codingbunny-database-cleaner'),
            '<strong>%1$s commentmeta row</strong> is orphaned, meaning its parent comment no longer exists, and can be deleted safely.',
            '<strong>%1$s commentmeta rows</strong> are orphaned, meaning their parent comments no longer exist, and can be deleted safely.',
            function_exists('cbdc_get_commentmeta_top_offender') ? cbdc_get_commentmeta_top_offender() : null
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
            $parts[] = $this->build_count_sentence($orphaned, $orphan_singular, $orphan_plural);
        } else {
            $parts[] = __('All of them are still tied to an existing parent, so nothing needs to be deleted right now.', 'codingbunny-database-cleaner');
        }

        $offender_sentence = $this->build_top_offender_sentence($top_offender, $total);

        if ('' !== $offender_sentence) {
            $parts[] = $offender_sentence;
        }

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
        $total = isset($payload['total']) ? (int) $payload['total'] : 0;

        if (0 === $total) {
            return $this->build_clean_section_message(__('transients', 'codingbunny-database-cleaner'));
        }

        $expired = 0;
        $unused = 0;
        $unknown = 0;
        $origin_counts = [];

        foreach ($rows as $row) {
            $expiry = isset($row['expiry']) ? (int) $row['expiry'] : 0;
            $installed = !empty($row['installed']);
            $origin = isset($row['origin']) ? (string) $row['origin'] : 'Unknown';

            if ($expiry > 0 && $expiry < time()) {
                $expired++;
            }

            if (!$installed && 'Unknown' !== $origin) {
                $unused++;
            }

            if ('Unknown' === $origin) {
                $unknown++;
            } else {
                $origin_counts[$origin] = ($origin_counts[$origin] ?? 0) + 1;
            }
        }

        $top_offender = null;

        if (!empty($origin_counts)) {
            arsort($origin_counts);
            $top_origin = key($origin_counts);
            $top_offender = [
                'label' => (string) $top_origin,
                'count' => (int) current($origin_counts),
            ];
        }

        $parts = [
            $this->build_intro_sentence($total, __('transients', 'codingbunny-database-cleaner')),
            __('They can be cleared safely when no longer needed, and expired transients are especially good candidates for cleanup.', 'codingbunny-database-cleaner'),
        ];

        if ($expired > 0) {
            $parts[] = $this->build_count_sentence($expired, '<strong>%1$s transient</strong> is expired.', '<strong>%1$s transients</strong> are expired.');
        }

        if ($unused > 0) {
            $parts[] = $this->build_count_sentence($unused, '<strong>%1$s transient</strong> appears unused.', '<strong>%1$s transients</strong> appear unused.');
        }

        if ($unknown > 0) {
            $parts[] = $this->build_count_sentence($unknown, '<strong>%1$s transient</strong> has an unknown origin.', '<strong>%1$s transients</strong> have an unknown origin.');
        }

        $offender_sentence = '';

        if (!empty($top_offender['label']) && !empty($top_offender['count'])) {
            $offender_sentence = sprintf(__('<strong>%1$s</strong> accounts for the largest share of these transients.', 'codingbunny-database-cleaner'), esc_html($top_offender['label']));
        }

        if ('' !== $offender_sentence) {
            $parts[] = $offender_sentence;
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
            $parts[] = $this->build_count_sentence(
                $not_used,
                '<strong>%1$s cron event</strong> belongs to a plugin that is no longer active and can be removed safely.',
                '<strong>%1$s cron events</strong> belong to plugins that are no longer active and can be removed safely.'
            );
        } else {
            $parts[] = __('All of them belong to plugins that are still active, so nothing needs to be removed right now.', 'codingbunny-database-cleaner');
        }

        if ($unknown > 0) {
            $parts[] = $this->build_count_sentence(
                $unknown,
                '<strong>%1$s event</strong> did not match a plugin I recognize. It is likely safe, but worth a quick check before deleting it.',
                '<strong>%1$s events</strong> did not match a plugin I recognize. They are likely safe, but worth a quick check before deleting them.'
            );
        }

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
        $complete = (int) ($summary['complete'] ?? 0);
        $failed = (int) ($summary['failed'] ?? 0);
        $canceled = (int) ($summary['canceled'] ?? 0);
        $unknown = function_exists('cbdc_as_count_unknown_origin') ? (int) cbdc_as_count_unknown_origin('') : 0;

        if (0 === $total) {
            return $this->build_clean_section_message(__('Action Scheduler actions', 'codingbunny-database-cleaner'));
        }

        $parts = [$this->build_intro_sentence($total, __('Action Scheduler actions', 'codingbunny-database-cleaner'))];

        if ($complete > 0) {
            $parts[] = $this->build_count_sentence($complete, '<strong>%1$s action</strong> has already completed and can be deleted safely.', '<strong>%1$s actions</strong> have already completed and can be deleted safely.');
        }

        if ($failed > 0) {
            $parts[] = $this->build_count_sentence(
                $failed,
                '<strong>%1$s action</strong> failed and can be removed if you do not need to investigate it further.',
                '<strong>%1$s actions</strong> failed and can be removed if you do not need to investigate them further.'
            );
        }

        if ($canceled > 0) {
            $parts[] = $this->build_count_sentence($canceled, '<strong>%1$s action</strong> was canceled and can be cleared safely.', '<strong>%1$s actions</strong> were canceled and can be cleared safely.');
        }

        if ($unknown > 0) {
            $parts[] = $this->build_count_sentence(
                $unknown,
                '<strong>%1$s action</strong> did not match a plugin I recognize. It is likely safe, but worth a quick check before deleting it.',
                '<strong>%1$s actions</strong> did not match a plugin I recognize. They are likely safe, but worth a quick check before deleting them.'
            );
        }

        $top_offender = function_exists('cbdc_get_as_top_offender') ? cbdc_get_as_top_offender() : null;
        $offender_sentence = $this->build_top_offender_sentence($top_offender, $total);

        if ('' !== $offender_sentence) {
            $parts[] = $offender_sentence;
        }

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

        $parts = [$this->build_intro_sentence($total, __('Action Scheduler log entries', 'codingbunny-database-cleaner')), __('Completed, failed, canceled, and orphan logs can be removed safely.', 'codingbunny-database-cleaner')];

        if ($deletable > 0) {
            $parts[] = $this->build_count_sentence(
                $deletable,
                '<strong>%1$s log entry</strong> falls into one of those categories and is ready to be cleared.',
                '<strong>%1$s log entries</strong> fall into one of those categories and are ready to be cleared.'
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
            $parts[] = $this->build_count_sentence(
                $not_used,
                '<strong>%1$s post type</strong> is no longer used by any active plugin or theme and can be cleaned up with confidence.',
                '<strong>%1$s post types</strong> are no longer used by any active plugin or theme and can be cleaned up with confidence.'
            );
        } else {
            $parts[] = __('All of them are still tied to an active plugin or theme, so there is nothing urgent to clean up here.', 'codingbunny-database-cleaner');
        }

        if ($unknown > 0) {
            $parts[] = $this->build_count_sentence(
                $unknown,
                '<strong>%1$s post type</strong> did not match a plugin or theme I recognize. It is likely safe, but worth a quick check before deleting it.',
                '<strong>%1$s post types</strong> did not match a plugin or theme I recognize. They are likely safe, but worth a quick check before deleting them.'
            );
        }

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
            $parts[] = $this->build_count_sentence($revisions, '<strong>%1$s revision</strong> is stored in the database and can be removed safely.', '<strong>%1$s revisions</strong> are stored in the database and can be removed safely.');
        } else {
            $parts[] = __('There are no revisions right now, so there is nothing urgent to remove there.', 'codingbunny-database-cleaner');
        }

        if ($auto_drafts > 0) {
            $parts[] = $this->build_count_sentence(
                $auto_drafts,
                '<strong>%1$s auto draft</strong> is still stored in the database and can be deleted safely.',
                '<strong>%1$s auto drafts</strong> are still stored in the database and can be deleted safely.'
            );
        } else {
            $parts[] = __('There are no auto drafts right now, so that area is already clean.', 'codingbunny-database-cleaner');
        }

        if ($trashed > 0) {
            $parts[] = $this->build_count_sentence(
                $trashed,
                '<strong>%1$s post</strong> is sitting in the trash and can be permanently deleted to free up space.',
                '<strong>%1$s posts</strong> are sitting in the trash and can be permanently deleted to free up space.'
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

        return $this->build_orphan_style_message(
            $summary,
            __('term relationships', 'codingbunny-database-cleaner'),
            '<strong>%1$s term relationship</strong> points to an object or term that no longer exists and can be deleted safely.',
            '<strong>%1$s term relationships</strong> point to objects or terms that no longer exist and can be deleted safely.',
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

        return [
            'text' => implode(' ', array_filter($parts)),
            'tone' => 'info',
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

        $parts = [$this->build_intro_sentence($total, __('comments', 'codingbunny-database-cleaner')), __('Spam, trash, orphaned comments, pingbacks, and trackbacks are usually safe to remove.', 'codingbunny-database-cleaner')];

        if ($spam > 0) {
            $parts[] = $this->build_count_sentence($spam, '<strong>%1$s comment</strong> is marked as spam.', '<strong>%1$s comments</strong> are marked as spam.');
        }

        if ($trash > 0) {
            $parts[] = $this->build_count_sentence($trash, '<strong>%1$s comment</strong> is sitting in the trash.', '<strong>%1$s comments</strong> are sitting in the trash.');
        }

        if ($orphans > 0) {
            $parts[] = $this->build_count_sentence(
                $orphans,
                '<strong>%1$s comment</strong> is orphaned, meaning its parent post no longer exists.',
                '<strong>%1$s comments</strong> are orphaned, meaning their parent posts no longer exist.'
            );
        }

        if ($pingbacks > 0) {
            $parts[] = $this->build_count_sentence($pingbacks, '<strong>%1$s pingback</strong> was found.', '<strong>%1$s pingbacks</strong> were found.');
        }

        if ($trackbacks > 0) {
            $parts[] = $this->build_count_sentence($trackbacks, '<strong>%1$s trackback</strong> was found.', '<strong>%1$s trackbacks</strong> were found.');
        }

        $has_actionable = $spam + $trash + $orphans + $pingbacks + $trackbacks > 0;

        return [
            'text' => implode(' ', array_filter($parts)),
            'tone' => $has_actionable ? 'warning' : 'clean',
        ];
    }
}