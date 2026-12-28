<?php
defined('ABSPATH') || exit;

add_action('init',function () {
    global $wpdb;
    if (zerobizo_news_schema_is_current('zerobizo_news_requests_schema','zb2_requests_schema','2')) return;
    require_once ABSPATH . 'wp-admin/includes/upgrade.php';
    $table = zerobizo_news_v2_table('requests');
    dbDelta("CREATE TABLE $table (
       id char(32) NOT NULL,
       email varchar(254) NOT NULL,
       categories text NOT NULL,
       requested bigint unsigned NOT NULL,
       status varchar(16) NOT NULL,
       detail varchar(32) NOT NULL DEFAULT '',
       source varchar(12) NOT NULL DEFAULT 'legacy',
       signup_name varchar(480) NOT NULL DEFAULT '',
       signup_note text,
       reminded bigint unsigned NOT NULL DEFAULT 0,
       PRIMARY KEY  (id),
       KEY requested (requested),
       KEY status (status)
    ) " . $wpdb->get_charset_collate() . ';');
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Verify the schema after dbDelta before marking the migration complete.
    if ($wpdb->get_var($wpdb->prepare("SHOW COLUMNS FROM %i WHERE `Field` = 'reminded'",$table)) === 'reminded') {
        update_option('zerobizo_news_requests_schema','2',false);
    }
}, 6);

function zerobizo_news_v2_request_policy() {
    return function_exists('zerobizo_online_settings') ? zerobizo_online_settings() : array('expiry'=>2,'reminder'=>0,'delete_pending'=>false);
}

function zerobizo_news_v2_request_expiry() {
    return time()-(int)zerobizo_news_v2_request_policy()['expiry']*DAY_IN_SECONDS;
}

function zerobizo_news_invalidate_requests_panel() {
    // A generation key keeps a concurrent reader from installing data from before a committed write.
    wp_cache_set('generation',wp_generate_uuid4(),'zerobizo_news_requests');
}

function zerobizo_news_v2_request_add($email,$keys,$source = 'program',$name = '',$note = '') {
    global $wpdb;
    $table = zerobizo_news_v2_table('requests');
    sort($keys);
    $categories = wp_json_encode($keys);
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Deduplicate against the current request queue.
    $existing = $wpdb->get_var($wpdb->prepare("SELECT id FROM %i WHERE email=%s AND categories=%s
      AND status IN ('queued','sending','sent','uncertain') AND requested>=%d LIMIT 1",$table,$email,$categories,zerobizo_news_v2_request_expiry()));
    if ($existing) return $existing;
    $id = bin2hex(random_bytes(16));
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- The request queue is stored in a custom table.
    $ok = $wpdb->insert($table,array('id'=>$id,'email'=>$email,'categories'=>$categories,
        'requested'=>time(),'status'=>'queued','source'=>$source,'signup_name'=>$name,'signup_note'=>$note));
    if ($ok) zerobizo_news_invalidate_requests_panel();
    return $ok ? $id : false;
}

function zerobizo_news_v2_request_url($id) {
    $code = hash_hmac('sha256','zerobizo-confirm:' . $id,wp_salt('auth'));
    return zerobizo_news_v2_url('confirm_queue',array('id'=>$id,'code'=>$code));
}

function zerobizo_news_v2_confirmation_mail($row,$reminder = false) {
    $site = wp_specialchars_decode(get_bloginfo('name'));
    $subject = $reminder ? zerobizo_news_text('Påmindelse om din nyhedsbrevstilmelding','Reminder about your newsletter subscription') :
        zerobizo_news_text('Bekræft din nyhedsbrevstilmelding','Confirm your newsletter subscription');
    $intro = $reminder ? zerobizo_news_text('Din ubekræftede tilmelding udløber snart.','Your unconfirmed subscription will expire soon.') :
        zerobizo_news_text('Tak for din tilmelding. Bekræft den via linket nedenfor.','Thank you for signing up. Confirm your subscription via the link below.');
    $logo = function_exists('zerobizo_brand_image') ? zerobizo_brand_image() : '';
    $body = $logo . '<p>' . esc_html($intro) . '</p><p><a href="' . esc_url(zerobizo_news_v2_request_url($row->id)) . '">' .
        esc_html(zerobizo_news_text('Bekræft tilmelding','Confirm subscription')) . '</a></p>';
    return wp_mail($row->email,$subject . ' · ' . $site,$body,array('Content-Type: text/html; charset=UTF-8'));
}

function zerobizo_news_v2_site_confirmation($id) {
    global $wpdb;
    $table = zerobizo_news_v2_table('requests');
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Claim the current queue item atomically before sending mail.
    $claimed = $wpdb->query($wpdb->prepare("UPDATE %i SET status='sending' WHERE id=%s AND status='queued' AND requested>=%d",$table,$id,zerobizo_news_v2_request_expiry()));
    if ($claimed !== 1) return;
    zerobizo_news_invalidate_requests_panel();
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read the item that was just claimed for delivery.
    $row = $wpdb->get_row($wpdb->prepare('SELECT * FROM %i WHERE id=%s',$table,$id));
    if (!$row) return;
    $ok = zerobizo_news_v2_confirmation_mail($row);
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Acknowledge the delivery only while its queue item is claimed.
    $changed = $wpdb->update($table,array('status'=>$ok ? 'sent' : 'failed','detail'=>$ok ? '' : 'wordpress-mail'),array('id'=>$id,'status'=>'sending'));
    if ($changed) zerobizo_news_invalidate_requests_panel();
}

add_action('init',function () {
    if (!function_exists('zerobizo_online_settings')) return;
    if (!wp_next_scheduled('zerobizo_news_lifecycle')) wp_schedule_event(time()+60,'hourly','zerobizo_news_lifecycle');
});

add_action('zerobizo_news_lifecycle',function () {
    global $wpdb;
    $table = zerobizo_news_v2_table('requests');
    $policy = zerobizo_news_v2_request_policy();
    $cutoff = zerobizo_news_v2_request_expiry();
    if ($policy['delete_pending']) {
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Remove only rows that still match the active expiry policy.
        $removed = $wpdb->query($wpdb->prepare("DELETE FROM %i WHERE status<>'confirmed' AND requested<%d",$table,$cutoff));
        if ($removed) zerobizo_news_invalidate_requests_panel();
    }
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Discover the current batch of unclaimed requests.
    foreach ($wpdb->get_col($wpdb->prepare("SELECT id FROM %i WHERE status='queued' AND requested>=%d ORDER BY requested LIMIT 30",$table,$cutoff)) as $id) {
        zerobizo_news_v2_site_confirmation($id);
    }
    if (!$policy['reminder']) return;
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Reminder eligibility changes with every claim or confirmation.
    $rows = $wpdb->get_results($wpdb->prepare("SELECT id,email FROM %i WHERE status IN ('sent','uncertain')
        AND reminded=0 AND requested BETWEEN %d AND %d ORDER BY requested LIMIT 50",$table,$cutoff,$cutoff+(int)$policy['reminder']*DAY_IN_SECONDS));
    foreach ($rows as $row) {
        $at = time();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Claim the reminder once using the current row state.
        $claimed = $wpdb->query($wpdb->prepare("UPDATE %i SET reminded=%d WHERE id=%s AND reminded=0 AND status IN ('sent','uncertain')",$table,$at,$row->id));
        if ($claimed === 1 && !zerobizo_news_v2_confirmation_mail($row,true)) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Release this reminder claim for retry.
            $changed = $wpdb->update($table,array('reminded'=>0,'detail'=>'reminder-mail'),array('id'=>$row->id,'reminded'=>$at));
            if ($changed) zerobizo_news_invalidate_requests_panel();
        }
    }
});

function zerobizo_news_v2_queue_confirm() {
    global $wpdb;
    $table = zerobizo_news_v2_table('requests');
    $post = zerobizo_news_is_post();
    // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.NonceVerification.Recommended -- Public confirmation requires the exact signed secret from the subscriber's email.
    $input = $post ? $_POST : $_GET;
    $id = wp_unslash($input['id'] ?? '');
    $code = wp_unslash($input['code'] ?? '');
    $title = zerobizo_news_text('Bekræft tilmelding','Confirm subscription');
    $invalid = zerobizo_news_text('Linket er ugyldigt eller udløbet.','The link is invalid or has expired.');
    if (!is_string($id) || !preg_match('/^[a-f0-9]{32}$/D',$id) || !is_string($code) || !preg_match('/^[a-f0-9]{64}$/D',$code) ||
        !hash_equals(hash_hmac('sha256','zerobizo-confirm:' . $id,wp_salt('auth')),$code)) zerobizo_news_page($title,$invalid);
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Re-check the current signed request and its expiry before displaying or confirming it.
    $row = $wpdb->get_row($wpdb->prepare('SELECT * FROM %i WHERE id=%s',$table,$id));
    if (!$row || $row->requested < zerobizo_news_v2_request_expiry() || ($row->source === 'legacy' && $row->requested < time()-2*DAY_IN_SECONDS) ||
        !in_array($row->status,array('sending','sent','uncertain','confirmed'),true)) zerobizo_news_page($title,$invalid);
    if ($row->status === 'confirmed') zerobizo_news_page($title,zerobizo_news_text('Din tilmelding er allerede bekræftet.','Your subscription is already confirmed.'));
    $nonce_action = 'zerobizo_news_confirm_queue_' . $id;
    if (!$post || !zerobizo_news_verify_nonce($nonce_action)) {
        $labels = zerobizo_news_v2_categories();
        $selected = array_intersect_key($labels,array_flip(json_decode($row->categories,true)));
        $html = '<p>' . esc_html(implode(', ',$selected)) . '</p><form method="post" action="' .
            esc_url(zerobizo_news_v2_url('confirm_queue')) . '">' . zerobizo_news_nonce_field($nonce_action);
        foreach (array('id'=>$id,'code'=>$code) as $key=>$value) $html .= '<input type="hidden" name="' . esc_attr($key) . '" value="' . esc_attr($value) . '">';
        zerobizo_news_page($title,zerobizo_news_text('Bekræft de valgte nyhedsbreve.','Confirm the selected newsletters.'),$html . '<button>' . esc_html($title) . '</button></form>');
    }
    $keys = array_intersect(json_decode($row->categories,true),array_keys(zerobizo_news_v2_categories()));
    $contact = zerobizo_news_v2_contact($row->email);
    if (!$keys || !$contact) zerobizo_news_page($title,$invalid);
    $name = $row->signup_name;
    $note = $row->signup_note ?? '';
    // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The row lock, subscription writes and status update must share this transaction.
    $current = $wpdb->query('START TRANSACTION') !== false
        ? $wpdb->get_var($wpdb->prepare('SELECT status FROM %i WHERE id=%s AND requested>=%d FOR UPDATE',$table,$id,zerobizo_news_v2_request_expiry()))
        : null;
    $ok = in_array($current,array('sending','sent','uncertain'),true);
    if ($ok) {
        $members = zerobizo_news_v2_table('members');
        foreach (array_merge(array('*'),$keys) as $key) {
            $ok = $ok && $wpdb->query($wpdb->prepare("INSERT INTO %i (contact,category,status,updated)
              VALUES(%d,%s,'active',%d) ON DUPLICATE KEY UPDATE
              status=IF(status='unsubscribed' AND updated>=%d,status,'active'),
              updated=GREATEST(updated,VALUES(updated))",$members,$contact,$key,$row->requested,$row->requested)) !== false;
        }
        $ok = $ok && $wpdb->update($table,array('status'=>'confirmed','detail'=>''),array('id'=>$id)) !== false;
    }
    // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
    if (!zerobizo_news_v2_commit($ok)) zerobizo_news_page($title,zerobizo_news_text('Ændringen kunne ikke gemmes. Prøv igen.','The change could not be saved. Try again.'));
    zerobizo_news_invalidate_requests_panel();
    if ($name !== '' || $note !== '') update_option('zerobizo_news_profile_' . $contact,array('name'=>$name,'note'=>$note),false);
    $members = zerobizo_news_v2_table('members');
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Check consent after the commit before showing a success message.
    $active = $wpdb->get_col($wpdb->prepare("SELECT category FROM %i WHERE contact=%d AND status='active'",$members,$contact));
    if (in_array('*',$active,true) && array_intersect($keys,$active)) zerobizo_news_confirmed_page();
    zerobizo_news_page($title,zerobizo_news_text('Din anmodning er behandlet. Hvis du siden har afmeldt dig, skal du tilmelde dig igen.','Your request has been processed. If you have since unsubscribed, please sign up again.'));
}
add_action('admin_post_zb2_confirm_queue','zerobizo_news_v2_queue_confirm');
add_action('admin_post_nopriv_zb2_confirm_queue','zerobizo_news_v2_queue_confirm');

function zerobizo_news_v2_request_routes() {
    return array(
        'requests'=>array('GET',function () {
            global $wpdb;
            $table = zerobizo_news_v2_table('requests');
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The Windows synchronization needs current queue state and live expiry.
            $rows = $wpdb->get_results($wpdb->prepare("SELECT id,email,categories,requested,status,detail,source FROM %i WHERE requested>=%d
                ORDER BY CASE WHEN status='queued' THEN 0 ELSE 1 END, requested DESC LIMIT 500",
                $table,zerobizo_news_v2_request_expiry()),ARRAY_A);
            if ($wpdb->last_error) return zerobizo_news_v2_error('zb2_database',500);
            foreach ($rows as &$row) $row['categories'] = json_decode($row['categories'],true);
            unset($row);
            $result = rest_ensure_response(array('rows'=>$rows,'site_managed'=>function_exists('zerobizo_online_settings')));
            $result->header('Cache-Control','private, no-store');
            return $result;
        }),
        'request-add'=>array('POST',function ($request) {
            $email = zerobizo_news_v2_email($request['email']);
            $keys = zerobizo_news_v2_keys($request['categories']);
            if (!$email || !$keys || array_diff($keys,array_keys(zerobizo_news_v2_categories()))) return zerobizo_news_v2_error('zb2_invalid',400);
            $id = zerobizo_news_v2_request_add($email,$keys);
            if ($id && function_exists('zerobizo_online_settings')) zerobizo_news_v2_site_confirmation($id);
            return $id ? array('id'=>$id) : zerobizo_news_v2_error('zb2_database',500);
        }),
        'request-claim'=>array('POST',function ($request) {
            global $wpdb;
            if (function_exists('zerobizo_online_settings')) return array('url'=>null);
            $id = $request['id'];
            if (!is_string($id) || !preg_match('/^[a-f0-9]{32}$/D',$id)) return zerobizo_news_v2_error('zb2_invalid',400);
            $table = zerobizo_news_v2_table('requests');
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Claim the queue item atomically for Windows delivery.
            $claimed = $wpdb->query($wpdb->prepare("UPDATE %i SET status='sending'
              WHERE id=%s AND status='queued' AND requested>=%d",$table,$id,time()-2*DAY_IN_SECONDS));
            if ($claimed === false) return zerobizo_news_v2_error('zb2_database',500);
            if ($claimed) zerobizo_news_invalidate_requests_panel();
            return $claimed ? array('url'=>zerobizo_news_v2_request_url($id),'language'=>get_option('zerobizo_language','da')) : array('url'=>null);
        }),
        'request-result'=>array('POST',function ($request) {
            global $wpdb;
            $id = $request['id'];
            $state = $request['state'];
            $detail = $request['detail'];
            if (!is_string($id) || !preg_match('/^[a-f0-9]{32}$/D',$id) ||
                !in_array($state,array('sent','failed','uncertain'),true) ||
                !is_string($detail) || !preg_match('/^[a-z0-9-]{0,32}$/D',$detail)) return zerobizo_news_v2_error('zb2_invalid',400);
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Record Windows delivery only for the item it claimed.
            $changed = $wpdb->update(zerobizo_news_v2_table('requests'),array('status'=>$state,'detail'=>$detail),array('id'=>$id,'status'=>'sending'));
            if ($changed) zerobizo_news_invalidate_requests_panel();
            return $changed === false ? zerobizo_news_v2_error('zb2_database',500) : array('ok'=>true);
        }),
    );
}

function zerobizo_news_recent_requests() {
    global $wpdb;
    $group = 'zerobizo_news_requests';
    $generation = wp_cache_get('generation',$group);
    if (!is_string($generation)) {
        $generation = wp_generate_uuid4();
        if (!wp_cache_add('generation',$generation,$group)) $generation = wp_cache_get('generation',$group);
    }
    if (is_string($generation)) {
        $rows = wp_cache_get('recent:' . $generation,$group);
        if (is_array($rows)) return $rows;
    }
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Read the latest signups from the custom queue table on a cache miss.
    $rows = $wpdb->get_results($wpdb->prepare("SELECT email,signup_name,requested,status,detail FROM %i
        WHERE source IN ('website','legacy') ORDER BY requested DESC LIMIT 25",zerobizo_news_v2_table('requests')),ARRAY_A);
    if (is_string($generation) && !$wpdb->last_error && is_array($rows)) {
        wp_cache_set('recent:' . $generation,$rows,$group,MINUTE_IN_SECONDS);
    }
    return $rows;
}

function zerobizo_news_v2_requests_panel() {
    $rows = zerobizo_news_recent_requests();
    $cutoff = zerobizo_news_v2_request_expiry();
    $states = array(
        'queued'=>zerobizo_news_text('I kø til bekræftelse','Queued for confirmation'),
        'sending'=>zerobizo_news_text('Sender','Sending'),
        'sent'=>zerobizo_news_text('Bekræftelsesmail sendt','Confirmation email sent'),
        'confirmed'=>zerobizo_news_text('Bekræftet','Confirmed'),
        'failed'=>zerobizo_news_text('Mailfejl','Email error'),
        'uncertain'=>zerobizo_news_text('Kræver kontrol','Needs review'),
    );
    echo '<hr><h2>' . esc_html(zerobizo_news_text('Seneste tilmeldingsanmodninger','Latest subscription requests')) . '</h2><ul>';
    foreach ($rows ?? array() as $row) {
        $status = $row['requested'] < $cutoff && $row['status'] !== 'confirmed'
            ? zerobizo_news_text('Link udløbet','Link expired') : ($states[$row['status']] ?? $row['status']);
        echo '<li>' . esc_html(wp_date('Y-m-d H:i',(int)$row['requested']) . ' · ' . ($row['signup_name'] ? $row['signup_name'] . ' · ' : '') . $row['email'] . ' · ' .
            $status . ($row['detail'] ? ' · ' . $row['detail'] : '')) . '</li>';
    }
    echo '</ul>';
}

function zerobizo_news_v2_backup_preview($user) {
    return get_transient('zerobizo_news_restore_' . $user) ?: get_transient('zb2_restore_' . $user);
}

function zerobizo_news_v2_backup_panel() {
    $backup = zerobizo_news_v2_backup_preview(get_current_user_id());
    $action = admin_url('admin-post.php');
    echo '<hr><h2>' . esc_html(zerobizo_news_text('Importér modulbackup','Import module backup')) . '</h2>';
    if (isset($_GET['zb2_restore_done'])) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- This GET flag only displays a notice.
        echo '<p>' . esc_html(zerobizo_news_text('Modulbackup er behandlet.','Module backup processed.')) . '</p>';
    }
    echo '<p>' . esc_html(zerobizo_news_text('Gendan manglende kategorier og afmeldinger fra en lokal Zerobizo-backup. Aktive tilmeldinger kræver fortsat bekræftelse.','Restore missing categories and opt-outs from a local Zerobizo backup. Active subscriptions still require confirmation.')) . '</p>';
    echo '<form method="post" enctype="multipart/form-data" action="' . esc_url($action) . '">';
    wp_nonce_field('zerobizo_news_backup_preview');
    echo '<input type="hidden" name="action" value="zb2_backup_preview"><input name="package" type="file" accept=".json,application/json" required aria-label="JSON">';
    echo ' <button class="button">' . esc_html(zerobizo_news_text('Forhåndsvis import','Preview import')) . '</button></form>';
    if (is_array($backup)) {
        echo '<p>' . esc_html(sprintf(zerobizo_news_text('%1$d synlige kategorier og %2$d afmeldinger i filen.','%1$d visible categories and %2$d opt-outs in the file.'),count($backup['categories']),count($backup['optouts']))) . '</p>';
        echo '<form method="post" action="' . esc_url($action) . '">';
        wp_nonce_field('zerobizo_news_backup_apply');
        echo '<input type="hidden" name="action" value="zb2_backup_apply"><button class="button button-primary">' .
            esc_html(zerobizo_news_text('Gendan fra backup','Restore from backup')) . '</button></form>';
    }
}

add_action('admin_post_zb2_backup_preview',function () {
    if (!current_user_can('manage_options')) wp_die('Access denied.', '', array('response'=>403));
    if (!zerobizo_news_is_post()) wp_die('Method not allowed.', '', array('response'=>405));
    check_admin_referer('zerobizo_news_backup_preview');
    $bad = zerobizo_news_text('Kan ikke læse denne Zerobizo-backup.','Cannot read this Zerobizo backup.');
    // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Validate the exact PHP upload path with is_uploaded_file before reading it.
    $tmp = $_FILES['package']['tmp_name'] ?? '';
    // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Require the exact integer success code from PHP.
    $upload_error = $_FILES['package']['error'] ?? UPLOAD_ERR_NO_FILE;
    if ($upload_error !== UPLOAD_ERR_OK || !is_string($tmp) || !is_uploaded_file($tmp)) wp_die(esc_html($bad));
    $size = filesize($tmp);
    if ($size === false || $size > 16000000) wp_die(esc_html($bad));
    $data = json_decode(file_get_contents($tmp),true);
    if (!is_array($data) || ($data['format'] ?? '') !== 'zerobizo-news-backup-v1' ||
        !is_array($data['categories'] ?? null) || count($data['categories']) > 80 ||
        !is_array($data['optouts'] ?? null) || count($data['optouts']) > 50000) wp_die(esc_html($bad));
    $categories = array();
    foreach ($data['categories'] as $row) {
        if (!is_array($row) || !zerobizo_news_v2_keys(array($row['key'] ?? '')) || !is_string($row['label'] ?? null)) wp_die(esc_html($bad));
        if (!empty($row['online'])) $categories[$row['key']] = sanitize_text_field($row['label']);
    }
    $optouts = array();
    foreach ($data['optouts'] as $row) {
        if (!is_array($row)) wp_die(esc_html($bad));
        $email = zerobizo_news_v2_email($row['email'] ?? '');
        $category = $row['category'] ?? '';
        if (!$email || ($category !== '*' && !zerobizo_news_v2_keys(array($category))) || !is_int($row['updated'] ?? null)) wp_die(esc_html($bad));
        $optouts[] = array($email,$category,max(0,min(time(),intdiv($row['updated'],1000))));
    }
    if (!set_transient('zerobizo_news_restore_' . get_current_user_id(),array('categories'=>$categories,'optouts'=>$optouts),10*MINUTE_IN_SECONDS)) wp_die(esc_html($bad));
    wp_safe_redirect(function_exists('zerobizo_core_newsletter_url') ?
        add_query_arg('zb_news_view','transfer',zerobizo_core_newsletter_url()) : admin_url('options-general.php?page=zerobizo-news-v2'));
    exit;
});

add_action('admin_post_zb2_backup_apply',function () {
    global $wpdb;
    if (!current_user_can('manage_options')) wp_die('Access denied.', '', array('response'=>403));
    if (!zerobizo_news_is_post()) wp_die('Method not allowed.', '', array('response'=>405));
    check_admin_referer('zerobizo_news_backup_apply');
    $user = get_current_user_id();
    $backup = zerobizo_news_v2_backup_preview($user);
    if (!is_array($backup)) wp_die(esc_html(zerobizo_news_text('Upload backupfilen igen.','Upload the backup file again.')));
    $members = zerobizo_news_v2_table('members');
    // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Restore opt-outs together, retaining newer consent states.
    $ok = $wpdb->query('START TRANSACTION') !== false;
    foreach ($backup['optouts'] as list($email,$category,$updated)) {
        $id = $ok ? zerobizo_news_v2_contact($email) : 0;
        $ok = $id && $wpdb->query($wpdb->prepare("INSERT INTO %i (contact,category,status,updated)
          VALUES(%d,%s,'unsubscribed',%d) ON DUPLICATE KEY UPDATE
          status=IF(updated<=VALUES(updated),'unsubscribed',status),updated=GREATEST(updated,VALUES(updated))",
          $members,$id,$category,$updated)) !== false;
        if (!$ok) break;
    }
    // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
    if (!zerobizo_news_v2_commit($ok)) wp_die(esc_html(zerobizo_news_text('Importen kunne ikke gennemføres.','Import could not be completed.')));
    $existing = zerobizo_news_v2_stored_categories();
    update_option('zerobizo_news_categories',$existing + $backup['categories'],false);
    delete_transient('zerobizo_news_restore_' . $user);
    delete_transient('zb2_restore_' . $user);
    $target = function_exists('zerobizo_core_newsletter_url') ?
        add_query_arg('zb_news_view','transfer',zerobizo_core_newsletter_url()) : admin_url('options-general.php?page=zerobizo-news-v2');
    wp_safe_redirect(add_query_arg('zb2_restore_done','1',$target));
    exit;
});
