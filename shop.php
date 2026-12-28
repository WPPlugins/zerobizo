<?php
defined('ABSPATH') || exit;
require_once __DIR__ . '/shop-online.php';

add_action('init', static function () {
    $capabilities = array_fill_keys(array('edit_post', 'read_post', 'delete_post', 'edit_posts', 'publish_posts',
        'read_private_posts', 'edit_others_posts', 'delete_posts', 'create_posts'), 'manage_options');
    register_post_type('zb_shop_order', array('public' => false, 'show_in_rest' => false, 'show_ui' => false,
        'publicly_queryable' => false, 'exclude_from_search' => true, 'rewrite' => false, 'query_var' => false,
        'supports' => false, 'capabilities' => $capabilities, 'map_meta_cap' => false));
});

function zerobizo_shop_uuid($value) {
    return is_string($value) && (bool) preg_match('/\A[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}\z/', $value);
}

function zerobizo_shop_page() {
    if (!zerobizo_drift_pc() && !zerobizo_drift_ready()) return null;
    $id = zerobizo_drift_online() ? zerobizo_online_page_id('shop') : (int) get_option('zerobizo_desktop_page_shop', 0);
    if (!$id || !function_exists('zerobizo_desktop_page_visible') || !zerobizo_desktop_page_visible('shop', $id)) return null;
    return get_post($id);
}

function zerobizo_shop_receipt_page() {
    if (!zerobizo_drift_pc()) return zerobizo_shop_page();
    $current = (int) get_option('zerobizo_desktop_page_shop', 0);
    $previous = (int) get_option('zerobizo_desktop_previous_shop', 0);
    $view = (int) get_queried_object_id();
    $id = $view && ($view === $current || $view === $previous) ? $view : 0;
    $page = $id ? get_post($id) : null;
    return $page && $page->post_type === 'page' && $page->post_status === 'publish' && $page->post_password === '' &&
        has_shortcode($page->post_content, 'zerobizo_shop') ? $page : null;
}

function zerobizo_shop_site() {
    if (!zerobizo_shop_uuid(get_option('zerobizo_shop_site', ''))) add_option('zerobizo_shop_site', wp_generate_uuid4(), '', false);
    return get_option('zerobizo_shop_site', '');
}

function zerobizo_shop_snapshot() {
    if (!zerobizo_drift_pc()) {
        $items = zerobizo_shop_online_items();
        return array('items'=>$items, 'invoice'=>true, 'shipping'=>false, 'deliveryFee'=>0, 'revision'=>hash('sha256', wp_json_encode($items)));
    }
    $value = get_option('zerobizo_shop_snapshot', array());
    return is_array($value) && isset($value['items'], $value['shipping'], $value['deliveryFee'], $value['revision'])
        ? $value : array('items' => array(), 'shipping' => false, 'deliveryFee' => 0, 'revision' => '');
}

function zerobizo_shop_post($id) {
    if (!zerobizo_shop_uuid($id)) return null;
    $post = get_page_by_path($id, OBJECT, array('zb_shop_order'));
    return $post && $post->post_type === 'zb_shop_order' && $post->post_status === 'private' ? $post : null;
}

function zerobizo_shop_row($post) {
    if (!$post) return null;
    $row = get_post_meta($post->ID, '_zerobizo_shop_order', true);
    return is_array($row) ? $row : null;
}

function zerobizo_shop_token($id) {
    return hash_hmac('sha256', 'zerobizo-shop-order|' . $id, wp_salt('secure_auth'));
}

function zerobizo_shop_private_order($id, $token) {
    if (!zerobizo_shop_uuid($id) || !is_string($token) || strlen($token) !== 64 || !hash_equals(zerobizo_shop_token($id), $token)) return null;
    if (!zerobizo_drift_pc()) {
        if (!zerobizo_shop_online_buyer()) return null;
        $receipt = zerobizo_online_receipt($id);
        return is_array($receipt) ? $receipt + array('id'=>$id, 'delivery'=>'collect', 'deliveryNote'=>'') : null;
    }
    return zerobizo_shop_row(zerobizo_shop_post($id));
}

function zerobizo_shop_verified_order($id, $token) {
    $row = zerobizo_shop_private_order($id, $token);
    if (!$row || in_array($row['status'], array('pending', 'rejected'), true)) return null;
    return array('id' => $id, 'email' => $row['email'], 'name' => $row['name'], 'reference' => $id,
        'item' => $row['lines'][0]['name'], 'items' => array_column($row['lines'], 'name', 'id'));
}

function zerobizo_shop_response($result) {
    $response = rest_ensure_response($result);
    $response->header('Cache-Control', 'private, no-store');
    $response->header('Referrer-Policy', 'no-referrer');
    return $response;
}

function zerobizo_shop_status() {
    $page = zerobizo_shop_page();
    return zerobizo_shop_response(array('site' => zerobizo_shop_site(), 'enabled' => (bool) $page, 'url' => $page ? get_permalink($page) : ''));
}

function zerobizo_shop_number($value, $maximum = 999999999) {
    return is_int($value) && $value >= 0 && $value <= $maximum;
}

function zerobizo_shop_publish($request) {
    if (!zerobizo_drift_pc()) return zerobizo_news_v2_error('zb_shop_offline', 403);
    if (strlen($request->get_body()) > 2600000) return zerobizo_news_v2_error('zb_shop_invalid', 400);
    $input = $request->get_json_params();
    $site = zerobizo_shop_site();
    $revision = $input['revision'] ?? '';
    $items = $input['items'] ?? null;
    $shipping = $input['shipping'] ?? null;
    $delivery = $input['deliveryFee'] ?? null;
    if (($input['site'] ?? null) !== $site || !is_string($revision) || !preg_match('/\A[a-f0-9]{64}\z/', $revision) ||
        !is_array($items) || count($items) > 500 || !is_bool($shipping) || !zerobizo_shop_number($delivery, 10000000) || (!$shipping && $delivery)) {
        return zerobizo_news_v2_error('zb_shop_invalid', 400);
    }
    $checked = array();
    $image_length = 0;
    foreach ($items as $row) {
        $id = $row['id'] ?? null;
        $name = $row['name'] ?? null;
        $sku = $row['sku'] ?? null;
        $price = $row['price'] ?? null;
        $stock = $row['stock'] ?? null;
        if (!zerobizo_shop_number($id) || !$id || isset($checked[$id]) || !is_string($name) || !is_string($sku) ||
            mb_strlen($name) > 200 || mb_strlen($sku) > 200 || !zerobizo_shop_number($price) || !zerobizo_shop_number($stock, 999999)) {
            return zerobizo_news_v2_error('zb_shop_invalid', 400);
        }
        $name = sanitize_text_field($name);
        $sku = sanitize_text_field($sku);
        $thumbnail = zerobizo_online_catalog_thumbnail($row['thumbnail'] ?? '');
        if ($name === '' || $thumbnail === null) return zerobizo_news_v2_error('zb_shop_invalid', 400);
        $image_length += strlen($thumbnail);
        if ($image_length > 2100000) return zerobizo_news_v2_error('zb_shop_invalid', 400);
        $checked[$id] = compact('id', 'name', 'sku', 'price', 'stock', 'thumbnail');
    }
    $snapshot = array('revision' => $revision, 'items' => $checked, 'shipping' => $shipping, 'deliveryFee' => $delivery);
    if (zerobizo_shop_snapshot() !== $snapshot && !update_option('zerobizo_shop_snapshot', $snapshot, false)) {
        return zerobizo_news_v2_error('zb_shop_unavailable', 500);
    }
    return zerobizo_shop_response(array('site' => $site, 'revision' => $revision));
}

function zerobizo_shop_inbox($request) {
    if (!zerobizo_drift_pc()) return zerobizo_news_v2_error('zb_shop_offline', 403);
    $site = zerobizo_shop_site();
    if ($request['site'] !== $site) return zerobizo_news_v2_error('zb_shop_invalid', 400);
    $cursor = max(0, min(100000, (int) $request['cursor']));
    $query = new WP_Query(array('post_type' => 'zb_shop_order', 'post_status' => 'private', 'fields' => 'ids',
        'posts_per_page' => 40, 'paged' => $cursor + 1, 'orderby' => 'ID', 'order' => 'ASC', 'no_found_rows' => true));
    update_meta_cache('post', $query->posts);
    $rows = array();
    foreach ($query->posts as $id) {
        $row = get_post_meta($id, '_zerobizo_shop_order', true);
        if (is_array($row)) $rows[] = $row;
    }
    return zerobizo_shop_response(array('site' => $site, 'rows' => $rows, 'next' => count($query->posts) === 40 ? $cursor + 1 : null));
}

function zerobizo_shop_transition($current, $next) {
    $states = array('pending' => array('accepted', 'rejected'), 'accepted' => array('paid', 'cancelled'),
        'paid' => array('fulfilled', 'cancelled'), 'fulfilled' => array('returned'));
    return in_array($next, $states[$current] ?? array(), true);
}

function zerobizo_shop_update($request) {
    if (!zerobizo_drift_pc()) return zerobizo_news_v2_error('zb_shop_offline', 403);
    $input = $request->get_json_params();
    $site = zerobizo_shop_site();
    $id = $input['id'] ?? '';
    $revision = $input['revision'] ?? null;
    $status = $input['status'] ?? '';
    $note = $input['deliveryNote'] ?? '';
    if (($input['site'] ?? null) !== $site || !zerobizo_shop_uuid($id) || !zerobizo_shop_number($revision) ||
        !is_string($status) || !is_string($note) || mb_strlen($note) > 250) return zerobizo_news_v2_error('zb_shop_invalid', 400);
    $post = zerobizo_shop_post($id);
    $row = zerobizo_shop_row($post);
    if (!$row) return zerobizo_news_v2_error('zb_shop_invalid', 404);
    $note = sanitize_text_field($note);
    if ($row['revision'] === $revision && $row['status'] === $status && $row['deliveryNote'] === $note) {
        return zerobizo_shop_response(array('site' => $site, 'row' => $row));
    }
    if ($row['revision'] + 1 !== $revision || !zerobizo_shop_transition($row['status'], $status)) {
        return zerobizo_news_v2_error('zb_shop_conflict', 409);
    }
    $previous = $row;
    if ($status === 'accepted' && !empty($row['discountCode'])) {
        $discount = $input['discount'] ?? null;
        if (!is_array($discount) || ($discount['code'] ?? '') !== $row['discountCode'] ||
            !zerobizo_shop_number($discount['amount'] ?? null) || ($discount['amount'] ?? 0) === 0 ||
            !isset($discount['lines']) || !is_array($discount['lines']) || count($discount['lines']) !== count($row['lines']) ||
            !zerobizo_shop_number($discount['total'] ?? null) || $row['total'] - $discount['amount'] !== $discount['total']) {
            return zerobizo_news_v2_error('zb_shop_invalid', 400);
        }
        $distributed = 0;
        foreach ($row['lines'] as $index => $line) {
            $amount = $discount['lines'][$index] ?? null;
            if (!zerobizo_shop_number($amount, $line['price'] * $line['quantity'])) return zerobizo_news_v2_error('zb_shop_invalid', 400);
            $distributed += $amount;
            if ($amount) $row['lines'][$index]['discount'] = $amount;
        }
        if ($distributed !== $discount['amount']) return zerobizo_news_v2_error('zb_shop_invalid', 400);
        $row['discount'] = $discount['amount'];
        $row['total'] = $discount['total'];
    } elseif (isset($input['discount'])) {
        return zerobizo_news_v2_error('zb_shop_invalid', 400);
    }
    $row['status'] = $status;
    $row['revision'] = $revision;
    $row['deliveryNote'] = $note;
    if (!update_post_meta($post->ID, '_zerobizo_shop_order', wp_slash($row), $previous)) {
        return zerobizo_news_v2_error('zb_shop_conflict', 409);
    }
    if ($status === 'paid' && get_post_meta($post->ID, '_zerobizo_receipt_requested', true) && function_exists('zerobizo_receipts_shop_mail')) {
        // Never roll back payment or request a new charge if optional receipt delivery failed.
        try {
            $sent = zerobizo_receipts_shop_mail($row);
        } catch (Throwable $exception) {
            $sent = false;
        }
        update_post_meta($post->ID, '_zerobizo_receipt_delivery', $sent ? 'sent' : 'failed');
    }
    return zerobizo_shop_response(array('site' => $site, 'row' => $row));
}

add_action('rest_api_init', static function () {
    $routes = array('status' => array('GET', 'zerobizo_shop_status'), 'catalog' => array('POST', 'zerobizo_shop_publish'),
        'inbox' => array('GET', 'zerobizo_shop_inbox'), 'update' => array('POST', 'zerobizo_shop_update'));
    foreach ($routes as $route => $definition) {
        register_rest_route('zerobizo/v2', '/shop-' . $route, array('methods' => $definition[0], 'callback' => $definition[1],
            'permission_callback' => in_array($route, array('catalog', 'update'), true) ? 'zerobizo_desktop_manage_permission' : 'zerobizo_news_v2_permission'));
    }
});

function zerobizo_shop_build_order($snapshot, $selected, $contact) {
    if (!is_array($selected) || count($selected) > 500 || $contact['name'] === '' || !is_email($contact['email']) ||
        mb_strlen($contact['name']) > 100 || strlen($contact['email']) > 254 || mb_strlen($contact['address']) > 400 ||
        !in_array($contact['delivery'], array('collect', 'ship'), true) ||
        ($contact['delivery'] === 'ship' && (!$snapshot['shipping'] || $contact['address'] === ''))) return null;
    $delivery = $contact['delivery'] === 'ship' ? $snapshot['deliveryFee'] : 0;
    if ($contact['delivery'] !== 'ship' && empty($snapshot['invoice'])) $contact['address'] = '';
    $lines = array();
    $total = $delivery;
    foreach ($selected as $id => $quantity) {
        if (!is_string($quantity) || strlen($quantity) > 2 || ($quantity !== '' && !ctype_digit($quantity))) return null;
        $quantity = (int) $quantity;
        if (!$quantity) continue;
        $product = $snapshot['items'][$id] ?? null;
        if (!$product || $quantity > $product['stock'] || count($lines) >= 30) return null;
        $lines[] = array('id' => $product['id'], 'sku' => $product['sku'], 'name' => $product['name'], 'price' => $product['price'], 'quantity' => $quantity);
        $total += $product['price'] * $quantity;
        if (!zerobizo_shop_number($total)) return null;
    }
    return $lines ? $contact + array('deliveryFee' => $delivery, 'total' => $total, 'lines' => $lines, 'deliveryNote' => '') : null;
}

function zerobizo_shop_store($id, $row) {
    if (!zerobizo_drift_pc()) return 'busy';
    $lock = 'zerobizo_shop_receive_' . $id;
    $held = (int) get_option($lock, 0);
    if ($held && $held < time() - MINUTE_IN_SECONDS) delete_option($lock);
    if (!add_option($lock, time(), '', false)) return 'busy';
    try {
        if (zerobizo_shop_post($id)) return 'exists';
        $row += array('id' => $id, 'revision' => 1, 'status' => 'pending', 'created' => gmdate('c'));
        $post = wp_insert_post(wp_slash(array('post_type' => 'zb_shop_order', 'post_status' => 'private', 'post_title' => 'Zerobizo web order',
            'post_name' => $id, 'meta_input' => array('_zerobizo_shop_order' => $row))), true);
        return is_wp_error($post) || !$post ? 'busy' : 'created';
    } finally { delete_option($lock); }
}

function zerobizo_shop_public_redirect($url) {
    wp_safe_redirect($url, 303);
    exit;
}

function zerobizo_shop_post_field($name) {
    // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Input is read only after the caller validates the public checkout nonce.
    return isset($_POST[$name]) && is_string($_POST[$name]) ? sanitize_text_field(wp_unslash($_POST[$name])) : '';
}

function zerobizo_shop_checkout() {
    if (!zerobizo_drift_pc()) wp_die('Access denied.', '', array('response'=>403));
    $page = zerobizo_shop_page();
    if (!$page) wp_die(esc_html(zerobizo_core_text('Webshoppen er lukket.', 'The store is closed.')), '', array('response' => 404));
    check_admin_referer('zerobizo_shop_checkout_' . $page->ID);
    $url = get_permalink($page);
    $fail = add_query_arg('zbo_result', 'invalid', $url);
    $snapshot = zerobizo_shop_snapshot();
    // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Validate each quantity and use server-owned item data.
    $selected = isset($_POST['zbo_quantity']) && is_array($_POST['zbo_quantity']) ? wp_unslash($_POST['zbo_quantity']) : array();
    $attempt = zerobizo_shop_post_field('zbo_attempt');
    if (!zerobizo_shop_uuid($attempt) || zerobizo_shop_post_field('zbo_company') !== '') zerobizo_shop_public_redirect($fail);
    $contact = array('name' => zerobizo_shop_post_field('zbo_name'), 'email' => sanitize_email(zerobizo_shop_post_field('zbo_email')),
        'address' => zerobizo_shop_post_field('zbo_address'), 'delivery' => zerobizo_shop_post_field('zbo_delivery'));
    $discount_code = strtoupper(trim(zerobizo_shop_post_field('zbo_discount_code')));
    if ($discount_code !== '') {
        if (!preg_match('/^[A-Z0-9][A-Z0-9-]{2,31}$/D', $discount_code)) zerobizo_shop_public_redirect($fail);
        $contact['discountCode'] = $discount_code;
    }
    $line_key = wp_json_encode(array($attempt, $contact, $selected));
    $hash = hash_hmac('sha256', 'zerobizo-shop-checkout|' . $line_key, wp_salt('nonce'));
    $id = substr($hash, 0, 8) . '-' . substr($hash, 8, 4) . '-' . substr($hash, 12, 4) . '-' . substr($hash, 16, 4) . '-' . substr($hash, 20, 12);
    $thanks = add_query_arg(array('zbo_order' => $id, 'zbo_access' => zerobizo_shop_token($id)), $url);
    if (zerobizo_shop_post($id)) zerobizo_shop_public_redirect($thanks);
    $order = zerobizo_shop_build_order($snapshot, $selected, $contact);
    if (!$order || !hash_equals($snapshot['revision'], zerobizo_shop_post_field('zbo_revision'))) zerobizo_shop_public_redirect($fail);
    // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Validate the socket address as an IP before hashing it.
    $ip = isset($_SERVER['REMOTE_ADDR']) && is_string($_SERVER['REMOTE_ADDR']) ? wp_unslash($_SERVER['REMOTE_ADDR']) : '';
    $key = 'zb_shop_submit_' . hash_hmac('sha256', filter_var($ip, FILTER_VALIDATE_IP) ? bin2hex(inet_pton($ip)) : 'unknown', wp_salt('nonce'));
    if (get_transient($key)) zerobizo_shop_public_redirect(add_query_arg('zbo_result', 'wait', $url));
    set_transient($key, 1, 15);
    $result = zerobizo_shop_store($id, $order);
    if ($result === 'busy') {
        delete_transient($key);
        zerobizo_shop_public_redirect(add_query_arg('zbo_result', 'wait', $url));
    }
    if ($result === 'created') {
        if (function_exists('zerobizo_receipts_page') && zerobizo_shop_post_field('zbo_receipt') === 'yes' && zerobizo_receipts_page()) {
            $post = zerobizo_shop_post($id);
            if ($post) add_post_meta($post->ID, '_zerobizo_receipt_requested', 1, true);
        }
        wp_mail($order['email'], zerobizo_core_text('Din forespørgsel til webshoppen', 'Your order request'),
            zerobizo_core_text('Se status via dit private link.', 'Check the status using your private link.') . "\n\n" . esc_url_raw($thanks));
    }
    zerobizo_shop_public_redirect($thanks);
}
add_action('admin_post_zerobizo_shop_checkout', 'zerobizo_shop_checkout');
add_action('admin_post_nopriv_zerobizo_shop_checkout', 'zerobizo_shop_checkout');

function zerobizo_shop_query_field($name) {
    // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only input selects a capability-checked receipt or display message.
    return isset($_GET[$name]) && is_string($_GET[$name]) ? sanitize_text_field(wp_unslash($_GET[$name])) : '';
}

add_action('template_redirect', static function () {
    $page = zerobizo_shop_receipt_page();
    if (!$page || !is_page($page->ID)) return;
    // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Standard interoperability flag for WordPress page caches.
    if (!defined('DONOTCACHEPAGE')) define('DONOTCACHEPAGE', true);
    nocache_headers();
    header('Cache-Control: private, no-store, max-age=0');
    if (zerobizo_shop_query_field('zbo_access') !== '') {
        header('Referrer-Policy: no-referrer');
        header('X-Robots-Tag: noindex, nofollow');
    }
});

function zerobizo_shop_status_labels() {
    return array('pending' => zerobizo_core_text('Afventer butikkens bekræftelse', 'Awaiting store confirmation'),
        'accepted' => zerobizo_core_text('Bekræftet · afventer betaling efter aftale', 'Confirmed · payment by arrangement'),
        'rejected' => zerobizo_core_text('Forespørgslen blev afvist', 'Request declined'), 'paid' => zerobizo_core_text('Betalt', 'Paid'),
        'fulfilled' => zerobizo_core_text('Udleveret eller sendt', 'Collected or shipped'), 'cancelled' => zerobizo_core_text('Annulleret', 'Cancelled'),
        'returned' => zerobizo_core_text('Returneret', 'Returned'));
}

function zerobizo_shop_money($amount) {
    return number_format_i18n($amount / 100, 2) . ' DKK';
}

function zerobizo_shop_receipt($order, $links) {
    $labels = zerobizo_shop_status_labels();
    $invoice = zerobizo_drift_ready();
    if ($invoice) $labels['accepted'] = zerobizo_core_text('Bestilt · afventer betaling på faktura', 'Ordered · awaiting invoice payment');
    ?>
    <article class="zbo-receipt">
        <h2><?php echo esc_html($invoice ? zerobizo_core_text('Din bestilling', 'Your order') : zerobizo_core_text('Din ordreforespørgsel', 'Your order request')); ?></h2>
        <p><strong><?php echo esc_html($labels[$order['status']]); ?></strong></p>
        <?php if (!$invoice && $order['status'] === 'paid') :
            $receipt_order = zerobizo_shop_post($order['id']);
            if ($receipt_order && get_post_meta($receipt_order->ID, '_zerobizo_receipt_delivery', true) === 'failed') : ?>
                <p><?php echo esc_html(zerobizo_core_text('Den digitale bon kunne ikke sendes. Kontakt butikken.', 'Your digital receipt could not be sent. Please contact the store.')); ?></p>
            <?php endif;
        endif; ?>
        <p><?php echo esc_html($invoice ? zerobizo_core_text('Fakturanummer', 'Invoice number') . ' · ' . $order['number'] :
            zerobizo_core_text('Ordrenummer', 'Order number') . ' · ' . $order['id']); ?></p>
        <ul><?php foreach ($order['lines'] as $line) : ?>
            <li><?php echo esc_html($line['quantity'] . ' × ' . $line['name'] . ' · ' . zerobizo_shop_money($line['price'] * $line['quantity'] - ($line['discount'] ?? 0))); ?></li>
        <?php endforeach; ?></ul>
        <?php if ($order['delivery'] === 'ship') : ?><p><?php echo esc_html(zerobizo_core_text('Fragt', 'Shipping') . ' · ' . zerobizo_shop_money($order['deliveryFee'])); ?></p><?php endif; ?>
        <?php if (!empty($order['discount'])) : ?><p><?php echo esc_html(zerobizo_core_text('Rabatkode', 'Discount code') . ' ' . $order['discountCode'] . ' · −' . zerobizo_shop_money($order['discount'])); ?></p>
        <?php elseif (!empty($order['discountCode']) && $order['status'] === 'pending') : ?><p><?php echo esc_html(zerobizo_core_text('Rabatkoden kontrolleres, når butikken behandler forespørgslen.', 'The store checks the discount code when it reviews the request.')); ?></p><?php endif; ?>
        <p><strong><?php echo esc_html(zerobizo_core_text('I alt', 'Total') . ' · ' . zerobizo_shop_money($order['total'])); ?></strong></p>
        <?php if ($invoice && !empty($order['invoice_text'])) : ?>
            <details open>
                <summary><?php echo esc_html(zerobizo_core_text('Faktura og betalingsoplysninger', 'Invoice and payment details')); ?></summary>
                <p><?php echo nl2br(esc_html($order['invoice_text'])); ?></p>
            </details>
        <?php endif; ?>
        <?php if ($order['deliveryNote'] !== '') : ?><p><?php echo esc_html($order['deliveryNote']); ?></p><?php endif; ?>
        <?php if ($links) : ?><p class="zbo-links"><?php foreach ($links as $label => $href) : ?>
            <a href="<?php echo esc_url($href); ?>"><?php echo esc_html($label); ?></a>
        <?php endforeach; ?></p><?php endif; ?>
    </article>
    <?php
}

function zerobizo_shop_shortcode() {
    $id = zerobizo_shop_query_field('zbo_order');
    $token = zerobizo_shop_query_field('zbo_access');
    $page = $id || $token ? zerobizo_shop_receipt_page() : zerobizo_shop_page();
    if (!$page || (int) get_queried_object_id() !== (int) $page->ID) return '<p>' . esc_html(zerobizo_core_text('Webshoppen er lukket.', 'The store is closed.')) . '</p>';
    wp_enqueue_style('zerobizo-shop', plugins_url('shop.css', __FILE__), array(), ZEROBIZO_CORE_VERSION);
    ob_start();
    if ($id || $token) {
        if (zerobizo_drift_online() && !is_user_logged_in() && zerobizo_shop_uuid($id) && preg_match('/^[a-f0-9]{64}$/D', $token)) {
            $url = add_query_arg(array('zbo_order'=>$id, 'zbo_access'=>$token), get_permalink($page));
            echo '<p><a href="' . esc_url(wp_login_url($url)) . '">' . esc_html(zerobizo_core_text('Log ind for at se din bestilling', 'Sign in to view your order')) . '</a></p>';
            return (string) ob_get_clean();
        }
        $order = zerobizo_shop_private_order($id, $token);
        if ($order) {
            $links = function_exists('zerobizo_support_native_order_links') ? zerobizo_support_native_order_links($id, $token) : array();
            zerobizo_shop_receipt($order, $links);
        } else {
            echo '<p>' . esc_html(zerobizo_core_text('Det private ordrelink kunne ikke åbnes.', 'The private order link could not be opened.')) . '</p>';
        }
    } elseif (zerobizo_drift_online()) {
        zerobizo_shop_online_render($page);
    } else {
        zerobizo_shop_public_form($page, zerobizo_shop_snapshot());
    }
    return (string) ob_get_clean();
}
add_shortcode('zerobizo_shop', 'zerobizo_shop_shortcode');

function zerobizo_shop_public_form($page, $snapshot) {
    $notices = array('invalid' => zerobizo_core_text('Kontrollér oplysningerne og varernes pris og lagerstatus, og prøv igen.', 'Check your details, prices and availability, then try again.'),
        'wait' => zerobizo_core_text('Vent et øjeblik, og prøv igen.', 'Wait a moment and try again.'));
    $result = zerobizo_shop_query_field('zbo_result');
    if (isset($notices[$result])) echo '<p role="status">' . esc_html($notices[$result]) . '</p>';
    if (!$snapshot['items']) {
        echo '<p>' . esc_html(zerobizo_core_text('Der er endnu ingen varer i webshoppen.', 'There are no products in the store yet.')) . '</p>';
        return;
    }
    $invoice = !empty($snapshot['invoice']);
    $can_order = !$invoice || zerobizo_shop_online_buyer();
    $available = false;
    ?>
    <form class="zbo-shop" action="<?php echo esc_url($invoice ? get_permalink($page) : admin_url('admin-post.php')); ?>" method="post">
        <?php if ($can_order) : ?>
        <?php if (!$invoice) : ?><input type="hidden" name="action" value="zerobizo_shop_checkout"><?php endif; ?>
        <input type="hidden" name="zbo_attempt" value="<?php echo esc_attr(wp_generate_uuid4()); ?>">
        <input type="hidden" name="zbo_revision" value="<?php echo esc_attr($snapshot['revision']); ?>">
        <?php if ($invoice) wp_nonce_field('zerobizo_shop_preview_' . $page->ID, 'zbo_preview', false);
        else wp_nonce_field('zerobizo_shop_checkout_' . $page->ID, '_wpnonce', false); ?>
        <?php endif; ?>
        <div class="zbo-grid">
            <?php foreach ($snapshot['items'] as $item) : ?>
                <article>
                    <?php if ($item['thumbnail']) : ?><img src="<?php echo esc_attr($item['thumbnail']); ?>" alt="" decoding="async" loading="lazy"><?php endif; ?>
                    <h2><?php echo esc_html($item['name']); ?></h2>
                    <strong><?php echo esc_html(zerobizo_shop_money($item['price'])); ?></strong>
                    <?php if ($item['stock'] > 0) : $available = true; ?>
                        <?php if ($can_order) : ?>
                        <label><?php echo esc_html(zerobizo_core_text('Antal', 'Quantity')); ?> <input name="zbo_quantity[<?php echo esc_attr($item['id']); ?>]" type="number" min="0" max="<?php echo esc_attr(min(99, $item['stock'])); ?>" value="0" aria-label="<?php echo esc_attr(zerobizo_core_text('Antal', 'Quantity') . ' · ' . $item['name']); ?>"></label>
                        <?php endif; ?>
                    <?php else : ?><span><?php echo esc_html(zerobizo_core_text('Udsolgt', 'Out of stock')); ?></span><?php endif; ?>
                </article>
            <?php endforeach; ?>
        </div>
        <?php if ($available && $invoice) : ?>
            <?php zerobizo_shop_online_contact($page, $can_order); ?>
        <?php elseif ($available) : ?>
            <fieldset>
                <legend><?php echo esc_html(zerobizo_core_text('Ordreforespørgsel', 'Order request')); ?></legend>
                <p><?php echo esc_html(zerobizo_core_text('Vælg antal ovenfor. Butikken bekræfter ordren og aftaler betaling med dig.', 'Choose quantities above. The store will confirm the order and arrange payment with you.')); ?></p>
                <label><?php echo esc_html(zerobizo_core_text('Navn', 'Name')); ?><input name="zbo_name" maxlength="100" required autocomplete="name"></label>
                <label><?php echo esc_html(zerobizo_core_text('E-mail', 'Email')); ?><input name="zbo_email" type="email" maxlength="254" required autocomplete="email"></label>
                <label><?php echo esc_html(zerobizo_core_text('Generel rabatkode (valgfri)', 'General discount code (optional)')); ?><input name="zbo_discount_code" maxlength="32" autocomplete="off"></label>
                <?php if ($snapshot['shipping']) : ?>
                    <label><?php echo esc_html(zerobizo_core_text('Levering', 'Delivery')); ?>
                        <select name="zbo_delivery">
                            <option value="collect"><?php echo esc_html(zerobizo_core_text('Afhentning', 'Collect in store')); ?></option>
                            <option value="ship"><?php echo esc_html(zerobizo_core_text('Forsendelse', 'Shipping') . ' · ' . zerobizo_shop_money($snapshot['deliveryFee'])); ?></option>
                        </select>
                    </label>
                    <label><?php echo esc_html(zerobizo_core_text('Leveringsadresse ved forsendelse', 'Delivery address for shipping')); ?><input name="zbo_address" maxlength="400" autocomplete="street-address"></label>
                <?php else : ?><input type="hidden" name="zbo_delivery" value="collect"><?php endif; ?>
                <label hidden><?php echo esc_html(zerobizo_core_text('Virksomhed', 'Company')); ?><input name="zbo_company" tabindex="-1" autocomplete="off"></label>
                <?php if (!$invoice && function_exists('zerobizo_receipts_page') && zerobizo_receipts_page()) : ?>
                    <label><input type="checkbox" name="zbo_receipt" value="yes"> <?php echo esc_html(zerobizo_core_text('Send mig et link og en kode til min digitale bon efter betaling. Bonen gemmes på butikkens hjemmeside i 14 dage, medmindre jeg selv gemmer den på mit kundekort.', 'Email me a link and code for my digital receipt after payment. The store keeps the receipt online for 14 days unless I save it to my customer card.')); ?></label>
                <?php endif; ?>
                <?php $privacy = get_privacy_policy_url(); if ($privacy) : ?><p><a href="<?php echo esc_url($privacy); ?>"><?php echo esc_html(zerobizo_core_text('Privatlivspolitik', 'Privacy policy')); ?></a></p><?php endif; ?>
                <button type="submit"><?php echo esc_html(zerobizo_core_text('Send ordreforespørgsel', 'Send order request')); ?></button>
            </fieldset>
        <?php endif; ?>
    </form>
    <?php
}
