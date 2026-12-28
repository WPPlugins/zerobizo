<?php
defined('ABSPATH') || exit;

function zerobizo_forum_category_defaults() {
    return array(
        'installation' => zerobizo_core_text('Installation', 'Installation'),
        'configuration' => zerobizo_core_text('Konfiguration', 'Configuration'),
        'question' => zerobizo_core_text('Brug', 'Using Zerobizo'),
        'idea' => zerobizo_core_text('Ønsker', 'Feature requests'),
        'bug' => zerobizo_core_text('Fejl', 'Bug reports'),
        'tips' => zerobizo_core_text('Tips og vejledninger', 'Tips and guides'),
    );
}

function zerobizo_forum_audiences() {
    return array(
        'everyone' => zerobizo_core_text('Alle, også uden konto', 'Everyone, including guests'),
        'registered' => zerobizo_core_text('Brugere, der er logget ind', 'Signed-in users'),
        'selected' => zerobizo_core_text('Udvalgte WordPress-brugere', 'Selected WordPress users'),
        'managers' => zerobizo_core_text('Administratorer', 'Administrators'),
    );
}

function zerobizo_forum_categories() {
    $defaults = zerobizo_forum_category_defaults();
    $stored = get_option('zerobizo_forum_categories', array());
    $stored = is_array($stored) ? $stored : array();
    $keys = array_unique(array_merge(array_keys($defaults), array_keys($stored)));
    $categories = array();
    foreach ($keys as $key) {
        $category = $stored[$key] ?? array();
        if (!is_string($key) || !preg_match('/\A[a-z0-9][a-z0-9_-]{0,63}\z/', $key) || !is_array($category)) {
            continue;
        }
        $label = $category['label'] ?? '';
        $label = is_string($label) && $label !== '' ? $label : ($defaults[$key] ?? '');
        if ($label === '') continue;
        $users = $category['users'] ?? array();
        $users = is_array($users) ? array_filter($users, static function ($user) {
            return (is_int($user) || is_string($user) && ctype_digit($user)) && (int) $user > 0;
        }) : array();
        $description = $category['description'] ?? '';
        $audience = $category['audience'] ?? 'registered';
        $categories[$key] = array(
            'label' => $label,
            'description' => is_string($description) ? $description : '',
            'audience' => is_string($audience) && in_array($audience, array('everyone', 'registered', 'selected', 'managers'), true) ? $audience : 'managers',
            'users' => array_values(array_unique(array_map('intval', $users))),
            'archived' => !empty($category['archived']),
        );
    }
    return $categories;
}

function zerobizo_forum_can_post($category, $user_id) {
    if (is_string($category)) {
        $category = zerobizo_forum_categories()[$category] ?? null;
    }
    if (!is_array($category) || !empty($category['archived'])) return false;
    $user_id = (int) $user_id;
    switch ($category['audience'] ?? '') {
        case 'everyone':
            return true;
        case 'registered':
            return $user_id > 0 && user_can($user_id, 'read');
        case 'selected':
            return $user_id > 0 && in_array($user_id, $category['users'] ?? array(), true) && user_can($user_id, 'read');
        case 'managers':
            return $user_id > 0 && user_can($user_id, 'manage_options');
        default:
            return false;
    }
}

function zerobizo_forum_category_redirect($notice, $key = '') {
    $params = array('forum_category_notice' => $notice);
    if ($key !== '') $params['forum_category'] = $key;
    wp_safe_redirect(add_query_arg($params, zerobizo_forum_admin_url()) . '#zerobizo-forum-category-editor', 303);
    exit;
}

function zerobizo_forum_store_category($key, $label, $description, $audience, $submitted, $archived, $operation = '') {
    $categories = zerobizo_forum_categories();
    if (($key !== '' && !array_key_exists($key, $categories)) || !isset(zerobizo_forum_audiences()[$audience]) || ($archived && $key === '') ||
        !preg_match('/\A.{1,80}\z/u', $label) || !preg_match('/\A.{0,240}\z/us', $description)) {
        return new WP_Error('invalid');
    }
    $users = array();
    if ($audience === 'selected') {
        foreach ($submitted as $id) {
            if ((!is_int($id) && (!is_string($id) || !ctype_digit($id))) || (int) $id < 1 || !user_can((int) $id, 'read')) {
                return new WP_Error('users');
            }
            $users[] = (int) $id;
        }
        $users = array_values(array_unique($users));
        if (!$users && !$archived) return new WP_Error('users');
    }

    $creating = $key === '';
    if ($creating) $key = 'custom-' . ($operation ?: wp_generate_uuid4());
    $defaults = zerobizo_forum_category_defaults();
    $stored = get_option('zerobizo_forum_categories', array());
    $stored = is_array($stored) ? $stored : array();
    $entry = array(
        'label' => ($defaults[$key] ?? '') === $label ? '' : $label,
        'description' => $description,
        'audience' => $audience,
        'users' => $users,
        'archived' => $archived,
    );
    if ($creating && isset($stored[$key])) return $key;
    if (($stored[$key] ?? null) !== $entry) {
        $stored[$key] = $entry;
        if (!update_option('zerobizo_forum_categories', $stored, false)) {
            return new WP_Error('unavailable');
        }
    }
    return $key;
}

function zerobizo_forum_save_category() {
    if (!current_user_can('manage_options')) {
        wp_die(esc_html(zerobizo_core_text('Adgang nægtet.', 'Access denied.')), '', array('response' => 403));
    }
    check_admin_referer('zerobizo_forum_save_category', 'zerobizo_forum_category_nonce');
    $key = isset($_POST['forum_category']) && is_string($_POST['forum_category']) ? sanitize_key(wp_unslash($_POST['forum_category'])) : '';
    $label = isset($_POST['forum_category_label']) && is_string($_POST['forum_category_label']) ? sanitize_text_field(wp_unslash($_POST['forum_category_label'])) : '';
    $description = isset($_POST['forum_category_description']) && is_string($_POST['forum_category_description'])
        ? sanitize_textarea_field(wp_unslash($_POST['forum_category_description'])) : '';
    $audience = isset($_POST['forum_category_audience']) && is_string($_POST['forum_category_audience'])
        ? sanitize_key(wp_unslash($_POST['forum_category_audience'])) : '';
    $archived = isset($_POST['forum_category_archived']) && is_string($_POST['forum_category_archived']) &&
        sanitize_key(wp_unslash($_POST['forum_category_archived'])) === '1' && $key !== '';
    // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- The shared store validates every submitted account ID.
    $submitted = isset($_POST['forum_category_users']) && is_array($_POST['forum_category_users']) ? wp_unslash($_POST['forum_category_users']) : array();
    $result = zerobizo_community_admin_lock('forum', static function () use ($key, $label, $description, $audience, $submitted, $archived) {
        return zerobizo_forum_store_category($key, $label, $description, $audience, $submitted, $archived);
    });
    if (is_wp_error($result) && $result->get_error_code() === 'community_busy') zerobizo_forum_category_redirect('unavailable', $key);
    if (is_wp_error($result)) zerobizo_forum_category_redirect($result->get_error_code(), $key);
    zerobizo_forum_category_redirect('saved', $result);
}
add_action('admin_post_zerobizo_forum_save_category', 'zerobizo_forum_save_category');

function zerobizo_forum_render_categories() {
    if (!current_user_can('manage_options')) return;
    // phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only parameters for the editor and status.
    $key = isset($_GET['forum_category']) && is_string($_GET['forum_category']) ? sanitize_key(wp_unslash($_GET['forum_category'])) : '';
    $notice = isset($_GET['forum_category_notice']) && is_string($_GET['forum_category_notice']) ? sanitize_key(wp_unslash($_GET['forum_category_notice'])) : '';
    // phpcs:enable WordPress.Security.NonceVerification.Recommended
    $messages = array(
        'saved' => zerobizo_core_text('Forumkategorien er gemt.', 'Forum category saved.'),
        'invalid' => zerobizo_core_text('Kontrollér kategorinavn, beskrivelse og adgang.', 'Check the category name, description and posting permissions.'),
        'users' => zerobizo_core_text('Vælg mindst én aktiv WordPress-bruger.', 'Select at least one active WordPress user.'),
        'unavailable' => zerobizo_core_text('Kategorien blev ikke gemt. Prøv igen.', 'The category could not be saved. Try again.'),
    );
    $categories = zerobizo_forum_categories();
    if (!isset($categories[$key])) $key = '';
    $editing = $key !== '';
    $category = $categories[$key] ?? array('label' => '', 'description' => '', 'audience' => 'registered', 'users' => array(), 'archived' => false);
    $audiences = zerobizo_forum_audiences();
    $url = zerobizo_forum_admin_url();
    ?>
    <h2><?php echo esc_html(zerobizo_core_text('Forumkategorier', 'Forum categories')); ?></h2>
    <p><?php echo esc_html(zerobizo_core_text(
        'Vælg, hvem der må oprette emner og skrive svar. Alle indlæg gennemgås inden udgivelse. Arkivering lukker for nye indlæg og bevarer det, der er udgivet.',
        'Choose who can start topics and post replies. Every submission is reviewed before publication. Archiving closes a category to new posts and keeps published content.'
    )); ?></p>
    <table class="widefat striped">
        <thead><tr>
            <th scope="col"><?php echo esc_html(zerobizo_core_text('Kategori', 'Category')); ?></th>
            <th scope="col"><?php echo esc_html(zerobizo_core_text('Hvem må skrive?', 'Who can post?')); ?></th>
            <th scope="col">Status</th>
        </tr></thead>
        <tbody>
        <?php foreach ($categories as $id => $entry) : ?>
            <tr>
                <th scope="row"><a href="<?php echo esc_url(add_query_arg('forum_category', $id, $url) . '#zerobizo-forum-category-editor'); ?>"><?php echo esc_html($entry['label']); ?></a></th>
                <td><?php echo esc_html($audiences[$entry['audience']]); ?></td>
                <td><?php echo esc_html($entry['archived'] ? zerobizo_core_text('Arkiveret', 'Archived') : zerobizo_core_text('Aktiv', 'Active')); ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    <div id="zerobizo-forum-category-editor">
        <?php if (isset($messages[$notice])) : ?>
            <div class="notice <?php echo esc_attr($notice === 'saved' ? 'notice-success' : 'notice-error'); ?>"><p><?php echo esc_html($messages[$notice]); ?></p></div>
        <?php endif; ?>
        <h3><?php echo esc_html($editing ? zerobizo_core_text('Redigér kategori', 'Edit category') : zerobizo_core_text('Ny kategori', 'New category')); ?></h3>
        <form action="<?php echo esc_url(admin_url('admin-post.php')); ?>" method="post">
            <?php wp_nonce_field('zerobizo_forum_save_category', 'zerobizo_forum_category_nonce', false); ?>
            <input type="hidden" name="action" value="zerobizo_forum_save_category">
            <input type="hidden" name="forum_category" value="<?php echo esc_attr($key); ?>">
            <p>
                <label for="zerobizo-forum-category-label"><?php echo esc_html(zerobizo_core_text('Kategorinavn', 'Category name')); ?></label><br>
                <input type="text" class="regular-text" name="forum_category_label" id="zerobizo-forum-category-label" maxlength="80" required value="<?php echo esc_attr($category['label']); ?>">
            </p>
            <p>
                <label for="zerobizo-forum-category-description"><?php echo esc_html(zerobizo_core_text('Beskrivelse (valgfri)', 'Description (optional)')); ?></label><br>
                <textarea name="forum_category_description" id="zerobizo-forum-category-description" maxlength="240" rows="3" class="large-text"><?php echo esc_textarea($category['description']); ?></textarea>
            </p>
            <p>
                <label for="zerobizo-forum-category-audience"><?php echo esc_html(zerobizo_core_text('Hvem må skrive?', 'Who can post?')); ?></label><br>
                <select name="forum_category_audience" id="zerobizo-forum-category-audience">
                    <?php foreach ($audiences as $value => $label) : ?>
                        <option value="<?php echo esc_attr($value); ?>" <?php selected($category['audience'], $value); ?>><?php echo esc_html($label); ?></option>
                    <?php endforeach; ?>
                </select>
            </p>
            <p>
                <label for="zerobizo-forum-category-users"><?php echo esc_html(zerobizo_core_text('Vælg WordPress-brugere', 'Select WordPress users')); ?></label><br>
                <select multiple size="7" name="forum_category_users[]" id="zerobizo-forum-category-users" aria-describedby="zerobizo-forum-category-users-help">
                    <?php foreach (get_users(array('fields' => array('ID', 'display_name', 'user_login'), 'orderby' => 'display_name', 'capability' => 'read')) as $user) : ?>
                        <option value="<?php echo esc_attr($user->ID); ?>" <?php selected(in_array((int) $user->ID, $category['users'], true)); ?>><?php echo esc_html($user->display_name . ' (' . $user->user_login . ')'); ?></option>
                    <?php endforeach; ?>
                </select>
                <span class="description" id="zerobizo-forum-category-users-help"><?php echo esc_html(zerobizo_core_text(
                    'Bruges kun ved udvalgte brugere. Hold Ctrl eller ⌘ nede for at vælge flere.',
                    'Applies only to selected users. Hold Ctrl or ⌘ to select more than one.'
                )); ?></span>
            </p>
            <?php if ($editing) : ?>
                <p><label><input type="checkbox" name="forum_category_archived" value="1" <?php checked($category['archived']); ?>>
                    <?php echo esc_html(zerobizo_core_text('Arkivér kategorien', 'Archive category')); ?>
                </label></p>
            <?php endif; ?>
            <?php submit_button($editing ? zerobizo_core_text('Gem kategori', 'Save category') : zerobizo_core_text('Opret kategori', 'Add category'), 'primary', 'submit', false); ?>
            <?php if ($editing) : ?>
                <a class="button" href="<?php echo esc_url($url . '#zerobizo-forum-category-editor'); ?>"><?php echo esc_html(zerobizo_core_text('Ny kategori', 'New category')); ?></a>
            <?php endif; ?>
        </form>
    </div>
    <?php
}
