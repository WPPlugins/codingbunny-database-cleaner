<?php
if (!defined('ABSPATH')) {
    exit();
}

if (!defined('CBDC_REPORT_EMAIL')) {
    define('CBDC_REPORT_EMAIL', 'coding.bunny.dev@gmail.com');
}

if (!defined('CBDC_REPORT_THROTTLE')) {
    define('CBDC_REPORT_THROTTLE', 60);
}

if (!defined('CBDC_REPORT_DAILY_LIMIT')) {
    define('CBDC_REPORT_DAILY_LIMIT', 20);
}

trait CBDC_Admin_Report
{
    public function register_report_menu(): void
    {
        add_submenu_page(
            'codingbunny-database-cleaner',
            __('Report Unknown Match', 'codingbunny-database-cleaner'),
            __('Report Match', 'codingbunny-database-cleaner'),
            'manage_options',
            'cbdc-report-match',
            [$this, 'render_report_page']
        );
    }

    protected function get_report_types(): array
    {
        return [
            'table' => __('Table', 'codingbunny-database-cleaner'),
            'option' => __('Option', 'codingbunny-database-cleaner'),
            'postmeta' => __('Post Meta key', 'codingbunny-database-cleaner'),
            'usermeta' => __('User Meta key', 'codingbunny-database-cleaner'),
            'termmeta' => __('Term Meta key', 'codingbunny-database-cleaner'),
            'commentmeta' => __('Comment Meta key', 'codingbunny-database-cleaner'),
            'transient' => __('Transient', 'codingbunny-database-cleaner'),
            'cron' => __('Cron job hook', 'codingbunny-database-cleaner'),
            'action-scheduler' => __('Action Scheduler hook', 'codingbunny-database-cleaner'),
            'other' => __('Other', 'codingbunny-database-cleaner'),
        ];
    }

    protected function get_report_limits(): array
    {
        return ['name' => 500, 'plugin' => 255, 'notes' => 1000];
    }

    protected function get_report_throttle_key(): string
    {
        return 'cbdc_report_throttle_' . get_current_user_id();
    }

    protected function report_is_throttled(): bool
    {
        $state = get_transient($this->get_report_throttle_key());

        if (!is_array($state)) {
            return false;
        }

        $last = isset($state['last']) ? (int) $state['last'] : 0;
        $count = isset($state['count']) ? (int) $state['count'] : 0;
        $throttle = (int) apply_filters('cbdc_report_throttle_seconds', CBDC_REPORT_THROTTLE);
        $limit = (int) apply_filters('cbdc_report_daily_limit', CBDC_REPORT_DAILY_LIMIT);

        if ($throttle > 0 && $last > 0 && time() - $last < $throttle) {
            return true;
        }

        return $limit > 0 && $count >= $limit;
    }

    protected function record_report_submission(): void
    {
        $state = get_transient($this->get_report_throttle_key());
        $count = is_array($state) && isset($state['count']) ? (int) $state['count'] : 0;

        set_transient($this->get_report_throttle_key(), ['last' => time(), 'count' => $count + 1], DAY_IN_SECONDS);
    }

    protected function get_report_notice($status): array
    {
        $map = [
            'sent' => [
                'notice-success',
                __('Thank you! Your report has been sent anonymously. We will review it and improve origin detection in a future update.', 'codingbunny-database-cleaner'),
            ],
            'failed' => ['notice-error', __('Something went wrong while sending the report. Please try again.', 'codingbunny-database-cleaner')],
            'invalid' => ['notice-error', __('Please pick an item type and enter the item name before sending the report.', 'codingbunny-database-cleaner')],
            'throttled' => ['notice-warning', __('Please wait a moment before sending another report.', 'codingbunny-database-cleaner')],
        ];

        $status = sanitize_key((string) $status);

        return isset($map[$status]) ? $map[$status] : [];
    }

    protected function get_report_prefill(): array
    {
        // phpcs:disable WordPress.Security.NonceVerification.Recommended
        $type = isset($_GET['cbdc_prefill_type']) ? sanitize_key(wp_unslash($_GET['cbdc_prefill_type'])) : '';
        $name = isset($_GET['cbdc_prefill_name']) ? sanitize_text_field(wp_unslash($_GET['cbdc_prefill_name'])) : '';
        $plugin = isset($_GET['cbdc_prefill_plugin']) ? sanitize_text_field(wp_unslash($_GET['cbdc_prefill_plugin'])) : '';
        $notes = isset($_GET['cbdc_prefill_notes']) ? sanitize_textarea_field(wp_unslash($_GET['cbdc_prefill_notes'])) : '';
        // phpcs:enable WordPress.Security.NonceVerification.Recommended

        $limits = $this->get_report_limits();

        return [
            'type' => isset($this->get_report_types()[$type]) ? $type : '',
            'name' => mb_substr($name, 0, $limits['name']),
            'plugin' => mb_substr($plugin, 0, $limits['plugin']),
            'notes' => mb_substr($notes, 0, $limits['notes']),
        ];
    }

    protected function get_report_origin_options(): array
    {
        if (!function_exists('get_plugins')) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }

        $plugins = [];

        foreach ((array) get_plugins() as $plugin_data) {
            $name = isset($plugin_data['Name']) ? (string) $plugin_data['Name'] : '';

            if ('' !== $name) {
                $plugins[$name] = $name;
            }
        }

        $themes = [];

        foreach ((array) wp_get_themes() as $theme) {
            $name = (string) $theme->get('Name');

            if ('' !== $name) {
                $themes[$name] = $name;
            }
        }

        ksort($plugins, SORT_NATURAL | SORT_FLAG_CASE);
        ksort($themes, SORT_NATURAL | SORT_FLAG_CASE);

        return ['plugins' => $plugins, 'themes' => $themes];
    }

    public function render_report_page(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Access denied.', 'codingbunny-database-cleaner'));
        }

        $status = isset($_GET['cbdc_report']) ? sanitize_key(wp_unslash($_GET['cbdc_report'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        $notice = $this->get_report_notice($status);

        $prefill = $this->get_report_prefill();
        $limits = $this->get_report_limits();
        $origins = $this->get_report_origin_options();

        $logo_file = CBDC_PLUGIN_DIR . 'assets/images/cbdc-logo.svg';
        $logo_url = file_exists($logo_file) ? CBDC_PLUGIN_URL . 'assets/images/cbdc-logo.svg' : '';

        echo '<div class="wrap cbdc-wrap">';

        if (!empty($notice)) {
            printf(
                '<div class="notice %1$s cbdc-report-notice"><p>%2$s</p></div>',
                esc_attr($notice[0]),
                esc_html($notice[1])
            );
        }
        ?>

        <h1 class="screen-reader-text"><?php esc_html_e('Report Unknown Match', 'codingbunny-database-cleaner'); ?></h1>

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
            <?php $cbdc_sponsor_url = function_exists('cbdc_sponsor_url') ? cbdc_sponsor_url() : ''; ?>
            <?php if ('' !== $cbdc_sponsor_url): ?>
                <div class="cbdc-header-right">
                    <a class="cbdc-sponsor-link"
                       href="<?php echo esc_url($cbdc_sponsor_url); ?>"
                       target="_blank"
                       rel="noopener">
                        <span class="dashicons dashicons-heart" aria-hidden="true"></span>
                        <?php esc_html_e('Love this plugin? Support the development', 'codingbunny-database-cleaner'); ?>
                    </a>
                </div>
            <?php endif; ?>
        </div>

        <div class="cbdc-pf-report-columns">
            <div class="cbdc-pf-report-col cbdc-pf-report-col--finder">
                <h2><?php esc_html_e('Prefix Scanner', 'codingbunny-database-cleaner'); ?></h2>
                <?php $this->render_prefix_finder_panel(); ?>
            </div>

            <div class="cbdc-pf-report-col cbdc-pf-report-col--report cbdc-content cbdc-report-content">
                <div class="cbdc-report-header">
                    <h2><?php esc_html_e('Report an Unknown Match', 'codingbunny-database-cleaner'); ?></h2>
                    <p class="cbdc-report-intro">
                        <?php esc_html_e(
                            'Did you find a table, option, meta key or other item listed as "Unknown" that you can identify? Help us improve the plugin by sending an anonymous report. No personal data is collected.',
                            'codingbunny-database-cleaner'
                        ); ?>
                    </p>
                </div>

                <form method="post"
                      action="<?php echo esc_url(admin_url('admin-post.php')); ?>"
                      class="cbdc-report-form"
                      novalidate>

                    <input type="hidden" name="action" value="cbdc_submit_report" />
                    <?php wp_nonce_field('cbdc_submit_report'); ?>

                    <div class="cbdc-report-field">
                        <label for="cbdc_report_type" class="cbdc-report-label">
                            <?php esc_html_e('Item type', 'codingbunny-database-cleaner'); ?>
                            <span class="cbdc-report-required" aria-hidden="true">*</span>
                        </label>
                        <select id="cbdc_report_type"
                                name="cbdc_report_type"
                                class="cbdc-report-select"
                                required
                                aria-required="true">
                            <option value=""><?php esc_html_e('— Select a type —', 'codingbunny-database-cleaner'); ?></option>
                            <?php foreach ($this->get_report_types() as $type_key => $type_label): ?>
                                <option value="<?php echo esc_attr($type_key); ?>" <?php selected($prefill['type'], $type_key); ?>>
                                    <?php echo esc_html($type_label); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="cbdc-report-field">
                        <label for="cbdc_report_name" class="cbdc-report-label">
                            <?php esc_html_e('Item name / key', 'codingbunny-database-cleaner'); ?>
                            <span class="cbdc-report-required" aria-hidden="true">*</span>
                        </label>
                        <input type="text"
                               id="cbdc_report_name"
                               name="cbdc_report_name"
                               class="cbdc-report-input"
                               placeholder="<?php esc_attr_e('e.g. cbdc_termmeta_state', 'codingbunny-database-cleaner'); ?>"
                               maxlength="<?php echo esc_attr((string) $limits['name']); ?>"
                               value="<?php echo esc_attr($prefill['name']); ?>"
                               required
                               aria-required="true" />
                        <p class="cbdc-report-hint"><?php esc_html_e('Copy the exact name or key as shown in the plugin.', 'codingbunny-database-cleaner'); ?></p>
                    </div>

                    <div class="cbdc-report-field">
                        <label for="cbdc_report_plugin" class="cbdc-report-label">
                            <?php esc_html_e('Plugin or theme it belongs to', 'codingbunny-database-cleaner'); ?>
                            <span class="cbdc-report-optional"><?php esc_html_e('(optional)', 'codingbunny-database-cleaner'); ?></span>
                        </label>
                        <select id="cbdc_report_plugin"
                                name="cbdc_report_plugin"
                                class="cbdc-report-select">
                            <option value=""><?php esc_html_e('— Select a plugin or theme —', 'codingbunny-database-cleaner'); ?></option>
                            <?php if (!empty($origins['plugins'])): ?>
                                <optgroup label="<?php esc_attr_e('Plugins', 'codingbunny-database-cleaner'); ?>">
                                    <?php foreach ($origins['plugins'] as $origin_name): ?>
                                        <option value="<?php echo esc_attr($origin_name); ?>" <?php selected($prefill['plugin'], $origin_name); ?>>
                                            <?php echo esc_html($origin_name); ?>
                                        </option>
                                    <?php endforeach; ?>
                                </optgroup>
                            <?php endif; ?>
                            <?php if (!empty($origins['themes'])): ?>
                                <optgroup label="<?php esc_attr_e('Themes', 'codingbunny-database-cleaner'); ?>">
                                    <?php foreach ($origins['themes'] as $origin_name): ?>
                                        <option value="<?php echo esc_attr($origin_name); ?>" <?php selected($prefill['plugin'], $origin_name); ?>>
                                            <?php echo esc_html($origin_name); ?>
                                        </option>
                                    <?php endforeach; ?>
                                </optgroup>
                            <?php endif; ?>
                            <optgroup label="<?php esc_attr_e('Other', 'codingbunny-database-cleaner'); ?>">
                                <option value="WordPress core" <?php selected($prefill['plugin'], 'WordPress core'); ?>><?php esc_html_e('WordPress core', 'codingbunny-database-cleaner'); ?></option>
                                <option value="Unknown" <?php selected($prefill['plugin'], 'Unknown'); ?>><?php esc_html_e('Unknown / not sure', 'codingbunny-database-cleaner'); ?></option>
                            </optgroup>
                        </select>
                        <p class="cbdc-report-hint"><?php esc_html_e('If the plugin is no longer installed, leave this empty and describe it in the notes.', 'codingbunny-database-cleaner'); ?></p>
                    </div>

                    <div class="cbdc-report-field">
                        <label for="cbdc_report_notes" class="cbdc-report-label">
                            <?php esc_html_e('Additional notes', 'codingbunny-database-cleaner'); ?>
                            <span class="cbdc-report-optional"><?php esc_html_e('(optional)', 'codingbunny-database-cleaner'); ?></span>
                        </label>
                        <textarea id="cbdc_report_notes"
                                  name="cbdc_report_notes"
                                  class="cbdc-report-textarea"
                                  rows="4"
                                  maxlength="<?php echo esc_attr((string) $limits['notes']); ?>"
                                  placeholder="<?php esc_attr_e('Any additional context that might help us identify the origin…', 'codingbunny-database-cleaner'); ?>"><?php echo esc_textarea($prefill['notes']); ?></textarea>
                    </div>

                    <div class="notice notice-info inline cbdc-report-notice">
                        <p>
                            <strong><?php esc_html_e('Privacy:', 'codingbunny-database-cleaner'); ?></strong>
                            <?php esc_html_e('This report is completely anonymous. No site URL, user data or personal information is collected or transmitted.', 'codingbunny-database-cleaner'); ?>
                        </p>
                    </div>

                    <div class="cbdc-report-actions">
                        <button type="submit" class="button button-primary cbdc-report-submit">
                            <?php esc_html_e('Send anonymous report', 'codingbunny-database-cleaner'); ?>
                        </button>
                    </div>

                </form>
            </div>
        </div>

        <?php echo '</div>';
    }

    protected function redirect_report(string $status): void
    {
        wp_safe_redirect(add_query_arg('cbdc_report', sanitize_key($status), admin_url('admin.php?page=cbdc-report-match')));
        exit();
    }

    protected function build_report_body(string $type, string $name, string $plugin, string $notes): string
    {
        $body = "A user submitted an anonymous unknown-match report from the CBDC plugin.\n\n";
        $body .= 'Item type   : ' . $type . "\n";
        $body .= 'Item name   : ' . $name . "\n";
        $body .= 'Plugin/theme: ' . ('' !== $plugin ? $plugin : '(not provided)') . "\n";
        $body .= 'Notes       : ' . ('' !== $notes ? $notes : '(none)') . "\n";
        $body .= "\nCBDC version: " . (defined('CBDC_PLUGIN_VERSION') ? CBDC_PLUGIN_VERSION : 'unknown') . "\n";
        $body .= 'WP version  : ' . get_bloginfo('version') . "\n";
        $body .= 'PHP version : ' . PHP_VERSION . "\n";

        return $body;
    }

    public function handle_submit_report(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Access denied.', 'codingbunny-database-cleaner'));
        }

        check_admin_referer('cbdc_submit_report');

        $limits = $this->get_report_limits();

        $type = isset($_POST['cbdc_report_type']) ? sanitize_key(wp_unslash($_POST['cbdc_report_type'])) : '';
        $name = isset($_POST['cbdc_report_name']) ? sanitize_text_field(wp_unslash($_POST['cbdc_report_name'])) : '';
        $plugin = isset($_POST['cbdc_report_plugin']) ? sanitize_text_field(wp_unslash($_POST['cbdc_report_plugin'])) : '';
        $notes = isset($_POST['cbdc_report_notes']) ? sanitize_textarea_field(wp_unslash($_POST['cbdc_report_notes'])) : '';

        if (!isset($this->get_report_types()[$type]) || '' === $name) {
            $this->redirect_report('invalid');
        }

        if (mb_strlen($name) > $limits['name'] || mb_strlen($plugin) > $limits['plugin'] || mb_strlen($notes) > $limits['notes']) {
            $this->redirect_report('invalid');
        }

        if ($this->report_is_throttled()) {
            $this->redirect_report('throttled');
        }

        $name = mb_substr($name, 0, $limits['name']);
        $plugin = mb_substr($plugin, 0, $limits['plugin']);
        $notes = mb_substr($notes, 0, $limits['notes']);

        $to = (string) apply_filters('cbdc_report_recipient', CBDC_REPORT_EMAIL);
        $subject = sprintf('[CBDC Report] Unknown match: %s (%s)', mb_substr($name, 0, 100), $type);
        $body = $this->build_report_body($type, $name, $plugin, $notes);
        $headers = ['Content-Type: text/plain; charset=UTF-8'];

        $this->record_report_submission();

        $sent = wp_mail($to, $subject, $body, $headers);

        $this->redirect_report($sent ? 'sent' : 'failed');
    }
}