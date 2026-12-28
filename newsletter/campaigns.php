<?php
defined('ABSPATH') || exit;

function zerobizo_news_v2_table($name) {
    global $wpdb;
    return $wpdb->prefix . 'zb_news_v2_' . $name;
}

function zerobizo_news_v2_install() {
    global $wpdb;
    if (zerobizo_news_schema_is_current('zerobizo_news_schema','zb2_schema','1')) return;
    require_once ABSPATH . 'wp-admin/includes/upgrade.php';
    $contacts = zerobizo_news_v2_table('contacts');
    $members = zerobizo_news_v2_table('members');
    $auth = zerobizo_news_v2_table('auth');
    $collation = $wpdb->get_charset_collate();
    dbDelta("CREATE TABLE $contacts (
      id bigint unsigned NOT NULL AUTO_INCREMENT,
      email varchar(254) NOT NULL,
      email_hash char(64) NOT NULL,
      PRIMARY KEY  (id),
      UNIQUE KEY email_hash (email_hash)
    ) $collation;");
    dbDelta("CREATE TABLE $members (
      id bigint unsigned NOT NULL AUTO_INCREMENT,
      contact bigint unsigned NOT NULL,
      category varchar(48) NOT NULL,
      status varchar(16) NOT NULL,
      updated bigint unsigned NOT NULL,
      PRIMARY KEY  (id),
      UNIQUE KEY contact_category (contact,category)
    ) $collation;");
    dbDelta("CREATE TABLE $auth (
      id char(32) NOT NULL,
      digest char(64) NOT NULL,
      failures int unsigned NOT NULL DEFAULT 0,
      locked_until bigint unsigned NOT NULL DEFAULT 0,
      PRIMARY KEY  (id)
    ) $collation;");
    $legacy = zerobizo_news_table();
    // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Copy contact and consent state between plugin tables during an upgrade.
    $copied = $wpdb->query($wpdb->prepare('INSERT IGNORE INTO %i (email,email_hash) SELECT email,email_hash FROM %i',$contacts,$legacy));
    if ($copied === false) return;
    $migrated = $wpdb->query($wpdb->prepare("INSERT IGNORE INTO %i (contact,category,status,updated)
      SELECT c.id,IF(l.status='active','nyheder','*'),l.status,
      COALESCE(l.unsubscribed_at,l.confirmed_at,l.requested_at)
      FROM %i l JOIN %i c ON c.email_hash=l.email_hash WHERE l.status IN ('active','unsubscribed')",$members,$legacy,$contacts));
    // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
    if ($migrated !== false) update_option('zerobizo_news_schema','1',false);
}
add_action('init', 'zerobizo_news_v2_install', 5);

function zerobizo_news_v2_stored_categories() {
    $categories = get_option('zerobizo_news_categories');
    return is_array($categories) ? $categories : get_option('zb2_categories',array('nyheder'=>'Nyheder','tilbud'=>'Tilbud','black-friday'=>'Black Friday'));
}

function zerobizo_news_v2_profile($id) {
    $profile = get_option('zerobizo_news_profile_' . $id);
    return is_array($profile) ? $profile : get_option('zb2_profile_' . $id,array());
}

function zerobizo_news_v2_categories() {
    $categories = zerobizo_news_v2_stored_categories();
    foreach (array('nyheder'=>array('Nyheder','News'), 'tilbud'=>array('Tilbud','Offers')) as $key=>$labels) {
        if (($categories[$key] ?? null) === $labels[0]) {
            $categories[$key] = zerobizo_news_text($labels[0], $labels[1]);
        }
    }
    return $categories;
}
function zerobizo_news_v2_email($value) {
    $value = is_string($value) ? strtolower(trim($value)) : '';
    return strlen($value) <= 254 && is_email($value) ? $value : '';
}
function zerobizo_news_v2_contact($email) {
    global $wpdb;
    $table = zerobizo_news_v2_table('contacts');
    $hash = hash('sha256',$email);
    // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The uniqueness constraint resolves concurrent imports and confirmations to the same contact.
    $ok = $wpdb->query($wpdb->prepare('INSERT IGNORE INTO %i (email,email_hash) VALUES (%s,%s)',$table,$email,$hash));
    return $ok === false ? 0 : (int) $wpdb->get_var($wpdb->prepare('SELECT id FROM %i WHERE email_hash=%s',$table,$hash));
    // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
}
function zerobizo_news_v2_set($id,$category,$status,$updated = null) {
    global $wpdb;
    $table = zerobizo_news_v2_table('members');
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomically save consent in the custom membership table.
    return $wpdb->query($wpdb->prepare('INSERT INTO %i (contact,category,status,updated) VALUES(%d,%s,%s,%d)
        ON DUPLICATE KEY UPDATE status=VALUES(status),updated=VALUES(updated)',$table,$id,$category,$status,$updated ?? time())) !== false;
}

function zerobizo_news_v2_commit($ok) {
    global $wpdb;
    // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- End the current custom-table transaction, rolling back after any failure.
    if ($ok && $wpdb->query('COMMIT') !== false) return true;
    $wpdb->query('ROLLBACK');
    // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
    return false;
}
function zerobizo_news_v2_url($action,$args = array()) {
    return add_query_arg(array('action'=>'zb2_' . $action) + $args,admin_url('admin-post.php'));
}
function zerobizo_news_v2_sign($id,$keys) {
    return hash_hmac('sha256','zb2-optout:' . $id . ':' . $keys,wp_salt('auth'));
}
function zerobizo_news_v2_keys($keys) {
    if (!is_array($keys) || count($keys) > 80) return null;
    foreach ($keys as $key) if (!is_string($key) || !preg_match('/^[a-z0-9-]{1,48}$/D',$key)) return null;
    return array_values(array_unique($keys));
}

function zerobizo_news_v2_signup_form($settings, $values = array()) {
    $categories = zerobizo_news_v2_categories();
    if (!$categories) return '';
    $default = isset($categories[$settings['category'] ?? '']) ? $settings['category'] : key($categories);
    $email = wp_unique_id('zerobizo-news-email-');
    $html = '<form class="zb-form" method="post" action="' . esc_url(zerobizo_news_v2_url('join')) . '">' .
        zerobizo_news_nonce_field('zerobizo_news_join') . '<label>' .
        esc_html(zerobizo_news_text('Dit navn','Your name')) . '<input type="text" name="name" maxlength="120" autocomplete="name"' .
        ' value="' . esc_attr($values['name'] ?? '') . '" required></label>' .
        '<label for="' . esc_attr($email) . '">' .
        esc_html(zerobizo_news_text('Din e-mail', 'Your email')) .
        '<input type="email" name="email" id="' . esc_attr($email) . '" maxlength="254" autocomplete="email"' .
        ' value="' . esc_attr($values['email'] ?? '') . '" required></label>';
    if (!empty($settings['categories']) && count($categories)>1) {
        $html .= '<fieldset class="zb-form-extra"><legend>' . esc_html(zerobizo_news_text('Vælg nyhedsbreve', 'Choose newsletters')) . '</legend>';
        foreach ($categories as $key=>$name) {
            $html .= '<label><input type="checkbox" name="categories[]" value="' . esc_attr($key) . '"' .
                checked(in_array($key,$values['categories'] ?? array(),true),true,false) . '> ' . esc_html($name) . '</label> ';
        }
        $html .= '</fieldset>';
    } else {
        $html .= '<input type="hidden" name="categories[]" value="' . esc_attr($default) . '">';
    }
    if (!empty($settings['note'])) {
        $html .= '<label class="zb-form-extra">' . esc_html(zerobizo_news_text('Besked (valgfri)','Message (optional)')) .
            '<textarea rows="2" name="note" maxlength="1000">' . esc_textarea($values['note'] ?? '') . '</textarea></label>';
    }
    return $html . '<button type="submit">' . esc_html(zerobizo_news_text('Tilmeld', 'Subscribe')) . '</button></form>';
}

add_shortcode('zerobizo_nyhedsbrev', function ($atts) {
    $settings = function_exists('zerobizo_online_settings') ? zerobizo_online_settings() : array();
    $form = zerobizo_news_v2_signup_form($settings);
    if ($form === '') return '';
    $attributes = shortcode_atts(array('layout'=>$settings['layout'] ?? 'vertical'),$atts,'zerobizo_nyhedsbrev');
    $layout = in_array($attributes['layout'],array('vertical','horizontal','minimal'),true) ? $attributes['layout'] : 'vertical';
    $title = ($settings['title'] ?? '') ?: zerobizo_news_text('Få nyt om Zerobizo','Get Zerobizo updates');
    $intro = ($settings['intro'] ?? '') ?: ($layout === 'minimal' ? '' :
        zerobizo_news_text('Følg udviklingen og få besked, når en ny version er klar.','Follow development and hear when a new release is ready.'));
    $logo = function_exists('zerobizo_brand_image') && ($layout !== 'minimal' || !empty($settings['compact_logo'])) ? zerobizo_brand_image() : '';
    return '<div class="zb-form-card zb-form-' . esc_attr($layout) . '"><div>' . $logo . '<h2 class="zb-form-title">' .
        esc_html($title) . '</h2>' . ($intro ? '<p class="zb-form-intro">' . esc_html($intro) . '</p>' : '') .
        '</div>' . $form . '</div>';
});

function zerobizo_news_v2_public_join() {
    if (!zerobizo_news_is_post()) {
        wp_die(esc_html(zerobizo_news_text('Brug tilmeldingsformularen.', 'Use the subscription form.')),
            esc_html(zerobizo_news_text('Tilmelding', 'Subscription')),array('response'=>405));
    }
    $email = zerobizo_news_signup_email();
    $valid_nonce = zerobizo_news_verify_nonce('zerobizo_news_join');
    // phpcs:disable WordPress.Security.NonceVerification.Missing -- These fields only repopulate the retry form until the nonce is valid.
    // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Validate each key, then match it against the configured categories.
    $keys = zerobizo_news_v2_keys(wp_unslash($_POST['categories'] ?? array()));
    $keys = array_values(array_intersect($keys ?? array(),array_keys(zerobizo_news_v2_categories())));
    $settings = function_exists('zerobizo_online_settings') ? zerobizo_online_settings() : array();
    $name = substr(sanitize_text_field(wp_unslash($_POST['name'] ?? '')),0,480);
    $note = !empty($settings['note']) ? substr(sanitize_textarea_field(wp_unslash($_POST['note'] ?? '')),0,4000) : '';
    // phpcs:enable WordPress.Security.NonceVerification.Missing
    if (!$valid_nonce) {
        zerobizo_news_page(zerobizo_news_text('Tilmelding', 'Subscription'),
            zerobizo_news_text('Formularen er opdateret. Tryk på Tilmeld igen for at fortsætte.', 'The form was refreshed. Select Subscribe again to continue.'),
            zerobizo_news_v2_signup_form($settings,array('email'=>$email,'name'=>$name,'categories'=>$keys,'note'=>$note)));
    }
    if (!$email || !$keys) zerobizo_news_page(zerobizo_news_text('Tilmelding', 'Subscription'),zerobizo_news_text('Indtast en e-mail og vælg mindst én kategori.', 'Enter an email address and choose at least one category.'));
    $ip = hash_hmac('sha256',sanitize_text_field(wp_unslash($_SERVER['REMOTE_ADDR'] ?? '')),wp_salt('nonce'));
    $limit = 'zerobizo_news_join_' . $ip;
    $email_hash = hash_hmac('sha256',$email,wp_salt('nonce'));
    $email_limit = 'zerobizo_news_throttle_' . $email_hash;
    $attempts = (int) (get_transient($limit) ?: get_transient('zb2_join_' . $ip));
    if ($attempts < 8 && !get_transient($email_limit) && !get_transient('zb2_request_' . $email_hash)) {
        set_transient($limit,$attempts + 1,HOUR_IN_SECONDS);
        set_transient($email_limit,1,5 * MINUTE_IN_SECONDS);
        $id = zerobizo_news_v2_request_add($email,$keys,'website',$name,$note);
        if ($id) zerobizo_news_v2_site_confirmation($id);
        else delete_transient($email_limit);
    }
    zerobizo_news_page(zerobizo_news_text('Tilmelding', 'Subscription'),zerobizo_news_text('Tak for din tilmelding! Vi sender et link, som du skal bruge til at bekræfte din tilmelding. Kig eventuelt i spam.', 'Thanks for signing up! We will send you a link to confirm your subscription. Check your spam folder if needed.'));
}

function zerobizo_news_v2_public_confirm() {
    global $wpdb;
    $post = zerobizo_news_is_post();
    // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- This exact one-time token must match the pending grant issued by email.
    $code = $post ? wp_unslash($_POST['code'] ?? '') : wp_unslash($_GET['code'] ?? '');
    $digest = is_string($code) && preg_match('/^[a-f0-9]{64}$/D',$code) ? hash('sha256',$code) : '';
    // Older links from the transient-based confirmation flow remain valid until expiry.
    $name = $digest ? 'zb2_pending_' . $digest : '';
    $pending = $name ? get_transient($name) : false;
    if (!$pending) zerobizo_news_page(zerobizo_news_text('Nyhedsbrev', 'Newsletter'),zerobizo_news_text('Linket er ugyldigt eller udløbet.', 'The link is invalid or has expired.'));
    $nonce_action = 'zerobizo_news_confirm_' . $digest;
    if (!$post || !zerobizo_news_verify_nonce($nonce_action)) {
        zerobizo_news_page(zerobizo_news_text('Bekræft tilmelding', 'Confirm subscription'),zerobizo_news_text('Bekræft de valgte nyhedsbreve.', 'Confirm the selected newsletters.'), '<form method="post" action="' .
            esc_url(zerobizo_news_v2_url('confirm')) . '">' . zerobizo_news_nonce_field($nonce_action) . '<input type="hidden" name="code" value="' . esc_attr($code) .
            '"><button>' . esc_html(zerobizo_news_text('Bekræft tilmelding', 'Confirm subscription')) . '</button></form>');
    }
    $id = zerobizo_news_v2_contact($pending['email']);
    $keys = array_intersect($pending['keys'],array_keys(zerobizo_news_v2_categories()));
    if (!$id || !$keys) zerobizo_news_page(zerobizo_news_text('Nyhedsbrev', 'Newsletter'),zerobizo_news_text('Tilmeldingen kunne ikke bekræftes.', 'The subscription could not be confirmed.'));
    $table = zerobizo_news_v2_table('members');
    // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Confirm all selected subscriptions together while preserving newer opt-outs.
    $ok = $wpdb->query('START TRANSACTION') !== false;
    foreach (array_merge(array('*'),$keys) as $key) {
        $ok = $ok && $wpdb->query($wpdb->prepare("INSERT INTO %i (contact,category,status,updated)
           VALUES(%d,%s,'active',%d) ON DUPLICATE KEY UPDATE
           status=IF(status='unsubscribed' AND updated>=%d,status,'active'),
           updated=GREATEST(updated,VALUES(updated))",$table,$id,$key,$pending['at'],$pending['at'])) !== false;
    }
    // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
    if (!zerobizo_news_v2_commit($ok)) zerobizo_news_page(zerobizo_news_text('Nyhedsbrev', 'Newsletter'),zerobizo_news_text('Ændringen kunne ikke gemmes. Prøv igen.', 'The change could not be saved. Try again.'));
    delete_transient($name);
    zerobizo_news_page(zerobizo_news_text('Nyhedsbrev', 'Newsletter'),zerobizo_news_text('Din anmodning er behandlet. Hvis du siden har afmeldt dig, skal du tilmelde dig igen.', 'Your request has been processed. If you have since unsubscribed, please sign up again.'));
}

function zerobizo_news_v2_preferences_code($id) {
    return hash_hmac('sha256','zb2-preferences:' . $id,wp_salt('auth'));
}

function zerobizo_news_v2_public_preferences() {
    global $wpdb;
    $title = zerobizo_news_text('Redigér nyhedsbreve', 'Manage newsletters');
    $bad = zerobizo_news_text('Linket er ugyldigt.', 'The link is invalid.');
    $error = zerobizo_news_text('Ændringen kunne ikke gemmes. Prøv igen.', 'The change could not be saved. Try again.');
    $post = zerobizo_news_is_post();
    // phpcs:disable WordPress.Security.NonceVerification.Missing, WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
    // Validate the exact contact ID and signed preferences code before showing or changing any preferences.
    $id = $post ? zerobizo_news_contact_id(wp_unslash($_POST['id'] ?? '')) : zerobizo_news_contact_id(wp_unslash($_GET['id'] ?? ''));
    $code = $post ? wp_unslash($_POST['code'] ?? '') : wp_unslash($_GET['code'] ?? '');
    // phpcs:enable WordPress.Security.NonceVerification.Missing, WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
    if (!$id || !is_string($code) || !hash_equals(zerobizo_news_v2_preferences_code($id),$code)) zerobizo_news_page($title,$bad);
    $contacts = zerobizo_news_v2_table('contacts');
    // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read the current subscriber record and choices, including the latest global opt-out.
    if (!$wpdb->get_var($wpdb->prepare('SELECT id FROM %i WHERE id=%d',$contacts,$id))) zerobizo_news_page($title,$bad);
    $members = zerobizo_news_v2_table('members');
    $states = $wpdb->get_results($wpdb->prepare('SELECT category,status FROM %i WHERE contact=%d',$members,$id),OBJECT_K);
    // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
    if ($wpdb->last_error) zerobizo_news_page($title,$error);
    if (($states['*']->status ?? '') === 'unsubscribed') {
        zerobizo_news_page($title,zerobizo_news_text('Du er afmeldt. Du kan tilmelde dig igen fra forsiden.', 'You are unsubscribed. You can sign up again from the homepage.'));
    }
    $categories = zerobizo_news_v2_categories();
    $nonce_action = 'zerobizo_news_preferences_' . $id;
    if ($post && zerobizo_news_verify_nonce($nonce_action)) {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- The action nonce and signed link are both verified. Require configured category keys.
        $selected = zerobizo_news_v2_keys(wp_unslash($_POST['categories'] ?? array()));
        if ($selected === null || array_diff($selected,array_keys($categories))) zerobizo_news_page($title,$error);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Apply all choices together.
        $ok = $wpdb->query('START TRANSACTION') !== false;
        foreach ($categories as $key=>$label) {
            $status = in_array($key,$selected,true) ? 'active' : 'unsubscribed';
            $ok = $ok && zerobizo_news_v2_set($id,$key,$status);
        }
        zerobizo_news_page($title,zerobizo_news_v2_commit($ok)
            ? zerobizo_news_text('Dine valg er gemt.', 'Your preferences have been saved.') : $error);
    }
    $form = '<form method="post" action="' . esc_url(zerobizo_news_v2_url('preferences')) . '">' . zerobizo_news_nonce_field($nonce_action);
    $form .= '<input type="hidden" name="id" value="' . esc_attr((string)$id) . '">';
    $form .= '<input type="hidden" name="code" value="' . esc_attr($code) . '">';
    foreach ($categories as $key=>$label) {
        $form .= '<label><input type="checkbox" name="categories[]" value="' . esc_attr($key) . '"' .
            checked(($states[$key]->status ?? '') === 'active',true,false) . '> ' . esc_html($label) . '</label>';
    }
    $form .= '<button type="submit">' . esc_html(zerobizo_news_text('Gem mine valg', 'Save my preferences')) . '</button></form>';
    zerobizo_news_page($title,zerobizo_news_text('Vælg de nyhedsbreve, du vil modtage.', 'Choose which newsletters you want to receive.'),$form);
}

function zerobizo_news_v2_public_optout() {
    global $wpdb;
    $post = zerobizo_news_is_post();
    // phpcs:disable WordPress.Security.NonceVerification.Missing, WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
    // One-click mail clients send the exact marker in POST and the signed values in the URL. Browser forms post the same signed values.
    $oneclick = $post && wp_unslash($_POST['List-Unsubscribe'] ?? '') === 'One-Click';
    $browser_form = $post && !$oneclick;
    $id = $browser_form ? zerobizo_news_contact_id(wp_unslash($_POST['id'] ?? '')) : zerobizo_news_contact_id(wp_unslash($_GET['id'] ?? ''));
    $keys = $browser_form ? wp_unslash($_POST['keys'] ?? '') : wp_unslash($_GET['keys'] ?? '');
    $code = $browser_form ? wp_unslash($_POST['code'] ?? '') : wp_unslash($_GET['code'] ?? '');
    // phpcs:enable WordPress.Security.NonceVerification.Missing, WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
    $categories = is_string($keys) ? zerobizo_news_v2_keys(explode(',',$keys)) : null;
    if (!$id || !$categories || !is_string($code) || !hash_equals(zerobizo_news_v2_sign($id,$keys),$code)) {
        zerobizo_news_page(zerobizo_news_text('Afmelding', 'Unsubscribe'),zerobizo_news_text('Linket er ugyldigt.', 'The link is invalid.'));
    }
    $contacts = zerobizo_news_v2_table('contacts');
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- An opt-out must refer to a contact that still exists.
    if (!$wpdb->get_var($wpdb->prepare('SELECT id FROM %i WHERE id=%d',$contacts,$id))) zerobizo_news_page(zerobizo_news_text('Afmelding', 'Unsubscribe'),zerobizo_news_text('Linket er ugyldigt.', 'The link is invalid.'));
    $nonce_action = 'zerobizo_news_optout_' . hash('sha256',$code);
    if (!$oneclick && (!$post || !zerobizo_news_verify_nonce($nonce_action))) {
        $form = '<form method="post" action="' . esc_url(zerobizo_news_v2_url('optout')) . '">' . zerobizo_news_nonce_field($nonce_action);
        foreach (array('id'=>$id,'keys'=>$keys,'code'=>$code) as $name=>$value) {
            $form .= '<input type="hidden" name="' . esc_attr($name) . '" value="' . esc_attr((string)$value) . '">';
        }
        foreach ($categories as $category) {
            $form .= '<button name="category" value="' . esc_attr($category) . '">' . esc_html(zerobizo_news_text('Afmeld ', 'Unsubscribe from ')) .
               esc_html(zerobizo_news_v2_categories()[$category] ?? $category) . '</button> ';
        }
        zerobizo_news_page(zerobizo_news_text('Afmelding', 'Unsubscribe'),zerobizo_news_text('Vælg hvilke nyhedsbreve du vil afmelde.', 'Choose which newsletters to unsubscribe from.'),$form . '<button name="category" value="*">' . esc_html(zerobizo_news_text('Afmeld alle', 'Unsubscribe from all')) . '</button></form>');
    }
    // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Browser POSTs require the action nonce above. One-click email clients use the signed URL and cannot send a browser nonce.
    $selected = $oneclick ? '*' : wp_unslash($_POST['category'] ?? '');
    if ($selected !== '*' && !in_array($selected,$categories,true)) zerobizo_news_page(zerobizo_news_text('Afmelding', 'Unsubscribe'),zerobizo_news_text('Vælg en kategori.', 'Choose a category.'));
    if (!zerobizo_news_v2_set($id,$selected,'unsubscribed')) zerobizo_news_page(zerobizo_news_text('Afmelding', 'Unsubscribe'),zerobizo_news_text('Ændringen kunne ikke gemmes. Prøv igen.', 'The change could not be saved. Try again.'));
    if ($oneclick) { nocache_headers(); status_header(200); exit; }
    zerobizo_news_page(zerobizo_news_text('Afmelding', 'Unsubscribe'),zerobizo_news_text('Din afmelding er registreret.', 'Your opt-out has been recorded.'));
}
foreach (array('admin_post_', 'admin_post_nopriv_') as $zerobizo_admin_post_prefix) {
    add_action($zerobizo_admin_post_prefix . 'zb2_join','zerobizo_news_v2_public_join');
    add_action($zerobizo_admin_post_prefix . 'zb2_confirm','zerobizo_news_v2_public_confirm');
    add_action($zerobizo_admin_post_prefix . 'zb2_optout','zerobizo_news_v2_public_optout');
    add_action($zerobizo_admin_post_prefix . 'zb2_preferences','zerobizo_news_v2_public_preferences');
}

function zerobizo_news_v2_error($id,$status) {
    return new WP_Error($id,zerobizo_news_text('zerobizo Nyhedsbrev', 'Zerobizo Newsletter'),array('status'=>$status));
}

function zerobizo_news_v2_permission(WP_REST_Request $request) {
    global $wpdb;
    if (!is_ssl()) return zerobizo_news_v2_error('zb2_https',403);
    $credentials = $request->get_header('x-zerobizo-connection');
    list($id,$key) = array_pad(explode(':',$credentials ?: '',2),2,'');
    $ip_hash = hash_hmac('sha256',sanitize_text_field(wp_unslash($_SERVER['REMOTE_ADDR'] ?? '')),wp_salt('nonce'));
    $ip = 'zerobizo_news_auth_' . $ip_hash;
    $attempts = (int) (get_transient($ip) ?: get_transient('zb2_auth_' . $ip_hash));
    if ($attempts >= 30) return zerobizo_news_v2_error('zb2_rate',429);
    $table = zerobizo_news_v2_table('auth');
    // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Verify the current key and lockout state, including rotations or lockouts during the same authentication attempt.
    $row = preg_match('/^[a-f0-9]{32}$/D',$id) ? $wpdb->get_row($wpdb->prepare('SELECT * FROM %i WHERE id=%s',$table,$id)) : null;
    $now = time();
    if ($row && (int)$row->locked_until > $now) return zerobizo_news_v2_error('zb2_locked',423);
    if (!$row || !hash_equals($row->digest,hash('sha256',$key))) {
        set_transient($ip,$attempts+1,10 * MINUTE_IN_SECONDS);
        if ($row) {
            $updated = $wpdb->query($wpdb->prepare('UPDATE %i SET
                failures=IF(locked_until>0,1,failures+1),
                locked_until=IF(failures>=3,%d,0)
                WHERE id=%s AND locked_until<=%d',$table,$now + 12 * HOUR_IN_SECONDS,$id,$now));
            if ($updated && (int)$wpdb->get_var($wpdb->prepare('SELECT locked_until FROM %i WHERE id=%s',$table,$id)) > $now) {
                return zerobizo_news_v2_error('zb2_locked',423);
            }
        }
        return zerobizo_news_v2_error('zb2_auth',401);
    }
    $wpdb->query($wpdb->prepare('UPDATE %i SET failures=0,locked_until=0 WHERE id=%s AND locked_until<=%d',$table,$id,$now));
    $current = $wpdb->get_row($wpdb->prepare('SELECT digest,locked_until FROM %i WHERE id=%s',$table,$id));
    // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
    if (!$current || !hash_equals($current->digest,$row->digest)) return zerobizo_news_v2_error('zb2_auth',401);
    if ((int)$current->locked_until > $now) return zerobizo_news_v2_error('zb2_locked',423);
    return true;
}

add_action('rest_api_init',function () {
    $handlers = array(
        'ping'=>array('GET',function () { return array('ok'=>true); }),
        'categories'=>array('POST',function ($request) {
            $categories = $request['categories'];
            if (!is_array($categories) || count($categories)>80) return zerobizo_news_v2_error('zb2_invalid',400);
            $result = array();
            foreach ($categories as $row) {
                if (!is_array($row) || !zerobizo_news_v2_keys(array($row['key'] ?? '')) || !is_string($row['label'] ?? null)) return zerobizo_news_v2_error('zb2_invalid',400);
                $result[$row['key']] = sanitize_text_field($row['label']);
            }
            update_option('zerobizo_news_categories',$result,false);
            return array('ok'=>true);
        }),
        'members'=>array('GET',function ($request) {
            global $wpdb;
            $members = zerobizo_news_v2_table('members');
            $contacts = zerobizo_news_v2_table('contacts');
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Synchronize current consent from the custom tables to the Windows program.
            $rows = $wpdb->get_results($wpdb->prepare('SELECT m.id,c.email,m.category,m.status,m.updated,c.id AS contact_id FROM %i m JOIN %i c
                ON c.id=m.contact WHERE m.id>%d ORDER BY m.id LIMIT 251',$members,$contacts,absint($request['after'])),ARRAY_A);
            if ($wpdb->last_error) return zerobizo_news_v2_error('zb2_database',500);
            $more = count($rows)>250;
            if ($more) array_pop($rows);
            foreach ($rows as &$row) {
                $profile = zerobizo_news_v2_profile($row['contact_id']);
                unset($row['contact_id']);
                if ($row['status'] === 'active' && $profile) $row['profile'] = $profile;
            }
            unset($row);
            $response = rest_ensure_response(array('rows'=>$rows,'more'=>$more));
            $response->header('Cache-Control','private, no-store');
            return $response;
        }),
        'optouts'=>array('POST',function ($request) {
            $entries = $request['entries'];
            if (!is_array($entries) || count($entries)>100) return zerobizo_news_v2_error('zb2_invalid',400);
            foreach ($entries as $entry) {
                if (!is_array($entry)) return zerobizo_news_v2_error('zb2_invalid',400);
                $email = zerobizo_news_v2_email($entry['email'] ?? '');
                $category = $entry['category'] ?? '';
                if (!$email || ($category !== '*' && !zerobizo_news_v2_keys(array($category)))) return zerobizo_news_v2_error('zb2_invalid',400);
                $id = zerobizo_news_v2_contact($email);
                if (!$id || !zerobizo_news_v2_set($id,$category,'unsubscribed')) return zerobizo_news_v2_error('zb2_database',500);
            }
            return array('ok'=>true);
        }),
        'link'=>array('POST',function ($request) {
            global $wpdb;
            $email = zerobizo_news_v2_email($request['email']);
            $keys = zerobizo_news_v2_keys($request['categories']);
            if (!$email || !$keys) return zerobizo_news_v2_error('zb2_invalid',400);
            $id = zerobizo_news_v2_contact($email);
            if (!$id) return zerobizo_news_v2_error('zb2_database',500);
            $members = zerobizo_news_v2_table('members');
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Check current opt-outs before issuing signed URLs.
            $blocked = $wpdb->get_col($wpdb->prepare("SELECT category FROM %i WHERE contact=%d AND status='unsubscribed'",$members,$id));
            if ($wpdb->last_error) return zerobizo_news_v2_error('zb2_database',500);
            if (in_array('*',$blocked,true) || array_intersect($keys,$blocked)) return array('blocked'=>true);
            $keys = implode(',',$keys);
            return array(
                'url'=>zerobizo_news_v2_url('optout',array('id'=>$id,'keys'=>$keys,'code'=>zerobizo_news_v2_sign($id,$keys))),
                'preferences_url'=>zerobizo_news_v2_url('preferences',array('id'=>$id,'code'=>zerobizo_news_v2_preferences_code($id))),
            );
        }),
    );
    $handlers = array_merge($handlers,zerobizo_news_v2_request_routes());
    foreach ($handlers as $path=>$definition) register_rest_route('zerobizo/v2','/' . $path,array(
        'methods'=>$definition[0],'callback'=>$definition[1],'permission_callback'=>'zerobizo_news_v2_permission',
    ));
});

add_action('admin_menu',function () {
    if (function_exists('zerobizo_core_newsletter_page')) return;
    $hook = add_options_page(zerobizo_news_text('Zerobizo Nyhedsbreve', 'Zerobizo Newsletters'),zerobizo_news_text('Zerobizo Nyhedsbreve', 'Zerobizo Newsletters'),'manage_options','zerobizo-news-v2','zerobizo_news_v2_admin');
    if ($hook && function_exists('zerobizo_core_assets')) add_action('load-' . $hook,'zerobizo_core_assets');
});

function zerobizo_news_v2_connection_panel() {
    global $wpdb;
    if (!current_user_can('manage_options')) return;
    $table = zerobizo_news_v2_table('auth');
    $key = '';
    $result = '';
    // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Render the current key ID and lockout. Key rotation and unlock write to the same custom table.
    $row = $wpdb->get_row($wpdb->prepare('SELECT id,locked_until FROM %i LIMIT 1',$table));
    $nonce = 'zb2_manage_' . ($row->id ?? '');
    if (isset($_POST['zb2_action'])) {
        check_admin_referer($nonce);
        $action = sanitize_key(wp_unslash($_POST['zb2_action']));
        if ($action === 'rotate') {
            $key = bin2hex(random_bytes(32));
            $id = bin2hex(random_bytes(16));
            $ok = $wpdb->query('START TRANSACTION') !== false &&
                $wpdb->query($wpdb->prepare('DELETE FROM %i',$table)) !== false &&
                $wpdb->insert($table,array('id'=>$id,'digest'=>hash('sha256',$key)));
            if (!zerobizo_news_v2_commit($ok)) {
                $key = '';
                $result = zerobizo_news_text('Sikkerhedsnøglen kunne ikke gemmes.','The security key could not be saved.');
            } else {
                $result = zerobizo_news_text('Sikkerhedsnøglen er gemt.','Security key saved.');
            }
        } elseif ($action === 'unlock') {
            $result = $wpdb->query($wpdb->prepare('UPDATE %i SET failures=0,locked_until=0',$table)) === false
                ? zerobizo_news_text('Forbindelsen kunne ikke låses op.','The connection could not be unlocked.')
                : zerobizo_news_text('Forbindelsen er låst op.','Connection unlocked.');
        }
    }
    if ($result) $row = $wpdb->get_row($wpdb->prepare('SELECT id,locked_until FROM %i LIMIT 1',$table));
    // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
    if ($row) {
        echo '<p>' . esc_html(zerobizo_news_text('Forbindelses-ID ', 'Connection ID ')) . '<code>' . esc_html($row->id) . '</code></p>';
        if ($row->locked_until > time()) echo '<p>' . esc_html(zerobizo_news_text('Låst indtil ', 'Locked until ')) . esc_html(wp_date('Y-m-d H:i',(int)$row->locked_until)) . '</p>';
    }
    if ($result) echo '<p class="zb-message" role="status">' . esc_html($result) . '</p>';
    if ($key) echo '<p>' . esc_html(zerobizo_news_text('Nøgle (vises én gang) ', 'Key (shown once) ')) . '<code>' . esc_html($key) . '</code></p>';
    elseif ($row) echo '<p>' . esc_html(zerobizo_news_text('En nøgle er allerede gemt.','A key is already saved.')) . '</p>';
    echo '<form method="post">';
    wp_nonce_field('zb2_manage_' . ($row->id ?? ''));
    echo '<button class="button button-primary" name="zb2_action" value="rotate">' . esc_html(zerobizo_news_text('Udsted ny nøgle', 'Issue new key')) . '</button> ';
    echo '<button class="button" name="zb2_action" value="unlock">' . esc_html(zerobizo_news_text('Lås op', 'Unlock')) . '</button></form>';
    echo '<p>' . esc_html(zerobizo_news_text('Hjemmesidens adresse til Zerobizo', 'Website URL for Zerobizo')) . ' <code>' . esc_html(home_url('/')) . '</code></p>';
}

function zerobizo_news_v2_admin() {
    if (!current_user_can('manage_options')) return;
    $shared = function_exists('zerobizo_core_brand');
    if ($shared) {
        echo '<div class="wrap zb-panel" data-theme="' . esc_attr(zerobizo_core_theme()) . '"><div class="zb-content"><div class="zb-heading">';
        zerobizo_core_brand();
        zerobizo_core_back();
        echo '</div><h1 class="zb-page-title">' . esc_html(zerobizo_news_text('Nyhedsbreve','Newsletters')) . '</h1><div class="zb-admin-card">';
    } else {
        echo '<div class="wrap"><h1>' . esc_html(zerobizo_news_text('Zerobizo Nyhedsbreve','Zerobizo Newsletters')) . '</h1>';
    }
    echo '<p>' . sprintf(esc_html(zerobizo_news_text('Brug kortkoden %s på hjemmesiden.', 'Use the %s shortcode on your website.')), '<code>[zerobizo_nyhedsbrev]</code>') . '</p>';
    if ($shared) {
        echo '<p><a class="zb-theme-link" href="' . esc_url(zerobizo_core_url('zerobizo-indstillinger')) . '">' .
            esc_html(zerobizo_news_text('Åbn forbindelses- og mailindstillinger','Open connection and mail settings')) . '</a></p>';
    } else {
        zerobizo_news_v2_connection_panel();
    }
    zerobizo_news_v2_requests_panel();
    zerobizo_news_v2_backup_panel();
    if ($shared) {
        echo '</div><p class="zb-back-footer">';
        zerobizo_core_back();
        echo '</p></div>';
    }
    echo '</div>';
}
