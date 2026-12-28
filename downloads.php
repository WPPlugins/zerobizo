<?php
defined('ABSPATH') || exit;

function zerobizo_release_get() {
    return get_option('zerobizo_windows_release', array(
        'version'=>'', 'url'=>'', 'description'=>'', 'changes'=>'', 'published'=>false, 'revision'=>'',
    ));
}

function zerobizo_release_url() {
    return zerobizo_core_url('zerobizo-downloads');
}

function zerobizo_windows_version_valid($version) {
    return is_string($version) && preg_match('/^[0-9]{1,3}\.[0-9]{1,3}\.[0-9]{1,3}(?:\.[0-9]{2})?$/D',$version) === 1;
}

function zerobizo_windows_same_site_url($target) {
    if (!is_string($target) || esc_url_raw($target,array('https')) !== $target) return false;
    $url = wp_parse_url($target);
    $site = wp_parse_url(home_url('/'));
    return $url && $site && ($url['scheme'] ?? '') === 'https' && !empty($url['host']) &&
        strcasecmp($url['host'],$site['host'] ?? '') === 0 && ($url['port'] ?? 443) === ($site['port'] ?? 443) &&
        !isset($url['user']) && !isset($url['pass']) && !isset($url['fragment']);
}

function zerobizo_windows_installer_url_valid($target,$version) {
    if (!zerobizo_windows_version_valid($version) || !zerobizo_windows_same_site_url($target)) return false;
    $url = wp_parse_url($target);
    return !isset($url['query']) && basename($url['path'] ?? '') === 'zerobizo-setup-' . $version . '.exe';
}

function zerobizo_release_save($fields) {
    global $wpdb;
    $name = 'zerobizo_windows_release';
    $current = zerobizo_release_get();
    if (($fields['revision'] ?? null) !== $current['revision']) {
        return new WP_Error('zb_release_conflict', 'Release changed', array('status'=>409));
    }

    $release = array();
    foreach (array('version'=>24, 'url'=>2048, 'description'=>600, 'changes'=>3000) as $key=>$limit) {
        $value = $fields[$key] ?? '';
        if (!is_string($value) || strlen($value) > $limit) {
            return new WP_Error('zb_release_invalid', 'Invalid release field', array('status'=>400));
        }
        $release[$key] = trim($value);
    }
    $release['published'] = in_array($fields['published'] ?? false, array(true, '1'), true);
    $version = $release['version'];
    $valid_version = zerobizo_windows_version_valid($version);
    $valid_url = zerobizo_windows_installer_url_valid($release['url'],$version);

    if (($version !== '' && !$valid_version) || ($release['url'] !== '' && (!$valid_url || !$valid_version)) ||
        ($release['published'] && (!$valid_version || !$valid_url))) {
        return new WP_Error('zb_release_invalid', 'Invalid version or download link', array('status'=>400));
    }
    $release['description'] = sanitize_textarea_field($release['description']);
    $release['changes'] = sanitize_textarea_field($release['changes']);
    $history = $current['history'] ?? array();
    if ($current['url'] && $current['url'] !== $release['url']) {
        unset($history[$current['url']]);
        $history[$current['url']] = array('version'=>$current['version'], 'url'=>$current['url']);
    }
    unset($history[$release['url']]);
    $release['history'] = array_slice($history, -50, null, true);
    $release['revision'] = wp_generate_uuid4();
    if ($current['revision'] === '') {
        $saved = add_option($name, $release, '', false);
    } else {
        // Compare and update in one statement so concurrent editors cannot overwrite a new revision.
        $saved = $wpdb->query($wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- The Options API cannot compare and update atomically.
            'UPDATE %i SET option_value=%s WHERE option_name=%s AND BINARY option_value=%s',
            $wpdb->options, maybe_serialize($release), $name, maybe_serialize($current)
        ));
        if ($saved) {
            if (isset(wp_load_alloptions()[$name])) wp_cache_delete('alloptions', 'options');
            wp_cache_delete($name, 'options');
        }
    }
    return $saved ? $release : new WP_Error('zb_release_conflict', 'Release could not be saved', array('status'=>409));
}

function zerobizo_windows_latest_release($supports_revision = true) {
    global $wpdb;
    $configured = zerobizo_release_get();
    $latest = null;
    if (is_array($configured) && in_array($configured['published'] ?? false,array(true,1,'1'),true) &&
        zerobizo_windows_installer_url_valid($configured['url'] ?? '',$configured['version'] ?? '') &&
        ($supports_revision || substr_count($configured['version'],'.') === 2)) {
        $latest = array(
            'version'=>$configured['version'],
            'url'=>$configured['url'],
            'changes'=>is_string($configured['changes'] ?? null) ? $configured['changes'] : '',
        );
    }

    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read current file and category access so private or unpublished files are never advertised.
    $installers = $wpdb->get_results($wpdb->prepare("SELECT f.id,f.stable_id,f.name FROM %i f
        JOIN %i c ON c.slug=f.category AND c.listed=1
        WHERE f.kind='file' AND f.state='ready' AND f.access='public' AND f.replaced_by=''
        AND (f.expires=0 OR f.expires>%d) AND f.name LIKE %s ORDER BY f.touched DESC,f.id",
        zerobizo_library_table('files'),zerobizo_library_table('categories'),time(),
        $wpdb->esc_like('zerobizo-setup-') . '%' . $wpdb->esc_like('.exe')),ARRAY_A) ?: array();

    $from_library = false;
    foreach ($installers as $file) {
        if (!preg_match('/^zerobizo-setup-([0-9.]+)\.exe$/D',$file['name'],$matches)) continue;
        $version = $matches[1];
        if (!zerobizo_windows_version_valid($version) || (!$supports_revision && substr_count($version,'.') !== 2)) continue;
        $comparison = $latest ? version_compare($version,$latest['version']) : 1;
        if ($comparison < 0 || ($comparison === 0 && $from_library)) continue;
        $url = set_url_scheme(zerobizo_library_asset_url(zerobizo_library_stable_id($file)),'https');
        if (!zerobizo_windows_same_site_url($url)) continue;
        $latest = array(
            'version'=>$version,
            'url'=>$url,
            'changes'=>$comparison === 0 && $version === $latest['version'] ? $latest['changes'] : '',
        );
        $from_library = true;
    }
    return $latest;
}

function zerobizo_windows_reported_version() {
    $report = get_option('zerobizo_windows_reported_version',array());
    if (!is_array($report) || !zerobizo_windows_version_valid($report['version'] ?? '') ||
        !is_int($report['seen_at'] ?? null) || $report['seen_at'] <= 0) return null;
    if (isset($report['connection_id']) && !zerobizo_windows_connection_is_current($report['connection_id'])) return null;
    return $report;
}

function zerobizo_windows_connection_is_current($id) {
    global $wpdb;
    if (function_exists('zerobizo_drift_pc') && !zerobizo_drift_pc()) return false;
    if (!is_string($id) || !preg_match('/^[a-f0-9]{32}$/D',$id)) return false;
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A rotated key must no longer identify the installed PC.
    return $id === $wpdb->get_var($wpdb->prepare('SELECT id FROM %i WHERE id=%s',zerobizo_news_v2_table('auth'),$id));
}

function zerobizo_windows_report_update(WP_REST_Request $request) {
    $fields = $request->get_json_params();
    $version = $fields['version'] ?? null;
    if (!zerobizo_windows_version_valid($version)) {
        return new WP_Error('zb_release_invalid','Invalid installed Windows version',array('status'=>400));
    }
    $connection_id = explode(':',(string)$request->get_header('x-zerobizo-connection'),2)[0];
    if (!zerobizo_windows_connection_is_current($connection_id)) {
        return zerobizo_news_v2_error('zb2_auth',401);
    }
    $report = get_option('zerobizo_windows_reported_version',array());
    $now = time();
    $seen = $report['seen_at'] ?? 0;
    if (($report['version'] ?? '') !== $version || ($report['connection_id'] ?? '') !== $connection_id ||
        !is_int($seen) || $now < $seen || $now - $seen >= DAY_IN_SECONDS) {
        update_option('zerobizo_windows_reported_version',array('version'=>$version,'seen_at'=>$now,'connection_id'=>$connection_id),false);
    }
    // Older Windows installations require a three-part installer before they can read revision numbers.
    $supports_revision = ($fields['supports_revision'] ?? false) === true;
    $response = rest_ensure_response(array('release'=>zerobizo_windows_latest_release($supports_revision)));
    $response->header('Cache-Control','private, no-store');
    return $response;
}

add_action('rest_api_init', function () {
    if (!function_exists('zerobizo_news_v2_permission')) return;
    register_rest_route('zerobizo/v2', '/windows-release', array(
        array('methods'=>'GET', 'callback'=>'zerobizo_release_get', 'permission_callback'=>'zerobizo_news_v2_permission'),
        array('methods'=>'POST', 'permission_callback'=>'zerobizo_news_v2_permission', 'callback'=>function ($request) {
            $fields = $request->get_json_params();
            return zerobizo_release_save(is_array($fields) ? $fields : array());
        }),
    ));
    register_rest_route('zerobizo/v2','/windows-update',array(
        'methods'=>'POST',
        'callback'=>'zerobizo_windows_report_update',
        'permission_callback'=>'zerobizo_news_v2_permission',
    ));
});

function zerobizo_download_patterns() {
    static $patterns = null;
    if ($patterns !== null) return $patterns;
    $patterns = array();
    foreach (array('zerobizo-downloadside', 'zerobizo-downloadkort') as $key) {
        $file = __DIR__ . '/patterns/' . $key . '.json';
        if (is_readable($file)) {
            $pattern = json_decode(file_get_contents($file), true);
            if (isset($pattern['title'], $pattern['content'])) $patterns[$key] = $pattern;
        }
    }
    return $patterns;
}

add_action('init', function () {
    register_block_pattern_category('zerobizo', array('label'=>'Zerobizo'));
    foreach (zerobizo_download_patterns() as $key=>$pattern) {
        register_block_pattern('zerobizo/' . $key, array(
            'title'=>$pattern['title'], 'content'=>$pattern['content'], 'categories'=>array('zerobizo'),
        ));
    }
});

function zerobizo_release_admin() {
    ?>
    <div class="zb-admin-card">
        <h2><?php echo esc_html(zerobizo_core_text('Offentlig downloadside','Public downloads page')); ?></h2>
        <div class="zb-signup-link">
            <code><?php echo esc_html(zerobizo_front_download_url()); ?></code>
            <button type="button" class="zb-theme-link" data-zb-copy data-copied="<?php echo esc_attr(zerobizo_core_text('Kopieret','Copied')); ?>">
                <?php echo esc_html(zerobizo_core_text('Kopiér link','Copy link')); ?>
            </button>
            <a class="zb-primary" href="<?php echo esc_url(zerobizo_front_download_url()); ?>" target="_blank" rel="noopener">
                <?php echo esc_html(zerobizo_core_text('Åbn side','Open page')); ?>
            </a>
        </div>
        <?php zerobizo_library_admin(); ?>
        <?php if (function_exists('zerobizo_digital_panel')) zerobizo_digital_panel(); ?>
    </div>
    <?php
}

function zerobizo_download_assets() {
    wp_enqueue_style('zerobizo-download', plugins_url('download.css', __FILE__), array(), ZEROBIZO_CORE_VERSION);
}

add_shortcode('zerobizo_download', function ($attributes) {
    $attributes = shortcode_atts(array('layout'=>'card', 'show_node_link'=>'no'), $attributes, 'zerobizo_download');
    $page = $attributes['layout'] === 'page';
    $show_node_link = $attributes['show_node_link'] === 'yes';
    $release = zerobizo_release_get();
    zerobizo_download_assets();
    ob_start();
    ?>
    <div class="zb-download <?php echo $page ? 'zb-download-page' : 'zb-download-card'; ?>">
        <div class="zb-download-main">
            <?php if (zerobizo_logo_url('downloads')) : ?>
                <?php echo wp_kses_post(zerobizo_brand_image('zb-download-logo','downloads')); ?>
            <?php elseif ($page) : ?><img src="<?php echo esc_url(plugins_url('zerobizo-z.png', __FILE__)); ?>" alt="" width="90" height="90"><?php endif; ?>
            <h2><?php echo esc_html(zerobizo_core_text('Zerobizo til Windows','Zerobizo for Windows')); ?></h2>
            <?php if ($release['published']) : ?>
                <span class="zb-download-badge"><?php echo esc_html('Version ' . $release['version']); ?></span>
                <?php if ($release['description']) : ?><p><?php echo esc_html($release['description']); ?></p><?php endif; ?>
                <a class="zb-download-button" href="<?php echo esc_url($release['url']); ?>"><?php echo esc_html(zerobizo_core_text('Hent Windows-installer','Download Windows installer')); ?></a>
            <?php else : ?>
                <p><?php echo esc_html(zerobizo_core_text('Windows-versionen er på vej.','The Windows version is coming soon.')); ?></p>
            <?php endif; ?>
        </div>
        <?php if ($page || $show_node_link) : ?>
            <div class="zb-download-node">
                <p><?php echo esc_html(zerobizo_core_text('Første gang? Zerobizo kræver Node.js 24 eller nyere.','First time? Zerobizo requires Node.js 24 or newer.')); ?></p>
                <?php if ($show_node_link) : ?>
                    <a href="https://nodejs.org/en/download"><?php echo esc_html(zerobizo_core_text('Hent Node.js','Download Node.js')); ?></a>
                <?php endif; ?>
            </div>
        <?php endif; ?>
        <?php if ($release['published'] && $release['changes']) : ?>
            <details><summary><?php echo esc_html(zerobizo_core_text('Nyt i denne version','What’s new')); ?></summary>
                <p><?php echo nl2br(esc_html($release['changes'])); ?></p>
            </details>
        <?php endif; ?>
    </div>
    <?php
    return ob_get_clean();
});
