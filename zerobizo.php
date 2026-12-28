<?php
/**
 * Plugin Name: Zerobizo
 * Description: Kontrolpanel og fælles administration af Zerobizo-moduler.
 * Version: 0.9.95.26
 * Requires at least: 6.2
 * Requires PHP: 7.4
 * Author: Hadsten Computer
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 */

defined('ABSPATH') || exit;

const ZEROBIZO_CORE_VERSION = '0.9.95.26';

require_once __DIR__ . '/drift.php';
require_once __DIR__ . '/desktop-drift.php';

register_deactivation_hook(__FILE__,function () {
    wp_clear_scheduled_hook('zerobizo_news_lifecycle');
    wp_clear_scheduled_hook('zerobizo_forum_category_index');
    wp_clear_scheduled_hook('zerobizo_receipts_expire');
    delete_option('zerobizo_library_rewrite');
    delete_option('zerobizo_windows_plugin_update_permission');
    delete_option('zerobizo_desktop_manage_grant');
});

require_once __DIR__ . '/icons.php';
require_once __DIR__ . '/modules.php';
require_once __DIR__ . '/panel.php';
require_once __DIR__ . '/usage-terms.php';
require_once __DIR__ . '/billing.php';
require_once __DIR__ . '/booking.php';
require_once __DIR__ . '/queue-number.php';
require_once __DIR__ . '/support.php';
require_once __DIR__ . '/contest.php';
require_once __DIR__ . '/connections.php';
require_once __DIR__ . '/signup.php';
require_once __DIR__ . '/downloads.php';
require_once __DIR__ . '/desktop-plugin-update.php';
require_once __DIR__ . '/front.php';
require_once __DIR__ . '/catalog-templates.php';
require_once __DIR__ . '/online-pages.php';
require_once __DIR__ . '/catalog-online.php';
require_once __DIR__ . '/online.php';
require_once __DIR__ . '/digital.php';
require_once __DIR__ . '/library-storage.php';
require_once __DIR__ . '/library.php';
require_once __DIR__ . '/library-zip.php';
require_once __DIR__ . '/library-public.php';
require_once __DIR__ . '/forum-categories.php';
require_once __DIR__ . '/forum.php';
require_once __DIR__ . '/community-pages.php';
require_once __DIR__ . '/desktop-site.php';
require_once __DIR__ . '/community-admin-rest.php';
require_once __DIR__ . '/shop.php';
require_once __DIR__ . '/receipts.php';
require_once __DIR__ . '/online-management.php';

add_action('plugins_loaded', function () {
    // Load the bundled module only when its standalone predecessor is inactive.
    if (function_exists('zerobizo_news_text')) return;
    if (function_exists('zb_news_text')) {
        require_once __DIR__ . '/newsletter-compat.php';
        return;
    }
    $module = __DIR__ . '/newsletter/zerobizo-nyhedsbrev.php';
    if (is_file($module)) {
        define('ZEROBIZO_BUNDLED_NEWSLETTER', '0.3.3');
        require_once $module;
    }
});

function zerobizo_core_text($da, $en) {
    return get_option('zerobizo_language', 'da') === 'en' ? $en : $da;
}

function zerobizo_core_url($page = 'zerobizo') {
    return add_query_arg('page', $page, admin_url('admin.php'));
}

function zerobizo_core_pages() {
    return array(
        'zerobizo' => array(zerobizo_core_text('Oversigt', 'Overview'), 'home'),
        'zerobizo-indstillinger' => array(zerobizo_core_text('Indstillinger', 'Settings'), 'settings'),
        'zerobizo-downloads' => array('Downloads', 'download'),
        'zerobizo-om' => array(zerobizo_core_text('Om Zerobizo', 'About Zerobizo'), 'invoice'),
        'zerobizo-program-support' => array(zerobizo_core_text('Support til programmet', 'Desktop program support'), 'support'),
    );
}

function zerobizo_core_register_menu() {
    // A compact monochrome Z for the native WordPress menu. The full logo is used on the plugin pages.
    $logo = 'data:image/svg+xml;base64,' . base64_encode('<svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 20 20"><path fill="#fff" d="M4 3h12l2 2v3L7 15h10l-2 2H3v-4L13 6H2z"/></svg>');
    add_menu_page('Zerobizo', 'Zerobizo', 'manage_options', 'zerobizo', 'zerobizo_core_render', $logo);
    foreach (zerobizo_core_pages() as $slug => $page) {
        $hook = add_submenu_page('zerobizo', $page[0], $page[0], 'manage_options', $slug, 'zerobizo_core_render');
        if ($hook) {
            add_action('load-' . $hook, 'zerobizo_core_assets');
        }
    }
}
add_action('admin_menu', 'zerobizo_core_register_menu');
add_action('admin_menu', function () {
    remove_submenu_page('options-general.php', 'zerobizo-news-v2');
}, 99);

add_action('admin_init', function () {
    global $pagenow;
    if (!in_array($pagenow, array('options-general.php', 'admin.php'), true) || !current_user_can('manage_options')) {
        return;
    }
    $page = sanitize_key(wp_unslash($_GET['page'] ?? '')); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Legacy admin routes only redirect.
    if (!in_array($page, array('zerobizo-news-v2', 'zerobizo-moduler'), true)) return;
    $target = $page === 'zerobizo-news-v2' ? zerobizo_core_newsletter_url() : zerobizo_core_url();
    if ($page === 'zerobizo-news-v2' && isset($_GET['zb2_restore_done'])) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Carry the display-only restore notice forward.
        $target = add_query_arg('zb2_restore_done', '1', $target);
    }
    wp_safe_redirect($target);
    exit;
});

function zerobizo_core_assets() {
    wp_enqueue_style('zerobizo-core-panel', plugins_url('panel.css', __FILE__), array(), ZEROBIZO_CORE_VERSION);
    $page = sanitize_key(wp_unslash($_GET['page'] ?? '')); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Select an asset for the current page.
    $view = sanitize_key(wp_unslash($_GET['view'] ?? '')); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Select an asset for the current view.
    if (in_array($page, array('zerobizo','zerobizo-indstillinger','zerobizo-downloads'), true) || $view === 'newsletters') {
        wp_enqueue_script('zerobizo-core-settings', plugins_url('settings.js', __FILE__), array(), ZEROBIZO_CORE_VERSION, true);
    }
}

function zerobizo_core_newsletter_url() {
    return add_query_arg('view', 'newsletters', zerobizo_core_url());
}

function zerobizo_core_theme() {
    $theme = get_user_meta(get_current_user_id(), 'zerobizo_panel_theme', true);
    return in_array($theme, array('light', 'dark', 'system'), true) ? $theme : 'light';
}

function zerobizo_core_save_preferences() {
    if (!current_user_can('manage_options')) {
        wp_die('Access denied.', '', array('response' => 403));
    }
    check_admin_referer('zerobizo_preferences');
    $language = sanitize_text_field(wp_unslash($_POST['language'] ?? ''));
    $theme = sanitize_text_field(wp_unslash($_POST['theme'] ?? ''));
    $first_open = !in_array(get_option('zerobizo_language', ''), array('da', 'en'), true);

    if (!in_array($language, array('da', 'en'), true) ||
        (!$first_open && !in_array($theme, array('light', 'dark', 'system'), true))) {
        wp_safe_redirect(add_query_arg('zerobizo_notice', 'invalid', zerobizo_core_url('zerobizo-indstillinger')));
        exit;
    }
    update_option('zerobizo_language', $language);
    if (!$first_open) {
        update_user_meta(get_current_user_id(), 'zerobizo_panel_theme', $theme);
    }
    wp_safe_redirect($first_open ? zerobizo_core_url() : add_query_arg(
        'zerobizo_notice', 'saved', zerobizo_core_url('zerobizo-indstillinger')
    ));
    exit;
}
add_action('admin_post_zerobizo_preferences', 'zerobizo_core_save_preferences');
