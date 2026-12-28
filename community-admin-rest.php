<?php
defined('ABSPATH') || exit;

function zerobizo_community_admin_error($code, $status) {
    return new WP_Error($code, zerobizo_core_text('Ændringen kunne ikke gennemføres.', 'The change could not be completed.'), array('status' => $status));
}

function zerobizo_community_admin_response($data) {
    $response = rest_ensure_response($data);
    $response->header('Cache-Control', 'no-store, private');
    return $response;
}

function zerobizo_community_admin_users($request, $selected, $for_chat = false) {
    $page = max(1, min(500, absint($request['userPage'] ?? 1)));
    $raw_search = $request['userSearch'] ?? '';
    $search = is_string($raw_search) ? wp_html_excerpt(sanitize_text_field($raw_search), 80, '') : '';
    $options = array('capability' => 'read', 'number' => 101, 'offset' => ($page - 1) * 100,
        'orderby' => array('display_name' => 'ASC', 'ID' => 'ASC'), 'count_total' => false);
    if ($search !== '') {
        $options['search'] = '*' . $search . '*';
        $options['search_columns'] = array('user_login', 'display_name');
    }
    $users = get_users($options);
    $more = count($users) > 100;
    $users = array_slice($users, 0, 100);
    if ($selected) $users = array_merge($users, get_users(array('include' => $selected, 'capability' => 'read')));
    $rows = array();
    foreach ($users as $user) {
        if ($for_chat && !zerobizo_support_customer_eligible($user)) continue;
        $label = sanitize_text_field($user->display_name ?: $user->user_login);
        $login = sanitize_text_field($user->user_login);
        $rows[$user->ID] = array('id' => (int) $user->ID, 'label' => $label === $login ? $login : $label . ' (' . $login . ')');
    }
    return array('users' => array_values($rows), 'usersMore' => $more);
}

function zerobizo_forum_admin_entry($entry, $page, $author) {
    $reply = $entry->post_type === 'zb_forum_reply';
    $topic = $reply ? get_post($entry->post_parent) : $entry;
    $category = $topic && $topic->post_type === 'zb_forum_topic' ? zerobizo_forum_topic_category($topic) : '';
    $published = $topic && $topic->post_status === 'publish' && $topic->post_password === '';
    return array('id' => (int) $entry->ID, 'kind' => $reply ? 'reply' : 'topic', 'categoryId' => $category,
        'title' => wp_strip_all_tags($entry->post_title), 'message' => $entry->post_content,
        'parentId' => (int) $entry->post_parent, 'created' => get_post_time(DATE_W3C, true, $entry),
        'url' => $page && $published ? esc_url_raw(add_query_arg('zerobizo_topic', $topic->ID, get_permalink($page))) : '',
        'canReply' => $page && !$reply && $published && zerobizo_forum_can_post($category, $author));
}

function zerobizo_forum_admin_state($request) {
    $categories = array();
    $selected = array();
    foreach (zerobizo_forum_categories() as $id => $category) {
        $categories[] = array('id' => $id) + $category;
        foreach ($category['users'] as $user) $selected[$user] = $user;
    }
    $base = array('posts_per_page' => 50, 'orderby' => 'ID', 'update_post_term_cache' => false);
    $pending = new WP_Query(array('post_type' => array('zb_forum_topic', 'zb_forum_reply'), 'post_status' => 'pending',
        'order' => 'ASC', 'paged' => max(1, min(10000, absint($request['pendingPage'] ?? 1)))) + $base);
    $topics = new WP_Query(array('post_type' => 'zb_forum_topic', 'post_status' => 'publish', 'has_password' => false,
        'order' => 'DESC', 'paged' => max(1, min(10000, absint($request['topicPage'] ?? 1)))) + $base);
    $page = zerobizo_forum_page();
    $author = zerobizo_desktop_manage_user_id();
    $rows = static function ($query) use ($page, $author) {
        return array_map(static function ($entry) use ($page, $author) {
            return zerobizo_forum_admin_entry($entry, $page, $author);
        }, $query->posts);
    };
    return zerobizo_community_admin_response(array('categories' => $categories, 'pending' => $rows($pending), 'topics' => $rows($topics),
        'pendingCount' => (int) $pending->found_posts, 'topicCount' => (int) $topics->found_posts) +
        zerobizo_community_admin_users($request, array_values($selected)));
}

function zerobizo_forum_admin_save_category($input) {
    $key = $input['id'] ?? '';
    $label = $input['label'] ?? null;
    $description = $input['description'] ?? '';
    $audience = $input['audience'] ?? null;
    $users = $input['users'] ?? array();
    $archived = $input['archived'] ?? false;
    $operation = $input['operationId'] ?? '';
    if (!is_string($key) || sanitize_key($key) !== $key || !is_string($label) || !is_string($description) || !is_string($audience) ||
        !is_array($users) || $users !== array_values($users) || !is_bool($archived) ||
        ($operation !== '' && !zerobizo_support_uuid($operation))) return zerobizo_community_admin_error('community_invalid', 400);
    $saved = zerobizo_forum_store_category(sanitize_key($key), sanitize_text_field($label), sanitize_textarea_field($description),
        sanitize_key($audience), $users, $archived, $operation);
    if (!is_wp_error($saved)) return true;
    $code = $saved->get_error_code();
    return zerobizo_community_admin_error('community_' . $code, $code === 'unavailable' ? 409 : 400);
}

function zerobizo_forum_admin_moderate($input) {
    $id = $input['id'] ?? null;
    $action = $input['status'] ?? '';
    if (!is_int($id) || $id < 1 || !in_array($action, array('approve', 'reject'), true)) return zerobizo_community_admin_error('community_invalid', 400);
    $entry = get_post($id);
    $status = $action === 'approve' ? 'publish' : 'draft';
    if (!$entry || !in_array($entry->post_type, array('zb_forum_topic', 'zb_forum_reply'), true) || $entry->post_password !== '') {
        return zerobizo_community_admin_error('community_missing', 404);
    }
    if ($entry->post_status === $status) return true;
    if ($entry->post_status !== 'pending' || ($action === 'approve' && $entry->post_type === 'zb_forum_reply' && !zerobizo_forum_public_topic($entry->post_parent))) {
        return zerobizo_community_admin_error('community_closed', 409);
    }
    $saved = wp_update_post(array('ID' => $id, 'post_status' => $status), true);
    return $saved && !is_wp_error($saved) ? true : zerobizo_community_admin_error('community_unavailable', 409);
}

function zerobizo_forum_admin_reply($input) {
    $id = $input['id'] ?? null;
    $operation = $input['operationId'] ?? '';
    $raw = $input['message'] ?? null;
    if (!is_int($id) || $id < 1 || !zerobizo_support_uuid($operation) || !is_string($raw) || strlen($raw) > 16000) {
        return zerobizo_community_admin_error('community_invalid', 400);
    }
    $message = sanitize_textarea_field($raw);
    if ($message === '' || preg_match('/\b[^\s<>@]+@[^\s<>@]+\.[^\s<>@]+\b/u', $message)) {
        return zerobizo_community_admin_error('community_invalid', 400);
    }
    $topic = zerobizo_forum_public_topic($id);
    $author = zerobizo_desktop_manage_user_id();
    if (!$topic || !zerobizo_forum_page() || !zerobizo_forum_can_post(zerobizo_forum_topic_category($topic), $author)) {
        return zerobizo_community_admin_error('community_closed', 409);
    }
    $slug = 'staff-' . $operation;
    $previous = get_posts(array('post_type' => 'zb_forum_reply', 'post_status' => 'any', 'post_parent' => $id,
        'name' => $slug, 'posts_per_page' => 1));
    if ($previous) {
        return $previous[0]->post_content === $message ? true : zerobizo_community_admin_error('community_conflict', 409);
    }
    $created = wp_insert_post(wp_slash(array('post_type' => 'zb_forum_reply', 'post_status' => 'publish', 'post_name' => $slug,
        'post_parent' => $id, 'post_author' => $author, 'post_title' => zerobizo_core_text('Svar til ', 'Reply to ') . $topic->post_title,
        'post_content' => $message, 'comment_status' => 'closed', 'ping_status' => 'closed',
        'meta_input' => array('_zerobizo_forum_staff' => 1))), true);
    return $created && !is_wp_error($created) ? true : zerobizo_community_admin_error('community_unavailable', 409);
}

function zerobizo_community_admin_lock($name, $action) {
    $key = 'zerobizo_' . $name . '_admin_lock';
    $prior = get_option($key, '');
    if ($prior && (int) $prior + MINUTE_IN_SECONDS < time() && get_option($key, '') === $prior) delete_option($key);
    $token = time() . ':' . wp_generate_uuid4();
    if (!add_option($key, $token, '', false)) return zerobizo_community_admin_error('community_busy', 409);
    try { return $action(); }
    finally { if (get_option($key, '') === $token) delete_option($key); }
}

function zerobizo_forum_admin_change($request) {
    $input = $request->get_json_params();
    if (!is_array($input) || strlen($request->get_body()) > 100000) return zerobizo_community_admin_error('community_invalid', 400);
    $action = $input['action'] ?? '';
    $handlers = array('save-category' => 'zerobizo_forum_admin_save_category', 'moderate' => 'zerobizo_forum_admin_moderate',
        'reply' => 'zerobizo_forum_admin_reply');
    if (!is_string($action) || !isset($handlers[$action])) return zerobizo_community_admin_error('community_invalid', 400);
    $result = zerobizo_community_admin_lock('forum', static function () use ($handlers, $action, $input) {
        return $handlers[$action]($input);
    });
    return is_wp_error($result) ? $result : zerobizo_forum_admin_state($request);
}

function zerobizo_chat_admin_state($request) {
    $customers = zerobizo_support_customers();
    return zerobizo_community_admin_response(array('mode' => zerobizo_support_mode(), 'customers' => $customers,
        'widget' => zerobizo_support_widget_enabled()) + zerobizo_community_admin_users($request, $customers, true));
}

function zerobizo_chat_admin_change($request) {
    $input = $request->get_json_params();
    if (!is_array($input) || strlen($request->get_body()) > 100000) return zerobizo_community_admin_error('community_invalid', 400);
    $mode = $input['mode'] ?? '';
    $customers = $input['customers'] ?? null;
    $widget = $input['widget'] ?? null;
    if (!in_array($mode, array('public', 'customers'), true) || !is_array($customers) || $customers !== array_values($customers) || !is_bool($widget)) {
        return zerobizo_community_admin_error('community_invalid', 400);
    }
    foreach ($customers as $customer) {
        if (!is_int($customer) || $customer < 1 || !zerobizo_support_customer_eligible(get_userdata($customer))) {
            return zerobizo_community_admin_error('community_users', 400);
        }
    }
    $result = zerobizo_community_admin_lock('chat', static function () use ($mode, $customers, $widget) {
        return zerobizo_support_store_settings($mode, $customers, $widget);
    });
    if (is_wp_error($result)) return $result;
    return $result ? zerobizo_chat_admin_state($request) : zerobizo_community_admin_error('community_unavailable', 409);
}

add_action('rest_api_init', static function () {
    foreach (array('forum' => 'zerobizo_forum_admin_', 'chat' => 'zerobizo_chat_admin_') as $slug => $handler) {
        register_rest_route('zerobizo/v2', '/' . $slug . '-admin', array(
            array('methods' => WP_REST_Server::READABLE, 'callback' => $handler . 'state', 'permission_callback' => 'zerobizo_desktop_manage_permission'),
            array('methods' => WP_REST_Server::CREATABLE, 'callback' => $handler . 'change', 'permission_callback' => 'zerobizo_desktop_manage_permission'),
        ));
    }
});
