<?php
defined('ABSPATH') || exit;

function zerobizo_forum_kinds() {
    return array_map(static function ($category) {
        return $category['label'];
    }, zerobizo_forum_categories());
}

function zerobizo_forum_register_types() {
    $capabilities = array_fill_keys(array(
        'edit_post', 'read_post', 'delete_post', 'edit_posts', 'edit_others_posts', 'delete_posts',
        'publish_posts', 'read_private_posts', 'delete_private_posts', 'delete_published_posts',
        'delete_others_posts', 'edit_private_posts', 'edit_published_posts', 'create_posts',
    ), 'manage_options');
    $base = array(
        'public' => false, 'publicly_queryable' => false, 'exclude_from_search' => true,
        'show_ui' => true, 'show_in_menu' => false, 'show_in_rest' => false,
        'rewrite' => false, 'query_var' => false, 'supports' => array('title', 'editor'),
        'capabilities' => $capabilities, 'map_meta_cap' => false,
    );
    register_post_type('zb_forum_topic', array('labels' => array(
        'name' => zerobizo_core_text('Forumemner', 'Forum topics'),
        'singular_name' => zerobizo_core_text('Forumemne', 'Forum topic'),
    )) + $base);
    register_post_type('zb_forum_reply', array('labels' => array(
        'name' => zerobizo_core_text('Forumsvar', 'Forum replies'),
        'singular_name' => zerobizo_core_text('Forumsvar', 'Forum reply'),
    )) + $base);
    register_taxonomy('zb_forum_category', 'zb_forum_topic', array(
        'public' => false, 'show_ui' => false, 'show_in_rest' => false,
        'show_in_quick_edit' => false, 'query_var' => false, 'rewrite' => false,
    ));
}
add_action('init', 'zerobizo_forum_register_types');

function zerobizo_forum_index_category($post_id, $category) {
    $category = sanitize_key((string) $category);
    if ($category === '') {
        $category = 'unclassified';
    }
    $term = get_term_by('slug', $category, 'zb_forum_category');
    if ($term) {
        return wp_set_object_terms($post_id, (int) $term->term_id, 'zb_forum_category');
    }
    // The internal term slug is the stable category ID. Display labels are editable separately.
    return wp_set_object_terms($post_id, $category, 'zb_forum_category');
}

function zerobizo_forum_sync_category_meta($meta_id, $post_id, $key, $value) {
    if ($key === 'zb_forum_kind' && is_string($value) && get_post_type($post_id) === 'zb_forum_topic') {
        if (is_wp_error(zerobizo_forum_index_category($post_id, $value))) {
            delete_option('zerobizo_forum_category_index_ready');
        }
    }
}
add_action('added_post_meta', 'zerobizo_forum_sync_category_meta', 10, 4);
add_action('updated_post_meta', 'zerobizo_forum_sync_category_meta', 10, 4);

function zerobizo_forum_migrate_category_index() {
    if (get_option('zerobizo_forum_category_index_ready')) return;

    $topics = get_posts(array(
        'post_type' => 'zb_forum_topic', 'post_status' => array('publish', 'pending', 'draft', 'future', 'private', 'trash'),
        'orderby' => 'ID', 'order' => 'ASC', 'fields' => 'ids', 'posts_per_page' => 100,
        // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query -- Select unindexed topics in bounded upgrade batches.
        'tax_query' => array(array('taxonomy' => 'zb_forum_category', 'operator' => 'NOT EXISTS')),
    ));
    update_meta_cache('post', $topics);
    foreach ($topics as $post_id) {
        $category = get_post_meta($post_id, 'zb_forum_kind', true);
        if (is_wp_error(zerobizo_forum_index_category($post_id, $category))) return;
    }
    if (count($topics) < 100) {
        update_option('zerobizo_forum_category_index_ready', 1, false);
    } elseif (!wp_next_scheduled('zerobizo_forum_category_index')) {
        wp_schedule_single_event(time() + MINUTE_IN_SECONDS, 'zerobizo_forum_category_index');
    }
}
add_action('admin_init', 'zerobizo_forum_migrate_category_index');
add_action('zerobizo_forum_category_index', 'zerobizo_forum_migrate_category_index');

function zerobizo_forum_published_page($id) {
    $page = $id ? get_post($id) : null;
    return $page && $page->post_type === 'page' && $page->post_status === 'publish' &&
        $page->post_password === '' && has_shortcode($page->post_content, 'zerobizo_forum') ? $page : null;
}

function zerobizo_forum_page() {
    return zerobizo_forum_published_page((int) get_option('zerobizo_forum_page', 0));
}

function zerobizo_forum_admin_url() {
    return zerobizo_core_url('zerobizo-forum');
}

add_action('admin_menu', function () {
    add_submenu_page(
        'zerobizo', 'Forum', 'Forum', 'manage_options', 'zerobizo-forum', 'zerobizo_forum_admin'
    );
}, 20);

function zerobizo_forum_settings() {
    if (!current_user_can('manage_options')) {
        wp_die(esc_html(zerobizo_core_text('Adgang nægtet.', 'Access denied.')), '', array('response' => 403));
    }
    check_admin_referer('zerobizo_forum_settings');
    $raw = isset($_POST['forum_page']) && is_string($_POST['forum_page'])
        ? sanitize_text_field(wp_unslash($_POST['forum_page'])) : '';
    $notice = 'invalid';
    if ($raw === '0') {
        delete_option('zerobizo_forum_page');
        $notice = 'saved';
    } elseif (ctype_digit($raw) && zerobizo_forum_published_page((int) $raw)) {
        update_option('zerobizo_forum_page', (int) $raw, false);
        $notice = 'saved';
    }
    wp_safe_redirect(add_query_arg('forum_notice', $notice, zerobizo_forum_admin_url()), 303);
    exit;
}
add_action('admin_post_zerobizo_forum_settings', 'zerobizo_forum_settings');

function zerobizo_forum_admin() {
    if (!current_user_can('manage_options')) return;
    // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display-only result of the settings form.
    $notice = isset($_GET['forum_notice']) && is_string($_GET['forum_notice']) ? sanitize_key(wp_unslash($_GET['forum_notice'])) : '';
    $page = zerobizo_forum_page();
    $topic = admin_url('edit.php?post_type=zb_forum_topic');
    $replies = admin_url('edit.php?post_type=zb_forum_reply');
    $topics_pending = wp_count_posts('zb_forum_topic');
    $replies_pending = wp_count_posts('zb_forum_reply');
    ?>
    <div class="wrap">
        <h1>Forum</h1>
        <?php if ($notice === 'saved') : ?>
            <div class="notice notice-success"><p><?php echo esc_html(zerobizo_core_text('Forumindstillinger gemt.', 'Forum settings saved.')); ?></p></div>
        <?php elseif ($notice === 'invalid') : ?>
            <div class="notice notice-error"><p><?php echo esc_html(zerobizo_core_text('Vælg en udgivet, offentlig side med kortkoden.', 'Choose a published public page with the shortcode.')); ?></p></div>
        <?php endif; ?>
        <p><?php echo esc_html(zerobizo_core_text(
            'Opret og udgiv en WordPress-side med denne kortkode. Vælg derefter siden her for at åbne forummet.',
            'Create and publish a WordPress page with this shortcode. Then select the page here to open the forum.'
        )); ?> <code>[zerobizo_forum]</code></p>
        <form action="<?php echo esc_url(admin_url('admin-post.php')); ?>" method="post">
            <?php wp_nonce_field('zerobizo_forum_settings'); ?>
            <input type="hidden" name="action" value="zerobizo_forum_settings">
            <label for="zerobizo-forum-page"><?php echo esc_html(zerobizo_core_text('Offentlig forumside', 'Public forum page')); ?></label>
            <?php echo wp_kses(wp_dropdown_pages(array(
                'name' => 'forum_page', 'id' => 'zerobizo-forum-page',
                'show_option_none' => esc_html(zerobizo_core_text('Forum lukket', 'Forum closed')), 'option_none_value' => '0',
                'selected' => $page ? (int) $page->ID : 0, 'echo' => false,
            )), array(
                'select' => array('id' => true, 'name' => true, 'class' => true),
                'option' => array('value' => true, 'selected' => true, 'class' => true),
            )); ?>
            <?php submit_button(zerobizo_core_text('Gem', 'Save')); ?>
        </form>
        <?php if ($page) : ?>
            <p><a href="<?php echo esc_url(get_permalink($page)); ?>"><?php echo esc_html(zerobizo_core_text('Åbn forummet', 'Open forum')); ?></a></p>
        <?php endif; ?>
        <?php if (function_exists('zerobizo_community_page_button')) zerobizo_community_page_button('forum'); ?>
        <?php zerobizo_forum_render_categories(); ?>
        <h2><?php echo esc_html(zerobizo_core_text('Moderation', 'Moderation')); ?></h2>
        <p><?php echo esc_html(zerobizo_core_text(
            'Åbn et emne eller svar, gennemgå teksten, og vælg Udgiv, når det må vises i forummet.',
            'Open a topic or reply, review its text, and choose Publish when it can appear in the forum.'
        )); ?></p>
        <p>
            <a class="button" href="<?php echo esc_url($topic); ?>"><?php echo esc_html(zerobizo_core_text('Forumemner', 'Forum topics')); ?></a>
            <a class="button" href="<?php echo esc_url(add_query_arg('post_status', 'pending', $topic)); ?>">
                <?php echo esc_html(zerobizo_core_text('Emner til godkendelse', 'Topics to approve') . ' · ' . number_format_i18n((int) ($topics_pending->pending ?? 0))); ?>
            </a>
            <a class="button" href="<?php echo esc_url($replies); ?>"><?php echo esc_html(zerobizo_core_text('Forumsvar', 'Forum replies')); ?></a>
            <a class="button" href="<?php echo esc_url(add_query_arg('post_status', 'pending', $replies)); ?>">
                <?php echo esc_html(zerobizo_core_text('Svar til godkendelse', 'Replies to approve') . ' · ' . number_format_i18n((int) ($replies_pending->pending ?? 0))); ?>
            </a>
        </p>
    </div>
    <?php
}

function zerobizo_forum_status() {
    $page = zerobizo_forum_page();
    $response = rest_ensure_response(array(
        'enabled' => (bool) $page,
        'url' => $page ? esc_url_raw(get_permalink($page)) : '',
        'manageUrl' => esc_url_raw(zerobizo_forum_admin_url()),
    ));
    $response->header('Cache-Control', 'no-store');
    return $response;
}
add_action('rest_api_init', function () {
    register_rest_route('zerobizo/v2', '/forum-status', array(
        'methods' => WP_REST_Server::READABLE,
        'callback' => 'zerobizo_forum_status',
        'permission_callback' => 'zerobizo_news_v2_permission',
    ));
});

function zerobizo_forum_public_topic($id) {
    $topic = $id ? get_post($id) : null;
    return $topic && $topic->post_type === 'zb_forum_topic' && $topic->post_status === 'publish' &&
        $topic->post_password === '' ? $topic : null;
}

function zerobizo_forum_topic_category($topic) {
    return sanitize_key((string) get_post_meta($topic->ID, 'zb_forum_kind', true));
}

function zerobizo_forum_actor($user) {
    if ($user) return wp_hash('zerobizo-forum:user:' . (int) $user, 'nonce');
    // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Validate the socket address as an IP before use.
    $address = isset($_SERVER['REMOTE_ADDR']) && is_string($_SERVER['REMOTE_ADDR']) ? wp_unslash($_SERVER['REMOTE_ADDR']) : '';
    $packed = filter_var($address, FILTER_VALIDATE_IP) ? bin2hex(inet_pton($address)) : 'unknown';
    return wp_hash('zerobizo-forum:guest:' . $packed, 'nonce');
}

function zerobizo_forum_nonce_action($user) {
    return $user ? 'zerobizo_forum_submit' : 'zerobizo_forum_submit_' . zerobizo_forum_actor(0);
}

function zerobizo_forum_result($status, $user) {
    $result = $status . '.' . (time() + 3 * MINUTE_IN_SECONDS);
    return $result . '.' . wp_create_nonce('zerobizo-forum-result:' . $result . ':' . zerobizo_forum_actor($user));
}

function zerobizo_forum_result_status($token, $user) {
    if (!preg_match('/\A([a-z]{3,12})\.([0-9]{1,12})\.([a-zA-Z0-9]{10})\z/', $token, $parts) || time() > (int) $parts[2]) return '';
    $action = 'zerobizo-forum-result:' . $parts[1] . '.' . $parts[2] . ':' . zerobizo_forum_actor($user);
    return wp_verify_nonce($parts[3], $action) ? $parts[1] : '';
}

function zerobizo_forum_submission($user, $parent, $kind, $title, $message) {
    $topic = zerobizo_forum_public_topic($parent);
    if ($parent && !$topic) return 'closed';
    if ($topic) $kind = zerobizo_forum_topic_category($topic);
    if ($message === '' || strlen($message) > 16000 ||
        (!$topic && ($title === '' || strlen($title) > 560 || !array_key_exists($kind, zerobizo_forum_kinds())))) {
        return 'invalid';
    }
    if (!zerobizo_forum_can_post($kind, $user)) return 'forbidden';
    if (preg_match('/\b[^\s<>@]+@[^\s<>@]+\.[^\s<>@]+\b/u', $title . ' ' . $message)) {
        return 'privacy';
    }
    $throttle = 'zb_forum_submit_' . zerobizo_forum_actor($user);
    if (get_transient($throttle)) return 'wait';
    set_transient($throttle, 1, $user ? 25 : MINUTE_IN_SECONDS);
    $id = wp_insert_post(wp_slash(array(
        'post_type' => $topic ? 'zb_forum_reply' : 'zb_forum_topic',
        'post_status' => 'pending',
        'post_author' => $user,
        'post_parent' => $topic ? $topic->ID : 0,
        'post_title' => $topic ? zerobizo_core_text('Svar til ', 'Reply to ') . $topic->post_title : $title,
        'post_content' => $message,
        'comment_status' => 'closed', 'ping_status' => 'closed',
        'meta_input' => $topic ? array() : array('zb_forum_kind' => $kind),
    )), true);
    if (is_wp_error($id) || !$id) {
        delete_transient($throttle);
        return 'invalid';
    }
    return 'pending';
}

function zerobizo_forum_submit() {
    $page = zerobizo_forum_page();
    if (!$page) {
        wp_die(esc_html(zerobizo_core_text('Forummet er lukket.', 'The forum is closed.')), '', array('response' => 404));
    }
    $user = get_current_user_id();
    check_admin_referer(zerobizo_forum_nonce_action($user));
    $raw_parent = isset($_POST['forum_topic']) && is_string($_POST['forum_topic']) ? sanitize_text_field(wp_unslash($_POST['forum_topic'])) : '';
    $parent = ctype_digit($raw_parent) ? (int) $raw_parent : 0;
    $kind = isset($_POST['forum_kind']) && is_string($_POST['forum_kind']) ? sanitize_key(wp_unslash($_POST['forum_kind'])) : '';
    $title = isset($_POST['forum_title']) && is_string($_POST['forum_title']) ? sanitize_text_field(wp_unslash($_POST['forum_title'])) : '';
    $message = isset($_POST['forum_message']) && is_string($_POST['forum_message']) ? sanitize_textarea_field(wp_unslash($_POST['forum_message'])) : '';
    // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Only check for presence without using the input value.
    $trap_used = isset($_POST['forum_website']) && $_POST['forum_website'] !== '';
    $status = $trap_used || !ctype_digit($raw_parent) ? 'invalid' : zerobizo_forum_submission($user, $parent, $kind, $title, $message);
    $url = get_permalink($page);
    if ($parent) {
        $url = add_query_arg('zerobizo_topic', $parent, $url);
    } elseif (array_key_exists($kind, zerobizo_forum_kinds())) {
        $url = add_query_arg('zerobizo_forum_category', $kind, $url);
    }
    wp_safe_redirect(add_query_arg('forum_result', zerobizo_forum_result($status, $user), $url), 303);
    exit;
}
add_action('admin_post_zerobizo_forum_submit', 'zerobizo_forum_submit');
add_action('admin_post_nopriv_zerobizo_forum_submit', 'zerobizo_forum_submit');

function zerobizo_forum_form($url, $topic, $categories, $allowed, $active, $user, $id) {
    $current = $categories[$active] ?? null;
    if (!$allowed) {
        ?>
        <div class="zb-forum-access" id="<?php echo esc_attr($id); ?>">
            <?php if (!empty($current['archived']) || ($topic && !$current)) : ?>
                <p><?php echo esc_html(zerobizo_core_text('Du kan læse tidligere indlæg her. Nye indlæg er lukket.', 'Previous posts are available to read. New posts are closed.')); ?></p>
            <?php elseif (!$user && $categories) : ?>
                <p><?php echo esc_html(zerobizo_core_text('Log ind for at skrive, hvis din konto har adgang til kategorien.', 'Log in to post if your account has access to the category.')); ?></p>
                <a class="zb-forum-secondary" href="<?php echo esc_url(wp_login_url($url)); ?>"><?php echo esc_html(zerobizo_core_text('Log ind', 'Log in')); ?></a>
                <?php if (get_option('users_can_register')) : ?>
                    <a href="<?php echo esc_url(wp_registration_url()); ?>"><?php echo esc_html(zerobizo_core_text('Opret konto', 'Create an account')); ?></a>
                <?php endif; ?>
            <?php else : ?>
                <p><?php echo esc_html(zerobizo_core_text('Du kan læse indlæggene her. Din konto har ikke adgang til at skrive.', 'You can read the posts here. Your account does not have permission to post.')); ?></p>
            <?php endif; ?>
        </div>
        <?php
        return;
    }
    ?>
    <form class="zb-forum-form" id="<?php echo esc_attr($id); ?>" method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
        <header>
            <h2><?php echo esc_html($topic ? zerobizo_core_text('Skriv et svar', 'Write a reply') : zerobizo_core_text('Opret et emne', 'Create a topic')); ?></h2>
            <?php if ($current) : ?><p class="zb-forum-note"><?php echo esc_html($current['label']); ?></p><?php endif; ?>
        </header>
        <?php wp_nonce_field(zerobizo_forum_nonce_action($user)); ?>
        <input type="hidden" name="action" value="zerobizo_forum_submit">
        <input type="hidden" name="forum_topic" value="<?php echo esc_attr($topic ? $topic->ID : 0); ?>">
        <div class="zb-forum-trap" aria-hidden="true"><label><?php echo esc_html(zerobizo_core_text('Hjemmeside', 'Website')); ?><input name="forum_website" type="text" autocomplete="off" tabindex="-1"></label></div>
        <?php if (!$topic) : ?>
            <div class="zb-forum-fields<?php echo $current ? ' zb-forum-fields-single' : ''; ?>">
                <?php if ($current) : ?>
                    <input type="hidden" name="forum_kind" value="<?php echo esc_attr($active); ?>">
                <?php else : ?>
                    <label><?php echo esc_html(zerobizo_core_text('Kategori', 'Category')); ?>
                        <select name="forum_kind" required>
                            <?php foreach ($allowed as $key => $category) : ?>
                                <option value="<?php echo esc_attr($key); ?>"><?php echo esc_html($category['label']); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </label>
                <?php endif; ?>
                <label><?php echo esc_html(zerobizo_core_text('Emne', 'Topic')); ?><input name="forum_title" maxlength="140" required></label>
            </div>
        <?php endif; ?>
        <label><?php echo esc_html(zerobizo_core_text('Besked', 'Message')); ?><textarea name="forum_message" rows="5" maxlength="4000" required></textarea></label>
        <p class="zb-forum-note"><?php echo esc_html(zerobizo_core_text(
            'Indlæg gennemgås inden udgivelse. Undlad personoplysninger, ordrenumre og adgangskoder.',
            'Posts are reviewed before publication. Leave out personal information, order numbers and passwords.'
        )); ?></p>
        <button type="submit"><?php echo esc_html(zerobizo_core_text('Send til godkendelse', 'Submit for approval')); ?></button>
    </form>
    <?php
}

function zerobizo_forum_category_links($url, $categories, $active) {
    ?>
    <nav class="zb-forum-categories" aria-label="<?php echo esc_attr(zerobizo_core_text('Forumkategorier', 'Forum categories')); ?>">
        <div class="zb-forum-category-head">
            <h2><?php echo esc_html(zerobizo_core_text('Kategorier', 'Categories')); ?></h2>
            <a href="<?php echo esc_url($url); ?>"<?php if ($active === '') echo ' aria-current="page"'; ?>><?php echo esc_html(zerobizo_core_text('Alle emner', 'All topics')); ?></a>
        </div>
        <ul>
            <?php foreach ($categories as $key => $category) : ?>
                <li>
                    <a href="<?php echo esc_url(add_query_arg('zerobizo_forum_category', $key, $url)); ?>"<?php if ($active === $key) echo ' aria-current="page"'; ?>>
                        <strong><?php echo esc_html($category['label']); ?></strong>
                        <?php if (!empty($category['description'])) : ?><span><?php echo esc_html($category['description']); ?></span><?php endif; ?>
                        <?php if (!empty($category['archived'])) : ?><small><?php echo esc_html(zerobizo_core_text('Arkiveret', 'Archived')); ?></small><?php endif; ?>
                    </a>
                </li>
            <?php endforeach; ?>
        </ul>
    </nav>
    <?php
}

function zerobizo_forum_post_meta($entry) {
    $name = zerobizo_core_text('Gæst', 'Guest');
    if ($entry->post_author) $name = zerobizo_core_text('Medlem', 'Member');
    if (get_post_meta($entry->ID, '_zerobizo_forum_staff', true)) $name = zerobizo_core_text('Butikken', 'The store');
    ?>
    <p class="zb-forum-note zb-forum-meta"><span><?php echo esc_html($name); ?></span><time datetime="<?php echo esc_attr(get_the_date(DATE_W3C, $entry)); ?>"><?php echo esc_html(get_the_date('', $entry)); ?></time></p>
    <?php
}

function zerobizo_forum_shortcode() {
    $page = zerobizo_forum_page();
    if (!$page || (int) get_queried_object_id() !== (int) $page->ID) {
        return '<p>' . esc_html(zerobizo_core_text('Forummet er lukket.', 'The forum is closed.')) . '</p>';
    }
    // phpcs:disable WordPress.Security.NonceVerification.Recommended -- Public topics, pagination and display-only form feedback.
    $id = isset($_GET['zerobizo_topic']) && is_string($_GET['zerobizo_topic']) ? absint(wp_unslash($_GET['zerobizo_topic'])) : 0;
    $number = isset($_GET['zerobizo_forum_page']) && is_string($_GET['zerobizo_forum_page'])
        ? max(1, min(10000, absint(wp_unslash($_GET['zerobizo_forum_page'])))) : 1;
    $filter = isset($_GET['zerobizo_forum_category']) && is_string($_GET['zerobizo_forum_category']) ? sanitize_key(wp_unslash($_GET['zerobizo_forum_category'])) : '';
    $token = isset($_GET['forum_result']) && is_string($_GET['forum_result']) ? sanitize_text_field(wp_unslash($_GET['forum_result'])) : '';
    // phpcs:enable WordPress.Security.NonceVerification.Recommended
    $topic = zerobizo_forum_public_topic($id);
    $url = get_permalink($page);
    $categories = zerobizo_forum_categories();
    if (!array_key_exists($filter, $categories)) $filter = '';
    $active = $topic ? zerobizo_forum_topic_category($topic) : $filter;
    $list_url = $filter === '' ? $url : add_query_arg('zerobizo_forum_category', $filter, $url);
    $view = $topic ? add_query_arg('zerobizo_topic', $id, $list_url) : $list_url;
    $user = get_current_user_id();
    $notice = zerobizo_forum_result_status($token, $user);
    $allowed = array_filter($categories, static function ($key) use ($topic, $active, $user) {
        return ((!$topic && $active === '') || $key === $active) && zerobizo_forum_can_post($key, $user);
    }, ARRAY_FILTER_USE_KEY);
    $form_id = wp_unique_id('zb-forum-compose-');
    $messages = array(
        'pending' => zerobizo_core_text('Tak. Dit indlæg afventer godkendelse.', 'Thanks. Your post is awaiting approval.'),
        'wait' => zerobizo_core_text('Vent et øjeblik, før du sender igen.', 'Wait a moment before submitting again.'),
        'invalid' => zerobizo_core_text('Gennemgå felterne, og prøv igen.', 'Review the fields and try again.'),
        'closed' => zerobizo_core_text('Emnet er lukket eller fjernet.', 'This topic is closed or has been removed.'),
        'privacy' => zerobizo_core_text('Fjern e-mailadresser fra indlægget, og prøv igen.', 'Remove email addresses from the post and try again.'),
        'forbidden' => zerobizo_core_text('Du har ikke adgang til at skrive i denne kategori.', 'You do not have permission to post in this category.'),
    );
    $query = array(
        'post_type' => $topic ? 'zb_forum_reply' : 'zb_forum_topic',
        'post_status' => 'publish', 'has_password' => false, 'posts_per_page' => 20, 'paged' => $number,
        'post_parent' => $topic ? $topic->ID : 0, 'ignore_sticky_posts' => true,
        'orderby' => array('date' => $topic ? 'ASC' : 'DESC', 'ID' => $topic ? 'ASC' : 'DESC'),
    );
    if (!$topic && $filter !== '') {
        if (get_option('zerobizo_forum_category_index_ready')) {
            // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query -- Filter using WordPress's indexed term relationships.
            $query['tax_query'] = array(array('taxonomy' => 'zb_forum_category', 'field' => 'slug', 'terms' => array($filter)));
        } else {
            // Read legacy topics until the bounded upgrade scan has filled the term index.
            // phpcs:disable WordPress.DB.SlowDBQuery -- Temporary compatibility for pre-0.9.95 topics during migration.
            $query['meta_key'] = 'zb_forum_kind';
            $query['meta_value'] = $filter;
            // phpcs:enable WordPress.DB.SlowDBQuery
        }
    }
    $posts = new WP_Query($query);
    ob_start();
    ?>
    <div class="zb-forum">
        <?php if (isset($messages[$notice])) : ?><p class="zb-forum-status" role="status"><?php echo esc_html($messages[$notice]); ?></p><?php endif; ?>
        <?php if ($id && !$topic) : ?><p class="zb-forum-status" role="status"><?php echo esc_html($messages['closed']); ?></p><?php endif; ?>
        <?php if ($topic) : ?>
            <p class="zb-forum-back"><a href="<?php echo esc_url($list_url); ?>"><?php echo esc_html(zerobizo_core_text('Tilbage til forummet', 'Back to forum')); ?></a></p>
            <article class="zb-forum-card zb-forum-topic">
                <p class="zb-forum-tag"><?php echo esc_html($categories[$active]['label'] ?? zerobizo_core_text('Emne', 'Topic')); ?></p>
                <h2><?php echo esc_html($topic->post_title); ?></h2>
                <?php zerobizo_forum_post_meta($topic); ?>
                <p class="zb-forum-message"><?php echo nl2br(esc_html($topic->post_content)); ?></p>
            </article>
        <?php else : ?>
            <?php zerobizo_forum_category_links($url, $categories, $filter); ?>
        <?php endif; ?>
        <section class="zb-forum-results">
            <div class="zb-forum-results-head">
                <h2><?php echo esc_html($topic ? zerobizo_core_text('Svar', 'Replies') : ($categories[$filter]['label'] ?? zerobizo_core_text('Seneste emner', 'Latest topics'))); ?></h2>
                <?php if ($allowed) : ?>
                    <a class="zb-forum-primary" href="<?php echo esc_url('#' . $form_id); ?>"><?php echo esc_html($topic ? zerobizo_core_text('Skriv et svar', 'Write a reply') : zerobizo_core_text('Opret et emne', 'Create a topic')); ?></a>
                <?php endif; ?>
            </div>
            <?php if (!$posts->post_count) : ?>
                <p class="zb-forum-empty"><?php echo esc_html($topic ? zerobizo_core_text('Der er endnu ingen svar.', 'There are no replies yet.')
                    : zerobizo_core_text('Der er endnu ingen emner.', 'There are no topics yet.')); ?></p>
            <?php endif; ?>
            <div class="zb-forum-entries">
                <?php foreach ($posts->posts as $entry) : ?>
                    <article class="zb-forum-card">
                        <?php if ($topic) : ?>
                            <?php zerobizo_forum_post_meta($entry); ?>
                            <p class="zb-forum-message"><?php echo nl2br(esc_html($entry->post_content)); ?></p>
                        <?php else : ?>
                            <?php $kind = zerobizo_forum_topic_category($entry); ?>
                            <p class="zb-forum-tag"><?php echo esc_html($categories[$kind]['label'] ?? zerobizo_core_text('Emne', 'Topic')); ?></p>
                            <h3><a href="<?php echo esc_url(add_query_arg('zerobizo_topic', $entry->ID, $list_url)); ?>"><?php echo esc_html($entry->post_title); ?></a></h3>
                            <?php zerobizo_forum_post_meta($entry); ?>
                        <?php endif; ?>
                    </article>
                <?php endforeach; ?>
            </div>
            <?php if ($posts->max_num_pages > 1) : ?>
                <nav class="zb-forum-pages" aria-label="<?php echo esc_attr(zerobizo_core_text('Sidenavigation', 'Pagination')); ?>">
                    <?php if ($number > 1) : ?>
                        <a class="zb-forum-secondary" href="<?php echo esc_url(add_query_arg('zerobizo_forum_page', $number - 1, $view)); ?>"><?php echo esc_html(zerobizo_core_text('Forrige', 'Previous')); ?></a>
                    <?php endif; ?>
                    <?php if ($number < $posts->max_num_pages) : ?>
                        <a class="zb-forum-secondary" href="<?php echo esc_url(add_query_arg('zerobizo_forum_page', $number + 1, $view)); ?>"><?php echo esc_html(zerobizo_core_text('Næste', 'Next')); ?></a>
                    <?php endif; ?>
                </nav>
            <?php endif; ?>
        </section>
        <?php zerobizo_forum_form($view, $topic, $categories, $allowed, $active, $user, $form_id); ?>
    </div>
    <?php
    return ob_get_clean();
}
add_shortcode('zerobizo_forum', 'zerobizo_forum_shortcode');

add_action('template_redirect', function () {
    $page = zerobizo_forum_page();
    if ($page && (int) get_queried_object_id() === (int) $page->ID) {
        nocache_headers();
    }
});

add_action('wp_enqueue_scripts', function () {
    $page = zerobizo_forum_page();
    if ($page && (int) get_queried_object_id() === (int) $page->ID) {
        wp_enqueue_style('zerobizo-forum', plugins_url('forum.css', __FILE__), array(), ZEROBIZO_CORE_VERSION);
    }
});
