<?php
defined('ABSPATH') || exit;

function zerobizo_support_uuid($value) {
    return is_string($value) && (bool) preg_match('/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/D', $value);
}

function zerobizo_support_site() {
    $site = get_option('zerobizo_support_site', '');
    if (!zerobizo_support_uuid($site)) {
        add_option('zerobizo_support_site', wp_generate_uuid4(), '', false);
        $site = get_option('zerobizo_support_site', '');
    }
    return $site;
}

function zerobizo_support_register() {
    $capabilities = array_fill_keys(array('edit_post', 'read_post', 'delete_post', 'edit_posts', 'edit_others_posts',
        'publish_posts', 'read_private_posts', 'delete_posts', 'delete_private_posts', 'delete_published_posts',
        'delete_others_posts', 'edit_private_posts', 'edit_published_posts', 'create_posts'), 'manage_options');
    register_post_type('zb_support_case', array(
        'public' => false, 'show_ui' => false, 'show_in_rest' => false, 'exclude_from_search' => true,
        'capabilities' => $capabilities, 'map_meta_cap' => false, 'supports' => array(),
    ));
}
add_action('init', 'zerobizo_support_register');

function zerobizo_support_page($id = null) {
    $id = $id ?? absint(get_option('zerobizo_support_page', 0));
    $page = $id ? get_post($id) : null;
    return $page && $page->post_type === 'page' && $page->post_status === 'publish' &&
        $page->post_password === '' && (has_shortcode($page->post_content, 'zerobizo_chat') ||
            has_shortcode($page->post_content, 'zerobizo_support')) ? $page : null;
}

function zerobizo_support_thread_page() {
    return zerobizo_support_page() ?: zerobizo_support_page(absint(get_option('zerobizo_support_previous_page', 0)));
}

function zerobizo_support_mode() {
    $settings = get_option('zerobizo_support_settings', array());
    $mode = $settings['mode'] ?? get_option('zerobizo_support_mode', null);
    if ($mode !== null) return $mode === 'public' ? 'public' : 'customers';
    $page = zerobizo_support_page();
    return $page && has_shortcode($page->post_content, 'zerobizo_support') ? 'public' : 'customers';
}

function zerobizo_support_customers() {
    $settings = get_option('zerobizo_support_settings', array());
    $users = $settings['customers'] ?? get_option('zerobizo_support_customers', array());
    return is_array($users) ? array_values(array_filter($users, static function ($id) {
        return is_int($id) && $id > 0;
    })) : array();
}

function zerobizo_support_widget_enabled() {
    $settings = get_option('zerobizo_support_settings', array());
    return (bool) ($settings['widget'] ?? get_option('zerobizo_support_widget'));
}

function zerobizo_support_customer_eligible($user) {
    return $user instanceof WP_User && $user->exists() && is_user_member_of_blog($user->ID) &&
        empty($user->spam) && empty($user->deleted) && (bool) is_email($user->user_email);
}

// Open chat and verified orders need no account. A restricted account supplies its own contact details.
function zerobizo_support_start_access($order) {
    if ($order || zerobizo_support_mode() === 'public') return true;
    $user = wp_get_current_user();
    return in_array($user->ID, zerobizo_support_customers(), true) && zerobizo_support_customer_eligible($user) ? $user : false;
}

function zerobizo_support_lookup($id) {
    if (!zerobizo_support_uuid($id)) return null;
    $post = get_page_by_path($id, OBJECT, 'zb_support_case');
    return $post && $post->post_type === 'zb_support_case' && $post->post_status === 'private' ? $post : null;
}

function zerobizo_support_case($post) {
    if (!$post || $post->post_type !== 'zb_support_case' || $post->post_status !== 'private') return null;
    $data = get_post_meta($post->ID, '_zerobizo_support_case', true);
    return is_array($data) ? $data : null;
}

function zerobizo_support_payload($post) {
    $row = zerobizo_support_case($post);
    if (!$row) return null;
    unset($row['operations']);
    $row['acknowledged'] = (int) get_post_meta($post->ID, '_zerobizo_support_ack', true) >= $row['version'];
    return $row;
}

function zerobizo_support_token($id) {
    return hash_hmac('sha256', 'zerobizo-support|' . $id, wp_salt('secure_auth'));
}

function zerobizo_support_authorized($id, $token) {
    return zerobizo_support_uuid($id) && is_string($token) && strlen($token) === 64 &&
        hash_equals(zerobizo_support_token($id), $token);
}

function zerobizo_support_order_token($order) {
    return hash_hmac('sha256', 'zerobizo-order|' . $order->get_id() . '|' . $order->get_order_key(), wp_salt('secure_auth'));
}

function zerobizo_support_order($id, $token) {
    if (!$id || !is_string($token) || strlen($token) !== 64 || !function_exists('wc_get_order')) return null;
    $order = wc_get_order($id);
    return $order instanceof WC_Order && hash_equals(zerobizo_support_order_token($order), $token) ? $order : null;
}

function zerobizo_support_native_order($id, $token) {
    if (!zerobizo_support_uuid($id) || !is_string($token) || !preg_match('/\A[a-f0-9]{64}\z/', $token) ||
        !function_exists('zerobizo_shop_verified_order')) return null;
    $customer = zerobizo_shop_verified_order($id, $token);
    if (!is_array($customer) || ($customer['id'] ?? '') !== $id ||
        !is_string($customer['email'] ?? null) || !is_email($customer['email']) || !is_string($customer['name'] ?? null)) return null;
    $items = array();
    $lines = $customer['items'] ?? null;
    foreach ((is_array($lines) ? $lines : array()) as $key => $label) {
        if (preg_match('/\A[1-9][0-9]{0,15}\z/', (string) $key) && is_string($label)) {
            $items[$key] = wp_html_excerpt(sanitize_text_field($label), 200, '');
        }
    }
    if (!$items && is_string($customer['item'] ?? null) && $customer['item'] !== '') {
        $items['1'] = wp_html_excerpt(sanitize_text_field($customer['item']), 200, '');
    }
    return array(
        'id' => $id,
        'token' => $token,
        'email' => sanitize_email($customer['email']),
        'name' => wp_html_excerpt(sanitize_text_field($customer['name']), 100, ''),
        'reference' => wp_html_excerpt(sanitize_text_field($customer['reference'] ?? $id), 100, ''),
        'items' => $items,
    );
}

function zerobizo_support_thread_url($page, $id) {
    return add_query_arg(array('zbs_case' => $id, 'zbs_key' => zerobizo_support_token($id)), get_permalink($page));
}

function zerobizo_support_lock() {
    $name = 'zerobizo_support_write_lock';
    $token = time() . ':' . wp_generate_uuid4();
    if (add_option($name, $token, '', false)) return $token;
    $prior = get_option($name, '');
    if (!$prior || (int) $prior + 60 >= time() || get_option($name, '') !== $prior) return '';
    delete_option($name);
    return add_option($name, $token, '', false) ? $token : '';
}

function zerobizo_support_unlock($token) {
    if (get_option('zerobizo_support_write_lock', '') === $token) delete_option('zerobizo_support_write_lock');
}

function zerobizo_support_error($code, $status) {
    return new WP_Error($code, zerobizo_core_text('Henvendelsen kunne ikke behandles.', 'The conversation could not be processed.'), array('status' => $status));
}

function zerobizo_support_response($data) {
    $response = rest_ensure_response($data);
    $response->header('Cache-Control', 'no-store, private');
    $response->header('Referrer-Policy', 'no-referrer');
    return $response;
}

function zerobizo_support_status() {
    $page = zerobizo_support_page();
    return zerobizo_support_response(array('site' => zerobizo_support_site(), 'enabled' => (bool) $page,
        'url' => $page ? get_permalink($page) : ''));
}

function zerobizo_support_inbox(WP_REST_Request $request) {
    $page = max(1, min(400, absint($request['page'] ?? 1)));
    $query = new WP_Query(array('post_type' => 'zb_support_case', 'post_status' => 'private', 'posts_per_page' => 25,
        'orderby' => 'ID', 'order' => 'ASC', 'paged' => $page, 'update_post_term_cache' => false));
    return zerobizo_support_response(array('site' => zerobizo_support_site(), 'more' => $query->max_num_pages > $page,
        'rows' => array_values(array_filter(array_map('zerobizo_support_payload', $query->posts)))));
}

function zerobizo_support_ack(WP_REST_Request $request) {
    $data = $request->get_json_params();
    $site = zerobizo_support_site();
    $rows = $data['rows'] ?? null;
    if (($data['site'] ?? '') !== $site || !is_array($rows) || count($rows) > 25) return zerobizo_support_error('support_invalid', 400);
    $lock = zerobizo_support_lock();
    if (!$lock) return zerobizo_support_error('support_busy', 409);
    try {
        foreach ($rows as $item) {
            $post = zerobizo_support_lookup($item['id'] ?? '');
            $row = zerobizo_support_case($post);
            $version = $item['version'] ?? 0;
            if ($row && is_int($version) && $version > 0 && $version <= $row['version'] &&
                $version > (int) get_post_meta($post->ID, '_zerobizo_support_ack', true)) {
                update_post_meta($post->ID, '_zerobizo_support_ack', $version);
            }
        }
    } finally { zerobizo_support_unlock($lock); }
    return zerobizo_support_response(array('site' => $site, 'ok' => true));
}

function zerobizo_support_message($value) {
    if (!is_string($value) || strlen($value) > 12000) return '';
    $value = sanitize_textarea_field($value);
    return preg_match('/^[\s\S]{1,3000}$/uD', $value) ? trim($value) : '';
}

function zerobizo_support_reply(WP_REST_Request $request) {
    $input = $request->get_json_params();
    $site = zerobizo_support_site();
    $id = $input['id'] ?? '';
    $status = $input['status'] ?? '';
    $raw = $input['message'] ?? '';
    $message = zerobizo_support_message($raw);
    $post = zerobizo_support_lookup($input['caseId'] ?? '');
    if (($input['site'] ?? '') !== $site || !zerobizo_support_uuid($id) || !$post ||
        !in_array($status, array('new', 'waiting', 'closed'), true) || ($raw !== '' && $message === '')) {
        return zerobizo_support_error('support_invalid', 400);
    }
    $lock = zerobizo_support_lock();
    if (!$lock) return zerobizo_support_error('support_busy', 409);
    $notify = false;
    try {
        $row = zerobizo_support_case($post);
        if (!empty($row['reviewRating']) && $message !== '') return zerobizo_support_error('support_invalid', 400);
        $fingerprint = hash('sha256', $status . '|' . $message);
        if (isset($row['operations'][$id])) {
            if (!hash_equals($row['operations'][$id], $fingerprint)) return zerobizo_support_error('support_invalid', 400);
            return zerobizo_support_response(array('site' => $site, 'ok' => true, 'row' => zerobizo_support_payload($post)));
        }
        if (count($row['operations']) >= 200 || ($message !== '' && count($row['messages']) >= 80)) {
            return zerobizo_support_error('support_limit', 409);
        }
        if ($message !== '') {
            $row['messages'][] = array('id' => $id, 'from' => 'staff', 'text' => $message, 'created' => gmdate('c'));
            $notify = true;
        }
        $row['status'] = $status;
        $row['operations'][$id] = $fingerprint;
        $row['version']++;
        if (!update_post_meta($post->ID, '_zerobizo_support_case', wp_slash($row))) return zerobizo_support_error('support_busy', 409);
    } finally { zerobizo_support_unlock($lock); }
    $page = zerobizo_support_thread_page();
    $mail = '';
    if ($notify && $page && $row['email']) {
        $subject = zerobizo_core_text('Nyt svar på din henvendelse', 'A new reply to your conversation');
        $body = zerobizo_core_text('Læs svaret via dit private link.', 'Read the reply through your private link.') .
            "\n\n" . zerobizo_support_thread_url($page, $row['id']);
        $mail = wp_mail($row['email'], $subject, $body) ? 'sent' : 'failed';
    }
    return zerobizo_support_response(array('site' => $site, 'ok' => true, 'mail' => $mail, 'row' => zerobizo_support_payload($post)));
}

function zerobizo_support_public_permission(WP_REST_Request $request) {
    if (!zerobizo_support_thread_page() || !zerobizo_support_authorized($request['id'], $request->get_header('X-Zerobizo-Support'))) {
        return zerobizo_support_error('support_private', 403);
    }
    return true;
}

function zerobizo_support_public_thread(WP_REST_Request $request) {
    $row = zerobizo_support_case(zerobizo_support_lookup($request['id']));
    if (!$row) return zerobizo_support_error('support_private', 404);
    return zerobizo_support_response(array('status' => $row['status'], 'messages' => $row['messages']));
}

add_action('rest_api_init', function () {
    $routes = array('support-status' => array('GET', 'zerobizo_support_status'),
        'support-inbox' => array('GET', 'zerobizo_support_inbox'), 'support-ack' => array('POST', 'zerobizo_support_ack'),
        'support-reply' => array('POST', 'zerobizo_support_reply'));
    foreach ($routes as $path => $route) {
        register_rest_route('zerobizo/v2', '/' . $path, array(
            'methods' => $route[0], 'callback' => $route[1], 'permission_callback' => 'zerobizo_news_v2_permission',
        ));
    }
    register_rest_route('zerobizo/v2', '/support-thread', array(
        'methods' => 'GET', 'callback' => 'zerobizo_support_public_thread', 'permission_callback' => 'zerobizo_support_public_permission',
    ));
});

function zerobizo_support_privacy_headers() {
    $page = zerobizo_support_thread_page();
    // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Query parameters only select a private, capability-checked page.
    if (!isset($_GET['zbs_case']) && !isset($_GET['zbs_order']) && !isset($_GET['zbs_native_order']) && (!$page || !is_page($page->ID))) return;
    // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- WordPress page caches use this interoperability constant to exclude private pages.
    if (!defined('DONOTCACHEPAGE')) define('DONOTCACHEPAGE', true);
    nocache_headers();
    header('Cache-Control: private, no-store, max-age=0');
    header('Referrer-Policy: no-referrer');
    header('X-Robots-Tag: noindex, nofollow');
}
add_action('template_redirect', 'zerobizo_support_privacy_headers', 0);

function zerobizo_support_post_value($field) {
    // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- The handler checks its nonce and applies type-specific validation, including email-address and multiline-text sanitization.
    return isset($_POST[$field]) && is_string($_POST[$field]) ? wp_unslash($_POST[$field]) : '';
}

function zerobizo_support_redirect($url, $state) {
    wp_safe_redirect(add_query_arg('zbs_result', $state, $url), 303);
    exit;
}

function zerobizo_support_start($id, $kind, $title, $contact, $email, $order, $item, $message, $review_rating = 0) {
    $lock = zerobizo_support_lock();
    if (!$lock) return 'busy';
    try {
        if (zerobizo_support_lookup($id)) return 'sent';
        $timestamp = gmdate('c');
        $row = array('id' => $id, 'kind' => $kind, 'title' => $title, 'contact' => $contact, 'email' => $email,
            'order' => $order, 'item' => $item, 'status' => 'new', 'version' => 1, 'operations' => array(), 'created' => $timestamp,
            'messages' => array(array('id' => wp_generate_uuid4(), 'from' => 'customer', 'text' => $message, 'created' => $timestamp)));
        if ($review_rating) $row['reviewRating'] = (int) $review_rating;
        $post = wp_insert_post(wp_slash(array('post_type' => 'zb_support_case', 'post_status' => 'private',
            'post_name' => $id, 'post_title' => 'Zerobizo support', 'meta_input' => array('_zerobizo_support_case' => $row))), true);
        return $post && !is_wp_error($post) ? 'created' : 'busy';
    } finally { zerobizo_support_unlock($lock); }
}

function zerobizo_support_add_customer($id, $operation, $message) {
    if (!zerobizo_support_uuid($operation)) return 'invalid';
    $lock = zerobizo_support_lock();
    if (!$lock) return 'busy';
    try {
        $post = zerobizo_support_lookup($id);
        $row = zerobizo_support_case($post);
        if (!$row || $row['status'] === 'closed') return 'closed';
        foreach ($row['messages'] as $entry) {
            if ($entry['id'] === $operation) return 'sent';
        }
        if (count($row['messages']) >= 80) return 'full';
        $row['messages'][] = array('id' => $operation, 'from' => 'customer', 'text' => $message, 'created' => gmdate('c'));
        $row['status'] = 'new';
        $row['version']++;
        return update_post_meta($post->ID, '_zerobizo_support_case', wp_slash($row)) ? 'sent' : 'busy';
    } finally { zerobizo_support_unlock($lock); }
}

function zerobizo_support_submit() {
    if (strtoupper(sanitize_text_field(wp_unslash($_SERVER['REQUEST_METHOD'] ?? ''))) !== 'POST') {
        wp_die(esc_html(zerobizo_core_text('Brug chatformularen.', 'Use the chat form.')), '', array('response' => 405));
    }
    $reply = zerobizo_support_post_value('zbs_reply');
    $page = $reply !== '' ? zerobizo_support_thread_page() : zerobizo_support_page();
    if (!$page) zerobizo_support_redirect(home_url('/'), 'closed');
    $id = sanitize_key(zerobizo_support_post_value('zbs_case'));
    if (!zerobizo_support_uuid($id)) zerobizo_support_redirect(get_permalink($page), 'invalid');
    check_admin_referer('zerobizo_support_submit_' . $page->ID . '_' . $id);
    $base = get_permalink($page);
    $order_id = absint(zerobizo_support_post_value('zbs_order'));
    $order_key = sanitize_text_field(zerobizo_support_post_value('zbs_access'));
    $order = $order_id ? zerobizo_support_order($order_id, $order_key) : null;
    $native_id = sanitize_key(zerobizo_support_post_value('zbs_native_order'));
    $native_token = sanitize_text_field(zerobizo_support_post_value('zbs_native_access'));
    $native_order = $native_id ? zerobizo_support_native_order($native_id, $native_token) : null;
    if (($order_id && !$order) || ($native_id && !$native_order) || ($order && $native_order)) zerobizo_support_redirect($base, 'private');
    if ($order) $base = add_query_arg(array('zbs_order' => $order_id, 'zbs_access' => $order_key), $base);
    if ($native_order) $base = add_query_arg(array('zbs_native_order' => $native_id, 'zbs_native_access' => $native_token), $base);
    $access = true;
    if ($reply !== '') {
        if (!zerobizo_support_authorized($id, $reply)) zerobizo_support_redirect($base, 'private');
        $base = zerobizo_support_thread_url($page, $id);
    } else {
        $access = zerobizo_support_start_access($order ?: $native_order);
        if ($access === false) zerobizo_support_redirect($base, 'customer_required');
    }
    $message = zerobizo_support_message(zerobizo_support_post_value('zbs_message'));
    if ($message === '') zerobizo_support_redirect($base, 'invalid');
    if (zerobizo_support_post_value('zbs_website') !== '') zerobizo_support_redirect($base, 'sent');
    // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Validate the address as a literal IP before hashing it for the rate limit.
    $address = wp_unslash($_SERVER['REMOTE_ADDR'] ?? '');
    $network = is_string($address) && filter_var($address, FILTER_VALIDATE_IP) ? $address : '';
    $bucket = 'zerobizo_support_rate_' . substr(hash_hmac('sha256', $network, wp_salt('nonce')), 0, 24);
    $count = (int) get_transient($bucket);
    if ($count >= 10) zerobizo_support_redirect($base, 'busy');
    set_transient($bucket, $count + 1, 15 * MINUTE_IN_SECONDS);
    if ($reply !== '') {
        zerobizo_support_redirect($base, zerobizo_support_add_customer($id, sanitize_key(zerobizo_support_post_value('zbs_operation')), $message));
    }
    $kind = sanitize_key(zerobizo_support_post_value('zbs_kind'));
    if ($native_order) {
        $name = $native_order['name'];
        $email = $native_order['email'];
    } elseif ($access instanceof WP_User) {
        $name = wp_html_excerpt(sanitize_text_field($access->display_name) ?: $access->user_login, 100, '');
        $email = sanitize_email($access->user_email);
    } else {
        $name = $order ? trim(sanitize_text_field($order->get_billing_first_name() . ' ' . $order->get_billing_last_name())) : '';
        $email = $order ? sanitize_email($order->get_billing_email()) : '';
        $name = $name ?: sanitize_text_field(zerobizo_support_post_value('zbs_name'));
        $email = $email ?: sanitize_email(zerobizo_support_post_value('zbs_email'));
    }
    $title = sanitize_text_field(zerobizo_support_post_value('zbs_title'));
    if (!preg_match('/^.{1,100}$/uD', $name) || !is_email($email) || strlen($email) > 254 || !preg_match('/^.{1,140}$/uD', $title) ||
        !in_array($kind, array('support', 'rma'), true) || ($kind === 'rma' && !$order && !$native_order)) {
        zerobizo_support_redirect($base, 'invalid');
    }
    $item = '';
    if ($kind === 'rma') {
        $line_id = sanitize_text_field(zerobizo_support_post_value('zbs_item'));
        if ($native_order) {
            if ($line_id === '' || !isset($native_order['items'][$line_id])) zerobizo_support_redirect($base, 'invalid');
            $item = $native_order['items'][$line_id];
        } else {
            $line_id = absint($line_id);
            $lines = $order->get_items();
            if (!$line_id || !isset($lines[$line_id])) zerobizo_support_redirect($base, 'invalid');
            $item = wp_html_excerpt(sanitize_text_field($lines[$line_id]->get_name()), 200, '');
        }
        $serial = wp_html_excerpt(sanitize_text_field(zerobizo_support_post_value('zbs_serial')), 100, '');
        if ($serial) {
            $message = wp_html_excerpt($message, 2800, '') . "\n\n" . zerobizo_core_text('Serienummer / IMEI ', 'Serial number / IMEI ') . $serial;
        }
    }
    // Include the complete submitted contents so a cached copy of the public form cannot share a case between visitors.
    $fingerprint = hash_hmac('sha256', wp_json_encode(array($id, $native_id ?: $order_id, $kind, $title, $name, $email, $item, $message)), wp_salt('secure_auth'));
    $id = implode('-', array(substr($fingerprint, 0, 8), substr($fingerprint, 8, 4), substr($fingerprint, 12, 4),
        substr($fingerprint, 16, 4), substr($fingerprint, 20, 12)));
    $order_reference = $native_order['reference'] ?? ($order ? wp_html_excerpt(sanitize_text_field($order->get_order_number()), 100, '') : '');
    $status = zerobizo_support_start($id, $kind, $title, $name, $email, $order_reference, $item, $message);
    if (in_array($status, array('created', 'sent'), true)) $base = zerobizo_support_thread_url($page, $id);
    if ($status === 'created') {
        $subject = zerobizo_core_text('Dit private link til Zerobizo-support', 'Your private Zerobizo support link');
        $body = zerobizo_core_text('Vi har modtaget din henvendelse. Følg sagen via dit private link.', 'We received your request. Follow it through your private link.');
        wp_mail($email, $subject, $body . "\n\n" . $base);
        $status = 'sent';
    }
    zerobizo_support_redirect($base, $status);
}
add_action('admin_post_zerobizo_support_submit', 'zerobizo_support_submit');
add_action('admin_post_nopriv_zerobizo_support_submit', 'zerobizo_support_submit');

function zerobizo_support_query($field) {
    // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only request parameters, with separate capability checks for the selected conversation or order.
    return isset($_GET[$field]) && is_string($_GET[$field]) ? sanitize_text_field(wp_unslash($_GET[$field])) : '';
}

function zerobizo_support_label($status) {
    $labels = array(
        'new' => zerobizo_core_text('Ny', 'New'),
        'waiting' => zerobizo_core_text('Afventer svar', 'Awaiting reply'),
        'closed' => zerobizo_core_text('Afsluttet', 'Closed'),
    );
    return $labels[$status] ?? '';
}

function zerobizo_support_public_assets() {
    wp_enqueue_style('zerobizo-support', plugins_url('support.css', __FILE__), array(), ZEROBIZO_CORE_VERSION);
}

function zerobizo_support_form($page, $row, $order, $customer = null, $native_order = null) {
    $id = $row ? $row['id'] : wp_generate_uuid4();
    ?>
    <form class="zb-support-form" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" method="post">
        <input type="hidden" name="action" value="zerobizo_support_submit">
        <input type="hidden" name="zbs_case" value="<?php echo esc_attr($id); ?>">
        <?php wp_nonce_field('zerobizo_support_submit_' . $page->ID . '_' . $id, '_wpnonce', false); ?>
        <?php if ($row) : ?>
            <input type="hidden" name="zbs_reply" value="<?php echo esc_attr(zerobizo_support_token($id)); ?>">
            <input type="hidden" name="zbs_operation" value="<?php echo esc_attr(wp_generate_uuid4()); ?>">
        <?php else : ?>
            <?php if ($order || $native_order) : ?>
                <?php if ($native_order) : ?>
                    <input type="hidden" name="zbs_native_order" value="<?php echo esc_attr($native_order['id']); ?>">
                    <input type="hidden" name="zbs_native_access" value="<?php echo esc_attr($native_order['token']); ?>">
                <?php else : ?>
                    <input type="hidden" name="zbs_order" value="<?php echo esc_attr($order->get_id()); ?>">
                    <input type="hidden" name="zbs_access" value="<?php echo esc_attr(zerobizo_support_order_token($order)); ?>">
                <?php endif; ?>
                <p><?php echo esc_html(zerobizo_core_text('Ordre ', 'Order ') . ($native_order['reference'] ?? $order->get_order_number())); ?></p>
                <label><?php echo esc_html(zerobizo_core_text('Hvad drejer det sig om?', 'What can we help with?')); ?>
                    <select name="zbs_kind">
                        <option value="support"><?php echo esc_html(zerobizo_core_text('Stil et spørgsmål', 'Ask a question')); ?></option>
                        <option value="rma" <?php selected(sanitize_key(zerobizo_support_query('zbs_kind')), 'rma'); ?>><?php echo esc_html(zerobizo_core_text('Opret RMA', 'Start a return request')); ?></option>
                    </select>
                </label>
                <label><?php echo esc_html(zerobizo_core_text('Vare ved RMA', 'Return item')); ?>
                    <select name="zbs_item">
                        <option value="0"><?php echo esc_html(zerobizo_core_text('Vælg en vare ved RMA', 'Select an item for a return request')); ?></option>
                        <?php foreach (($native_order['items'] ?? $order->get_items()) as $line_id => $line) : ?>
                            <option value="<?php echo esc_attr($line_id); ?>"><?php echo esc_html($native_order ? $line : $line->get_name()); ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <label><?php echo esc_html(zerobizo_core_text('Serienummer / IMEI ved RMA (valgfrit)', 'Serial number / IMEI for returns (optional)')); ?>
                    <input name="zbs_serial" maxlength="100">
                </label>
            <?php else : ?>
                <input type="hidden" name="zbs_kind" value="support">
            <?php endif; ?>
            <?php if (!$customer && !$native_order && (!$order || !trim($order->get_billing_first_name() . ' ' . $order->get_billing_last_name()))) : ?>
                <label><?php echo esc_html(zerobizo_core_text('Navn', 'Name')); ?><input name="zbs_name" maxlength="100" autocomplete="name" required></label>
            <?php endif; ?>
            <?php if (!$customer && !$native_order && (!$order || !$order->get_billing_email())) : ?>
                <label><?php echo esc_html(zerobizo_core_text('E-mail', 'Email')); ?><input name="zbs_email" type="email" maxlength="254" autocomplete="email" required></label>
            <?php endif; ?>
            <label><?php echo esc_html(zerobizo_core_text('Emne', 'Subject')); ?><input name="zbs_title" maxlength="140" required></label>
        <?php endif; ?>
        <label><?php echo esc_html(zerobizo_core_text('Din besked', 'Your message')); ?><textarea name="zbs_message" rows="4" maxlength="3000" required></textarea></label>
        <div hidden><label>Website<input name="zbs_website" autocomplete="off" tabindex="-1"></label></div>
        <?php if (!$row) : ?>
            <p><?php echo esc_html(zerobizo_core_text('Vi bruger din e-mail til at sende et privat link og give besked om svar.', 'We use your email to send a private link and let you know when we reply.')); ?>
            <?php if (get_privacy_policy_url()) : ?><a href="<?php echo esc_url(get_privacy_policy_url()); ?>"><?php echo esc_html(zerobizo_core_text('Privatlivspolitik', 'Privacy policy')); ?></a><?php endif; ?></p>
        <?php endif; ?>
        <button type="submit"><?php echo esc_html(zerobizo_core_text('Send besked', 'Send message')); ?></button>
    </form>
    <?php
}

function zerobizo_support_shortcode() {
    $id = sanitize_key(zerobizo_support_query('zbs_case'));
    $active_page = zerobizo_support_page();
    $page = $id ? zerobizo_support_thread_page() : $active_page;
    if (!$page) return '<p>' . esc_html(zerobizo_core_text('Support er endnu ikke åben.', 'Support is currently closed.')) . '</p>';
    $order_id = absint(zerobizo_support_query('zbs_order'));
    $row = $id && zerobizo_support_authorized($id, zerobizo_support_query('zbs_key'))
        ? zerobizo_support_case(zerobizo_support_lookup($id)) : null;
    $order = $order_id ? zerobizo_support_order($order_id, zerobizo_support_query('zbs_access')) : null;
    $native_id = sanitize_key(zerobizo_support_query('zbs_native_order'));
    $native_order = $native_id ? zerobizo_support_native_order($native_id, zerobizo_support_query('zbs_native_access')) : null;
    if (($id && !$row) || ($order_id && !$order) || ($native_id && !$native_order) || ($order && $native_order)) {
        return '<p>' . esc_html(zerobizo_core_text('Det private link kunne ikke åbnes.', 'The private link could not be opened.')) . '</p>';
    }
    if (!$row && !$order && !$native_order && get_queried_object_id() !== $page->ID) {
        return '<a href="' . esc_url(get_permalink($page)) . '">' . esc_html(zerobizo_core_text('Åbn chat', 'Open chat')) . '</a>';
    }
    $customer = null;
    if (!$row) {
        $access = zerobizo_support_start_access($order ?: $native_order);
        if ($access === false) {
            $help = zerobizo_core_text('Chatten er for kunder. Brug det private link fra din ordrebekræftelse, eller log ind med en kundekonto, der har fået adgang.',
                'Chat is available to customers. Use the private link from your order confirmation, or sign in with a customer account that has been granted access.');
            $login = !is_user_logged_in() ? '<p><a href="' . esc_url(wp_login_url(get_permalink($page))) . '">' .
                esc_html(zerobizo_core_text('Log ind', 'Sign in')) . '</a></p>' : '';
            return '<section class="zb-support-box"><p>' . esc_html($help) . '</p>' . $login . '</section>';
        }
        if ($access instanceof WP_User) $customer = $access;
    }
    $notices = array('sent' => zerobizo_core_text('Beskeden er gemt.', 'Your message was saved.'),
        'invalid' => zerobizo_core_text('Kontrollér oplysningerne, og prøv igen.', 'Check the information and try again.'),
        'closed' => zerobizo_core_text('Henvendelsen er afsluttet.', 'The conversation is closed.'),
        'full' => zerobizo_core_text('Denne samtale er fuld. Opret en ny henvendelse.', 'This conversation is full. Start a new conversation.'),
        'busy' => zerobizo_core_text('Vent lidt, og prøv igen.', 'Wait a moment and try again.'));
    $notice = sanitize_key(zerobizo_support_query('zbs_result'));
    zerobizo_support_public_assets();
    if ($row) wp_enqueue_script('zerobizo-support', plugins_url('support.js', __FILE__), array(), ZEROBIZO_CORE_VERSION, true);
    ob_start();
    ?>
    <section class="zb-support-box">
        <?php if (isset($notices[$notice])) : ?><p role="status"><?php echo esc_html($notices[$notice]); ?></p><?php endif; ?>
        <?php if ($row) : ?>
            <h2><?php echo esc_html($row['title']); ?></h2>
            <p data-zbs-status><?php echo esc_html(zerobizo_support_label($row['status'])); ?></p>
            <ol class="zb-support-messages" data-zbs-feed
                data-url="<?php echo esc_url(add_query_arg('id', $id, rest_url('zerobizo/v2/support-thread'))); ?>"
                data-key="<?php echo esc_attr(zerobizo_support_token($id)); ?>"
                data-staff="<?php echo esc_attr(zerobizo_core_text('Butikken', 'The store')); ?>"
                data-customer="<?php echo esc_attr(zerobizo_core_text('Dig', 'You')); ?>"
                data-new="<?php echo esc_attr(zerobizo_support_label('new')); ?>"
                data-waiting="<?php echo esc_attr(zerobizo_support_label('waiting')); ?>"
                data-closed="<?php echo esc_attr(zerobizo_support_label('closed')); ?>">
                <?php foreach ($row['messages'] as $message) : ?>
                    <li><strong><?php echo esc_html($message['from'] === 'staff' ? zerobizo_core_text('Butikken', 'The store') : zerobizo_core_text('Dig', 'You')); ?></strong>
                        <p><?php echo esc_html($message['text']); ?></p></li>
                <?php endforeach; ?>
            </ol>
            <p><?php echo esc_html(zerobizo_core_text('Gem det private link, så du kan vende tilbage til sagen.', 'Save the private link so you can return to this conversation.')); ?></p>
        <?php endif; ?>
        <?php if (!$row || $row['status'] !== 'closed') zerobizo_support_form($page, $row, $order, $customer, $native_order); ?>
        <?php if ($row && $active_page) : ?><p><a href="<?php echo esc_url(get_permalink($active_page)); ?>"><?php echo esc_html(zerobizo_core_text('Ny henvendelse', 'Start a new conversation')); ?></a></p><?php endif; ?>
    </section>
    <?php
    return (string) ob_get_clean();
}
add_shortcode('zerobizo_support', 'zerobizo_support_shortcode');
add_shortcode('zerobizo_chat', 'zerobizo_support_shortcode');

function zerobizo_support_order_links($order) {
    $page = zerobizo_support_page();
    if (!$page || !($order instanceof WC_Order)) return array();
    $base = add_query_arg(array('zbs_order' => $order->get_id(), 'zbs_access' => zerobizo_support_order_token($order)), get_permalink($page));
    return array(
        zerobizo_core_text('Stil et spørgsmål til ordren', 'Ask a question about this order') => $base,
        zerobizo_core_text('Opret RMA', 'Start a return request') => add_query_arg('zbs_kind', 'rma', $base),
    );
}

function zerobizo_support_native_order_links($id, $token) {
    $page = zerobizo_support_page();
    $order = $page ? zerobizo_support_native_order($id, $token) : null;
    if (!$order) return array();
    $url = add_query_arg(array('zbs_native_order' => $id, 'zbs_native_access' => $token), get_permalink($page));
    $links = array(zerobizo_core_text('Stil et spørgsmål til ordren', 'Ask a question about this order') => $url);
    if ($order['items']) $links[zerobizo_core_text('Opret RMA', 'Start a return request')] = add_query_arg('zbs_kind', 'rma', $url);
    return $links;
}

function zerobizo_support_print_order_links($order, $plain = false) {
    foreach (zerobizo_support_order_links($order) as $label => $url) {
        if ($plain) {
            echo "\n" . esc_html($label) . ' ' . esc_url($url, array('http', 'https'), 'db') . "\n";
        } else {
            echo '<p><a href="' . esc_url($url) . '">' . esc_html($label) . '</a></p>';
        }
    }
}

add_action('woocommerce_email_after_order_table', function ($order, $to_admin, $plain) {
    if (!$to_admin) zerobizo_support_print_order_links($order, $plain);
}, 20, 3);

function zerobizo_support_customer_order_links($id) {
    if (!function_exists('wc_get_order')) return;
    $order = wc_get_order($id);
    if (!($order instanceof WC_Order)) return;
    $current_user = get_current_user_id();
    $order_key = sanitize_text_field(zerobizo_support_query('key'));
    if (($current_user && $current_user === (int) $order->get_customer_id()) ||
        ($order_key && hash_equals($order->get_order_key(), $order_key))) {
        zerobizo_support_print_order_links($order);
    }
}
add_action('woocommerce_thankyou', 'zerobizo_support_customer_order_links', 20);
add_action('woocommerce_view_order', 'zerobizo_support_customer_order_links', 20);

add_action('wp_enqueue_scripts', function () {
    if (zerobizo_support_widget_enabled() && zerobizo_support_page()) zerobizo_support_public_assets();
});
add_action('wp_footer', function () {
    $page = zerobizo_support_page();
    if (!$page || !zerobizo_support_widget_enabled() || is_page($page->ID)) return;
    ?>
    <a class="zb-support-launcher" href="<?php echo esc_url(get_permalink($page)); ?>"><?php echo esc_html(zerobizo_core_text('Chat med butikken', 'Chat with the store')); ?></a>
    <?php
});

function zerobizo_support_admin_url() {
    return add_query_arg('page', 'zerobizo-support', admin_url('admin.php'));
}

function zerobizo_support_parse_customers($input) {
    if (strlen($input) > 40000) return null;
    $names = array();
    foreach (array_map('trim', explode("\n", $input)) as $login) {
        if ($login === '') continue;
        if (strlen($login) > 60) return null;
        $names[strtolower($login)] = $login;
    }
    if (!$names) return array();
    $ids = array();
    foreach (get_users(array('login__in' => array_values($names))) as $user) {
        $login = strtolower($user->user_login);
        if (!isset($names[$login]) || !zerobizo_support_customer_eligible($user)) return null;
        $ids[] = (int) $user->ID;
        unset($names[$login]);
    }
    return $names ? null : $ids;
}

function zerobizo_support_store_settings($mode, $customers, $widget) {
    $settings = array('mode' => $mode, 'customers' => array_values(array_unique($customers)), 'widget' => $widget);
    return update_option('zerobizo_support_settings', $settings, false) || get_option('zerobizo_support_settings', array()) === $settings;
}

function zerobizo_support_admin_save() {
    if (!current_user_can('manage_options')) {
        wp_die(esc_html(zerobizo_core_text('Adgang nægtet.', 'Access denied.')), '', array('response' => 403));
    }
    check_admin_referer('zerobizo_support_admin');
    $id = absint(zerobizo_support_post_value('zbs_page'));
    $mode = zerobizo_support_post_value('zbs_mode');
    if (($id && !zerobizo_support_page($id)) || !in_array($mode, array('public', 'customers'), true)) {
        zerobizo_support_redirect(zerobizo_support_admin_url(), 'invalid');
    }
    $customers = zerobizo_support_parse_customers(zerobizo_support_post_value('zbs_customers'));
    if ($customers === null) zerobizo_support_redirect(zerobizo_support_admin_url(), 'accounts');
    $widget = zerobizo_support_post_value('zbs_widget') === '1';
    $saved = zerobizo_community_admin_lock('chat', static function () use ($mode, $customers, $widget, $id) {
        if (!zerobizo_support_store_settings($mode, $customers, $widget)) return false;
        zerobizo_set_feature_page('zerobizo_support_page', $id);
        return (int) get_option('zerobizo_support_page', 0) === $id;
    });
    if ($saved !== true) zerobizo_support_redirect(zerobizo_support_admin_url(), 'busy');
    zerobizo_support_redirect(zerobizo_support_admin_url(), 'sent');
}
add_action('admin_post_zerobizo_support_admin', 'zerobizo_support_admin_save');

function zerobizo_support_admin() {
    if (!current_user_can('manage_options')) return;
    $page = zerobizo_support_page();
    $mode = zerobizo_support_mode();
    $login_names = array();
    foreach (zerobizo_support_customers() as $id) {
        $user = get_userdata($id);
        if (zerobizo_support_customer_eligible($user)) $login_names[] = $user->user_login;
    }
    $result = sanitize_key(zerobizo_support_query('zbs_result'));
    ?>
    <div class="wrap">
        <h1><?php echo esc_html(zerobizo_core_text('Chat', 'Chat')); ?></h1>
        <p><?php echo esc_html(zerobizo_core_text('Vælg den udgivne side til chat. Siden skal indeholde kortkoden', 'Select the published chat page. The page must include the shortcode')); ?> <code>[zerobizo_chat]</code>.</p>
        <?php if (function_exists('zerobizo_community_page_button')) { zerobizo_community_page_button('chat'); } ?>
        <?php if ($result === 'invalid') : ?>
            <p role="status"><?php echo esc_html(zerobizo_core_text('Vælg en udgivet chatside og en adgangsindstilling.', 'Select a published chat page and an access setting.')); ?></p>
        <?php elseif ($result === 'accounts') : ?>
            <p role="status"><?php echo esc_html(zerobizo_core_text('Angiv eksisterende WordPress-brugernavne med gyldig e-mail, ét pr. linje.', 'Enter existing WordPress usernames with valid emails, one per line.')); ?></p>
        <?php elseif ($result === 'busy') : ?>
            <p role="status"><?php echo esc_html(zerobizo_core_text('Chatindstillingerne kunne ikke gemmes. Prøv igen.', 'Chat settings could not be saved. Try again.')); ?></p>
        <?php elseif ($result === 'sent') : ?>
            <p role="status"><?php echo esc_html(zerobizo_core_text('Chatindstillingerne er gemt.', 'Chat settings were saved.')); ?></p>
        <?php endif; ?>
        <form action="<?php echo esc_url(admin_url('admin-post.php')); ?>" method="post">
            <input type="hidden" name="action" value="zerobizo_support_admin">
            <?php wp_nonce_field('zerobizo_support_admin'); ?>
            <label for="zbs-page"><?php echo esc_html(zerobizo_core_text('Chatside', 'Chat page')); ?></label>
            <?php echo wp_kses(wp_dropdown_pages(array(
                'name' => 'zbs_page', 'id' => 'zbs-page',
                'show_option_none' => esc_html(zerobizo_core_text('Chat lukket', 'Chat closed')), 'option_none_value' => '0',
                'selected' => (int) ($page->ID ?? 0), 'echo' => false,
            )), array('select' => array('id' => true, 'name' => true, 'class' => true),
                'option' => array('value' => true, 'selected' => true, 'class' => true))); ?>
            <fieldset>
                <legend><?php echo esc_html(zerobizo_core_text('Hvem kan starte en chat?', 'Who can start a chat?')); ?></legend>
                <p><label><input type="radio" name="zbs_mode" value="public" <?php checked($mode, 'public'); ?>>
                    <?php echo esc_html(zerobizo_core_text('Åben for alle', 'Open to everyone')); ?></label></p>
                <p><label><input type="radio" name="zbs_mode" value="customers" <?php checked($mode, 'customers'); ?>>
                    <?php echo esc_html(zerobizo_core_text('Kun kunder', 'Customers only')); ?></label></p>
            </fieldset>
            <p><label for="zbs-customers"><?php echo esc_html(zerobizo_core_text('WordPress-brugere med kundeadgang', 'WordPress users with customer access')); ?></label></p>
            <textarea name="zbs_customers" id="zbs-customers" class="large-text" rows="5" maxlength="40000" aria-describedby="zbs-customers-help"><?php echo esc_textarea(implode("\n", $login_names)); ?></textarea>
            <p id="zbs-customers-help" class="description"><?php echo esc_html(zerobizo_core_text('Ved Kun kunder kan man bruge sit private ordrelink eller logge ind med et godkendt brugernavn. Skriv ét eksisterende WordPress-brugernavn pr. linje.', 'In customers-only mode, customers can use a private order link or sign in with an approved username. Enter one existing WordPress username per line.')); ?></p>
            <p><label><input type="checkbox" name="zbs_widget" value="1" <?php checked(zerobizo_support_widget_enabled()); ?>>
                <?php echo esc_html(zerobizo_core_text('Vis en chatknap på hjemmesiden', 'Show a chat button on the website')); ?></label></p>
            <?php submit_button(zerobizo_core_text('Gem', 'Save')); ?>
        </form>
        <?php if ($page) : ?><p><a href="<?php echo esc_url(get_permalink($page)); ?>"><?php echo esc_html(zerobizo_core_text('Åbn chatsiden', 'Open the chat page')); ?></a></p><?php endif; ?>
        <?php if (zerobizo_drift_ready()) : ?>
            <?php zerobizo_web_support_panel(); ?>
        <?php elseif (zerobizo_drift_online()) : ?>
            <?php zerobizo_drift_panel(); ?>
        <?php else : ?>
            <p><?php echo esc_html(zerobizo_core_text('Behandl henvendelser under Support og RMA i Windows-programmet.', 'Process conversations under Support and returns in the Windows app.')); ?></p>
        <?php endif; ?>
    </div>
    <?php
}

add_action('admin_menu', function () {
    $label = zerobizo_core_text('Chat', 'Chat');
    add_submenu_page('zerobizo', $label, $label, 'manage_options', 'zerobizo-support', 'zerobizo_support_admin');
}, 25);
