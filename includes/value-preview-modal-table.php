<?php
if (!defined('ABSPATH')) {
    exit();
}

if (!function_exists('cbdc_render_table_rows_modal')) {
    function cbdc_render_table_rows_modal(): void
    {
        ?>
        <div id="cbdc-table-rows-modal"
             role="dialog"
             aria-modal="true"
             aria-labelledby="cbdc-trm-title"
             style="display:none;">

            <div class="cbdc-trm-backdrop"></div>

            <div class="cbdc-trm-panel">

                <div class="cbdc-trm-header">
                    <div class="cbdc-trm-header-left">
                        <span class="cbdc-trm-icon dashicons dashicons-database-view" aria-hidden="true"></span>
                        <span id="cbdc-trm-title" class="cbdc-trm-title"></span>
                    </div>
                    <div class="cbdc-trm-header-right">
                        <span id="cbdc-trm-count" class="cbdc-trm-count"></span>
                        <button id="cbdc-trm-close"
                                type="button"
                                class="cbdc-trm-close"
                                aria-label="<?php esc_attr_e('Close', 'codingbunny-database-cleaner'); ?>">
                            &times;
                        </button>
                    </div>
                </div>

                <div class="cbdc-trm-body">

                    <div id="cbdc-trm-loading" class="cbdc-trm-loading" style="display:none;" aria-live="polite">
                        <span class="cbdc-trm-spinner" aria-hidden="true"></span>
                        <?php esc_html_e('Loading rows…', 'codingbunny-database-cleaner'); ?>
                    </div>

                    <div id="cbdc-trm-error" class="cbdc-trm-error" style="display:none;" role="alert"></div>

                    <div id="cbdc-trm-table-wrap" class="cbdc-trm-table-wrap" style="display:none;">
                        <table id="cbdc-trm-table" class="widefat cbdc-table cbdc-trm-table" cellspacing="0">
                            <thead id="cbdc-trm-thead"><tr></tr></thead>
                            <tbody id="cbdc-trm-tbody"></tbody>
                        </table>
                    </div>

                    <div id="cbdc-trm-empty" class="cbdc-trm-empty" style="display:none;">
                        <?php esc_html_e('This table has no rows.', 'codingbunny-database-cleaner'); ?>
                    </div>
                </div>

                <div class="cbdc-trm-footer">
                    <nav id="cbdc-trm-pagination"
                         class="cbdc-pagination cbdc-trm-pagination"
                         aria-label="<?php esc_attr_e('Table rows pagination', 'codingbunny-database-cleaner'); ?>"
                         style="display:none;">
                    </nav>
                </div>

            </div>
        </div>
        <?php
    }
}
