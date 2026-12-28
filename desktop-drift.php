<?php
defined('ABSPATH') || exit;

// Both plugins carry this guard, including when a legacy newsletter plugin is active.
// Check the matched route before authentication, so a stopped PC cannot lock out its old key.
if (!function_exists('zerobizo_drift_guard_desktop')) {
    function zerobizo_drift_guard_desktop($response, $handler, $request) {
        $route = strtolower(rtrim($request->get_route(), '/'));
        if (is_wp_error($response) || !preg_match('~^/zerobizo/v[12]/~', $route) || zerobizo_drift_pc()) {
            return $response;
        }
        // These routes carry their own public/private access checks and never use a PC key.
        if (in_array($route, array('/zerobizo/v2/support-thread', '/zerobizo/v2/queue-number-status',
            '/zerobizo/v2/queue-number-ticket'), true)) {
            return $response;
        }
        return new WP_Error('zb_pc_disabled', 'Windows-synkronisering er slået fra i onlinedrift.', array('status'=>403));
    }
    add_filter('rest_request_before_callbacks', 'zerobizo_drift_guard_desktop', 10, 3);
}
