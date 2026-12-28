<?php
defined('ABSPATH') || exit;

function zerobizo_core_connection_details() {
    if (!current_user_can('manage_options') || zerobizo_drift_mode() !== 'pc') return;
    global $wpdb;
    $table = zerobizo_news_v2_table('auth');
    // The current key and lockout are read from the custom table, including after a rotation.
    // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
    $row = $wpdb->get_row($wpdb->prepare('SELECT id,locked_until FROM %i LIMIT 1',$table));
    $result = '';
    $key = '';

    if (isset($_POST['zerobizo_connection_action'])) {
        check_admin_referer('zerobizo_connection_' . ($row->id ?? ''));
        $action = sanitize_text_field(wp_unslash($_POST['zerobizo_connection_action']));
        if ($action === 'rotate') {
            $key = bin2hex(random_bytes(32));
            $id = bin2hex(random_bytes(16));
            $ok = $wpdb->query('START TRANSACTION') !== false &&
                $wpdb->query($wpdb->prepare('DELETE FROM %i',$table)) !== false &&
                $wpdb->insert($table, array('id' => $id, 'digest' => hash('sha256', $key)));
            if ($ok && $wpdb->query('COMMIT') !== false) {
                delete_option('zerobizo_windows_reported_version');
                delete_option('zerobizo_windows_plugin_update_permission');
                delete_option('zerobizo_desktop_manage_grant');
                $result = zerobizo_core_text('Sikkerhedsnøglen er gemt.', 'Security key saved.');
            } else {
                $wpdb->query('ROLLBACK');
                $key = '';
                $result = zerobizo_core_text('Sikkerhedsnøglen kunne ikke gemmes.', 'The security key could not be saved.');
            }
        } elseif ($action === 'unlock') {
            $ok = $wpdb->query($wpdb->prepare('UPDATE %i SET failures=0,locked_until=0',$table)) !== false;
            $result = $ok ? zerobizo_core_text('Forbindelsen er låst op.', 'Connection unlocked.') :
                zerobizo_core_text('Forbindelsen kunne ikke låses op.', 'The connection could not be unlocked.');
        }
        $row = $wpdb->get_row($wpdb->prepare('SELECT id,locked_until FROM %i LIMIT 1',$table));
    }
    // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

    $fields = array(zerobizo_core_text('Hjemmesidens adresse', 'Website address') => home_url('/'));
    if ($row) {
        $fields[zerobizo_core_text('Forbindelses-ID', 'Connection ID')] = $row->id;
    }
    if ($key) {
        $fields[zerobizo_core_text('Nøglen vises kun nu', 'Key shown only now')] = $key;
    }
    ?>
    <dl class="zb-connection-values">
        <?php foreach ($fields as $label => $value) : ?>
            <dt><?php echo esc_html($label); ?></dt>
            <dd>
                <code><?php echo esc_html($value); ?></code>
                <button class="zb-theme-link" type="button" data-zb-copy
                    data-copied="<?php echo esc_attr(zerobizo_core_text('Kopieret', 'Copied')); ?>">
                    <?php echo esc_html(zerobizo_core_text('Kopiér', 'Copy')); ?>
                </button>
            </dd>
        <?php endforeach; ?>
    </dl>
    <?php if ($result) : ?>
        <p class="zb-message" role="status"><?php echo esc_html($result); ?></p>
    <?php elseif ($row) : ?>
        <p><?php echo esc_html(zerobizo_core_text('En nøgle er allerede gemt.', 'A key is already saved.')); ?></p>
    <?php endif; ?>
    <form method="post">
        <?php wp_nonce_field('zerobizo_connection_' . ($row->id ?? '')); ?>
        <button class="zb-primary" name="zerobizo_connection_action" value="rotate"><?php echo esc_html(zerobizo_core_text('Udsted ny nøgle', 'Issue new key')); ?></button>
        <?php if ($row && $row->locked_until > time()) : ?>
            <button type="submit" class="zb-theme-link" name="zerobizo_connection_action" value="unlock"><?php echo esc_html(zerobizo_core_text('Lås op', 'Unlock')); ?></button>
            <span><?php echo esc_html(zerobizo_core_text('Låst indtil ', 'Locked until ') . wp_date('Y-m-d H:i', (int)$row->locked_until)); ?></span>
        <?php endif; ?>
    </form>
    <?php zerobizo_plugin_update_access_controls($row->id ?? ''); ?>
    <?php zerobizo_desktop_manage_controls($row->id ?? ''); ?>
    <?php
}

function zerobizo_core_connections() {
    if (zerobizo_drift_mode() !== 'pc') return;
    ?>
    <div class="zb-admin-card" id="zerobizo-connection">
        <h2><?php echo esc_html(zerobizo_core_text('Forbindelse til Windows-programmet','Connection to the Windows program')); ?></h2>
        <?php if (function_exists('zerobizo_news_v2_table')) {
            zerobizo_core_connection_details();
            zerobizo_receipts_settings();
        } else { ?>
            <p><?php echo esc_html(zerobizo_core_text('Forbindelsesmodulet er ikke tilgængeligt.', 'The connection module is unavailable.')); ?></p>
        <?php } ?>
        <p><?php echo esc_html(zerobizo_core_text(
            'Mails sendes fra Zerobizo til Windows. Mailkontoen indstilles i programmet.',
            'Email is sent by Zerobizo for Windows. Configure the mail account in the Windows program.'
        )); ?></p>
    </div>
    <?php
}
