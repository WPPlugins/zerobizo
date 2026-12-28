<?php
defined('ABSPATH') || exit;

function zerobizo_desktop_manage_user_id($connection_id = null) {
    $grant = get_option('zerobizo_desktop_manage_grant', array());
    $id = is_array($grant) ? ($grant['id'] ?? '') : '';
    $user = is_array($grant) ? (int) ($grant['user'] ?? 0) : 0;
    if (!$user || ($connection_id !== null && $id !== $connection_id) ||
        !zerobizo_windows_connection_is_current($id) || !user_can($user, 'manage_options') || !user_can($user, 'publish_pages')) {
        return 0;
    }
    return $user;
}

function zerobizo_desktop_manage_permission(WP_REST_Request $request) {
    $auth = zerobizo_news_v2_permission($request);
    if ($auth !== true) return $auth;
    $id = explode(':', (string) $request->get_header('x-zerobizo-connection'), 2)[0];
    return zerobizo_desktop_manage_user_id($id) ? true :
        new WP_Error('zb_site_permission', 'Windows site management permission required.', array('status' => 403));
}

function zerobizo_desktop_manage_controls($id) {
    if (!$id || !current_user_can('manage_options') || !current_user_can('publish_pages')) return;
    $allowed = zerobizo_desktop_manage_user_id($id);
    ?>
    <h3><?php echo esc_html(zerobizo_core_text('Administrér Zerobizo-sider fra Windows', 'Manage Zerobizo pages from Windows')); ?></h3>
    <p><?php echo esc_html(zerobizo_core_text('Giv den tilknyttede computer lov til at udgive Zerobizo-sider, styre chat og moderere forummet. Du kan trække tilladelsen tilbage her.', 'Allow the connected computer to publish Zerobizo pages, manage chat and moderate the forum. You can revoke access here.')); ?></p>
    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
        <?php wp_nonce_field('zerobizo_desktop_manage_' . $id); ?>
        <input type="hidden" name="action" value="zerobizo_desktop_manage">
        <input type="hidden" name="zerobizo_desktop_id" value="<?php echo esc_attr($id); ?>">
        <button class="zb-theme-link" name="zerobizo_desktop_access" value="<?php echo esc_attr($allowed ? 'revoke' : 'grant'); ?>">
            <?php echo esc_html($allowed ? zerobizo_core_text('Fjern tilladelse', 'Remove permission') : zerobizo_core_text('Tillad administration fra Windows', 'Allow management from Windows')); ?>
        </button>
    </form>
    <?php
}

function zerobizo_desktop_manage_save() {
    if (!current_user_can('manage_options') || !current_user_can('publish_pages')) {
        wp_die('Access denied.', '', array('response' => 403));
    }
    // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Scoped by the nonce check that follows.
    $id = isset($_POST['zerobizo_desktop_id']) && is_string($_POST['zerobizo_desktop_id']) ? sanitize_key(wp_unslash($_POST['zerobizo_desktop_id'])) : '';
    check_admin_referer('zerobizo_desktop_manage_' . $id);
    if (!zerobizo_windows_connection_is_current($id)) wp_die('Access denied.', '', array('response' => 403));
    $access = isset($_POST['zerobizo_desktop_access']) && is_string($_POST['zerobizo_desktop_access']) ? sanitize_key(wp_unslash($_POST['zerobizo_desktop_access'])) : '';
    if ($access === 'revoke') delete_option('zerobizo_desktop_manage_grant');
    if ($access === 'grant') update_option('zerobizo_desktop_manage_grant', array('id' => $id, 'user' => get_current_user_id()), false);
    wp_safe_redirect(zerobizo_core_url('zerobizo-indstillinger') . '#zerobizo-connection', 303);
    exit;
}
add_action('admin_post_zerobizo_desktop_manage', 'zerobizo_desktop_manage_save');

function zerobizo_desktop_page_specs() {
    return array(
        'forum' => zerobizo_community_page_details('forum') + array('slug' => 'forum'),
        'chat' => zerobizo_community_page_details('chat') + array('slug' => 'chat'),
        'catalog' => array('slug' => 'varekatalog', 'title' => 'Varekatalog', 'shortcodes' => array('zerobizo_varekatalog'), 'template' => 'zerobizo-varekatalog.php', 'option' => 'zerobizo_desktop_page_catalog'),
        'booking' => array('slug' => 'booking', 'title' => zerobizo_core_text('Booking', 'Booking'), 'shortcodes' => array('zerobizo_booking'), 'option' => 'zerobizo_desktop_page_booking'),
        'newsletter' => array('slug' => 'nyhedsbrev', 'title' => zerobizo_core_text('Nyhedsbrev', 'Newsletter'), 'shortcodes' => array('zerobizo_nyhedsbrev'), 'option' => 'zerobizo_desktop_page_newsletter'),
        'downloads' => array('slug' => 'downloads', 'title' => 'Downloads', 'shortcodes' => array('zerobizo_downloads'), 'option' => 'zerobizo_desktop_page_downloads'),
        'shop' => array('slug' => 'webshop', 'title' => zerobizo_core_text('Webshop', 'Shop'), 'shortcodes' => array('zerobizo_shop'), 'option' => 'zerobizo_desktop_page_shop'),
    );
}

function zerobizo_desktop_page_eligible($page, $spec) {
    return $page && $page->post_type === 'page' && $page->post_status === 'publish' && $page->post_password === '' &&
        (zerobizo_community_page_matches($page, '', $spec) ||
            (!empty($spec['template']) && $spec['template'] === get_page_template_slug($page)));
}

function zerobizo_desktop_page_visible($kind, $page_id) {
    $spec = zerobizo_desktop_page_specs()[$kind] ?? null;
    if (!$spec) return false;
    if (function_exists('zerobizo_drift_online') && zerobizo_drift_online()) {
        if (!zerobizo_drift_ready()) return false;
        return in_array($kind, array('catalog', 'booking'), true) ||
            (zerobizo_online_page_id($kind) === $page_id && zerobizo_desktop_page_eligible(get_post($page_id), $spec));
    }
    $selected = get_option($spec['option'], null);
    if ($selected === null) return in_array($kind, array('catalog', 'booking'), true);
    return (int) $selected > 0 && (int) $selected === $page_id && zerobizo_desktop_page_eligible(get_post($page_id), $spec);
}

function zerobizo_desktop_page_state($kind, $spec, $options = false) {
    $id = (int) get_option($spec['option'], 0);
    $page = $id ? get_post($id) : null;
    $active = zerobizo_desktop_page_eligible($page, $spec);
    $fallback = array('downloads' => zerobizo_library_url(), 'newsletter' => zerobizo_core_signup_url());
    $state = array('kind' => $kind, 'id' => $active ? $id : 0, 'active' => (bool) $active, 'slug' => $spec['slug'],
        'url' => $active ? (string) get_permalink($id) : '', 'standardUrl' => $fallback[$kind] ?? '');
    if ($options) {
        $state['pages'] = array();
        $published = get_pages(array('post_status' => 'publish', 'sort_column' => 'post_title')) ?: array();
        foreach ($published as $candidate) {
            if (zerobizo_desktop_page_eligible($candidate, $spec)) {
                $state['pages'][] = array('id' => (int) $candidate->ID, 'label' => $candidate->post_title ?: $candidate->post_name);
            }
        }
    }
    return $state;
}

function zerobizo_desktop_site_request(WP_REST_Request $request) {
    $kind = $request['kind'];
    $spec = zerobizo_desktop_page_specs()[$kind];
    $connection_id = explode(':', (string) $request->get_header('x-zerobizo-connection'), 2)[0];
    $user = zerobizo_desktop_manage_user_id($connection_id);
    if ($request->get_method() === 'POST') {
        if (!$user) return new WP_Error('zb_site_permission', 'Windows site management permission required.', array('status' => 403));
        $input = $request->get_json_params();
        $action = $input['action'] ?? '';
        if ($action === 'publish') {
            $published = zerobizo_create_feature_page($spec['slug'], $spec, $user);
            if (is_wp_error($published)) {
                return new WP_Error('zb_site_' . $published->get_error_code(), 'Could not publish page.', array('status' => 409));
            }
        } elseif ($action === 'use' && is_int($input['id'] ?? null) && $input['id'] > 0 && zerobizo_desktop_page_eligible(get_post($input['id']), $spec)) {
            zerobizo_set_feature_page($spec['option'], $input['id']);
        } elseif ($action === 'disconnect') {
            zerobizo_set_feature_page($spec['option'], 0);
        } else {
            return new WP_Error('zb_site_invalid', 'Choose a compatible public page or a supported action.', array('status' => 400));
        }
    }
    $state = zerobizo_desktop_page_state($kind, $spec, (bool) $user);
    $state['allowed'] = (bool) $user;
    $state['settingsUrl'] = zerobizo_core_url('zerobizo-indstillinger') . '#zerobizo-connection';
    $response = rest_ensure_response($state);
    $response->header('Cache-Control', 'private, no-store');
    return $response;
}

add_action('rest_api_init', static function () {
    register_rest_route('zerobizo/v2', '/site-pages/(?P<kind>forum|chat|catalog|booking|newsletter|downloads|shop)', array(
        'methods' => 'GET,POST', 'callback' => 'zerobizo_desktop_site_request', 'permission_callback' => 'zerobizo_news_v2_permission',
    ));
});

add_filter('pre_do_shortcode_tag', static function ($value, $tag) {
    $modules = array('zerobizo_nyhedsbrev' => 'zerobizo_desktop_page_newsletter', 'zerobizo_downloads' => 'zerobizo_desktop_page_downloads');
    if (!isset($modules[$tag]) || !is_page()) return $value;
    $id = (int) get_queried_object_id();
    $managed = get_post_meta($id, '_zerobizo_managed_shortcode_page', true);
    // Apply the Windows toggle only to its dedicated page; editorial embeds remain under the site editor's control.
    return $managed === $modules[$tag] && (int) get_option($managed, 0) !== $id ? '' : $value;
}, 10, 2);
