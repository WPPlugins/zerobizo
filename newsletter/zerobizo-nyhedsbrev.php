<?php

defined('ABSPATH') || exit;

function zerobizo_news_text($da, $en) {
    return get_option('zerobizo_language', 'da') === 'en' ? $en : $da;
}

function zerobizo_news_is_post() {
    return sanitize_text_field(wp_unslash($_SERVER['REQUEST_METHOD'] ?? '')) === 'POST';
}

function zerobizo_news_contact_id($value) {
    if ((!is_string($value) && !is_int($value)) || !preg_match('/^[1-9][0-9]*$/D', (string) $value)) {
        return 0;
    }

    return filter_var($value, FILTER_VALIDATE_INT, array('options' => array('min_range' => 1))) ?: 0;
}

function zerobizo_news_signup_email() {
    // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Validate the complete email. Callers verify the nonce before processing or use this only to repopulate the retry form.
    return zerobizo_news_v2_email(wp_unslash($_POST['email'] ?? ''));
}

function zerobizo_news_nonce_field($action) {
    return '<input type="hidden" name="zerobizo_news_nonce" value="' . esc_attr(wp_create_nonce($action)) . '">';
}

function zerobizo_news_verify_nonce($action) {
    return wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['zerobizo_news_nonce'] ?? '')), $action) !== false;
}

function zerobizo_news_schema_is_current($name, $legacy, $version) {
    if (get_option($name) === $version) return true;
    if (get_option($legacy) !== $version) return false;
    update_option($name, $version, false);
    return true;
}

function zerobizo_news_table() {
    global $wpdb;
    return $wpdb->prefix . 'zb_newsletter';
}

function zerobizo_news_install_legacy() {
    global $wpdb;
    require_once ABSPATH . 'wp-admin/includes/upgrade.php';
    $table = zerobizo_news_table();
    $collation = $wpdb->get_charset_collate();
    dbDelta("CREATE TABLE $table (
        id bigint unsigned NOT NULL AUTO_INCREMENT,
        email varchar(254) NOT NULL,
        email_hash char(64) NOT NULL,
        confirmation char(64) NOT NULL,
        status varchar(16) NOT NULL,
        requested_at bigint unsigned NOT NULL,
        confirmed_at bigint unsigned DEFAULT NULL,
        unsubscribed_at bigint unsigned DEFAULT NULL,
        PRIMARY KEY  (id),
        UNIQUE KEY email_hash (email_hash),
        UNIQUE KEY confirmation (confirmation)
    ) $collation;");
    add_role('zb_news_sync', 'zerobizo Nyhedsbrev – synkronisering', array('read' => true, 'zb_read_newsletter' => true));
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Record the migration only after checking that the table exists.
    if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table))) === $table) {
        update_option('zerobizo_news_legacy_schema', '1', false);
    }
}
register_activation_hook(__FILE__, 'zerobizo_news_install_legacy');
if (defined('ZEROBIZO_BUNDLED_NEWSLETTER')) {
    add_action('init', function () {
        if (!zerobizo_news_schema_is_current('zerobizo_news_legacy_schema','zb_news_legacy_schema','1')) zerobizo_news_install_legacy();
    },4);
}

function zerobizo_news_public_url($action, $parameters = array()) {
    return add_query_arg(array('action' => 'zb_news_' . $action) + $parameters, admin_url('admin-post.php'));
}

function zerobizo_news_legacy_signup_form($email = '') {
    $input_id = wp_unique_id('zerobizo-news-email-');
    return '<form method="post" action="' . esc_url(zerobizo_news_public_url('join')) . '">'
        . zerobizo_news_nonce_field('zerobizo_news_legacy_join')
        . '<label for="' . esc_attr($input_id) . '">' . esc_html(zerobizo_news_text('Din e-mail', 'Your email')) . '</label> '
        . '<input id="' . esc_attr($input_id) . '" name="email" type="email" autocomplete="email" maxlength="254" value="' . esc_attr($email) . '" required> '
        . '<button type="submit">' . esc_html(zerobizo_news_text('Tilmeld nyhedsbrev', 'Subscribe')) . '</button>'
        . '<p>' . esc_html(sprintf(zerobizo_news_text('Du får nyt om %s og kan afmelde dig via et link i hver mail.', 'Get updates from %s and unsubscribe using the link in each email.'), get_bloginfo('name'))) . '</p></form>';
}
add_shortcode('zerobizo_nyhedsbrev', function () { return zerobizo_news_legacy_signup_form(); });

function zerobizo_news_page($title, $message, $form = '', $confirmed = false) {
    nocache_headers();
    header('Cache-Control: private, no-store, max-age=0');
    header('Referrer-Policy: no-referrer');
    header('X-Robots-Tag: noindex, nofollow');
    status_header(200);
    header('Content-Type: text/html; charset=UTF-8');
    $home = home_url('/');
    $logo = function_exists('zerobizo_logo_url') ? zerobizo_logo_url() : '';
    if (!$logo) $logo = plugins_url('zerobizo-z.png', __FILE__);
    $language = zerobizo_news_text('da','en');
    // The shared page displays confirmation forms and download links, which need different tags from post content.
    $allowed_content = array(
        'a' => array('class' => true, 'href' => true),
        'button' => array('class' => true, 'type' => true, 'name' => true, 'value' => true, 'formnovalidate' => true),
        'div' => array('class' => true),
        'fieldset' => array('class' => true),
        'form' => array('class' => true, 'method' => true, 'action' => true),
        'h2' => array('class' => true),
        'img' => array('class' => true, 'src' => true, 'alt' => true),
        'input' => array('type' => true, 'name' => true, 'id' => true, 'value' => true, 'required' => true,
            'checked' => true, 'maxlength' => true, 'autocomplete' => true, 'inputmode' => true),
        'label' => array('class' => true, 'for' => true),
        'legend' => array(),
        'li' => array(),
        'p' => array('class' => true),
        'textarea' => array('rows' => true, 'name' => true, 'maxlength' => true),
        'ul' => array(),
    );
    ?>
    <!doctype html>
    <html lang="<?php echo esc_attr($language); ?>">
    <head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?php echo esc_html($title); ?> · Zerobizo</title>
    <?php
    $style_dependencies = array();
    if (function_exists('zerobizo_enqueue_form_style')) {
        zerobizo_enqueue_form_style();
        $style_dependencies[] = 'zerobizo-newsletter-form';
    }
    wp_enqueue_style('zerobizo-newsletter-page', plugins_url('newsletter-page.css', __FILE__), $style_dependencies,
        defined('ZEROBIZO_CORE_VERSION') ? ZEROBIZO_CORE_VERSION : '0.3.3');
    wp_print_styles(array('zerobizo-newsletter-page'));
    ?>
    </head>
    <body class="zerobizo-news-page">
    <header><a href="<?php echo esc_url($home); ?>"><img src="<?php echo esc_url($logo); ?>" alt="">Zerobizo</a></header>
    <main><article>
        <?php if ($confirmed) { ?><div class="zerobizo-news-confirmed" aria-hidden="true">✓</div><?php } ?>
        <h1><?php echo esc_html($title); ?></h1>
        <p><?php echo esc_html($message); ?></p>
        <?php echo wp_kses($form,$allowed_content); ?>
        <?php if ($confirmed) { ?><p><?php echo esc_html(zerobizo_news_text('Nederst i hver mail kan du hurtigt afmelde dig eller ændre, hvilke nyhedsbreve du vil modtage.', 'At the bottom of each email you can unsubscribe or change which newsletters you receive.')); ?></p><?php } ?>
        <?php if ($form === '') { ?><a href="<?php echo esc_url($home); ?>"><?php echo esc_html(zerobizo_news_text('Fortsæt', 'Continue')); ?> <span aria-hidden="true">→</span></a><?php } ?>
    </article></main>
    </body>
    </html>
    <?php
    exit;
}

function zerobizo_news_confirmed_page() {
    zerobizo_news_page(
        zerobizo_news_text('Tak, fordi du tilmeldte dig!', 'Thanks for signing up!'),
        zerobizo_news_text('Din tilmelding er bekræftet. Vi glæder os til at dele nyt om Zerobizo med dig.', 'Your subscription is confirmed. We look forward to sharing Zerobizo news with you.'),
        '',
        true
    );
}

function zerobizo_news_join() {
    global $wpdb;
    if (!zerobizo_news_is_post()) {
        status_header(405);
        exit;
    }
    $email = zerobizo_news_signup_email();
    if (!zerobizo_news_verify_nonce('zerobizo_news_legacy_join')) {
        zerobizo_news_page(zerobizo_news_text('Tilmelding', 'Subscription'),
            zerobizo_news_text('Formularen er opdateret. Tryk på Tilmeld igen for at fortsætte.', 'The form was refreshed. Select Subscribe again to continue.'),
            zerobizo_news_legacy_signup_form($email));
    }
    if (!$email) {
        zerobizo_news_page(zerobizo_news_text('Tilmelding', 'Subscription'), zerobizo_news_text('Indtast en gyldig e-mailadresse.', 'Enter a valid email address.'));
    }
    $ip = hash_hmac('sha256', sanitize_text_field(wp_unslash($_SERVER['REMOTE_ADDR'] ?? '')), wp_salt('nonce'));
    $limit = 'zerobizo_news_legacy_join_' . $ip;
    $attempts = (int) (get_transient($limit) ?: get_transient('zb_news_join_' . $ip));
    if ($attempts < 8) {
        set_transient($limit, $attempts + 1, HOUR_IN_SECONDS);
        $table = zerobizo_news_table();
        $key = hash('sha256', $email);
        $code = bin2hex(random_bytes(32));
        $digest = hash('sha256', $code);
        $now = time();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Issue a new confirmation only when the current address is eligible.
        $changed = $wpdb->query($wpdb->prepare(
            "INSERT INTO %i (email,email_hash,confirmation,status,requested_at) VALUES (%s,%s,%s,'pending',%d)
             ON DUPLICATE KEY UPDATE
              confirmation=IF(status!='active' AND requested_at<%d,VALUES(confirmation),confirmation),
              requested_at=IF(status!='active' AND requested_at<%d,VALUES(requested_at),requested_at)",
            $table, $email, $key, $digest, $now, $now - 900, $now - 900
        ));
        if ($changed) {
            $url = zerobizo_news_public_url('confirm', array('code' => $code));
            if (!wp_mail($email, sprintf(zerobizo_news_text('Bekræft din tilmelding til %s', 'Confirm your subscription to %s'), wp_specialchars_decode(get_bloginfo('name'))),
                sprintf(zerobizo_news_text("Bekræft, at du vil modtage nyhedsbrevet, via dette link:\n\n%s\n\nLinket udløber efter 48 timer.", "Confirm that you want to receive the newsletter using this link:\n\n%s\n\nThe link expires in 48 hours."), $url))) {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Mark only the failed confirmation for retry.
                $wpdb->update($table, array('requested_at' => 0), array('confirmation' => $digest));
            }
        }
    }
    zerobizo_news_page(zerobizo_news_text('Tilmelding', 'Subscription'), zerobizo_news_text('Hvis adressen kan tilmeldes, modtager du en mail med et link.', 'If the address can be subscribed, you will receive an email with a link.'));
}

function zerobizo_news_unsubscribe_code($id) {
    return hash_hmac('sha256', 'unsubscribe:' . $id, wp_salt('auth'));
}

function zerobizo_news_choice($action) {
    global $wpdb;
    $confirm = $action === 'confirm';
    $table = zerobizo_news_table();
    $post = zerobizo_news_is_post();
    // phpcs:disable WordPress.Security.NonceVerification.Missing, WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
    // Read the exact link values. The one-time confirmation code or signed unsubscribe code authorizes the operation below.
    $code = $post ? wp_unslash($_POST['code'] ?? '') : wp_unslash($_GET['code'] ?? '');
    $id = $post ? zerobizo_news_contact_id(wp_unslash($_POST['id'] ?? '')) : zerobizo_news_contact_id(wp_unslash($_GET['id'] ?? ''));
    // phpcs:enable WordPress.Security.NonceVerification.Missing, WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
    $valid = is_string($code) && preg_match('/^[a-f0-9]{64}$/D', $code);
    // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Verify current subscription and token state in the legacy table.
    if ($valid && $confirm) {
        $digest = hash('sha256', $code);
        $row = $wpdb->get_row($wpdb->prepare('SELECT * FROM %i WHERE confirmation=%s', $table, $digest));
    } elseif ($valid && $id && hash_equals(zerobizo_news_unsubscribe_code($id), $code)) {
        $row = $wpdb->get_row($wpdb->prepare('SELECT * FROM %i WHERE id=%d', $table, $id));
    }
    // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
    if (empty($row) || ($confirm && (int) $row->requested_at <= time() - 172800)) {
        zerobizo_news_page(zerobizo_news_text('Nyhedsbrev', 'Newsletter'), zerobizo_news_text('Linket er ugyldigt eller udløbet.', 'The link is invalid or has expired.'));
    }
    $label = $confirm ? zerobizo_news_text('Bekræft tilmelding', 'Confirm subscription') : zerobizo_news_text('Afmeld nyhedsbrev', 'Unsubscribe');
    $nonce_action = 'zerobizo_news_legacy_' . $action . '_' . hash('sha256', $code);
    if (!$post || !zerobizo_news_verify_nonce($nonce_action)) {
        $form = '<form method="post" action="' . esc_url(zerobizo_news_public_url($action)) . '">'
            . zerobizo_news_nonce_field($nonce_action)
            . '<input type="hidden" name="code" value="' . esc_attr($code) . '">'
            . '<input type="hidden" name="id" value="' . esc_attr((string) $id) . '">'
            . '<button type="submit">' . esc_html($label) . '</button></form>';
        zerobizo_news_page($label, zerobizo_news_text('Klik på knappen for at fortsætte.', 'Click the button to continue.'), $form);
    }
    // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Apply consent and invalidate the token against the latest legacy state.
    if ($confirm) {
        $updated = $wpdb->query($wpdb->prepare(
            "UPDATE %i SET status='active', confirmed_at=%d, unsubscribed_at=NULL
             WHERE id=%d AND confirmation=%s AND requested_at>%d AND status!='active'",
            $table, time(), $row->id, $digest, time() - 172800
        ));
    } else {
        $updated = $wpdb->query($wpdb->prepare(
            "UPDATE %i SET unsubscribed_at=IF(status='unsubscribed',unsubscribed_at,%d),
             status='unsubscribed', confirmation=%s WHERE id=%d",
            $table, time(), bin2hex(random_bytes(32)), $row->id
        ));
    }
    if ($updated === false || ($confirm && !$updated && $row->status !== 'active')) {
        zerobizo_news_page(zerobizo_news_text('Nyhedsbrev', 'Newsletter'), zerobizo_news_text('Ændringen kunne ikke gemmes. Prøv igen eller bed om et nyt link.', 'The change could not be saved. Try again or request a new link.'));
    }
    // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
    if ($updated && function_exists('zerobizo_news_v2_contact')) {
        $contact = zerobizo_news_v2_contact($row->email);
        if ($contact) zerobizo_news_v2_set($contact,$confirm ? 'nyheder' : '*',$confirm ? 'active' : 'unsubscribed');
    }
    zerobizo_news_page(zerobizo_news_text('Nyhedsbrev', 'Newsletter'), $confirm ? zerobizo_news_text('Din tilmelding er bekræftet.', 'Your subscription is confirmed.') : zerobizo_news_text('Du er nu afmeldt.', 'You are now unsubscribed.'));
}

foreach (array('admin_post_', 'admin_post_nopriv_') as $zerobizo_admin_post_prefix) {
    add_action($zerobizo_admin_post_prefix . 'zb_news_join', 'zerobizo_news_join');
    add_action($zerobizo_admin_post_prefix . 'zb_news_confirm', function () { zerobizo_news_choice('confirm'); });
    add_action($zerobizo_admin_post_prefix . 'zb_news_unsubscribe', function () { zerobizo_news_choice('unsubscribe'); });
}

add_action('rest_api_init', function () {
    register_rest_route('zerobizo/v1', '/subscribers', array(
        'methods' => 'GET',
        'permission_callback' => function () {
            return is_ssl() && current_user_can('zb_read_newsletter');
        },
        'callback' => function (WP_REST_Request $request) {
            global $wpdb;
            $table = zerobizo_news_table();
            $start = absint($request->get_param('after'));
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Export current legacy consent to older clients.
            $rows = $wpdb->get_results($wpdb->prepare(
                "SELECT id,email,status,confirmed_at,unsubscribed_at FROM %i
                 WHERE id>%d AND status IN ('active','unsubscribed') ORDER BY id LIMIT 251", $table, $start
            ), ARRAY_A);
            if ($wpdb->last_error) {
                return new WP_Error('zb_read_failed', zerobizo_news_text('Listen kunne ikke hentes.', 'Could not retrieve the list.'), array('status' => 500));
            }
            $more = count($rows) > 250;
            if ($more) {
                array_pop($rows);
            }
            foreach ($rows as &$row) {
                if ($row['status'] === 'active') {
                    $row['unsubscribe_url'] = zerobizo_news_public_url('unsubscribe', array(
                        'id' => $row['id'], 'code' => zerobizo_news_unsubscribe_code($row['id']),
                    ));
                }
            }
            unset($row);
            $response = rest_ensure_response(array('subscribers' => $rows, 'more' => $more));
            $response->header('Cache-Control', 'private, no-store');
            return $response;
        },
    ));
});

require_once __DIR__ . '/campaigns.php';

require_once __DIR__ . '/requests.php';
