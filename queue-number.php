<?php
defined('ABSPATH') || exit;

function zerobizo_queue_state() {
    $stored = get_option(zerobizo_queue_option(), array());
    return (is_array($stored) ? $stored : array()) + array('run'=>'','revision'=>0,'display'=>'','enabled'=>false,
        'paper'=>false,'digital'=>false,'phone'=>false,'called'=>0,'issued'=>0,'seen'=>0);
}

function zerobizo_queue_option() {
    return function_exists('zerobizo_drift_online') && zerobizo_drift_online() ? 'zerobizo_web_queue' : 'zerobizo_queue_state';
}

function zerobizo_queue_contacts($run, $called, $phone) {
    $current = get_transient('zerobizo_queue_contacts');
    $rows = array();
    if ($phone && is_array($current) && ($current['run'] ?? '') === $run) {
        foreach ($current['rows'] as $entry) {
            if ($entry['ticket'] > $called && $entry['expires'] > time()) $rows[] = $entry;
        }
    }
    if ($rows) set_transient('zerobizo_queue_contacts', array('run'=>$run, 'rows'=>$rows), 15 * MINUTE_IN_SECONDS);
    else delete_transient('zerobizo_queue_contacts');
    return $rows;
}

function zerobizo_queue_response($payload) {
    $response = rest_ensure_response($payload);
    $response->header('Cache-Control', 'no-store, private');
    return $response;
}

function zerobizo_queue_error($key, $status) {
    return new WP_Error($key, zerobizo_core_text('Køen kunne ikke behandles.', 'The queue could not be processed.'), array('status'=>$status));
}

function zerobizo_queue_specs() {
    return array(
        'queue_display'=>array('slug'=>'nummersystem', 'title'=>'Nummersystem', 'shortcodes'=>array('zerobizo_nummersystem'), 'option'=>'zerobizo_queue_display'),
        'queue_kiosk'=>array('slug'=>'tag-et-nummer', 'title'=>'Tag et nummer', 'shortcodes'=>array('zerobizo_tag_nummer'), 'option'=>'zerobizo_queue_kiosk'),
    );
}

function zerobizo_queue_pages($input, WP_REST_Request $request) {
    $urls = array();
    $person = 0;
    if ($input['publish'] && $input['enabled']) {
        $id = explode(':', (string) $request->get_header('x-zerobizo-connection'), 2)[0];
        $person = zerobizo_desktop_manage_user_id($id);
        if (!$person) return zerobizo_queue_error('zb_site_permission', 403);
    }
    foreach (zerobizo_queue_specs() as $key=>$spec) {
        $page_id = (int) get_option($spec['option'], 0);
        if ($person && ($key !== 'queue_kiosk' || $input['digital'])) {
            $page_id = zerobizo_create_feature_page($spec['slug'], $spec, $person);
            if (is_wp_error($page_id)) return zerobizo_queue_error('zb_site_conflict', 409);
        }
        $page = $page_id ? get_post($page_id) : null;
        $urls[$key === 'queue_display' ? 'displayUrl' : 'kioskUrl'] = zerobizo_desktop_page_eligible($page, $spec)
            ? (string) get_permalink($page_id) : '';
    }
    return $urls;
}

function zerobizo_queue_sync(WP_REST_Request $request) {
    if (function_exists('zerobizo_drift_pc') && !zerobizo_drift_pc()) return zerobizo_queue_error('zb_pc_disabled', 403);
    $input = $request->get_json_params();
    if (!is_array($input) || !zerobizo_booking_uuid($input['run'] ?? '') || !is_int($input['revision'] ?? null) ||
        $input['revision'] < 1 || !is_int($input['called'] ?? null) || $input['called'] < 0 || $input['called'] > 99999 ||
        !is_int($input['issued'] ?? null) || $input['issued'] < $input['called'] || $input['issued'] > 99999 ||
        !is_string($input['display'] ?? null) || !preg_match('/^(?:(?:P-|D-)?[1-9][0-9]{0,4})?$/D', $input['display']) ||
        !is_bool($input['enabled'] ?? null) || !is_bool($input['paper'] ?? null) || !is_bool($input['digital'] ?? null) ||
        !is_bool($input['publish'] ?? null) || (isset($input['phone']) && !is_bool($input['phone']))) return zerobizo_queue_error('zb_queue_input', 400);
    $input['phone'] = $input['phone'] ?? false;
    $urls = zerobizo_queue_pages($input, $request);
    if (is_wp_error($urls)) return $urls;
    $lock = zerobizo_booking_lock('zerobizo_queue_write_lock');
    if (!$lock) return zerobizo_queue_error('zb_queue_busy', 409);
    try {
        $old = zerobizo_queue_state();
        if ($old['run'] && $input['revision'] < $old['revision']) return zerobizo_queue_error('zb_queue_revision', 409);
        if ($old['run'] === $input['run'] && $input['called'] < $old['called']) return zerobizo_queue_error('zb_queue_revision', 409);
        $issued = $old['run'] === $input['run'] ? max($old['issued'], $input['issued']) : $input['issued'];
        $row = array_replace(array_intersect_key($input, $old), array('issued'=>$issued,'seen'=>time()));
        update_option('zerobizo_queue_state', $row, false);
        $contacts = zerobizo_queue_contacts($row['run'], $row['called'], $row['enabled'] && $row['digital'] && $row['phone']);
        return zerobizo_queue_response(array('run'=>$row['run'],'issued'=>$issued,'contacts'=>$contacts) + $urls);
    } finally { zerobizo_booking_unlock($lock, 'zerobizo_queue_write_lock'); }
}

function zerobizo_queue_live($state) {
    if (function_exists('zerobizo_drift_online') && zerobizo_drift_online()) {
        return zerobizo_drift_ready() && !empty($state['run']) && $state['enabled'];
    }
    return $state['enabled'] && $state['seen'] > 0 && time() - $state['seen'] <= 45;
}

function zerobizo_queue_public_status(?WP_REST_Request $request = null) {
    $state = zerobizo_queue_state();
    $live = zerobizo_queue_live($state);
    $response = array('connected'=>$live,'active'=>$state['enabled'],'digital'=>$live && $state['digital'],'number'=>$state['display']);
    if ($request && $request->get_param('kiosk') === '1') $response['phone'] = $live && $state['digital'] && $state['phone'];
    return zerobizo_queue_response($response);
}

function zerobizo_queue_origin_ok(WP_REST_Request $request) {
    $actual = wp_parse_url($request->get_header('origin'));
    $expected = wp_parse_url(home_url('/'));
    foreach (array('scheme','host','port') as $key) {
        if (($actual[$key] ?? null) !== ($expected[$key] ?? null)) return false;
    }
    return !empty($expected['host']);
}

function zerobizo_queue_ticket(WP_REST_Request $request) {
    if (!zerobizo_queue_origin_ok($request)) return zerobizo_queue_error('zb_queue_origin', 403);
    $payload = $request->get_json_params();
    $request_id = $payload['requestId'] ?? '';
    if (!zerobizo_booking_uuid($request_id)) return zerobizo_queue_error('zb_queue_input', 400);
    $lock = zerobizo_booking_lock('zerobizo_queue_write_lock');
    if (!$lock) return zerobizo_queue_error('zb_queue_busy', 409);
    try {
        $state = zerobizo_queue_state();
        if (!zerobizo_queue_live($state) || !$state['digital']) return zerobizo_queue_error('zb_queue_offline', 409);
        $ticket_key = 'zb_ticket_' . substr(hash('sha256', $state['run'] . ':' . $request_id), 0, 40);
        $ticket = get_transient($ticket_key);
        if (is_int($ticket)) return zerobizo_queue_response(array('number'=>($state['paper'] ? 'D-' : '') . $ticket));
        $phone = '';
        if ($state['phone']) {
            $raw = $payload['phone'] ?? '';
            if (is_string($raw) && strlen($raw) <= 24) $phone = preg_replace('/(?:^\+45|^0045|[ -])/','',trim($raw));
            if (!preg_match('/^[0-9]{8}$/D', $phone)) return zerobizo_queue_error('zb_queue_phone', 400);
        }
        $ip = isset($_SERVER['REMOTE_ADDR']) ? sanitize_text_field(wp_unslash($_SERVER['REMOTE_ADDR'])) : '';
        $client_key = 'zb_queue_' . substr(hash_hmac('sha256', $ip, wp_salt('nonce')), 0, 40);
        if (false !== get_transient($client_key) || $state['issued'] >= 99999 || $state['issued'] - $state['called'] >= 60) {
            return zerobizo_queue_error('zb_queue_wait', 429);
        }
        $ticket = $state['issued'] + 1;
        $state['issued'] = $ticket;
        if (!update_option(zerobizo_queue_option(), $state, false)) return zerobizo_queue_error('zb_queue_busy', 409);
        if ($phone !== '') {
            $rows = zerobizo_queue_contacts($state['run'], $state['called'], true);
            $rows[] = array('ticket'=>$ticket, 'phone'=>$phone, 'expires'=>time() + 15 * MINUTE_IN_SECONDS);
            set_transient('zerobizo_queue_contacts', array('run'=>$state['run'],'rows'=>$rows), 15 * MINUTE_IN_SECONDS);
        }
        set_transient($ticket_key, $ticket, HOUR_IN_SECONDS);
        set_transient($client_key, 1, 2);
        return zerobizo_queue_response(array('number'=>($state['paper'] ? 'D-' : '') . $ticket));
    } finally { zerobizo_booking_unlock($lock, 'zerobizo_queue_write_lock'); }
}

add_action('rest_api_init', static function () {
    register_rest_route('zerobizo/v2', '/queue-number-sync', array('methods'=>'POST','callback'=>'zerobizo_queue_sync',
        'permission_callback'=>'zerobizo_news_v2_permission'));
    register_rest_route('zerobizo/v2', '/queue-number-status', array('methods'=>'GET','callback'=>'zerobizo_queue_public_status',
        'permission_callback'=>'__return_true'));
    register_rest_route('zerobizo/v2', '/queue-number-ticket', array('methods'=>'POST','callback'=>'zerobizo_queue_ticket',
        'permission_callback'=>'__return_true'));
});

function zerobizo_queue_shortcode($kiosk) {
    wp_enqueue_script('zerobizo-queue-number', plugin_dir_url(__FILE__) . 'queue-number.js', array(), ZEROBIZO_CORE_VERSION, true);
    wp_enqueue_style('zerobizo-queue-number', plugin_dir_url(__FILE__) . 'queue-number.css', array(), ZEROBIZO_CORE_VERSION);
    ob_start();
    ?>
    <section class="zb-queue-number" data-zb-queue
        data-kiosk="<?php echo esc_attr($kiosk ? 'yes' : 'no'); ?>"
        data-status="<?php echo esc_url(add_query_arg('kiosk', $kiosk ? '1' : '0', rest_url('zerobizo/v2/queue-number-status'))); ?>"
        data-ticket="<?php echo esc_url(rest_url('zerobizo/v2/queue-number-ticket')); ?>">
        <h2><?php echo esc_html($kiosk ? 'Tag et kønummer' : 'Nu betjenes'); ?></h2>
        <output data-zb-number aria-live="polite">—</output>
        <?php if ($kiosk) : ?>
            <form data-zb-kiosk>
                <div data-zb-contact hidden>
                    <label>Telefonnummer <input type="tel" inputmode="tel" maxlength="24" autocomplete="off"></label>
                    <p>Personalet kan se nummeret, mens du venter, i op til 15 minutter. Der sendes ingen SMS.</p>
                </div>
                <button type="submit" data-zb-issue disabled>Tag et nummer</button>
            </form>
        <?php endif; ?>
        <p data-zb-feedback role="status">Forbinder til kassen …</p>
        <noscript><p>Slå JavaScript til for at bruge nummersystemet.</p></noscript>
    </section>
    <?php
    return ob_get_clean();
}

add_shortcode('zerobizo_nummersystem', static function () {return zerobizo_queue_shortcode(false);});
add_shortcode('zerobizo_tag_nummer', static function () {return zerobizo_queue_shortcode(true);});
