<?php

defined('CBDC_THEMEISLE_SUITE') || define('CBDC_THEMEISLE_SUITE', [
    ['name' => 'Assets manager, dequeue scripts, dequeue styles for WordPress', 'slug' => 'gonzales'],
    ['name' => 'Auto Featured Image (Auto Post Thumbnail)', 'slug' => 'auto-post-thumbnail'],
    ['name' => 'Blocks Animation: CSS Animations for Gutenberg Blocks', 'slug' => 'blocks-animation'],
    ['name' => 'Blocks CSS: CSS Editor for Gutenberg Blocks', 'slug' => 'blocks-css'],
    ['name' => 'Blocks Export Import – Backup & Move Gutenberg Blocks as JSON', 'slug' => 'blocks-export-import'],
    ['name' => 'Clearfy Cache – WordPress optimization plugin, Minify HTML, CSS & JS, Defer', 'slug' => 'clearfy'],
    ['name' => 'Cyr to Lat Reloaded - Transliteration of Links and File Names', 'slug' => 'cyr-and-lat'],
    ['name' => 'Cyrlitera – Transliteration of Links and File Names', 'slug' => 'cyrlitera'],
    ['name' => 'Disable Admin Notices - Hide Dashboard Notifications', 'slug' => 'disable-admin-notices'],
    ['name' => 'Disable Comments & Delete All Comments', 'slug' => 'comments-plus'],
    ['name' => 'Disable Updates - Updates Manager, Disable Automatic Updates, Disable All Updates', 'slug' => 'webcraftic-updates-manager'],
    ['name' => 'Feedzy RSS Feeds', 'slug' => 'feedzy-rss-feeds'],
    ['name' => 'FreshRank - Instant Feedback for Better Content', 'slug' => 'freshrank-ai'],
    ['name' => 'Hyve', 'slug' => 'hyve-lite'],
    ['name' => 'LightStart - Maintenance Mode, Coming Soon and Landing Page Builder', 'slug' => 'wp-maintenance-mode'],
    ['name' => 'Local Google Analytics for Wordpress - caches external requests', 'slug' => 'simple-google-analytics'],
    ['name' => 'Masteriyo LMS', 'slug' => 'learning-management-system'],
    ['name' => 'Media Library Organizer – Folders, File Manager & Media Categories', 'slug' => 'media-library-organizer'],
    ['name' => 'Menu Icons by Themeisle – Add Icons to Navigation Menus', 'slug' => 'menu-icons'],
    ['name' => 'Multiple Pages Generator', 'slug' => 'multiple-pages-generator-by-porthas'],
    ['name' => 'Neve Hooks', 'slug' => 'neve-hooks'],
    ['name' => 'Optimole', 'slug' => 'optimole-wp'],
    ['name' => 'Orbit Fox: Duplicate Page, Menu Icons, SVG Support, Cookie Notice, Custom Fonts & More', 'slug' => 'themeisle-companion'],
    ['name' => 'Otter Blocks', 'slug' => 'otter-blocks'],
    ['name' => 'PPOM for WooCommerce', 'slug' => 'woocommerce-product-addon'],
    ['name' => 'Redirection for Contact Form 7', 'slug' => 'wpcf7-redirect'],
    ['name' => "Remove Category URL - Remove 'category' base from category permalinks", 'slug' => 'remove-category-url'],
    ['name' => 'Revive Social', 'slug' => 'tweet-old-post'],
    ['name' => 'Robin image optimizer', 'slug' => 'robin-image-optimizer'],
    ['name' => 'Social Slider Feed – Social Media Feed & Gallery Widgets', 'slug' => 'instagram-slider-widget'],
    ['name' => 'Starter Sites & Templates by Neve', 'slug' => 'templates-patterns-collection'],
    ['name' => 'Super Page Cache', 'slug' => 'wp-cloudflare-page-cache'],
    ['name' => 'Titan Anti-spam & Security – Brute Force Protection, 2FA & Spam Filter', 'slug' => 'anti-spam'],
    ['name' => 'Visualizer', 'slug' => 'visualizer'],
    ['name' => 'Woody Code Snippets – Insert PHP, CSS, JS, and Header/Footer Scripts', 'slug' => 'insert-php'],
    ['name' => 'WP Full Pay', 'slug' => 'wp-full-stripe-free'],
]);

defined('CBDC_THEMEISLE_SDK') || define('CBDC_THEMEISLE_SDK', [
    ['name' => 'Blocks Animation: CSS Animations for Gutenberg Blocks', 'slug' => 'blocks-animation'],
    ['name' => 'Hyve', 'slug' => 'hyve-lite'],
    ['name' => 'Feedzy RSS Feeds', 'slug' => 'feedzy-rss-feeds'],
    ['name' => 'Optimole', 'slug' => 'optimole-wp'],
    ['name' => 'Masteriyo LMS', 'slug' => 'learning-management-system'],
    ['name' => 'Multiple Pages Generator', 'slug' => 'multiple-pages-generator-by-porthas'],
    ['name' => 'Otter Blocks', 'slug' => 'otter-blocks'],
    ['name' => 'PPOM for WooCommerce', 'slug' => 'woocommerce-product-addon'],
    ['name' => 'Revive Social', 'slug' => 'tweet-old-post'],
    ['name' => 'Robin image optimizer', 'slug' => 'robin-image-optimizer'],
    ['name' => 'Starter Sites & Templates by Neve', 'slug' => 'templates-patterns-collection'],
    ['name' => 'Super Page Cache', 'slug' => 'wp-cloudflare-page-cache'],
    ['name' => 'Visualizer', 'slug' => 'visualizer'],
    ['name' => 'WP Full Pay', 'slug' => 'wp-full-stripe-free'],
]);

defined('CBDC_THEMEISLE_THEMES') || define('CBDC_THEMEISLE_THEMES', [
    ['name' => 'Church FSE', 'slug' => 'church-fse'],
    ['name' => 'Eduacademy', 'slug' => 'eduacademy'],
    ['name' => 'Fork', 'slug' => 'fork'],
    ['name' => 'Hestia', 'slug' => 'hestia'],
    ['name' => 'Jaxon', 'slug' => 'jaxon'],
    ['name' => 'LMSCourse FSE', 'slug' => 'lmscourse-fse'],
    ['name' => 'Neve', 'slug' => 'neve'],
    ['name' => 'Neve FSE', 'slug' => 'neve-fse'],
    ['name' => 'Non Profit FSE', 'slug' => 'non-profit-fse'],
    ['name' => 'Raft', 'slug' => 'raft'],
    ['name' => 'Riverbank', 'slug' => 'riverbank'],
]);

return [
    /** ================= ThemeIsle SDK ================= */
    'themeisle_sdk_' => CBDC_THEMEISLE_SDK,
    'ti_plugin_' => CBDC_THEMEISLE_SDK,
    'tisdk_' => CBDC_THEMEISLE_SDK,
    'tsk_' => CBDC_THEMEISLE_SDK,

    /** ================= Blocks Animation: CSS Animations for Gutenberg Blocks ================= */
    'blocks_animation_' => ['name' => 'Blocks Animation: CSS Animations for Gutenberg Blocks', 'slug' => 'blocks-animation'],

    /** ================= Feedzy RSS Feeds ================= */
    '_feedzy_' => ['name' => 'Feedzy RSS Feeds', 'slug' => 'feedzy-rss-feeds'],
    'feedzy-' => ['name' => 'Feedzy RSS Feeds', 'slug' => 'feedzy-rss-feeds'],
    'feedzy_' => ['name' => 'Feedzy RSS Feeds', 'slug' => 'feedzy-rss-feeds'],
    'task_feedzy_' => ['name' => 'Feedzy RSS Feeds', 'slug' => 'feedzy-rss-feeds'],
    'widget_feedzy_' => ['name' => 'Feedzy RSS Feeds', 'slug' => 'feedzy-rss-feeds'],

    /** ================= Hestia Theme ================= */
    'hestia_' => ['name' => 'Hestia', 'slug' => 'hestia'],
    'theme_mods_hestia' => ['name' => 'Hestia', 'slug' => 'hestia'],

    /** ================= Hyve ================= */
    'hyve' => ['name' => 'Hyve', 'slug' => 'hyve-lite'],
    'hyve_' => ['name' => 'Hyve', 'slug' => 'hyve-lite'],

    /** ================= Masteriyo LMS ================= */
    '_masteriyo_' => ['name' => 'Masteriyo LMS', 'slug' => 'learning-management-system'],
    'course_difficulty_' => ['name' => 'Masteriyo LMS', 'slug' => 'learning-management-system'],
    'learning-management-' => ['name' => 'Masteriyo LMS', 'slug' => 'learning-management-system'],
    'learning_management_' => ['name' => 'Masteriyo LMS', 'slug' => 'learning-management-system'],
    'masteriyo_' => ['name' => 'Masteriyo LMS', 'slug' => 'learning-management-system'],
    'mto-' => ['name' => 'Masteriyo LMS', 'slug' => 'learning-management-system'],

    /** ================= Multiple Pages Generator ================= */
    'mpg_' => ['name' => 'Multiple Pages Generator', 'slug' => 'multiple-pages-generator-by-porthas'],
    'multiple-pages-generator-' => ['name' => 'Multiple Pages Generator', 'slug' => 'multiple-pages-generator-by-porthas'],
    'multiple_pages_generator_' => ['name' => 'Multiple Pages Generator', 'slug' => 'multiple-pages-generator-by-porthas'],

    /** ================= Neve Theme ================= */
    'neve_' => ['name' => 'Neve', 'slug' => 'neve'],
    'theme_mods_neve' => ['name' => 'Neve', 'slug' => 'neve'],

    /** ================= Optimole ================= */
    'optimole-' => ['name' => 'Optimole', 'slug' => 'optimole-wp'],
    'optimole_' => ['name' => 'Optimole', 'slug' => 'optimole-wp'],
    'optml-' => ['name' => 'Optimole', 'slug' => 'optimole-wp'],
    'optml_' => ['name' => 'Optimole', 'slug' => 'optimole-wp'],

    /** ================= Otter Blocks ================= */
    'otter-blocks_' => ['name' => 'Otter Blocks', 'slug' => 'otter-blocks'],
    'otter_' => ['name' => 'Otter Blocks', 'slug' => 'otter-blocks'],
    'themeisle_blocks_' => ['name' => 'Otter Blocks', 'slug' => 'otter-blocks'],

    /** ================= PPOM for WooCommerce ================= */
    'nm_' => ['name' => 'PPOM for WooCommerce', 'slug' => 'woocommerce-product-addon'],
    'ppom_' => ['name' => 'PPOM for WooCommerce', 'slug' => 'woocommerce-product-addon'],

    /** ================= Revive Social ================= */
    'rop_' => ['name' => 'Revive Social', 'slug' => 'tweet-old-post'],
    'tweet-old-post_' => ['name' => 'Revive Social', 'slug' => 'tweet-old-post'],

    /** ================= Robin Image Optimizer ================= */
    'rio_' => ['name' => 'Robin image optimizer', 'slug' => 'robin-image-optimizer'],
    'robin-image-optimizer_' => ['name' => 'Robin image optimizer', 'slug' => 'robin-image-optimizer'],
    'robin_image_optimizer_' => ['name' => 'Robin image optimizer', 'slug' => 'robin-image-optimizer'],
    'spc_robin_data' => ['name' => 'Robin image optimizer', 'slug' => 'robin-image-optimizer'],
    'wbcr_io_' => ['name' => 'Robin image optimizer', 'slug' => 'robin-image-optimizer'],

    /** ================= Starter Sites & Templates by Neve ================= */
    'tiob_' => ['name' => 'Starter Sites & Templates by Neve', 'slug' => 'templates-patterns-collection'],
    'tpc_' => ['name' => 'Starter Sites & Templates by Neve', 'slug' => 'templates-patterns-collection'],

    /** ================= Super Page Cache ================= */
    'spc_docs_api_cache' => ['name' => 'Super Page Cache', 'slug' => 'wp-cloudflare-page-cache'],
    'swcfpc_' => ['name' => 'Super Page Cache', 'slug' => 'wp-cloudflare-page-cache'],
    'wp-cloudflare-page-cache_version' => ['name' => 'Super Page Cache', 'slug' => 'wp-cloudflare-page-cache'],

    /** ================= Visualizer ================= */
    'visualizer-' => ['name' => 'Visualizer', 'slug' => 'visualizer'],
    'visualizer_' => ['name' => 'Visualizer', 'slug' => 'visualizer'],

    /** ================= WP Full Pay ================= */
    'fullstripe_' => ['name' => 'WP Full Pay', 'slug' => 'wp-full-stripe-free'],
    'wp-full-stripe-' => ['name' => 'WP Full Pay', 'slug' => 'wp-full-stripe-free'],
    'wpfp_' => ['name' => 'WP Full Pay', 'slug' => 'wp-full-stripe-free'],

    /** ================= CTX Feed ================= */
    'wpfp_' => ['name' => 'CTX Feed', 'slug' => 'webappick-product-feed-for-woocommerce'],
];
