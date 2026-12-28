<?php
defined('ABSPATH') || exit;

function zerobizo_booking_uuid($value) {
    return is_string($value) && (bool) preg_match('/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/D',$value);
}

function zerobizo_booking_site() {
    $site = get_option('zerobizo_booking_site','');
    if (!zerobizo_booking_uuid($site)) {
        add_option('zerobizo_booking_site',wp_generate_uuid4(),'','no');
        $site = get_option('zerobizo_booking_site','');
    }
    return $site;
}

function zerobizo_booking_settings() {
    if (function_exists('zerobizo_drift_online') && zerobizo_drift_online()) {
        $stored = zerobizo_drift_ready() ? get_option('zerobizo_web_booking_settings',array()) : array();
    } else {
        $stored = get_option('zerobizo_booking_settings',array());
    }
    return (is_array($stored) ? $stored : array()) + array('enabled'=>false,'resources'=>array());
}

function zerobizo_booking_error($code,$status) {
    return new WP_Error($code,zerobizo_core_text('Bookingen kunne ikke behandles.','The booking could not be processed.'),array('status'=>$status));
}

function zerobizo_booking_response($payload) {
    $result = rest_ensure_response($payload);
    $result->header('Cache-Control','no-store, private');
    return $result;
}

function zerobizo_booking_register() {
    $caps = array_fill_keys(array('edit_post','read_post','delete_post','edit_posts','edit_others_posts',
        'publish_posts','read_private_posts','delete_posts','delete_private_posts','delete_published_posts',
        'delete_others_posts','edit_private_posts','edit_published_posts','create_posts'),'manage_options');
    register_post_type('zb_booking_request',array(
        'public'=>false,'show_ui'=>false,'show_in_rest'=>false,'exclude_from_search'=>true,
        'capabilities'=>$caps,'map_meta_cap'=>false,'supports'=>array(),
    ));
}
add_action('init','zerobizo_booking_register');

function zerobizo_booking_row($post) {
    if (!$post || $post->post_type !== 'zb_booking_request' || $post->post_status !== 'private') return null;
    $value = get_post_meta($post->ID,'_zerobizo_booking',true);
    if (!is_array($value)) return null;
    $state = get_post_meta($post->ID,'_zerobizo_booking_state',true);
    return $value + array('id'=>$post->post_name,'status'=>$state ?: 'pending',
        'mail'=>get_post_meta($post->ID,'_zerobizo_booking_mail',true));
}

function zerobizo_booking_posts($query = array()) {
    return new WP_Query($query + array('post_type'=>'zb_booking_request','post_status'=>'private','posts_per_page'=>100,
        'orderby'=>'ID','order'=>'ASC','ignore_sticky_posts'=>true,'update_post_term_cache'=>false));
}

function zerobizo_booking_payment_policy($policy) {
    if (!is_array($policy) || !is_string($policy['mode'] ?? null) || !is_int($policy['price'] ?? null) ||
        !is_int($policy['amount'] ?? null)) return null;
    $mode = $policy['mode'];
    $price = $policy['price'];
    $amount = $policy['amount'];
    $maximum = 100000000;
    if ($price < 0 || $price > $maximum || $amount < 0 || $amount > $maximum) return null;
    if ($mode === 'deposit') $valid = $amount > 0 && $amount <= $price;
    elseif ($mode === 'percent') $valid = $amount > 0 && $amount <= 100 && (int) round($price * $amount / 100) > 0;
    elseif ($mode === 'fee') $valid = $amount > 0 && $price + $amount <= $maximum;
    elseif ($mode === 'full') $valid = $price > 0 && $amount === 0;
    else $valid = $mode === 'arrival' && $amount === 0;
    return $valid ? array('mode'=>$mode,'price'=>$price,'amount'=>$amount) : null;
}

function zerobizo_booking_payment_amounts($policy) {
    $price = $policy['price'];
    $upfront = 0;
    $total = $price;
    switch ($policy['mode']) {
        case 'deposit': $upfront = $policy['amount']; break;
        case 'percent': $upfront = (int) round($price * $policy['amount'] / 100); break;
        case 'fee': $upfront = $policy['amount']; $total += $upfront; break;
        case 'full': $upfront = $price; break;
    }
    return array($upfront,$total);
}

function zerobizo_booking_payment_label($policy) {
    list($upfront,$total) = zerobizo_booking_payment_amounts($policy);
    $format = static function ($amount) { return number_format_i18n($amount / 100,2) . ' DKK'; };
    if (!$upfront) return zerobizo_core_text('Ved fremmøde','On arrival') . ' ' . $format($total);
    $type = $policy['mode'] === 'fee' ? zerobizo_core_text('Bookinggebyr','Booking fee')
        : ($policy['mode'] === 'full' ? zerobizo_core_text('Forudbetaling','Prepayment') : zerobizo_core_text('Depositum','Deposit'));
    return $type . ' ' . $format($upfront) . ' · ' . zerobizo_core_text('Rest','Remaining') . ' ' .
        $format($total - $upfront) . ' · ' . zerobizo_core_text('I alt','Total') . ' ' . $format($total);
}

function zerobizo_booking_public_settings(WP_REST_Request $request) {
    $input = $request->get_json_params();
    $enabled = $input['enabled'] ?? null;
    $resources = $input['resources'] ?? null;
    if (!is_bool($enabled) || !is_array($resources) || count($resources)>30 || ($enabled && !$resources)) {
        return zerobizo_booking_error('zb_booking_invalid',400);
    }
    $checked = array();
    foreach ($resources as $row) {
        $id = $row['id'] ?? null;
        $label = $row['label'] ?? null;
        $minutes = $row['minutes'] ?? null;
        if (!zerobizo_booking_uuid($id) || isset($checked[$id]) || !is_string($label) || !preg_match('/^.{1,80}$/uD',$label) ||
            !is_int($minutes) || $minutes<10 || $minutes>240) return zerobizo_booking_error('zb_booking_invalid',400);
        $label = sanitize_text_field($label);
        if ($label === '') return zerobizo_booking_error('zb_booking_invalid',400);
        $checked[$id] = array('id'=>$id,'label'=>$label,'minutes'=>$minutes);
        if (isset($row['paymentPolicy'])) {
            $policy = zerobizo_booking_payment_policy($row['paymentPolicy']);
            if (!$policy) return zerobizo_booking_error('zb_booking_invalid',400);
            $checked[$id]['paymentPolicy'] = $policy;
        }
    }
    update_option('zerobizo_booking_settings',array('enabled'=>$enabled,'resources'=>$checked),false);
    return array('enabled'=>$enabled,'site'=>zerobizo_booking_site(),'payments'=>true);
}

function zerobizo_booking_inbox(WP_REST_Request $request) {
    $page = max(1,min(100,absint($request['page'] ?? 1)));
    $query = zerobizo_booking_posts(array('paged'=>$page));
    return zerobizo_booking_response(array('site'=>zerobizo_booking_site(),'enabled'=>zerobizo_booking_settings()['enabled'],'payments'=>true,
        'more'=>$query->max_num_pages>$page,'rows'=>array_values(array_filter(array_map('zerobizo_booking_row',$query->posts)))));
}

function zerobizo_booking_lock($key = 'zerobizo_booking_write_lock') {
    $token = time() . ':' . wp_generate_uuid4();
    if (add_option($key,$token,'','no')) return $token;
    $old = get_option($key,'');
    if (!$old || (int) $old + 60 >= time() || get_option($key,'') !== $old) return '';
    delete_option($key);
    return add_option($key,$token,'','no') ? $token : '';
}

function zerobizo_booking_unlock($token, $key = 'zerobizo_booking_write_lock') {
    if (get_option($key,'') === $token) delete_option($key);
}

function zerobizo_booking_has_overlap($row) {
    $page = 1;
    do {
        // The metadata comparison has a site-bounded number of confirmed requests.
        // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key, WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Only confirmed reservations can take up a timeslot.
        $query = zerobizo_booking_posts(array('paged'=>$page,'meta_key'=>'_zerobizo_booking_state','meta_value'=>'confirmed'));
        foreach ($query->posts as $post) {
            $other = zerobizo_booking_row($post);
            if ($other && $other['id'] !== $row['id'] && $other['resource'] === $row['resource'] &&
                $other['date'] === $row['date'] && $row['start'] < $other['start'] + $other['duration'] &&
                $other['start'] < $row['start'] + $row['duration']) return true;
        }
        ++$page;
    } while ($page <= $query->max_num_pages);
    return false;
}

function zerobizo_booking_decision(WP_REST_Request $request) {
    $input = $request->get_json_params();
    $id = $input['id'] ?? null;
    $next = $input['status'] ?? '';
    if (!zerobizo_booking_uuid($id) || !in_array($next,array('confirmed','declined'),true)) {
        return zerobizo_booking_error('zb_booking_invalid',400);
    }
    $token = zerobizo_booking_lock();
    if (!$token) return zerobizo_booking_error('zb_booking_busy',409);
    try {
        $post = get_page_by_path($id,OBJECT,'zb_booking_request');
        $row = zerobizo_booking_row($post);
        if (!$row) return zerobizo_booking_error('zb_booking_missing',404);
        if ($row['status'] !== 'pending') {
            return zerobizo_booking_response(array('site'=>zerobizo_booking_site(),'row'=>$row,'conflict'=>$row['status']!==$next));
        }
        if ($next === 'confirmed') {
            if (isset($row['paymentPolicy'])) {
                list($upfront,$total) = zerobizo_booking_payment_amounts($row['paymentPolicy']);
                $received = $input['receivedUpfront'] ?? 0;
                if ($upfront && (!is_int($received) || $received < $upfront || $received > $total)) {
                    return zerobizo_booking_error('zb_booking_payment_needed',409);
                }
            }
            if (zerobizo_booking_has_overlap($row)) {
                return zerobizo_booking_response(array('site'=>zerobizo_booking_site(),'row'=>$row,'conflict'=>true));
            }
        }
        if (!update_post_meta($post->ID,'_zerobizo_booking_state',$next,'pending')) {
            return zerobizo_booking_error('zb_booking_busy',409);
        }
    } finally {
        zerobizo_booking_unlock($token);
    }
    zerobizo_booking_notify($post->ID, $row, $next);
    return zerobizo_booking_response(array('site'=>zerobizo_booking_site(),'row'=>zerobizo_booking_row(get_post($post->ID)),'conflict'=>false));
}

function zerobizo_booking_notify($post_id, $row, $next) {
    $confirmed = $next === 'confirmed';
    $subject = $confirmed ? zerobizo_core_text('Din reservation er bekræftet','Your reservation is confirmed')
        : zerobizo_core_text('Svar på din bookingforespørgsel','Response to your booking request');
    $clock = sprintf('%02d:%02d',intdiv($row['start'],60),$row['start']%60);
    $line = $confirmed ? zerobizo_core_text('Din ønskede reservation er bekræftet.','Your requested reservation is confirmed.')
        : zerobizo_core_text('Vi kan desværre ikke tilbyde den ønskede tid.','We are unable to offer the requested time.');
    $message = $line . "\n\n" . $row['resourceLabel'] . "\n" . $row['date'] . ' ' . $clock . "\n\n" . wp_strip_all_tags(get_bloginfo('name'));
    $sent = wp_mail($row['email'],$subject,$message);
    update_post_meta($post_id,'_zerobizo_booking_mail',$sent ? 'sent' : 'failed');
    return $sent;
}

add_action('rest_api_init',function () {
    $routes = array('booking-settings'=>array('POST','zerobizo_booking_public_settings'),
        'booking-inbox'=>array('GET','zerobizo_booking_inbox'),'booking-decision'=>array('POST','zerobizo_booking_decision'));
    foreach ($routes as $path=>$definition) register_rest_route('zerobizo/v2','/' . $path,array(
        'methods'=>$definition[0],'callback'=>$definition[1],'permission_callback'=>'zerobizo_news_v2_permission',
    ));
});

function zerobizo_booking_redirect($url,$result) {
    wp_safe_redirect(add_query_arg('zb_booking_result',$result,$url),303);
    exit;
}

function zerobizo_booking_store($kind,$date,$time,$start,$contact,$email) {
    $token = zerobizo_booking_lock();
    if (!$token) return 'busy';
    try {
        $key = hash_hmac('sha256',strtolower($email) . '|' . $kind['id'] . '|' . $date . '|' . $time,wp_salt('nonce'));
        // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key, WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- A single identifier detects retries without storing an extra copy of the contact details.
        $previous = zerobizo_booking_posts(array('posts_per_page'=>1,'meta_key'=>'_zerobizo_booking_key','meta_value'=>$key));
        if ($previous->have_posts()) return 'sent';
        $booking = array('resource'=>$kind['id'],'resourceLabel'=>$kind['label'],'date'=>$date,'start'=>$start,
            'duration'=>$kind['minutes'],'contact'=>$contact,'email'=>$email,'created'=>gmdate('c'));
        if (isset($kind['paymentPolicy'])) $booking['paymentPolicy'] = $kind['paymentPolicy'];
        $created = wp_insert_post(wp_slash(array('post_type'=>'zb_booking_request','post_status'=>'private',
            'post_name'=>wp_generate_uuid4(),'post_title'=>'Zerobizo reservation',
            'meta_input'=>array('_zerobizo_booking_state'=>'pending','_zerobizo_booking_key'=>$key,
                '_zerobizo_booking'=>$booking))),true);
        return $created && !is_wp_error($created) ? 'sent' : 'busy';
    } finally {
        zerobizo_booking_unlock($token);
    }
}

function zerobizo_booking_page_visible($page) {
    return $page instanceof WP_Post && $page->post_type === 'page' && $page->post_status === 'publish' &&
        $page->post_password === '' && (!function_exists('zerobizo_desktop_page_visible') ||
            zerobizo_desktop_page_visible('booking', (int) $page->ID));
}

function zerobizo_booking_submit() {
    $page = absint(wp_unslash($_POST['booking_page'] ?? '0')); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- The page scopes the nonce validated just below.
    check_admin_referer('zerobizo_booking_submit_' . $page);
    $post = get_post($page);
    if (!zerobizo_booking_page_visible($post) || !has_shortcode($post->post_content,'zerobizo_booking')) {
        wp_safe_redirect(home_url('/'),303);
        exit;
    }
    $url = get_permalink($post);
    $config = zerobizo_booking_settings();
    if (!$config['enabled']) zerobizo_booking_redirect($url,'closed');
    $honeypot = sanitize_text_field(wp_unslash($_POST['booking_website'] ?? ''));
    if ($honeypot !== '') zerobizo_booking_redirect($url,'sent');
    $id = sanitize_key(wp_unslash($_POST['booking_resource'] ?? ''));
    $kind = $config['resources'][$id] ?? null;
    $contact = sanitize_text_field(wp_unslash($_POST['booking_name'] ?? ''));
    $email = sanitize_email(wp_unslash($_POST['booking_email'] ?? ''));
    $date = sanitize_text_field(wp_unslash($_POST['booking_date'] ?? ''));
    $time = sanitize_text_field(wp_unslash($_POST['booking_time'] ?? ''));
    if (!$kind || !preg_match('/^.{1,100}$/uD',$contact) || !is_email($email) || strlen($email)>254 ||
        !preg_match('/^([01]\d|2[0-3]):[0-5]\d$/D',$time)) zerobizo_booking_redirect($url,'invalid');
    $stamp = DateTimeImmutable::createFromFormat('!Y-m-d H:i',$date . ' ' . $time,wp_timezone());
    $start = (int) substr($time,0,2)*60 + (int) substr($time,3);
    if (!$stamp || $stamp->format('Y-m-d H:i') !== $date . ' ' . $time || $stamp->getTimestamp()<time() ||
        $stamp->getTimestamp()>time()+180*DAY_IN_SECONDS || $start+$kind['minutes']>1440) {
        zerobizo_booking_redirect($url,'invalid');
    }
    $remote = sanitize_text_field(wp_unslash($_SERVER['REMOTE_ADDR'] ?? ''));
    $bucket = 'zerobizo_booking_rate_' . substr(wp_hash($remote,'nonce'),0,20);
    $count = (int) get_transient($bucket);
    if ($count>=8) zerobizo_booking_redirect($url,'busy');
    set_transient($bucket,$count+1,15*MINUTE_IN_SECONDS);
    zerobizo_booking_redirect($url,zerobizo_booking_store($kind,$date,$time,$start,$contact,$email));
}
add_action('admin_post_zerobizo_booking_submit','zerobizo_booking_submit');
add_action('admin_post_nopriv_zerobizo_booking_submit','zerobizo_booking_submit');

function zerobizo_booking_shortcode() {
    $config = zerobizo_booking_settings();
    $page = get_queried_object();
    if (!$config['enabled'] || empty($config['resources']) || !zerobizo_booking_page_visible($page)) {
        return '<p>' . esc_html(zerobizo_core_text('Onlinebooking er endnu ikke åben.','Online booking is currently closed.')) . '</p>';
    }
    wp_enqueue_style('zerobizo-booking',plugins_url('booking.css',__FILE__),array(),ZEROBIZO_CORE_VERSION);
    $result = sanitize_key(wp_unslash($_GET['zb_booking_result'] ?? '')); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only feedback after redirect.
    $messages = array(
        'sent'=>zerobizo_core_text('Vi har modtaget din forespørgsel. Tiden er først reserveret, når du får en bekræftelse.','We received your request. The time is reserved once you receive a confirmation.'),
        'busy'=>zerobizo_core_text('Det lykkedes ikke lige nu. Prøv igen senere.','The request could not be completed. Try again later.'),
        'invalid'=>zerobizo_core_text('Kontrollér oplysningerne og vælg en kommende dato.','Check your details and choose a future date.'),
    );
    ob_start();
    ?>
    <div class="zerobizo-booking">
        <?php if (isset($messages[$result])) : ?><p class="zerobizo-booking-feedback" role="status"><?php echo esc_html($messages[$result]); ?></p><?php endif; ?>
        <form action="<?php echo esc_url(admin_url('admin-post.php')); ?>" method="post">
            <input type="hidden" name="action" value="zerobizo_booking_submit">
            <input type="hidden" name="booking_page" value="<?php echo esc_attr($page->ID); ?>">
            <?php wp_nonce_field('zerobizo_booking_submit_' . $page->ID,'_wpnonce',false); ?>
            <label><?php echo esc_html(zerobizo_core_text('Hvad vil du booke?','What would you like to book?')); ?>
                <select name="booking_resource" required>
                    <?php foreach ($config['resources'] as $row) : ?>
                        <option value="<?php echo esc_attr($row['id']); ?>"><?php echo esc_html($row['label'] .
                            (isset($row['paymentPolicy']) ? ' · ' . zerobizo_booking_payment_label($row['paymentPolicy']) : '')); ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <div class="zerobizo-booking-fields">
                <label><?php echo esc_html(zerobizo_core_text('Ønsket dato','Preferred date')); ?><input name="booking_date" type="date" min="<?php echo esc_attr(wp_date('Y-m-d')); ?>" required></label>
                <label><?php echo esc_html(zerobizo_core_text('Ønsket tidspunkt','Preferred time')); ?><input name="booking_time" type="time" required></label>
                <label><?php echo esc_html(zerobizo_core_text('Navn','Name')); ?><input name="booking_name" autocomplete="name" maxlength="100" required></label>
                <label><?php echo esc_html(zerobizo_core_text('E-mail','Email')); ?><input name="booking_email" type="email" autocomplete="email" maxlength="254" required></label>
            </div>
            <div hidden><label>Website<input name="booking_website" autocomplete="off" tabindex="-1"></label></div>
            <?php if (array_filter(array_column($config['resources'],'paymentPolicy'))) : ?>
                <p><?php echo esc_html(zerobizo_core_text('Betaling aftales med virksomheden. Du betaler ikke på denne side.','Payment is arranged with the business. No payment is taken on this page.')); ?></p>
            <?php endif; ?>
            <p><?php echo esc_html(zerobizo_core_text('Vi bruger dine oplysninger til at behandle forespørgslen og sende svar pr. e-mail.','We use your details to process the request and reply by email.')); ?>
            <?php if (get_privacy_policy_url()) : ?><a href="<?php echo esc_url(get_privacy_policy_url()); ?>"><?php echo esc_html(zerobizo_core_text('Privatlivspolitik','Privacy policy')); ?></a><?php endif; ?></p>
            <button type="submit"><?php echo esc_html(zerobizo_core_text('Send bookingforespørgsel','Send booking request')); ?></button>
        </form>
    </div>
    <?php
    return ob_get_clean();
}
add_shortcode('zerobizo_booking','zerobizo_booking_shortcode');

add_action('admin_menu',function () {
    $title = zerobizo_core_text('Reservationer','Reservations');
    add_submenu_page('zerobizo',$title,$title,'manage_options','zerobizo-reservations','zerobizo_booking_admin');
},20);

function zerobizo_booking_admin() {
    if (!current_user_can('manage_options')) return;
    $config = zerobizo_booking_settings();
    $list = zerobizo_booking_posts(array('posts_per_page'=>50,'order'=>'DESC'));
    ?>
    <div class="wrap">
        <h1><?php echo esc_html(zerobizo_core_text('Reservationer','Reservations')); ?></h1>
        <p><?php echo esc_html($config['enabled'] ? zerobizo_core_text('Onlinebooking er slået til.','Online booking is enabled.') : zerobizo_core_text('Onlinebooking er slået fra.','Online booking is disabled.')); ?>
        <?php echo esc_html(zerobizo_core_text('På en side kan du indsætte en Kortkode-blok og bruge','Add a Shortcode block to a page and enter')); ?>
        <code>[zerobizo_booking]</code></p>
        <?php if (zerobizo_drift_ready()) : ?>
            <?php zerobizo_web_booking_panel($config); ?>
        <?php elseif (zerobizo_drift_online()) : ?>
            <?php zerobizo_drift_panel(); ?>
        <?php else : ?>
            <p><?php echo esc_html(zerobizo_core_text('Bekræft eller afvis forespørgsler under Kalender og reservationer i Windows-programmet. Tabellen viser de seneste forespørgsler.','Confirm or decline requests under Calendar and reservations in the Windows app. This table shows the latest requests.')); ?></p>
        <?php endif; ?>
        <table class="widefat striped"><thead><tr>
            <?php foreach (array('Dato og tid'=>'Date and time','Ressource'=>'Resource','Navn'=>'Name','E-mail'=>'Email','Status'=>'Status') as $da=>$en) : ?>
                <th scope="col"><?php echo esc_html(zerobizo_core_text($da,$en)); ?></th>
            <?php endforeach; ?>
        </tr></thead><tbody>
        <?php foreach ($list->posts as $post) :
            $row = zerobizo_booking_row($post);
            if (!$row) continue;
            $statuses = array('pending'=>zerobizo_core_text('Afventer','Pending'),'confirmed'=>zerobizo_core_text('Bekræftet','Confirmed'),'declined'=>zerobizo_core_text('Afvist','Declined'));
            ?>
            <tr><td><?php echo esc_html($row['date'] . ' ' . sprintf('%02d:%02d',intdiv($row['start'],60),$row['start']%60)); ?></td>
                <td><?php echo esc_html($row['resourceLabel']); ?></td><td><?php echo esc_html($row['contact']); ?></td>
                <td><?php echo esc_html($row['email']); ?></td><td><?php echo esc_html($statuses[$row['status']]); ?></td></tr>
        <?php endforeach; ?>
        </tbody></table>
    </div>
    <?php
}
