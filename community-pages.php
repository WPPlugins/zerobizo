<?php
defined('ABSPATH') || exit;

function zerobizo_community_page_details($kind) {
    $pages = array(
        'forum' => array('title' => 'Forum', 'shortcodes' => array('zerobizo_forum'), 'menu' => 'zerobizo-forum', 'option' => 'zerobizo_forum_page'),
        'chat' => array('title' => 'Chat', 'shortcodes' => array('zerobizo_chat', 'zerobizo_support'), 'menu' => 'zerobizo-support', 'option' => 'zerobizo_support_page'),
    );
    return $pages[$kind] ?? null;
}

function zerobizo_community_page_matches($post, $kind, $details) {
    if (!$post || $post->post_type !== 'page' || $post->post_password !== '' ||
        ($kind !== '' && ($post->post_name !== $kind || $post->post_parent))) {
        return false;
    }
    foreach ($details['shortcodes'] as $shortcode) {
        if (has_shortcode($post->post_content, $shortcode)) {
            return true;
        }
    }
    return false;
}

function zerobizo_community_publish_page($kind) {
    $details = zerobizo_community_page_details($kind);
    if (!$details || !current_user_can('manage_options') || !current_user_can('publish_pages')) {
        return new WP_Error('forbidden');
    }
    return zerobizo_create_feature_page($kind, $details, get_current_user_id());
}

function zerobizo_create_feature_page($slug, $details, $author) {
    $lock = 'zerobizo_community_publishing_' . $slug;
    $held = get_option($lock);
    if (is_string($held) && (int) $held < time() - MINUTE_IN_SECONDS) {
        delete_option($lock);
    }
    $token = time() . ':' . wp_generate_uuid4();
    if (!add_option($lock, $token, '', false)) {
        return new WP_Error('busy');
    }

    try {
        $post = get_page_by_path($slug, OBJECT, array('page', 'post', 'attachment'));
        if ($post) {
            if (!zerobizo_community_page_matches($post, $slug, $details) || !in_array($post->post_status, array('draft', 'publish'), true)) {
                return new WP_Error('conflict');
            }
            if ($post->post_status === 'draft' && !user_can($author, 'edit_post', $post->ID)) {
                return new WP_Error('forbidden');
            }
            $id = $post->post_status === 'publish' ? $post->ID : wp_update_post(array('ID' => $post->ID, 'post_status' => 'publish'), true);
        } else {
            if (wp_unique_post_slug($slug, 0, 'publish', 'page', 0) !== $slug) {
                return new WP_Error('conflict');
            }
            $id = wp_insert_post(array(
                'post_type' => 'page',
                'post_author' => $author,
                'post_status' => 'publish',
                'post_title' => $details['title'],
                'post_name' => $slug,
                'post_content' => '[' . $details['shortcodes'][0] . ']',
                'comment_status' => 'closed',
                'ping_status' => 'closed',
            ), true);
        }
        if (is_wp_error($id) || !$id) {
            return new WP_Error('failed');
        }
        $published = get_post($id);
        if (!zerobizo_community_page_matches($published, $slug, $details) || $published->post_status !== 'publish') {
            // A concurrent page edit or a permalink filter may change the requested slug.
            if (!$post || $post->post_status === 'draft') {
                wp_update_post(array('ID' => $id, 'post_status' => 'draft'));
            }
            return new WP_Error('conflict');
        }
        zerobizo_set_feature_page($details['option'], (int) $id);
        return (int) $id;
    } finally {
        if (get_option($lock) === $token) {
            delete_option($lock);
        }
    }
}

function zerobizo_set_feature_page($option, $id) {
    $previous = (int) get_option($option, 0);
    if ($option === 'zerobizo_support_page') {
        add_option('zerobizo_support_mode', zerobizo_support_mode(), '', false);
        if ($previous && $previous !== $id) {
            update_option('zerobizo_support_previous_page', $previous, false);
        }
    }
    if ($option === 'zerobizo_desktop_page_shop' && $previous && $previous !== $id) {
        update_option('zerobizo_desktop_previous_shop', $previous, false);
    }
    if (in_array($option, array('zerobizo_desktop_page_newsletter', 'zerobizo_desktop_page_downloads'), true) && $id) {
        update_post_meta($id, '_zerobizo_managed_shortcode_page', $option);
    }
    update_option($option, $id, false);
}

function zerobizo_community_publish_action() {
    if (!current_user_can('manage_options') || !current_user_can('publish_pages')) {
        wp_die(esc_html(zerobizo_core_text('Adgang nægtet.', 'Access denied.')), '', array('response' => 403));
    }
    check_admin_referer('zerobizo_publish_community_page');
    $kind = isset($_POST['zerobizo_community_kind']) && is_string($_POST['zerobizo_community_kind'])
        ? sanitize_key(wp_unslash($_POST['zerobizo_community_kind'])) : '';
    $details = zerobizo_community_page_details($kind);
    if (!$details) {
        wp_die(esc_html(zerobizo_core_text('Ukendt side.', 'Unknown page.')), '', array('response' => 400));
    }
    $result = zerobizo_community_publish_page($kind);
    $status = is_wp_error($result) ? $result->get_error_code() : 'published';
    wp_safe_redirect(add_query_arg('zerobizo_community_status', $status, zerobizo_core_url($details['menu'])), 303);
    exit;
}
add_action('admin_post_zerobizo_community_publish', 'zerobizo_community_publish_action');

function zerobizo_community_page_button($kind) {
    $details = zerobizo_community_page_details($kind);
    if (!$details || !current_user_can('manage_options') || !current_user_can('publish_pages')) {
        return;
    }
    // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display-only result from the publish action.
    $status = isset($_GET['zerobizo_community_status']) && is_string($_GET['zerobizo_community_status']) ? sanitize_key(wp_unslash($_GET['zerobizo_community_status'])) : '';
    $selected_id = (int) get_option($details['option'], 0);
    $selected = $selected_id ? get_post($selected_id) : null;
    $canonical = zerobizo_community_page_matches($selected, $kind, $details) && $selected->post_status === 'publish';
    $messages = array(
        'published' => zerobizo_core_text('Siden er udgivet og tilknyttet.', 'The page is published and connected.'),
        'conflict' => zerobizo_core_text('Adressen er allerede i brug. Vælg en anden udgivet side med kortkoden nedenfor.', 'The address is already in use. Choose another published page with the shortcode below.'),
        'forbidden' => zerobizo_core_text('Du har ikke tilladelse til at udgive siden.', 'You do not have permission to publish the page.'),
        'busy' => zerobizo_core_text('Siden er ved at blive oprettet. Prøv igen om lidt.', 'The page is being created. Try again shortly.'),
        'failed' => zerobizo_core_text('Siden kunne ikke udgives. Prøv igen.', 'The page could not be published. Try again.'),
    );
    if (isset($messages[$status])) {
        printf('<div class="notice %1$s"><p>%2$s</p></div>', esc_attr($status === 'published' ? 'notice-success' : 'notice-error'), esc_html($messages[$status]));
    }
    if ($canonical) {
        return;
    }
    $path = '/' . $kind . '/';
    ?>
    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
        <input type="hidden" name="action" value="zerobizo_community_publish">
        <input type="hidden" name="zerobizo_community_kind" value="<?php echo esc_attr($kind); ?>">
        <?php wp_nonce_field('zerobizo_publish_community_page'); ?>
        <p><button class="button button-primary" type="submit"><?php echo esc_html(zerobizo_core_text('Udgiv og tilknyt', 'Publish and connect') . ' ' . $path); ?></button></p>
        <?php if (!get_option('permalink_structure')) : ?>
            <p><?php echo esc_html(zerobizo_core_text('Slå pæne permalinks til i WordPress for at bruge denne adresse. Siden virker også med din nuværende linkstruktur.', 'Enable pretty permalinks in WordPress to use this address. The page also works with your current permalink structure.')); ?></p>
        <?php endif; ?>
    </form>
    <?php
}
