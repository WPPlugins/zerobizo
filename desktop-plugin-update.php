<?php
defined('ABSPATH') || exit;

const ZEROBIZO_DIRECTORY_PLUGIN = 'zerobizo/zerobizo.php';

function zerobizo_plugin_update_site_supported() {
    return !is_multisite() &&
        plugin_basename(__DIR__ . '/zerobizo.php') === ZEROBIZO_DIRECTORY_PLUGIN &&
        wp_is_file_mod_allowed('capability_update_core');
}

function zerobizo_plugin_update_allowed($connection_id) {
    $permission = get_option('zerobizo_windows_plugin_update_permission',array());
    if (!is_array($permission) || ($permission['connection_id'] ?? null) !== $connection_id ||
        !is_int($permission['user_id'] ?? null) || $permission['user_id'] <= 0 ||
        !zerobizo_windows_connection_is_current($connection_id)) return false;
    return user_can($permission['user_id'],'manage_options') && user_can($permission['user_id'],'update_plugins');
}

function zerobizo_plugin_update_access_controls($id) {
    if (!$id || !current_user_can('manage_options') || !current_user_can('update_plugins')) return;
    $enabled = zerobizo_plugin_update_allowed($id);
    if (!$enabled && !zerobizo_plugin_update_site_supported()) return;
    ?>
    <h3><?php echo esc_html(zerobizo_core_text('Opdatér pluginnet fra Windows','Update the plugin from Windows')); ?></h3>
    <p><?php echo esc_html($enabled
        ? zerobizo_core_text('Den nuværende forbindelse må starte en opdatering af Zerobizo via WordPress.org.',
            'The current connection can start a Zerobizo update through WordPress.org.')
        : zerobizo_core_text('Giv den nuværende forbindelse tilladelse til at starte en opdatering af Zerobizo via WordPress.org.',
            'Allow the current connection to start a Zerobizo update through WordPress.org.')); ?></p>
    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
        <?php wp_nonce_field('zerobizo_plugin_update_access_' . $id); ?>
        <input type="hidden" name="action" value="zerobizo_plugin_update_access">
        <input type="hidden" name="zerobizo_connection_id" value="<?php echo esc_attr($id); ?>">
        <button class="zb-theme-link" type="submit" name="zerobizo_update_access" value="<?php echo esc_attr($enabled ? 'revoke' : 'grant'); ?>">
            <?php echo esc_html($enabled
                ? zerobizo_core_text('Fjern tilladelse','Remove permission')
                : zerobizo_core_text('Tillad opdatering fra Windows','Allow updates from Windows')); ?>
        </button>
    </form>
    <?php
}

function zerobizo_plugin_update_save_access() {
    if (!current_user_can('manage_options') || !current_user_can('update_plugins')) {
        wp_die('Access denied.', '', array('response'=>403));
    }
    // phpcs:ignore WordPress.Security.NonceVerification.Missing -- This value selects the connection-specific nonce action verified immediately below.
    $id = sanitize_key(wp_unslash($_POST['zerobizo_connection_id'] ?? ''));
    check_admin_referer('zerobizo_plugin_update_access_' . $id);
    $operation = sanitize_key(wp_unslash($_POST['zerobizo_update_access'] ?? ''));
    if (!zerobizo_windows_connection_is_current($id)) wp_die('Access denied.', '', array('response'=>403));
    if ($operation === 'revoke') {
        delete_option('zerobizo_windows_plugin_update_permission');
    } elseif ($operation === 'grant' && zerobizo_plugin_update_site_supported()) {
        update_option('zerobizo_windows_plugin_update_permission',array('connection_id'=>$id,'user_id'=>get_current_user_id()),false);
    }
    wp_safe_redirect(zerobizo_core_url('zerobizo-indstillinger') . '#zerobizo-connection');
    exit;
}
add_action('admin_post_zerobizo_plugin_update_access','zerobizo_plugin_update_save_access');

function zerobizo_plugin_update_version_valid($version) {
    return zerobizo_windows_version_valid($version);
}

function zerobizo_plugin_update_directory_offer($offer) {
    return is_object($offer) && ($offer->slug ?? '') === 'zerobizo' &&
        ($offer->plugin ?? '') === ZEROBIZO_DIRECTORY_PLUGIN &&
        in_array($offer->id ?? '',array('w.org/plugins/zerobizo','https://wordpress.org/plugins/zerobizo/'),true) &&
        zerobizo_plugin_update_version_valid($offer->new_version ?? null);
}

function zerobizo_plugin_update_package($offer) {
    $prefix = 'https://downloads.wordpress.org/plugin/zerobizo';
    return in_array($offer->package ?? '',array($prefix . '.' . $offer->new_version . '.zip',$prefix . '.zip'),true)
        ? $offer->package : '';
}

function zerobizo_plugin_disk_version() {
    $header = get_file_data(__DIR__ . '/zerobizo.php',array('version'=>'Version'));
    return zerobizo_plugin_update_version_valid($header['version'] ?? null) ? $header['version'] : ZEROBIZO_CORE_VERSION;
}

function zerobizo_plugin_update_state($connection_id,$lock_owned = false) {
    $installed = zerobizo_plugin_disk_version();
    $status = array('state'=>'unavailable','installedVersion'=>$installed);
    if (!zerobizo_plugin_update_site_supported()) return $status;
    if (!zerobizo_plugin_update_allowed($connection_id)) {
        $status['state'] = 'permission_required';
        return $status;
    }

    require_once ABSPATH . 'wp-admin/includes/plugin.php';
    require_once ABSPATH . 'wp-admin/includes/file.php';
    if (!is_plugin_active(ZEROBIZO_DIRECTORY_PLUGIN) || get_filesystem_method(array(),WP_CONTENT_DIR) !== 'direct') return $status;
    if (!$lock_owned && (int)get_option('auto_updater.lock',0) > time() - HOUR_IN_SECONDS) {
        $status['state'] = 'busy';
        return $status;
    }

    // Use WordPress's own refresh schedule and update record.
    wp_update_plugins();
    $updates = get_site_transient('update_plugins');
    $offer = $updates->response[ZEROBIZO_DIRECTORY_PLUGIN] ?? $updates->no_update[ZEROBIZO_DIRECTORY_PLUGIN] ?? null;
    if (!zerobizo_plugin_update_directory_offer($offer)) return $status;
    if (version_compare($offer->new_version,$installed,'<=')) {
        $status['state'] = 'current';
        $status['latestVersion'] = $offer->new_version;
        return $status;
    }
    $package = zerobizo_plugin_update_package($offer);
    if (!$package || !is_wp_version_compatible($offer->requires ?? '') || !is_php_version_compatible($offer->requires_php ?? '')) {
        return $status;
    }
    return array('state'=>'available','installedVersion'=>$installed,'latestVersion'=>$offer->new_version,'package'=>$package);
}

function zerobizo_plugin_update_response($status) {
    unset($status['package']);
    $response = rest_ensure_response($status);
    $response->header('Cache-Control','private, no-store');
    return $response;
}

function zerobizo_plugin_update_install($status) {
    $plugin = ZEROBIZO_DIRECTORY_PLUGIN;
    $upgrader = new Plugin_Upgrader(new WP_Ajax_Upgrader_Skin());
    $package = $status['package'];
    $version = $status['latestVersion'];
    $verify_download = static function ($reply,$target,$caller,$args) use ($upgrader,$plugin,$package) {
        if ($caller !== $upgrader) return $reply;
        if ($reply !== false || $target !== $package || ($args['plugin'] ?? '') !== $plugin) {
            return new WP_Error('zerobizo_package_changed','The WordPress.org package changed.');
        }
        return false;
    };
    $secure_http = static function ($args,$url) use ($package) {
        if ($url === $package) {
            $args['redirection'] = 0;
            $args['sslverify'] = true;
            $args['reject_unsafe_urls'] = true;
        }
        return $args;
    };
    $verify_source = static function ($source,$remote,$caller,$args) use ($upgrader,$plugin,$version) {
        if ($caller !== $upgrader || is_wp_error($source)) return $source;
        if (($args['plugin'] ?? '') === $plugin && basename(untrailingslashit($source)) === 'zerobizo' &&
            is_file(trailingslashit($source) . 'zerobizo.php')) {
            $header = get_plugin_data(trailingslashit($source) . 'zerobizo.php',false,false);
            if ($header['Name'] === 'Zerobizo' && $header['Version'] === $version) {
                return $source;
            }
        }
        return new WP_Error('zerobizo_wrong_package','The package is not the selected Zerobizo version.');
    };

    add_filter('upgrader_pre_download',$verify_download,PHP_INT_MAX,4);
    add_filter('http_request_args',$secure_http,PHP_INT_MAX,2);
    add_filter('upgrader_source_selection',$verify_source,PHP_INT_MAX,4);
    try {
        // The native list update retains activation, even for an update requested outside the browser.
        $result = $upgrader->bulk_upgrade(array($plugin));
        return is_array($result) && !empty($result[$plugin]) && !is_wp_error($result[$plugin]) &&
            is_plugin_active($plugin) && zerobizo_plugin_disk_version() === $version;
    } catch (Throwable $error) {
        $upgrader->maintenance_mode(false);
        return false;
    } finally {
        remove_filter('upgrader_pre_download',$verify_download,PHP_INT_MAX);
        remove_filter('http_request_args',$secure_http,PHP_INT_MAX);
        remove_filter('upgrader_source_selection',$verify_source,PHP_INT_MAX);
    }
}

function zerobizo_plugin_update_request(WP_REST_Request $request) {
    $id = explode(':',(string)$request->get_header('x-zerobizo-connection'),2)[0];
    $status = zerobizo_plugin_update_state($id);
    if ($request->get_method() !== 'POST' || $status['state'] !== 'available') {
        return zerobizo_plugin_update_response($status);
    }
    $fields = $request->get_json_params();
    $expected = $fields['version'] ?? null;
    if (!zerobizo_plugin_update_version_valid($expected)) {
        $status['state'] = 'failed';
        return zerobizo_plugin_update_response($status);
    }
    if ($expected !== $status['latestVersion']) return zerobizo_plugin_update_response($status);

    require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
    if (!WP_Upgrader::create_lock('auto_updater')) {
        $status['state'] = 'busy';
        return zerobizo_plugin_update_response($status);
    }
    try {
        $status = zerobizo_plugin_update_state($id,true);
        if ($status['state'] === 'available' && $expected === $status['latestVersion']) {
            $status['state'] = zerobizo_plugin_update_install($status) ? 'updated' : 'failed';
            $status['installedVersion'] = zerobizo_plugin_disk_version();
        }
        return zerobizo_plugin_update_response($status);
    } finally {
        WP_Upgrader::release_lock('auto_updater');
    }
}

add_action('rest_api_init',function () {
    if (!function_exists('zerobizo_news_v2_permission')) return;
    register_rest_route('zerobizo/v2','/plugin-update',array(
        'methods'=>WP_REST_Server::READABLE . ',' . WP_REST_Server::CREATABLE,
        'callback'=>'zerobizo_plugin_update_request',
        'permission_callback'=>'zerobizo_news_v2_permission',
    ));
});
