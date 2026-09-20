<?php
if (!defined('ABSPATH')) {
    exit();
}

if (!function_exists('cbdc_preview_print_modal_data')) {
    function cbdc_preview_print_modal_data(): void
    {
        static $printed = false;

        if ($printed) {
            return;
        }

        $printed = true;

        $data = [
            'nonce' => wp_create_nonce('cbdc_preview_value'),
            'ajaxUrl' => admin_url('admin-ajax.php'),
        ];

        $script = 'window.cbdcPreviewNonce = ' . wp_json_encode($data['nonce']) . ';' . "\n" . 'window.cbdcValuePreview = ' . wp_json_encode($data) . ';';

        if (function_exists('wp_script_is') && wp_script_is('cbdc-value-preview', 'enqueued')) {
            wp_add_inline_script('cbdc-value-preview', $script, 'before');

            return;
        }

        if (function_exists('wp_print_inline_script_tag')) {
            wp_print_inline_script_tag($script, ['id' => 'cbdc-value-preview-data']);

            return;
        }

        echo '<script id="cbdc-value-preview-data">' . $script . '</script>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
    }
}

if (!function_exists('cbdc_render_value_preview_modal')) {
    function cbdc_render_value_preview_modal(): void
    {
        cbdc_preview_print_modal_data();
        ?>
        <div id="cbdc-preview-modal"
             class="cbdc-preview-modal"
             role="dialog"
             aria-modal="true"
             aria-labelledby="cbdc-preview-modal-title"
             style="display:none;">

            <div class="cbdc-preview-modal-panel">

                <div class="cbdc-preview-modal-header">
                    <span id="cbdc-preview-modal-entity" class="cbdc-preview-modal-entity"></span>
                    <strong id="cbdc-preview-modal-title" class="cbdc-mono cbdc-preview-modal-title"></strong>
                    <button id="cbdc-preview-modal-close"
                            type="button"
                            class="cbdc-preview-modal-close"
                            aria-label="<?php esc_attr_e('Close', 'codingbunny-database-cleaner'); ?>">&times;</button>
                </div>

                <div class="cbdc-preview-modal-meta">
                    <span><?php esc_html_e('Type:', 'codingbunny-database-cleaner'); ?>
                        <strong id="cbdc-preview-modal-type"></strong></span>
                    <span id="cbdc-preview-modal-id-wrap" class="cbdc-preview-modal-id-wrap">
                        <?php esc_html_e('Object ID:', 'codingbunny-database-cleaner'); ?>
                        <strong id="cbdc-preview-modal-id"></strong></span>
                </div>

                <pre id="cbdc-preview-modal-value" class="cbdc-preview-modal-value cbdc-mono"></pre>

            </div>
        </div>
        <?php
    }
}
