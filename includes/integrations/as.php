<?php
if (!defined('ABSPATH')) {
    exit();
}

function cbdc_is_action_scheduler_label($label)
{
    return 'action scheduler' === strtolower(trim((string) $label));
}

function cbdc_is_action_scheduler_active()
{
    return class_exists('ActionScheduler') || class_exists('ActionScheduler_Store') || function_exists('as_enqueue_async_action');
}