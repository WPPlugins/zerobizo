<?php
/** Optional digital receipts on the merchant's own WordPress site. */
defined('ABSPATH') || exit;

function zerobizo_receipts_table() {
    global $wpdb;
    return $wpdb->prefix . 'zerobizo_receipts';
}

// This table is the authoritative access list. Never cache lookups after a receipt has been claimed or erased.
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

function zerobizo_receipts_install() {
    global $wpdb;
    if (get_option('zerobizo_receipts_schema') !== '1') {
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $table = zerobizo_receipts_table();
        $collation = $wpdb->get_charset_collate();
        dbDelta("CREATE TABLE $table (
            source char(64) NOT NULL,
            receipt_no varchar(32) NOT NULL,
            digest char(64) NOT NULL,
            purchased bigint unsigned NOT NULL,
            expires bigint unsigned NOT NULL,
            owner_id bigint unsigned NOT NULL DEFAULT 0,
            payload longtext NOT NULL,
            PRIMARY KEY  (source),
            UNIQUE KEY digest (digest),
            KEY expiry (owner_id,expires)
        ) $collation;");
        if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table))) !== $table) return;
        update_option('zerobizo_receipts_schema', '1', false);
    }
    if (!wp_next_scheduled('zerobizo_receipts_expire')) wp_schedule_event(time() + HOUR_IN_SECONDS, 'daily', 'zerobizo_receipts_expire');
}
add_action('init', 'zerobizo_receipts_install', 8);

function zerobizo_receipts_expire() {
    global $wpdb;
    $wpdb->query($wpdb->prepare('DELETE FROM %i WHERE owner_id=0 AND expires<=%d', zerobizo_receipts_table(), time()));
}
add_action('zerobizo_receipts_expire', 'zerobizo_receipts_expire');

function zerobizo_receipts_forget_owner($user) {
    global $wpdb;
    if ((int) $user > 0) $wpdb->delete(zerobizo_receipts_table(), array('owner_id' => (int) $user));
}
add_action('deleted_user', 'zerobizo_receipts_forget_owner');
add_action('remove_user_from_blog', 'zerobizo_receipts_forget_owner');

function zerobizo_receipts_page() {
    if (!zerobizo_drift_pc() || get_option('zerobizo_receipts_schema') !== '1') return null;
    $page = get_page_by_path('bon', OBJECT, array('page'));
    return $page && $page->post_status === 'publish' && $page->post_password === '' &&
        has_shortcode($page->post_content, 'zerobizo_bon') && wp_parse_url(get_permalink($page), PHP_URL_SCHEME) === 'https' ? $page : null;
}

function zerobizo_receipts_settings() {
    if (!current_user_can('manage_options')) return;
    $page = zerobizo_receipts_page();
    echo '<h3>' . esc_html(zerobizo_core_text('Digital bon og kundekort', 'Digital receipt and customer card')) . '</h3>';
    if ($page) {
        echo '<a href="' . esc_url(get_permalink($page)) . '">' . esc_html(zerobizo_core_text('Åbn kundekort', 'Open customer card')) . '</a>';
    } else {
        echo '<p>' . esc_html(zerobizo_core_text(
            'Udgiv en HTTPS-side med kortkoden [zerobizo_bon] på adressen /bon/. Giv Windows tilladelse til at administrere sider.',
            'Publish an HTTPS page with shortcode [zerobizo_bon] at /bon/. Allow Windows to manage pages.')) . '</p>';
    }
    echo '<p>' . esc_html(zerobizo_core_text(
        'Undtag siden fra cache. Kunden kan vælge at gemme bonen på sin WordPress-konto. Øvrige bonner udløber efter 14 dage. Anmeldelser og reklamationer kommer i supportindbakken.',
        'Exclude this page from caching. Customers may save receipts to their WordPress accounts. Other receipts expire in 14 days. Reviews and complaints go to the support inbox.')) . '</p>';
}

function zerobizo_receipts_digest($number, $code) {
    return hash_hmac('sha256', 'receipt|' . $number . '|' . $code, wp_salt('secure_auth'));
}

function zerobizo_receipts_valid_number($value) {
    return is_string($value) && preg_match('/\A(?:[1-9][0-9]{0,15}|W-[A-F0-9]{16})\z/', $value);
}

function zerobizo_receipts_issue($input, $online = false) {
    global $wpdb;
    if (!is_array($input) || !zerobizo_receipts_page()) return false;
    $now = time();
    $number = $input['number'] ?? '';
    $code = $input['code'] ?? '';
    $source = $input['source'] ?? '';
    $purchased = $input['purchased'] ?? 0;
    $total = $input['total'] ?? null;
    $currency = $input['currency'] ?? '';
    $shipping = $online ? ($input['shipping'] ?? 0) : 0;
    if (!zerobizo_receipts_valid_number($number) || $online !== (strpos($number, 'W-') === 0) ||
        !is_string($code) || !preg_match('/\A[0-9]{12}\z/', $code) ||
        !is_string($source) || !preg_match('/\A[a-f0-9]{64}\z/', $source) ||
        !is_int($purchased) || $purchased <= $now - 14 * DAY_IN_SECONDS || $purchased > $now + 120 ||
        !is_int($total) || $total < 0 || !is_int($shipping) || $shipping < 0 ||
        !is_string($currency) || !preg_match('/\A[A-Z]{3}\z/', $currency) || !is_bool($input['invoice'] ?? null) ||
        empty($input['lines']) || !is_array($input['lines']) || count($input['lines']) > 100) return false;
    $lines = array();
    $sum = $shipping;
    foreach ($input['lines'] as $line) {
        if (!is_array($line) || !is_string($line['name'] ?? null) || mb_strlen($line['name']) > 250 ||
            !is_int($line['quantity'] ?? null) || $line['quantity'] < 1 || $line['quantity'] > 999999 ||
            !is_int($line['gross'] ?? null) || $line['gross'] < 0) return false;
        $name = sanitize_text_field($line['name']);
        if ($name === '') return false;
        $lines[] = array('name' => $name, 'quantity' => $line['quantity'], 'gross' => $line['gross']);
        $sum += $line['gross'];
    }
    if ($total !== $sum) return false;
    $digest = zerobizo_receipts_digest($number, $code);
    $payload = wp_json_encode(array('currency' => $currency, 'total' => $total, 'shipping' => $shipping,
        'invoice' => $input['invoice'], 'lines' => $lines));
    if (!$payload) return false;
    $existing = $wpdb->get_row($wpdb->prepare('SELECT * FROM %i WHERE source=%s', zerobizo_receipts_table(), $source));
    if ($existing) {
        // Reprints are idempotent and can never extend the original access window or overwrite a card.
        return hash_equals($existing->digest, $digest) && (int) $existing->purchased === $purchased &&
            $existing->payload === $payload && (int) $existing->expires > $now;
    }
    return 1 === $wpdb->insert(zerobizo_receipts_table(), array(
        'source' => $source, 'receipt_no' => $number, 'digest' => $digest, 'purchased' => $purchased,
        'expires' => $purchased + 14 * DAY_IN_SECONDS, 'payload' => $payload,
    ));
}

function zerobizo_receipts_endpoint(WP_REST_Request $request) {
    $page = zerobizo_receipts_page();
    if ($request->get_method() === 'GET') return zerobizo_support_response(array('enabled' => (bool) $page, 'url' => $page ? get_permalink($page) : ''));
    if (!$page || !zerobizo_receipts_issue($request->get_json_params())) return zerobizo_support_error('receipt_invalid', 400);
    return zerobizo_support_response(array('ok' => true, 'url' => get_permalink($page)));
}

add_action('rest_api_init', static function () {
    foreach (array('status' => 'GET', 'issue' => 'POST') as $path => $method) {
        register_rest_route('zerobizo/v2', '/receipts-' . $path, array(
            'methods' => $method, 'callback' => 'zerobizo_receipts_endpoint', 'permission_callback' => 'zerobizo_desktop_manage_permission',
        ));
    }
});

function zerobizo_receipts_shop_mail($order) {
    $page = zerobizo_receipts_page();
    if (!$page || $order['status'] !== 'paid' || !is_email($order['email'])) return false;
    $number = 'W-' . strtoupper(substr(str_replace('-', '', $order['id']), 0, 16));
    $code = str_pad((string) random_int(0, 999999999999), 12, '0', STR_PAD_LEFT);
    $lines = array();
    foreach ($order['lines'] as $line) {
        $lines[] = array('name' => $line['name'], 'quantity' => $line['quantity'],
            'gross' => $line['quantity'] * $line['price'] - ($line['discount'] ?? 0));
    }
    if (!zerobizo_receipts_issue(array('source' => hash('sha256', 'webshop|' . $order['id']), 'number' => $number,
        'code' => $code, 'purchased' => time(), 'currency' => 'DKK', 'total' => $order['total'],
        'shipping' => $order['deliveryFee'], 'invoice' => false, 'lines' => $lines), true)) return false;
    $url = add_query_arg('zb_bon', $number, get_permalink($page));
    $message = zerobizo_core_text('Åbn din bon inden 14 dage. Du kan anmelde varer eller kontakte butikken.',
        'Open your receipt within 14 days to review products or contact the store.') . "\n\n" . esc_url_raw($url) .
        "\n" . zerobizo_core_text('Din kode er ', 'Your code is ') . $code;
    return wp_mail($order['email'], zerobizo_core_text('Din digitale bon ', 'Your digital receipt ') . $number, $message);
}

function zerobizo_receipts_lookup($number, $code) {
    global $wpdb;
    $ip = sanitize_text_field(wp_unslash($_SERVER['REMOTE_ADDR'] ?? ''));
    $bucket = 'zerobizo_bon_' . hash_hmac('sha256', $ip, wp_salt('nonce'));
    $attempts = (int) get_transient($bucket);
    if ($attempts >= 3) return null;
    $number = is_string($number) ? strtoupper($number) : '';
    if (preg_match('/\A[0-9]{1,16}\z/', $number)) $number = ltrim($number, '0');
    if (zerobizo_receipts_valid_number($number) && is_string($code) && preg_match('/\A[0-9]{12}\z/', $code)) {
        $row = $wpdb->get_row($wpdb->prepare('SELECT * FROM %i WHERE receipt_no=%s AND digest=%s AND expires>%d AND (owner_id=0 OR owner_id=%d)',
            zerobizo_receipts_table(), $number, zerobizo_receipts_digest($number, $code), time(), get_current_user_id()));
        if ($row) {
            delete_transient($bucket);
            return $row;
        }
    }
    set_transient($bucket, $attempts + 1, 12 * HOUR_IN_SECONDS);
    return null;
}

function zerobizo_receipts_my_card() {
    global $wpdb;
    if (!is_user_logged_in()) return array();
    return $wpdb->get_results($wpdb->prepare('SELECT * FROM %i WHERE owner_id=%d ORDER BY purchased DESC',
        zerobizo_receipts_table(), get_current_user_id()));
}

function zerobizo_receipts_save($row) {
    global $wpdb;
    $user = get_current_user_id();
    if (!$user || !$row || (int) $row->expires <= time() || (int) $row->owner_id !== 0) return false;
    return 1 === $wpdb->query($wpdb->prepare('UPDATE %i SET owner_id=%d WHERE source=%s AND owner_id=0 AND expires>%d',
        zerobizo_receipts_table(), $user, $row->source, time()));
}

function zerobizo_receipts_remove($source) {
    global $wpdb;
    $user = get_current_user_id();
    return $user && 1 === $wpdb->delete(zerobizo_receipts_table(), array('source' => $source, 'owner_id' => $user));
}

// For follow-up posts issue a short-lived access proof. Do not copy the PIN to the document, URL, or cookies.
function zerobizo_receipts_proof($row, $until) {
    return hash_hmac('sha256', implode('|', array('receipt-form', $row->source, $row->digest, $until, get_current_user_id())), wp_salt('auth'));
}

function zerobizo_receipts_access($source, $until, $proof) {
    global $wpdb;
    if (!preg_match('/\A[a-f0-9]{64}\z/', $source) || !ctype_digit($until) || (int) $until < time()) return null;
    $row = $wpdb->get_row($wpdb->prepare('SELECT * FROM %i WHERE source=%s', zerobizo_receipts_table(), $source));
    if (!$row || !hash_equals(zerobizo_receipts_proof($row, $until), $proof)) return null;
    if ((int) $row->owner_id > 0) return (int) $row->owner_id === get_current_user_id() ? $row : null;
    return (int) $row->expires > time() ? $row : null;
}
// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

function zerobizo_receipts_submit_case($row, $fields) {
    $data = json_decode($row->payload, true);
    $kind = $fields['kind'] ?? '';
    $index = $fields['line'] ?? '';
    $message = zerobizo_support_message($fields['message'] ?? '');
    if (!$message || !ctype_digit($index) || !isset($data['lines'][$index]) || !in_array($kind, array('review', 'rma', 'question'), true)) return 'invalid';
    $item = wp_html_excerpt($data['lines'][$index]['name'], 200, '');
    $case = 'support';
    $rating = 0;
    if ($kind === 'review') {
        if ((int) $row->expires <= time()) return 'expired';
        if (!preg_match('/\A[1-5]\z/', $fields['rating'] ?? '')) return 'invalid';
        $rating = (int) $fields['rating'];
        $name = zerobizo_core_text('Bekræftet køb', 'Verified purchase');
        $email = '';
        $title = zerobizo_core_text('Anmeldelse', 'Review') . ' · ' . $rating . '/5 · ' . $item;
        // A sale line can produce at most one review, even if the form is submitted twice.
        $operation = 'review';
    } else {
        $email = sanitize_email($fields['email'] ?? '');
        $name = sanitize_text_field($fields['name'] ?? '');
        if (!$name || mb_strlen($name) > 100 || !is_email($email) || strlen($email) > 254) return 'invalid';
        $case = $kind === 'rma' ? 'rma' : 'support';
        $title = ($kind === 'rma' ? zerobizo_core_text('Reklamation', 'Complaint') : zerobizo_core_text('Spørgsmål', 'Question')) . ' · ' . $item;
        $operation = $kind . '|' . $email . '|' . $message;
    }
    $digest = hash_hmac('sha256', $row->source . '|' . $index . '|' . $operation, wp_salt('secure_auth'));
    $id = substr($digest, 0, 8) . '-' . substr($digest, 8, 4) . '-' . substr($digest, 12, 4) . '-' .
        substr($digest, 16, 4) . '-' . substr($digest, 20, 12);
    $status = zerobizo_support_start($id, $case, wp_html_excerpt($title, 140, ''), $name, $email,
        $row->receipt_no, $item, $message, $rating);
    if ($status === 'sent') return 'duplicate';
    if ($status !== 'created') return 'invalid';
    $page = zerobizo_support_thread_page();
    if ($email && $page) {
        $link = zerobizo_support_thread_url($page, $id);
        wp_mail($email, zerobizo_core_text('Din sag hos butikken', 'Your case with the store'),
            zerobizo_core_text('Følg din sag her', 'Follow your case here') . "\n\n" . $link);
    }
    return 'sent';
}

require_once __DIR__ . '/receipt-page.php';
