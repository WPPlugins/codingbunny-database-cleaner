<?php
if (!defined('ABSPATH')) {
    exit();
}

trait CBDC_Admin_Report
{
    public function register_report_menu(): void
    {
        add_submenu_page('codingbunny-database-cleaner', __('Report Unknown Match', 'codingbunny-database-cleaner'), __('Report Match', 'codingbunny-database-cleaner'), 'manage_options', 'cbdc-report-match', [$this, 'render_report_page']);
    }

    public function render_report_page(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Access denied.', 'codingbunny-database-cleaner'));
        }

        $sent = isset($_GET['cbdc_report']) && 'sent' === $_GET['cbdc_report'];
        $failed = isset($_GET['cbdc_report']) && 'failed' === $_GET['cbdc_report'];

        $prefill_name = isset($_GET['cbdc_prefill_name']) ? sanitize_text_field(wp_unslash($_GET['cbdc_prefill_name'])) : '';
        $prefill_plugin = isset($_GET['cbdc_prefill_plugin']) ? sanitize_text_field(wp_unslash($_GET['cbdc_prefill_plugin'])) : '';
        $prefill_notes = isset($_GET['cbdc_prefill_notes']) ? sanitize_text_field(wp_unslash($_GET['cbdc_prefill_notes'])) : '';

        $logo_file = CBDC_PLUGIN_DIR . 'assets/images/cbdc-logo.svg';
        $logo_url = file_exists($logo_file) ? CBDC_PLUGIN_URL . 'assets/images/cbdc-logo.svg' : '';

        echo '<div class="wrap cbdc-wrap">';

        if ($sent): ?>
            <div class="notice notice-success cbdc-report-notice">
                <p><?php esc_html_e('Thank you! Your report has been sent anonymously. We will review it and improve origin detection in a future update.', 'codingbunny-database-cleaner'); ?></p>
            </div>
        <?php elseif ($failed): ?>
            <div class="notice notice-error cbdc-report-notice">
                <p><?php esc_html_e('Something went wrong while sending the report. Please try again.', 'codingbunny-database-cleaner'); ?></p>
            </div>
        <?php endif;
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
                    <div class="cbdc-logo-fallback" aria-hidden="false"><?php esc_html_e('CodingBunny', 'codingbunny-database-cleaner'); ?></div>
                <?php endif; ?>
                <div class="cbdc-title">
                    <p>
                        <?php esc_html_e('CodingBunny Database Cleaner', 'codingbunny-database-cleaner'); ?>
                        <span class="cbdc-version">v<?php echo defined('CBDC_PLUGIN_VERSION') ? esc_html(CBDC_PLUGIN_VERSION) : ''; ?></span>
                    </p>
                </div>
            </div>
        </div>

        <div class="cbdc-pf-report-columns">
            <div class="cbdc-pf-report-col cbdc-pf-report-col--finder">
                <h2><?php esc_html_e('Prefix Finder', 'codingbunny-database-cleaner'); ?></h2>
                <?php
                $this->render_prefix_finder_panel();
                $this->render_prefix_finder_settings_panel();
                ?>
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
                            <option value="table"><?php esc_html_e('Table', 'codingbunny-database-cleaner'); ?></option>
                            <option value="option"><?php esc_html_e('Option', 'codingbunny-database-cleaner'); ?></option>
                            <option value="postmeta"><?php esc_html_e('Post Meta key', 'codingbunny-database-cleaner'); ?></option>
                            <option value="usermeta"><?php esc_html_e('User Meta key', 'codingbunny-database-cleaner'); ?></option>
                            <option value="termmeta"><?php esc_html_e('Term Meta key', 'codingbunny-database-cleaner'); ?></option>
                            <option value="commentmeta"><?php esc_html_e('Comment Meta key', 'codingbunny-database-cleaner'); ?></option>
                            <option value="transient"><?php esc_html_e('Transient', 'codingbunny-database-cleaner'); ?></option>
                            <option value="cron"><?php esc_html_e('Cron job hook', 'codingbunny-database-cleaner'); ?></option>
                            <option value="action-scheduler"><?php esc_html_e('Action Scheduler hook', 'codingbunny-database-cleaner'); ?></option>
                            <option value="other"><?php esc_html_e('Other', 'codingbunny-database-cleaner'); ?></option>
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
                               maxlength="500"
                               value="<?php echo esc_attr($prefill_name); ?>"
                               required
                               aria-required="true" />
                        <p class="cbdc-report-hint"><?php esc_html_e('Copy the exact name or key as shown in the plugin.', 'codingbunny-database-cleaner'); ?></p>
                    </div>

                    <div class="cbdc-report-field">
                        <label for="cbdc_report_plugin" class="cbdc-report-label">
                            <?php esc_html_e('Plugin or theme it belongs to', 'codingbunny-database-cleaner'); ?>
                            <span class="cbdc-report-optional"><?php esc_html_e('(optional)', 'codingbunny-database-cleaner'); ?></span>
                        </label>
                        <?php
                        if (!function_exists('get_plugins')) {
                            require_once ABSPATH . 'wp-admin/includes/plugin.php';
                        }
                        $cbdc_all_plugins = get_plugins();
                        $cbdc_all_themes = wp_get_themes();
                        ?>
                        <select id="cbdc_report_plugin"
                                name="cbdc_report_plugin"
                                class="cbdc-report-select">
                            <option value=""><?php esc_html_e('— Select a plugin or theme —', 'codingbunny-database-cleaner'); ?></option>
                            <?php if (!empty($cbdc_all_plugins)): ?>
                                <optgroup label="<?php esc_attr_e('Plugins', 'codingbunny-database-cleaner'); ?>">
                                    <?php foreach ($cbdc_all_plugins as $cbdc_plugin_data): ?>
                                        <option value="<?php echo esc_attr($cbdc_plugin_data['Name']); ?>" <?php selected($prefill_plugin, $cbdc_plugin_data['Name']); ?>>
                                            <?php echo esc_html($cbdc_plugin_data['Name']); ?>
                                        </option>
                                    <?php endforeach; ?>
                                </optgroup>
                            <?php endif; ?>
                            <?php if (!empty($cbdc_all_themes)): ?>
                                <optgroup label="<?php esc_attr_e('Themes', 'codingbunny-database-cleaner'); ?>">
                                    <?php foreach ($cbdc_all_themes as $cbdc_theme): ?>
                                        <option value="<?php echo esc_attr($cbdc_theme->get('Name')); ?>" <?php selected($prefill_plugin, $cbdc_theme->get('Name')); ?>>
                                            <?php echo esc_html($cbdc_theme->get('Name')); ?>
                                        </option>
                                    <?php endforeach; ?>
                                </optgroup>
                            <?php endif; ?>
                            <optgroup label="<?php esc_attr_e('Other', 'codingbunny-database-cleaner'); ?>">
                                <option value="WordPress core" <?php selected($prefill_plugin, 'WordPress core'); ?>><?php esc_html_e('WordPress core', 'codingbunny-database-cleaner'); ?></option>
                                <option value="Unknown" <?php selected($prefill_plugin, 'Unknown'); ?>><?php esc_html_e('Unknown / not sure', 'codingbunny-database-cleaner'); ?></option>
                            </optgroup>
                        </select>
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
                                  maxlength="1000"
                                  placeholder="<?php esc_attr_e('Any additional context that might help us identify the origin…', 'codingbunny-database-cleaner'); ?>"><?php echo esc_textarea($prefill_notes); ?></textarea>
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

    public function handle_submit_report(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Access denied.', 'codingbunny-database-cleaner'));
        }

        check_admin_referer('cbdc_submit_report');

        $allowed_types = ['table', 'option', 'postmeta', 'usermeta', 'termmeta', 'commentmeta', 'transient', 'cron', 'action-scheduler', 'other'];

        $type = isset($_POST['cbdc_report_type']) ? sanitize_text_field(wp_unslash($_POST['cbdc_report_type'])) : '';
        $name = isset($_POST['cbdc_report_name']) ? sanitize_text_field(wp_unslash($_POST['cbdc_report_name'])) : '';
        $plugin = isset($_POST['cbdc_report_plugin']) ? sanitize_text_field(wp_unslash($_POST['cbdc_report_plugin'])) : '';
        $notes = isset($_POST['cbdc_report_notes']) ? sanitize_textarea_field(wp_unslash($_POST['cbdc_report_notes'])) : '';

        $redirect_base = admin_url('admin.php?page=cbdc-report-match');

        if (!in_array($type, $allowed_types, true) || '' === $name) {
            wp_safe_redirect(add_query_arg('cbdc_report', 'failed', $redirect_base));
            exit();
        }

        if (mb_strlen($name) > 500 || mb_strlen($plugin) > 255 || mb_strlen($notes) > 1000) {
            wp_safe_redirect(add_query_arg('cbdc_report', 'failed', $redirect_base));
            exit();
        }

        $name = substr($name, 0, 500);
        $plugin = substr($plugin, 0, 255);
        $notes = substr($notes, 0, 1000);

        $to = 'support@coding-bunny.com';
        $subject = sprintf('[CBDC Report] Unknown match: %.100s (%s)', $name, $type);

        $body = "A user submitted an anonymous unknown-match report from the CBDC plugin.\n\n";
        $body .= "Item type   : {$type}\n";
        $body .= "Item name   : {$name}\n";
        $body .= "Plugin/theme: " . ('' !== $plugin ? $plugin : '(not provided)') . "\n";
        $body .= "Notes       : " . ('' !== $notes ? $notes : '(none)') . "\n";
        $body .= "\nCBDC version: " . (defined('CBDC_PLUGIN_VERSION') ? CBDC_PLUGIN_VERSION : 'unknown') . "\n";
        $body .= "WP version  : " . get_bloginfo('version') . "\n";

        $headers = ['Content-Type: text/plain; charset=UTF-8'];

        $sent = wp_mail($to, $subject, $body, $headers);

        $status = $sent ? 'sent' : 'failed';
        wp_safe_redirect(add_query_arg('cbdc_report', $status, $redirect_base));
        exit();
    }
}