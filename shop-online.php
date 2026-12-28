<?php
/** Invoice checkout for Zerobizo Online. Public products and orders stay in the online store. */
defined('ABSPATH') || exit;

function zerobizo_shop_online_items() {
    if (!zerobizo_drift_ready()) return array();
    $items = array();
    foreach (zerobizo_online_products() as $row) {
        $id = (int) $row['id'];
        $items[$id] = array('id'=>$id, 'sku'=>$row['sku'] ?? '', 'name'=>$row['name'],
            'price'=>(int) $row['price'], 'stock'=>max(0, (int) $row['stock']), 'thumbnail'=>'');
    }
    return $items;
}

function zerobizo_shop_online_buyer() {
    if (!zerobizo_drift_ready() || !is_user_logged_in()) return false;
    $user = wp_get_current_user();
    return is_user_member_of_blog($user->ID) && empty($user->spam) && empty($user->deleted) && is_email($user->user_email);
}

function zerobizo_shop_online_contact($page, $can_order) {
    if (!$can_order) {
        echo '<p><a href="' . esc_url(wp_login_url(get_permalink($page))) . '">' .
            esc_html(zerobizo_core_text('Log ind med din kundekonto for at bestille', 'Sign in with your customer account to order')) . '</a></p>';
        return;
    }
    $privacy = get_privacy_policy_url();
    ?>
    <fieldset>
        <legend><?php echo esc_html(zerobizo_core_text('Køb på faktura', 'Buy by invoice')); ?></legend>
        <p><?php echo esc_html(zerobizo_core_text('Vælg varer til afhentning i butikken. Du ser den samlede pris, før du bestiller.', 'Select items for collection in store. You will see the total before ordering.')); ?></p>
        <label><?php echo esc_html(zerobizo_core_text('Navn', 'Name')); ?><input name="zbo_name" required maxlength="100" autocomplete="name"></label>
        <label><?php echo esc_html(zerobizo_core_text('Fakturaadresse med postnummer og by', 'Billing address including postcode and city')); ?><input name="zbo_address" required maxlength="200" autocomplete="street-address"></label>
        <p><?php echo esc_html(zerobizo_core_text('E-mail', 'Email') . ' · ' . wp_get_current_user()->user_email); ?></p>
        <?php if ($privacy) : ?><p><a href="<?php echo esc_url($privacy); ?>"><?php echo esc_html(zerobizo_core_text('Privatlivspolitik', 'Privacy policy')); ?></a></p><?php endif; ?>
        <button type="submit"><?php echo esc_html(zerobizo_core_text('Gennemse bestilling', 'Review order')); ?></button>
    </fieldset>
    <?php
}

function zerobizo_shop_online_order($snapshot) {
    $address = zerobizo_shop_post_field('zbo_address');
    if (!$address || mb_strlen($address) > 200 || !zerobizo_shop_online_buyer()) return null;
    // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Both callers verify a nonce. The shared order builder checks every ID and quantity and uses server prices.
    $selected = isset($_POST['zbo_quantity']) && is_array($_POST['zbo_quantity']) ? wp_unslash($_POST['zbo_quantity']) : array();
    return zerobizo_shop_build_order($snapshot, $selected, array(
        'name'=>zerobizo_shop_post_field('zbo_name'), 'email'=>wp_get_current_user()->user_email,
        'address'=>$address, 'delivery'=>'collect',
    ));
}

function zerobizo_shop_online_render($page) {
    $snapshot = zerobizo_shop_snapshot();
    $nonce = zerobizo_shop_post_field('zbo_preview');
    if ($nonce && wp_verify_nonce($nonce, 'zerobizo_shop_preview_' . $page->ID)) {
        $attempt = zerobizo_shop_post_field('zbo_attempt');
        $cart = zerobizo_shop_online_order($snapshot);
        if ($cart && zerobizo_shop_uuid($attempt) && hash_equals($snapshot['revision'], zerobizo_shop_post_field('zbo_revision'))) {
            zerobizo_shop_online_review($page, $attempt, $cart);
            return;
        }
        echo '<p role="alert">' . esc_html(zerobizo_core_text('Kontrollér antal, priser og adresse. Vælg højst 30 forskellige varer.', 'Check quantities, prices and address. Select up to 30 different products.')) . '</p>';
    }
    $total = max(1, (int) ceil(count($snapshot['items']) / 48));
    $current = min($total, max(1, absint(zerobizo_shop_query_field('zbo_page'))));
    $snapshot['items'] = array_slice($snapshot['items'], ($current - 1) * 48, 48, true);
    zerobizo_shop_public_form($page, $snapshot);
    if ($total > 1) {
        echo '<p>' . esc_html(zerobizo_core_text('Bestil fra én side ad gangen.', 'Order from one page at a time.')) . '</p>';
        echo wp_kses_post(paginate_links(array('current'=>$current, 'total'=>$total,
            'base'=>add_query_arg('zbo_page', '%#%', get_permalink($page)), 'format'=>'', 'type'=>'list')));
    }
}

function zerobizo_shop_online_confirmation($attempt, $cart) {
    return 'zerobizo_shop_confirm_' . $attempt . '_' . hash('sha256', wp_json_encode($cart));
}

function zerobizo_shop_online_review($page, $attempt, $cart) {
    ?>
    <form class="zbo-shop" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" method="post">
        <input type="hidden" name="action" value="zerobizo_shop_invoice">
        <input type="hidden" name="zbo_attempt" value="<?php echo esc_attr($attempt); ?>">
        <input type="hidden" name="zbo_name" value="<?php echo esc_attr($cart['name']); ?>">
        <input type="hidden" name="zbo_address" value="<?php echo esc_attr($cart['address']); ?>">
        <?php wp_nonce_field('zerobizo_shop_invoice_' . $page->ID, '_wpnonce', false); ?>
        <?php wp_nonce_field(zerobizo_shop_online_confirmation($attempt, $cart), 'zbo_confirm', false); ?>
        <fieldset>
            <legend><?php echo esc_html(zerobizo_core_text('Gennemse bestilling', 'Review order')); ?></legend>
            <p><?php echo esc_html($cart['name'] . ' · ' . $cart['address'] . ' · ' . $cart['email']); ?></p>
            <ul><?php foreach ($cart['lines'] as $line) : ?>
                <li><?php echo esc_html($line['quantity'] . ' × ' . $line['name'] . ' · ' . zerobizo_shop_money($line['quantity'] * $line['price'])); ?>
                    <input type="hidden" name="zbo_quantity[<?php echo esc_attr($line['id']); ?>]" value="<?php echo esc_attr($line['quantity']); ?>">
                </li>
            <?php endforeach; ?></ul>
            <p><strong><?php echo esc_html(zerobizo_core_text('I alt inkl. moms', 'Total incl. VAT') . ' · ' . zerobizo_shop_money($cart['total'])); ?></strong></p>
            <p><?php echo esc_html(zerobizo_core_text('Afhentning i butikken. Betaling på faktura.', 'Collect in store. Pay by invoice.')); ?></p>
            <button type="submit"><?php echo esc_html(zerobizo_core_text('Køb med betalingspligt', 'Order with obligation to pay')); ?></button>
            <a href="<?php echo esc_url(get_permalink($page)); ?>"><?php echo esc_html(zerobizo_core_text('Annullér', 'Cancel')); ?></a>
        </fieldset>
    </form>
    <?php
}

function zerobizo_shop_invoice() {
    $page = zerobizo_shop_page();
    if (!$page || !zerobizo_shop_online_buyer()) wp_die('Access denied.', '', array('response'=>403));
    check_admin_referer('zerobizo_shop_invoice_' . $page->ID);
    $url = get_permalink($page);
    $fail = add_query_arg('zbo_result', 'invalid', $url);
    $id = zerobizo_shop_post_field('zbo_attempt');
    if (!zerobizo_shop_uuid($id)) zerobizo_shop_public_redirect($fail);
    $token = zerobizo_shop_token($id);
    $thanks = add_query_arg(array('zbo_order'=>$id, 'zbo_access'=>$token), $url);
    if (zerobizo_shop_private_order($id, $token)) zerobizo_shop_public_redirect($thanks);
    $cart = zerobizo_shop_online_order(zerobizo_shop_snapshot());
    if (!$cart || !wp_verify_nonce(zerobizo_shop_post_field('zbo_confirm'), zerobizo_shop_online_confirmation($id, $cart))) {
        zerobizo_shop_public_redirect($fail);
    }
    // The online ledger serializes the final stock and price check with invoicing.
    $result = zerobizo_online_checkout($id, $cart);
    if (!in_array($result, array('created', 'exists'), true)) zerobizo_shop_public_redirect($fail);
    if ('created' === $result) {
        wp_mail($cart['email'], zerobizo_core_text('Din bestilling til afhentning', 'Your order for collection'),
            zerobizo_core_text('Log ind for at se din bestilling og din faktura.', 'Sign in to view your order and invoice.') . "\n\n" . esc_url_raw($thanks));
    }
    zerobizo_shop_public_redirect($thanks);
}
add_action('admin_post_zerobizo_shop_invoice', 'zerobizo_shop_invoice');
