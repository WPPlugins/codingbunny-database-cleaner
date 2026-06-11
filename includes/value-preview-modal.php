<?php
if ( ! defined( 'ABSPATH' ) ) exit;

function cbdc_render_value_preview_modal(): void { ?>
    <div id="cbdc-preview-modal"
         role="dialog" aria-modal="true" aria-labelledby="cbdc-preview-modal-title">

        <div class="cbdc-preview-modal-panel">

            <div class="cbdc-preview-modal-header">
                <span id="cbdc-preview-modal-entity" class="cbdc-preview-modal-entity"></span>
                <strong id="cbdc-preview-modal-title" class="cbdc-mono cbdc-preview-modal-title"></strong>
                <button id="cbdc-preview-modal-close" type="button"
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

    <script>
    window.cbdcPreviewNonce = <?php echo wp_json_encode(wp_create_nonce('cbdc_preview_value')); ?>;
    </script>
<?php }