<?php

defined('CBDC_METABOX_SUITE') || define('CBDC_METABOX_SUITE', [
['name' => 'Meta Box', 'slug' => 'meta-box'],
['name' => 'Meta Box Lite', 'slug' => 'meta-box-lite'],
['name' => 'Meta Box AIO', 'slug' => 'meta-box-aio'],
]);

return [
// === Common prefixes ===
'mb-' => CBDC_METABOX_SUITE,
'mb_' => CBDC_METABOX_SUITE,
'mbb_' => CBDC_METABOX_SUITE,
'mbb-' => CBDC_METABOX_SUITE,
'mbfs_' => CBDC_METABOX_SUITE,
'meta-box' => CBDC_METABOX_SUITE,
'meta_box_' => CBDC_METABOX_SUITE,
'rwmb_' => CBDC_METABOX_SUITE,

// === Meta Box Lite ===
'mb_cpt_' => ['name' => 'Meta Box Lite', 'slug' => 'meta-box-lite'],
'mb-cpt-' => ['name' => 'Meta Box Lite', 'slug' => 'meta-box-lite'],
'mbcpt_' => ['name' => 'Meta Box Lite', 'slug' => 'meta-box-lite'],
'mbcpt-' => ['name' => 'Meta Box Lite', 'slug' => 'meta-box-lite'],
'mbr_' => ['name' => 'Meta Box Lite', 'slug' => 'meta-box-lite'],
'mb_relationships' => ['name' => 'Meta Box Lite', 'slug' => 'meta-box-lite'],

// === Meta Box AIO ===
'mb_cpt_' => ['name' => 'Meta Box AIO', 'slug' => 'meta-box-aio'],
'mb-cpt-' => ['name' => 'Meta Box AIO', 'slug' => 'meta-box-aio'],
'mbcpt_' => ['name' => 'Meta Box AIO', 'slug' => 'meta-box-aio'],
'mbcpt-' => ['name' => 'Meta Box AIO', 'slug' => 'meta-box-aio'],
'mbr_' => ['name' => 'Meta Box AIO', 'slug' => 'meta-box-aio'],
'mb_relationships' => ['name' => 'Meta Box AIO', 'slug' => 'meta-box-aio'],
'aioseo_activation_redirect' => ['name' => 'Meta Box AIO', 'slug' => 'meta-box-aio'],
'optin_monster_api_activation_redirect_disabled' => ['name' => 'Meta Box AIO', 'slug' => 'meta-box-aio'],
'wpforms_activation_redirect' => ['name' => 'Meta Box AIO', 'slug' => 'meta-box-aio'],

// === MB Custom Post Types & Custom Taxonomies ===
'mb_cpt_' => ['name' => 'MB Custom Post Types & Custom Taxonomies', 'slug' => 'mb-custom-post-type'],
'mb-cpt-' => ['name' => 'MB Custom Post Types & Custom Taxonomies', 'slug' => 'mb-custom-post-type'],
'mbcpt_' => ['name' => 'MB Custom Post Types & Custom Taxonomies', 'slug' => 'mb-custom-post-type'],
'mbcpt-' => ['name' => 'MB Custom Post Types & Custom Taxonomies', 'slug' => 'mb-custom-post-type'],

// === MB Relationships ===
'mbr_' => ['name' => 'MB Relationships', 'slug' => 'mb-relationships'],
'mb_relationships' => ['name' => 'MB Relationships', 'slug' => 'mb-relationships'],
];