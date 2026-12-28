<?php
defined('ABSPATH') || exit;

function zerobizo_contest_identifier($value) {
    return is_string($value) && (bool) preg_match('/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/D', $value);
}

function zerobizo_contest_digest($value) {
    return is_string($value) && (bool) preg_match('/^[a-f0-9]{64}$/D', $value);
}

function zerobizo_contest_url($id, $arguments = array()) {
    return add_query_arg(array('zerobizo_contest' => $id) + $arguments, home_url('/'));
}

function zerobizo_contest_write_lock($id) {
    $name = 'zerobizo_contest_lock_' . $id;
    $token = time() . ':' . wp_generate_uuid4();
    if (add_option($name, $token, '', false)) {
        return $token;
    }
    $old = get_option($name, '');
    if (!$old || (int) $old >= time() - MINUTE_IN_SECONDS || get_option($name, '') !== $old) {
        return '';
    }
    delete_option($name);
    return add_option($name, $token, '', false) ? $token : '';
}

function zerobizo_contest_write_unlock($id, $token) {
    $name = 'zerobizo_contest_lock_' . $id;
    if (get_option($name, '') === $token) {
        delete_option($name);
    }
}

function zerobizo_contest_failure($status) {
    return new WP_Error('zb_contest_unavailable', zerobizo_core_text('Konkurrencen kunne ikke behandles.', 'The competition could not be processed.'), array('status' => $status));
}

function zerobizo_contest_rest(WP_REST_Request $request) {
    $input = $request->get_json_params();
    $id = $input['id'] ?? '';
    $secret = $input['secret'] ?? '';
    $operation = $input['operation'] ?? '';
    if (!zerobizo_contest_identifier($id) || !zerobizo_contest_digest($secret) ||
        !in_array($operation, array('open','close','status'), true)) {
        return zerobizo_contest_failure(400);
    }
    $lock = zerobizo_contest_write_lock($id);
    if (!$lock) {
        return zerobizo_contest_failure(409);
    }
    try {
        $option = 'zerobizo_contest_' . $id;
        $data = get_option($option, null);
        if ($data && !hash_equals($data['secret'], $secret)) {
            return zerobizo_contest_failure(403);
        }
        if ($operation === 'open') {
            $title = $input['title'] ?? null;
            $rules = $input['rules'] ?? null;
            if (!is_string($title) || !is_string($rules) || !preg_match('/^.{1,120}$/uD', $title) ||
                strlen($rules) > 8000 || trim($title) === '') {
                return zerobizo_contest_failure(400);
            }
            if (!$data) {
                $data = array(
                    'title' => sanitize_text_field($title), 'rules' => sanitize_textarea_field($rules),
                    'secret' => $secret, 'state' => 'open', 'entries' => array(),
                );
                if (!add_option($option, $data, '', false)) {
                    return zerobizo_contest_failure(409);
                }
            }
        } elseif (!$data) {
            return zerobizo_contest_failure(404);
        }
        if ($operation === 'close' && $data['state'] === 'open') {
            $data['state'] = 'closed';
            if (!update_option($option, $data, false)) {
                return zerobizo_contest_failure(409);
            }
        }
        $result = array(
            'id' => $id, 'state' => $data['state'], 'count' => count($data['entries']),
            'url' => zerobizo_contest_url($id),
        );
        if ($operation === 'close') {
            $result['entries'] = array_keys($data['entries']);
        }
        $response = rest_ensure_response($result);
        $response->header('Cache-Control', 'private, no-store');
        return $response;
    } finally {
        zerobizo_contest_write_unlock($id, $lock);
    }
}

add_action('rest_api_init', function () {
    register_rest_route('zerobizo/v2', '/contest-online', array(
        'methods' => 'POST', 'callback' => 'zerobizo_contest_rest',
        'permission_callback' => 'zerobizo_news_v2_permission',
    ));
});

function zerobizo_contest_valid_entry($data, $key, $proof) {
    return is_array($data) && zerobizo_contest_digest($key) && zerobizo_contest_digest($proof) &&
        hash_equals(hash_hmac('sha256', 'entry:' . $key, $data['secret']), $proof);
}

function zerobizo_contest_accept($id, $key, $proof) {
    if (!zerobizo_contest_identifier($id)) {
        return false;
    }
    $lock = zerobizo_contest_write_lock($id);
    if (!$lock) {
        return false;
    }
    try {
        $option = 'zerobizo_contest_' . $id;
        $data = get_option($option, null);
        if (!zerobizo_contest_valid_entry($data, $key, $proof)) {
            return false;
        }
        if (isset($data['entries'][$key])) {
            return true;
        }
        if ($data['state'] !== 'open' || count($data['entries']) >= 20000) {
            return false;
        }
        $data['entries'][$key] = time();
        return update_option($option, $data, false);
    } finally {
        zerobizo_contest_write_unlock($id, $lock);
    }
}

function zerobizo_contest_public() {
    // phpcs:disable WordPress.Security.NonceVerification.Recommended -- Signed, read-only view. A POST nonce and the token are required to register.
    $id = sanitize_key(wp_unslash($_GET['zerobizo_contest'] ?? ''));
    if ($id === '') {
        return;
    }
    $key = sanitize_key(wp_unslash($_GET['zb_entry'] ?? ''));
    $proof = sanitize_key(wp_unslash($_GET['zb_proof'] ?? ''));
    $status = sanitize_key(wp_unslash($_GET['zb_result'] ?? ''));
    // phpcs:enable WordPress.Security.NonceVerification.Recommended

    $data = zerobizo_contest_identifier($id) ? get_option('zerobizo_contest_' . $id, null) : null;
    if (!function_exists('zerobizo_news_page')) {
        wp_die(esc_html(zerobizo_core_text('Konkurrencesiden er ikke tilgængelig.', 'The competition page is unavailable.')), '', array('response' => 404));
    }
    if (!zerobizo_contest_valid_entry($data, $key, $proof)) {
        zerobizo_news_page(
            zerobizo_core_text('Konkurrence', 'Competition'),
            zerobizo_core_text('Åbn dit personlige link fra nyhedsbrevet.', 'Use your personal link from the newsletter.')
        );
        return;
    }
    if (isset($data['entries'][$key])) {
        zerobizo_news_page($data['title'],
            zerobizo_core_text('Din deltagelse er registreret.', 'Your entry has been recorded.'), '', true);
        return;
    }
    if ($data['state'] !== 'open') {
        zerobizo_news_page($data['title'], zerobizo_core_text('Konkurrencen er afsluttet.', 'The competition is closed.'));
        return;
    }
    $form = '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">'
        . '<input type="hidden" name="action" value="zerobizo_contest_join">'
        . wp_nonce_field('zerobizo_contest_join', '_wpnonce', false, false)
        . '<input type="hidden" name="contest_id" value="' . esc_attr($id) . '">'
        . '<input type="hidden" name="entry_key" value="' . esc_attr($key) . '">'
        . '<input type="hidden" name="entry_proof" value="' . esc_attr($proof) . '">';
    if ($data['rules'] !== '') {
        $form .= '<p>' . esc_html($data['rules']) . '</p>';
    }
    $form .= '<button type="submit">' . esc_html(zerobizo_core_text('Jeg vil deltage', 'I want to take part')) . '</button></form>';
    $privacy = get_privacy_policy_url();
    if ($privacy) {
        $form .= '<p><a href="' . esc_url($privacy) . '">' . esc_html(zerobizo_core_text('Privatlivspolitik', 'Privacy policy')) . '</a></p>';
    }
    $message = $status === 'retry'
        ? zerobizo_core_text('Tilmeldingen kunne ikke gemmes. Prøv igen, mens konkurrencen er åben.', 'The entry could not be saved. Try again while the competition is open.')
        : zerobizo_core_text('Klik nedenfor for at tilmelde dig konkurrencen.', 'Use the button below to join the competition.');
    zerobizo_news_page($data['title'], $message, $form);
}
add_action('template_redirect', 'zerobizo_contest_public', 0);

function zerobizo_contest_submit() {
    check_admin_referer('zerobizo_contest_join');
    $id = sanitize_key(wp_unslash($_POST['contest_id'] ?? ''));
    $key = sanitize_key(wp_unslash($_POST['entry_key'] ?? ''));
    $proof = sanitize_key(wp_unslash($_POST['entry_proof'] ?? ''));
    if (!zerobizo_contest_identifier($id) || !zerobizo_contest_digest($key) || !zerobizo_contest_digest($proof)) {
        wp_safe_redirect(home_url('/'), 303);
        exit;
    }
    $saved = zerobizo_contest_accept($id, $key, $proof);
    wp_safe_redirect(zerobizo_contest_url($id, array(
        'zb_entry' => $key, 'zb_proof' => $proof, 'zb_result' => $saved ? 'saved' : 'retry',
    )), 303);
    exit;
}
add_action('admin_post_zerobizo_contest_join', 'zerobizo_contest_submit');
add_action('admin_post_nopriv_zerobizo_contest_join', 'zerobizo_contest_submit');
