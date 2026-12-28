<?php
defined('ABSPATH') || exit;

// Bridge the shared calls when an older standalone newsletter module is active.
function zerobizo_news_page($title, $message, $form = '', $confirmed = false) {
    zb_news_page($title, $message, $form, $confirmed);
}

function zerobizo_news_v2_table($name) {
    return zb2_table($name);
}

function zerobizo_news_v2_error($id, $status) {
    return zb2_error($id, $status);
}

function zerobizo_news_v2_permission(WP_REST_Request $request) {
    return zb2_permission($request);
}

function zerobizo_news_v2_email($value) {
    return zb2_email($value);
}

function zerobizo_news_v2_keys($keys) {
    return zb2_keys($keys);
}

function zerobizo_news_v2_categories() {
    return zb2_categories();
}

function zerobizo_news_v2_profile($id) {
    return get_option('zb2_profile_' . $id,array());
}

if (function_exists('zb2_requests_panel')) {
    function zerobizo_news_v2_requests_panel() {
        zb2_requests_panel();
    }
}

if (function_exists('zb2_backup_panel')) {
    function zerobizo_news_v2_backup_panel() {
        zb2_backup_panel();
    }
}

if (function_exists('zb2_request_expiry')) {
    function zerobizo_news_v2_request_expiry() {
        return zb2_request_expiry();
    }
}
