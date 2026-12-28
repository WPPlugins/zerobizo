<?php
/** Shared by Zerobizo and Zerobizo Online. The site has one persistent data owner. */
defined('ABSPATH') || exit;
if (function_exists('zerobizo_drift_mode')) {
    return;
}

if (!function_exists('zerobizo_drift_mode')) {
    function zerobizo_drift_mode() {
        $mode = get_option('zerobizo_drift', false);
        if (false === $mode) {
            zerobizo_drift_init();
            $mode = get_option('zerobizo_drift', false);
        }
        if (!in_array($mode, array('pc', 'online', 'new'), true)) {
            return 'unavailable';
        }
        return 'new' === $mode ? '' : $mode;
    }

    function zerobizo_drift_pc() {
        return in_array(zerobizo_drift_mode(), array('', 'pc'), true);
    }

    function zerobizo_drift_online() {
        // Never expose a stale Windows snapshot when data ownership is unclear.
        return !zerobizo_drift_pc();
    }

    function zerobizo_drift_compatible() {
        return !defined('ZEROBIZO_CORE_VERSION') || version_compare(ZEROBIZO_CORE_VERSION, '0.9.95.23', '>=');
    }

    function zerobizo_drift_ready() {
        return 'online' === zerobizo_drift_mode() && zerobizo_drift_compatible() &&
            function_exists('zerobizo_online_installed') && zerobizo_online_installed();
    }

    function zerobizo_drift_has_connection() {
        global $wpdb;
        $table = $wpdb->prefix . 'zb_news_v2_auth';
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read the existing pairing once, before the optional newsletter schema loads.
        $found = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table)));
        if (!$found || $wpdb->last_error) {
            return $wpdb->last_error ? true : false;
        }
        $paired = $wpdb->get_var($wpdb->prepare('SELECT 1 FROM %i LIMIT 1', $table));
        return $paired || $wpdb->last_error;
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
    }

    // The management plugin also needs to recognise an existing ledger when 1b is inactive.
    function zerobizo_drift_ledger_state() {
        global $wpdb;
        $table = $wpdb->prefix . 'zerobizo_online_records';
        $schema = get_option('zerobizo_online_schema', false);
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Only inspect ownership at first setup or after a missing mode option.
        $found = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table)));
        if ($wpdb->last_error || (!$found && false !== $schema)) {
            return 'unavailable';
        }
        if (!$found) {
            return 'absent';
        }
        $lock = $wpdb->get_var($wpdb->prepare("SELECT id FROM %i WHERE kind='lock' AND token='journal' LIMIT 1", $table));
        if (!$lock || $wpdb->last_error) {
            return 'unavailable';
        }
        $data = $wpdb->get_var($wpdb->prepare("SELECT 1 FROM %i WHERE kind <> 'lock' LIMIT 1", $table));
        if ($wpdb->last_error) {
            return 'unavailable';
        }
        return $data ? 'populated' : 'empty';
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
    }

    function zerobizo_drift_init() {
        if (false !== get_option('zerobizo_drift', false)) {
            return;
        }
        $ledger = zerobizo_drift_ledger_state();
        if ('unavailable' === $ledger) {
            // Do not persist a guess following a failed read or a partial restore.
            return;
        }
        if ('populated' === $ledger) {
            if (!zerobizo_drift_has_connection()) {
                add_option('zerobizo_drift', 'online', '', true);
            }
            return;
        }
        // Keep a fresh install distinct from an upgrade even after the first language choice.
        $legacy = get_option('zerobizo_language') || get_option('zerobizo_terms_seen_at') ||
            get_option('zerobizo_windows_reported_version') || get_option('zerobizo_desktop_manage_grant') ||
            get_option('zerobizo_windows_plugin_update_permission') || zerobizo_drift_has_connection();
        add_option('zerobizo_drift', $legacy ? 'pc' : 'new', '', true);
    }
    add_action('plugins_loaded', 'zerobizo_drift_init', -1);

    function zerobizo_drift_choose($mode) {
        global $wpdb;
        if (!current_user_can('manage_options') || !in_array($mode, array('pc','online'), true)) {
            return false;
        }
        zerobizo_drift_init();
        if ('' !== zerobizo_drift_mode() || !in_array(zerobizo_drift_ledger_state(), array('absent', 'empty'), true)) {
            return false;
        }
        if ('online' === $mode && (!zerobizo_drift_compatible() || !function_exists('zerobizo_online_installed')
            || !zerobizo_online_installed() || zerobizo_drift_has_connection())) {
            return false;
        }
        // Only one administrator can claim an unconfigured site, even from two simultaneous tabs.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomic compare and set. Both option caches invalidated below.
        $saved = $wpdb->update($wpdb->options, array('option_value'=>$mode), array('option_name'=>'zerobizo_drift','option_value'=>'new'));
        wp_cache_delete('alloptions', 'options');
        wp_cache_delete('zerobizo_drift', 'options');
        return 1 === $saved;
    }

    function zerobizo_drift_submit() {
        check_admin_referer('zerobizo_drift_choose');
        $mode = sanitize_key(wp_unslash($_POST['mode'] ?? ''));
        if (!zerobizo_drift_choose($mode)) {
            wp_die('Valget kunne ikke gemmes. Kontrollér de aktive plugins, og genindlæs siden.', '', array('response'=>409,'back_link'=>true));
        }
        $slug = 'pc' === $mode && defined('ZEROBIZO_CORE_VERSION') ? 'zerobizo' : 'zerobizo-online';
        wp_safe_redirect(add_query_arg('page', $slug, admin_url('admin.php')));
        exit;
    }
    add_action('admin_post_zerobizo_drift_choose', 'zerobizo_drift_submit');

    function zerobizo_drift_panel() {
        if (!current_user_can('manage_options')) {
            return;
        }
        $mode = zerobizo_drift_mode();
        $english = 'en' === get_option('zerobizo_language');
        ?>
        <section class="zb-admin-card zbo-card">
        <?php if ('' === $mode) : ?>
            <h2><?php echo esc_html($english ? 'Where do you want to run Zerobizo?' : 'Hvor skal Zerobizo køre?'); ?></h2>
            <p><?php echo esc_html($english ? 'Choose once for this site. No data will be moved.' : 'Vælg én gang for denne hjemmeside. Valget flytter ingen data.'); ?></p>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                <input type="hidden" name="action" value="zerobizo_drift_choose">
                <?php wp_nonce_field('zerobizo_drift_choose'); ?>
                <p><strong><?php echo esc_html($english ? '1a · Windows (recommended) or 1c · Mac (alpha)' : '1a · Windows (anbefalet) eller 1c · Mac (alfa)'); ?></strong><br>
                <?php echo esc_html($english ? 'Keep operating data on your computer. WordPress is optional.' : 'Driftsdata ligger på din egen computer. WordPress kan tilkobles.'); ?></p>
                <button class="button button-primary" name="mode" value="pc"><?php echo esc_html($english ? 'Choose local operation' : 'Vælg lokal drift'); ?></button>
                <p><strong>1b · Online WordPress (alfa)</strong><br>
                <?php echo esc_html($english ? 'Data on your web host. Invoices only. Test with fictitious data.' : 'Data på dit webhotel. Kun faktura. Brug fiktive data under afprøvningen.'); ?></p>
                <?php if (zerobizo_drift_compatible() && function_exists('zerobizo_online_installed') && zerobizo_online_installed()) : ?>
                    <button class="button" name="mode" value="online"><?php echo esc_html($english ? 'Choose WordPress' : 'Vælg WordPress'); ?></button>
                <?php else : ?>
                    <p><?php echo esc_html($english ? 'Activate 1b and update the management plugin if installed to enable this choice.' : 'Aktivér 1b, og opdatér plugin 2, hvis det er installeret, for at vælge onlinedrift.'); ?></p>
                <?php endif; ?>
            </form>
        <?php elseif ('pc' === $mode) : ?>
            <strong><?php echo esc_html($english ? '1a · Windows or 1c · Mac (alpha)' : '1a · Windows eller 1c · Mac (alfa)'); ?></strong>
            <p><?php echo esc_html($english ? 'Your computer manages the data. Online is inactive.' : 'Din computer styrer driften. Online er inaktiv.'); ?></p>
        <?php elseif (zerobizo_drift_ready()) : ?>
            <strong>1b · Online WordPress (alfa)</strong>
            <p><?php echo esc_html($english ? 'PC synchronization is off.' : 'Pc-synkronisering er slået fra.'); ?></p>
            <a class="button" href="<?php echo esc_url(zerobizo_online_url('kasse')); ?>"><?php echo esc_html($english ? 'Open checkout' : 'Åbn kassen'); ?></a>
        <?php else : ?>
            <strong><?php echo esc_html($english ? 'Online unavailable. Check your plugins. PC synchronization remains off.' : 'Online er utilgængelig. Kontrollér dine plugins. Pc-synkronisering er fortsat slået fra.'); ?></strong>
        <?php endif; ?>
        </section>
        <?php
    }
}
