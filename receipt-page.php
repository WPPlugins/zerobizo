<?php
/** Merchant-hosted digital customer card. */
defined('ABSPATH') || exit;

function zerobizo_receipts_headers() {
    $page = zerobizo_receipts_page();
    if (!$page || !is_page($page->ID)) return;
    // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Standard interoperability flag for WordPress page caches.
    if (!defined('DONOTCACHEPAGE')) define('DONOTCACHEPAGE', true);
    nocache_headers();
    header('Cache-Control: private, no-store, max-age=0');
    header('Referrer-Policy: no-referrer');
    header('X-Robots-Tag: noindex, nofollow');
}
add_action('template_redirect', 'zerobizo_receipts_headers', 0);

function zerobizo_receipts_style() {
    $page = zerobizo_receipts_page();
    if ($page && is_page($page->ID)) wp_enqueue_style('zerobizo-receipts', plugins_url('receipt-page.css', __FILE__), array(), '0.9.95.25');
}
add_action('wp_enqueue_scripts', 'zerobizo_receipts_style');

function zerobizo_receipts_fields($action, $row = null) {
    wp_nonce_field('zerobizo_receipts_' . $action, 'zbr_nonce', false);
    echo '<input type="hidden" name="zbr_action" value="' . esc_attr($action) . '">';
    if (!$row) return;
    $until = time() + 15 * MINUTE_IN_SECONDS;
    echo '<input type="hidden" name="zbr_source" value="' . esc_attr($row->source) . '">';
    echo '<input type="hidden" name="zbr_until" value="' . esc_attr($until) . '">';
    echo '<input type="hidden" name="zbr_proof" value="' . esc_attr(zerobizo_receipts_proof($row, $until)) . '">';
}

function zerobizo_receipts_handle(&$row) {
    $action = zerobizo_shop_post_field('zbr_action');
    if (!$action) return '';
    if (!wp_verify_nonce(zerobizo_shop_post_field('zbr_nonce'), 'zerobizo_receipts_' . $action)) return 'denied';
    if ($action === 'lookup') {
        $row = zerobizo_receipts_lookup(zerobizo_shop_post_field('zbr_number'), zerobizo_shop_post_field('zbr_code'));
        return $row ? '' : 'denied';
    }
    $row = zerobizo_receipts_access(zerobizo_shop_post_field('zbr_source'), zerobizo_shop_post_field('zbr_until'), zerobizo_shop_post_field('zbr_proof'));
    if (!$row) return 'denied';
    if ($action === 'save') {
        if (zerobizo_shop_post_field('zbr_consent') !== 'yes' || !zerobizo_receipts_save($row)) return 'invalid';
        $row = null;
        return 'saved';
    }
    if ($action === 'remove') {
        if (!zerobizo_receipts_remove($row->source)) return 'invalid';
        $row = null;
        return 'removed';
    }
    if ($action !== 'case') return 'invalid';
    return zerobizo_receipts_submit_case($row, array(
        'kind' => zerobizo_shop_post_field('zbr_kind'), 'line' => zerobizo_shop_post_field('zbr_line'),
        'message' => zerobizo_support_post_value('zbr_message'), 'rating' => zerobizo_shop_post_field('zbr_rating'),
        'name' => zerobizo_shop_post_field('zbr_name'), 'email' => zerobizo_shop_post_field('zbr_email'),
    ));
}

function zerobizo_receipts_case_form($page, $row, $lines, $review) {
    $title = $review ? zerobizo_core_text('Anmeld en vare', 'Review an item') : zerobizo_core_text('Meld en fejl eller stil et spørgsmål', 'Report a fault or ask a question');
    ?>
    <details>
        <summary><?php echo esc_html($title); ?></summary>
        <form method="post" action="<?php echo esc_url(get_permalink($page)); ?>">
            <?php zerobizo_receipts_fields('case', $row); ?>
            <label><?php echo esc_html(zerobizo_core_text('Vælg vare', 'Choose item')); ?>
                <select required name="zbr_line">
                    <?php foreach ($lines as $index => $line) : ?>
                        <option value="<?php echo esc_attr($index); ?>"><?php echo esc_html($line['name']); ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <?php if ($review) : ?>
                <input type="hidden" name="zbr_kind" value="review">
                <label><?php echo esc_html(zerobizo_core_text('Din vurdering fra 1 til 5', 'Your rating from 1 to 5')); ?>
                    <select required name="zbr_rating">
                        <option value="">–</option>
                        <?php foreach (range(5, 1) as $stars) : ?>
                            <option value="<?php echo esc_attr($stars); ?>"><?php echo esc_html($stars . ' ' . str_repeat('★', $stars)); ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <small><?php echo esc_html(zerobizo_core_text('Kun butikken ser anmeldelsen. Du kan anmelde hver varelinje én gang.', 'Only the store sees your review. One review per line item.')); ?></small>
            <?php else : ?>
                <label><?php echo esc_html(zerobizo_core_text('Det drejer sig om', 'Type')); ?>
                    <select name="zbr_kind">
                        <option value="rma"><?php echo esc_html(zerobizo_core_text('Reklamation', 'Complaint')); ?></option>
                        <option value="question"><?php echo esc_html(zerobizo_core_text('Spørgsmål', 'Question')); ?></option>
                    </select>
                </label>
                <label><?php echo esc_html(zerobizo_core_text('Dit navn', 'Your name')); ?><input required name="zbr_name" maxlength="100" autocomplete="name"></label>
                <label><?php echo esc_html(zerobizo_core_text('Din e-mail til svar', 'Your email for replies')); ?><input required type="email" name="zbr_email" maxlength="254" autocomplete="email"></label>
            <?php endif; ?>
            <label><?php echo esc_html(zerobizo_core_text('Din besked', 'Your message')); ?><textarea required name="zbr_message" rows="4" maxlength="3000"></textarea></label>
            <small><?php echo esc_html(zerobizo_core_text('Butikken gemmer din besked med bonnummer og varenavn i sin supportindbakke. Del aldrig din kode.', 'The store saves your message with receipt number and item name in its support inbox. Never share your code.')); ?></small>
            <button type="submit"><?php echo esc_html(zerobizo_core_text('Send til butikken', 'Send to store')); ?></button>
        </form>
    </details>
    <?php
}

function zerobizo_receipts_show($page, $row, $open) {
    $data = json_decode($row->payload, true);
    $active = (int) $row->expires > time();
    $amount = static function ($value) use ($data) { return number_format_i18n($value / 100, 2) . ' ' . $data['currency']; };
    ?>
    <details class="zb-bon-copy" <?php if ($open) echo 'open'; ?>>
        <summary><?php echo esc_html(zerobizo_core_text('Bon ', 'Receipt ') . $row->receipt_no . ' · ' . wp_date('d.m.Y', $row->purchased) . ' · ' . $amount($data['total'])); ?></summary>
        <?php if ($data['invoice']) : ?><p><?php echo esc_html(zerobizo_core_text('Fakturakøb. Betalingsstatus fremgår ikke her.', 'Invoice sale. Payment status is not shown here.')); ?></p><?php endif; ?>
        <ul>
            <?php foreach ($data['lines'] as $line) : ?>
                <li><?php echo esc_html($line['quantity'] . ' × ' . $line['name'] . ' · ' . $amount($line['gross'])); ?></li>
            <?php endforeach; ?>
            <?php if ($data['shipping']) : ?><li><?php echo esc_html(zerobizo_core_text('Fragt', 'Shipping') . ' · ' . $amount($data['shipping'])); ?></li><?php endif; ?>
        </ul>
        <?php if ($active) : ?>
            <small><?php echo esc_html(zerobizo_core_text('Anmeld senest ', 'Review by ') . wp_date('d.m.Y H:i', $row->expires)); ?></small>
            <?php zerobizo_receipts_case_form($page, $row, $data['lines'], true); ?>
        <?php endif; ?>
        <?php zerobizo_receipts_case_form($page, $row, $data['lines'], false); ?>
        <?php if ($row->owner_id) : ?>
            <details>
                <summary><?php echo esc_html(zerobizo_core_text('Fjern bon fra kundekort', 'Remove receipt from card')); ?></summary>
                <form method="post" action="<?php echo esc_url(get_permalink($page)); ?>">
                    <?php zerobizo_receipts_fields('remove', $row); ?>
                    <small><?php echo esc_html(zerobizo_core_text('Onlinekopien slettes permanent. Det påvirker hverken butikkens regnskab eller tidligere beskeder.', 'The online copy will be deleted permanently. This does not affect store records or past messages.')); ?></small>
                    <button type="submit"><?php echo esc_html(zerobizo_core_text('Slet onlinekopi', 'Delete online copy')); ?></button>
                </form>
            </details>
        <?php elseif (is_user_logged_in()) : ?>
            <form method="post" action="<?php echo esc_url(get_permalink($page)); ?>">
                <?php zerobizo_receipts_fields('save', $row); ?>
                <label><input required type="checkbox" name="zbr_consent" value="yes"> <?php echo esc_html(zerobizo_core_text('Ja, knyt bonen til min konto og gem den efter de 14 dage, indtil jeg sletter den eller min konto.', 'Link the receipt to my account and keep it after 14 days until I delete it or my account.')); ?></label>
                <button type="submit"><?php echo esc_html(zerobizo_core_text('Gem på kundekort', 'Save to card')); ?></button>
            </form>
        <?php else : ?>
            <p><?php echo esc_html(zerobizo_core_text('Vil du gemme bonen på et digitalt kundekort? Log ind, og indtast bonnummer og kode igen.', 'To keep this receipt on a digital customer card, sign in and enter the receipt number and code again.')); ?></p>
        <?php endif; ?>
    </details>
    <?php
}

function zerobizo_receipts_shortcode() {
    $page = zerobizo_receipts_page();
    if (!$page || !is_ssl() || !is_page($page->ID) || is_feed() || (defined('REST_REQUEST') && REST_REQUEST)) return '';
    $row = null;
    $state = zerobizo_receipts_handle($row);
    $labels = array(
        'denied' => zerobizo_core_text('Bonen kunne ikke åbnes. Kontrollér nummer og kode, eller log ind på dit kundekort. Efter tre fejl skal du vente 12 timer.', 'Receipt unavailable. Check your number and code or sign in to your card. After three errors, please wait 12 hours.'),
        'invalid' => zerobizo_core_text('Kontrollér felterne, og prøv igen.', 'Please check the fields and try again.'),
        'saved' => zerobizo_core_text('Bonen er gemt på dit kundekort.', 'Receipt saved to your customer card.'),
        'removed' => zerobizo_core_text('Din onlinekopi er slettet.', 'Your online copy was deleted.'),
        'sent' => zerobizo_core_text('Tak. Butikken har modtaget din besked.', 'Thank you. The store received your message.'),
        'duplicate' => zerobizo_core_text('Butikken har allerede modtaget den.', 'The store already received it.'),
        'expired' => zerobizo_core_text('Fristen for at anmelde er udløbet.', 'The review period has ended.'),
    );
    $number = zerobizo_support_query('zb_bon');
    ob_start();
    ?>
    <div class="zb-bon">
        <?php if (isset($labels[$state])) : ?><p role="status"><?php echo esc_html($labels[$state]); ?></p><?php endif; ?>
        <?php if ($row && !$row->owner_id) zerobizo_receipts_show($page, $row, true); ?>
        <?php if (is_user_logged_in()) : ?>
            <h2><?php echo esc_html(zerobizo_core_text('Mit kundekort', 'My customer card')); ?></h2>
            <?php $saved = zerobizo_receipts_my_card(); ?>
            <?php if (!$saved) : ?><p><?php echo esc_html(zerobizo_core_text('Du har ingen gemte bonner endnu.', 'No saved receipts yet.')); ?></p><?php endif; ?>
            <?php foreach ($saved as $copy) zerobizo_receipts_show($page, $copy, $row && $row->source === $copy->source); ?>
        <?php else : ?>
            <a href="<?php echo esc_url(wp_login_url(get_permalink($page))); ?>"><?php echo esc_html(zerobizo_core_text('Log ind på kundekort', 'Sign in to customer card')); ?></a>
            <?php if (get_option('users_can_register')) : ?>
                · <a href="<?php echo esc_url(wp_registration_url()); ?>"><?php echo esc_html(zerobizo_core_text('Opret konto', 'Create account')); ?></a>
            <?php endif; ?>
        <?php endif; ?>
        <h2><?php echo esc_html(zerobizo_core_text('Find din bon', 'Find your receipt')); ?></h2>
        <p><?php echo esc_html(zerobizo_core_text('Brug koden på din bon eller i din e-mail. Du har 14 dage fra købet til at gemme bonen og anmelde en vare. Kontakt butikken direkte ved fejl, hvis bonen er udløbet.', 'Use the code on your receipt or in your email. Save your receipt and review items within 14 days of purchase. For faults after expiry, contact the store directly.')); ?></p>
        <form method="post" action="<?php echo esc_url(get_permalink($page)); ?>">
            <?php zerobizo_receipts_fields('lookup'); ?>
            <label><?php echo esc_html(zerobizo_core_text('Bonnummer', 'Receipt number')); ?><input name="zbr_number" required maxlength="18" value="<?php echo esc_attr(zerobizo_receipts_valid_number($number) ? $number : ''); ?>"></label>
            <label><?php echo esc_html(zerobizo_core_text('Din 12-cifrede kode', 'Your 12-digit code')); ?><input name="zbr_code" type="password" inputmode="numeric" pattern="[0-9]{12}" maxlength="12" required autocomplete="one-time-code"></label>
            <button type="submit"><?php echo esc_html(zerobizo_core_text('Åbn bon', 'Open receipt')); ?></button>
        </form>
    </div>
    <?php
    return ob_get_clean();
}
add_shortcode('zerobizo_bon', 'zerobizo_receipts_shortcode');
