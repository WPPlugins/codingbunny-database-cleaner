<?php
if (!defined('ABSPATH')) { exit(); }

return [
    'deletable_patterns' => [
        ['pattern' => '_wp_session_',               'label' => 'Expired User Sessions',                'type' => 'usermeta'],
        ['pattern' => 'closedpostboxes_',           'label' => 'Closed Postboxes UI',                  'type' => 'usermeta'],
        ['pattern' => 'community-events-location',  'label' => 'Dashboard Community Events Location',  'type' => 'usermeta'],
        ['pattern' => 'dismissed_',                 'label' => 'Dismissed Admin Notices',              'type' => 'usermeta'],
		['pattern' => 'manageedit-',                'label' => 'Manage Edit Columns UI',               'type' => 'usermeta'],
        ['pattern' => 'managenav-',                 'label' => 'Manage Nav Columns UI',                'type' => 'usermeta'],
        ['pattern' => 'manageupload',               'label' => 'Manage Upload Columns UI',             'type' => 'usermeta'],
        ['pattern' => 'meta-box-order_',            'label' => 'Metabox Order UI',                     'type' => 'usermeta'],
        ['pattern' => 'metaboxhidden_',             'label' => 'Hidden Metaboxes UI',                  'type' => 'usermeta'],
        ['pattern' => 'nav_menu_item_settings',     'label' => 'Nav Menu Item UI Settings',            'type' => 'usermeta'],
        ['pattern' => 'nav_menu_recently_edited',   'label' => 'Recently Edited Nav Menu ID',          'type' => 'usermeta'],
        ['pattern' => 'screen_layout_',             'label' => 'Screen Layout UI',                     'type' => 'usermeta'],
        ['pattern' => 'wp_dashboard_quick_press_',  'label' => 'Dashboard Quick Press Drafts',         'type' => 'usermeta'],
		
        ['pattern' => 'edd_license_log',            'label' => 'Easy Digital Download log',            'type' => 'posttype'],
        ['pattern' => 'edd_log',                    'label' => 'Easy Digital Download log',            'type' => 'posttype'],
        ['pattern' => 'edd_subscription_log',       'label' => 'Easy Digital Download log',            'type' => 'posttype'],

		['pattern' => '_edit_lock', 				'label' => 'Post Edit Lock', 					   'type' => 'postmeta'],
		['pattern' => '_edit_last', 				'label' => 'Last Editor User ID', 			       'type' => 'postmeta'],
    ],
];