<?php
defined('ABSPATH') || exit;

function zerobizo_online_pages() {
    $pages = array(
        'catalog' => array(
            'title' => zerobizo_core_text('Varekatalog', 'Product catalogue'),
            'help' => zerobizo_core_text('Vælg varer i Zerobizo til Windows, og udgiv dem til kataloget.', 'Select products in Zerobizo for Windows and publish them to the catalogue.'),
            'content' => '[zerobizo_varekatalog]',
        ),
        'shop' => array(
            'title' => zerobizo_core_text('Webshop', 'Webshop'),
            'help' => zerobizo_core_text('WooCommerce styrer kurv, betaling og webshopordrer.', 'WooCommerce handles the cart, payment and webshop orders.'),
            'template' => 'zerobizo-webshop.php',
        ),
        'booking' => array(
            'title' => zerobizo_core_text('Kalender og reservationer', 'Calendar and reservations'),
            'help' => zerobizo_core_text('Slå online booking til i Windows. Forespørgsler gemmes i WordPress, indtil de hentes i kalenderen.', 'Enable online booking in Windows. Requests are stored in WordPress until the calendar retrieves them.'),
            'content' => '[zerobizo_booking]',
        ),
        'forum' => array(
            'title' => zerobizo_core_text('Forum', 'Forum'),
            'help' => zerobizo_core_text('Udgiv /forum/ og vælg, hvem der må skrive i hver kategori.', 'Publish /forum/ and choose who can write in each category.'),
            'content' => '[zerobizo_forum]',
            'settings' => 'zerobizo-forum',
        ),
        'requests' => array(
            'title' => zerobizo_core_text('Chat og ordresupport', 'Chat and order support'),
            'help' => zerobizo_core_text('Udgiv /chat/ og vælg, om chatten er åben for alle eller kun kunder.', 'Publish /chat/ and choose whether chat is open to everyone or customers only.'),
            'content' => '[zerobizo_chat]',
            'settings' => 'zerobizo-support',
        ),
    );
    if (function_exists('zerobizo_drift_online') && zerobizo_drift_online()) {
        $pages['catalog']['help'] = zerobizo_core_text('Vælg varer fra Zerobizo Online til dit katalog.', 'Choose products from Zerobizo Online for your catalogue.');
        unset($pages['shop']['template']);
        $pages['shop']['content'] = '[zerobizo_shop]';
        $pages['shop']['help'] = zerobizo_core_text('Udgiv denne side for at modtage ordrer med fakturabetaling i Zerobizo Online.', 'Publish this page to accept orders for invoicing in Zerobizo Online.');
        $pages['booking']['help'] = zerobizo_core_text('Opret ressourcer under Reservationer. Se og besvar forespørgsler i kalenderen i Zerobizo Online.', 'Add resources under Reservations. Review and answer requests in the Zerobizo Online calendar.');
        $pages['booking']['manage'] = 'zerobizo-reservations';
    }
    return $pages;
}

function zerobizo_online_page_id($type) {
    $id = (int) get_option('zerobizo_online_page_' . $type, 0);
    if (!$id) {
        return 0;
    }
    $post = get_post($id);
    return $post && $post->post_type === 'page' && $post->post_status !== 'trash' ? (int) $post->ID : 0;
}

function zerobizo_online_pages_render() {
    $create = admin_url('admin-post.php');
    ?>
    <div class="zb-settings-grid">
        <?php foreach (zerobizo_online_pages() as $type => $details) : ?>
            <section id="<?php echo esc_attr('zerobizo-online-' . $type); ?>" class="zb-admin-card">
                <h2><?php echo esc_html($details['title']); ?></h2>
                <p><?php echo esc_html($details['help']); ?></p>
                <?php if (!empty($details['content'])) : ?>
                    <p><code><?php echo esc_html($details['content']); ?></code></p>
                <?php endif; ?>
                <?php
                $id = zerobizo_online_page_id($type);
                $edit = $id ? get_edit_post_link($id, 'raw') : '';
                if ($edit) :
                    ?>
                    <a class="zb-primary" href="<?php echo esc_url($edit); ?>"><?php echo esc_html(zerobizo_core_text('Redigér siden', 'Edit page')); ?></a>
                <?php elseif (empty($details['settings']) && current_user_can('edit_pages')) : ?>
                    <form method="post" action="<?php echo esc_url($create); ?>">
                        <input type="hidden" name="action" value="zerobizo_online_page">
                        <input type="hidden" name="zerobizo_page_kind" value="<?php echo esc_attr($type); ?>">
                        <?php wp_nonce_field('zerobizo_online_page'); ?>
                        <button class="zb-primary" type="submit"><?php echo esc_html(zerobizo_core_text('Opret sidekladde', 'Create page draft')); ?></button>
                    </form>
                <?php endif; ?>
                <?php if (!empty($details['settings'])) : ?>
                    <a class="zb-primary" href="<?php echo esc_url(zerobizo_core_url($details['settings'])); ?>"><?php echo esc_html(zerobizo_core_text('Åbn indstillinger', 'Open settings')); ?></a>
                <?php endif; ?>
                <?php if (!empty($details['manage'])) : ?>
                    <a class="zb-theme-link" href="<?php echo esc_url(zerobizo_core_url($details['manage'])); ?>"><?php echo esc_html(zerobizo_core_text('Åbn reservationer', 'Open reservations')); ?></a>
                <?php endif; ?>
            </section>
        <?php endforeach; ?>
    </div>
    <?php
}

function zerobizo_online_page_create() {
    if (!current_user_can('manage_options') || !current_user_can('edit_pages')) {
        wp_die(esc_html(zerobizo_core_text('Adgang nægtet.', 'Access denied.')), '', array('response' => 403));
    }
    check_admin_referer('zerobizo_online_page');
    $type = sanitize_key(wp_unslash($_POST['zerobizo_page_kind'] ?? ''));
    $details = zerobizo_online_pages()[$type] ?? null;
    if (!$details) {
        wp_die(esc_html(zerobizo_core_text('Ukendt side.', 'Unknown page.')), '', array('response' => 400));
    }
    $id = zerobizo_online_get_or_create_draft($type, $details);
    if (!$id) {
        wp_die(esc_html(zerobizo_core_text('Sidekladden kunne ikke oprettes. Prøv igen om lidt.', 'The page draft could not be created. Try again shortly.')), '', array('response' => 500));
    }
    wp_safe_redirect(get_edit_post_link($id, 'raw') ?: add_query_arg('view', 'online-modules', zerobizo_core_url()));
    exit;
}
add_action('admin_post_zerobizo_online_page', 'zerobizo_online_page_create');

function zerobizo_online_get_or_create_draft($type, $details) {
    $known = zerobizo_online_page_id($type);
    if ($known) {
        return $known;
    }
    $option = 'zerobizo_online_page_' . $type;
    $lock = $option . '_building';
    $held_since = (int) get_option($lock, 0);
    if ($held_since && $held_since < time() - MINUTE_IN_SECONDS) {
        delete_option($lock);
    }
    if (!add_option($lock, time(), '', false)) {
        return zerobizo_online_page_id($type);
    }
    try {
        $known = zerobizo_online_page_id($type);
        if ($known) {
            return $known;
        }
        $id = wp_insert_post(array(
            'post_type' => 'page',
            'post_status' => 'draft',
            'post_title' => $details['title'],
            'post_content' => $details['content'] ?? '',
            'comment_status' => 'closed',
            'ping_status' => 'closed',
        ), true);
        if (is_wp_error($id) || !$id) {
            return 0;
        }
        if (!empty($details['template'])) {
            update_post_meta($id, '_wp_page_template', $details['template']);
        }
        update_option($option, (int) $id, false);
        return (int) $id;
    } finally {
        delete_option($lock);
    }
}
