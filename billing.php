<?php
defined('ABSPATH') || exit;

function zerobizo_billing_url() {
    return add_query_arg('view', 'subscriptions', zerobizo_core_url());
}

function zerobizo_billing_render() {
    if (zerobizo_drift_online()) {
        echo '<p>' . esc_html(zerobizo_core_text('Onlineudgaven understøtter enkeltfakturaer. Automatisk abonnementsfakturering er ikke med i alfaen.', 'Online supports individual invoices. Recurring billing is unavailable in this alpha.')) . '</p>';
        return;
    }
    ?>
    <div class="zb-support">
        <h2><?php echo esc_html(zerobizo_core_text('Abonnementer i Windows-programmet', 'Subscriptions in the Windows program')); ?></h2>
        <ol>
            <li><?php echo esc_html(zerobizo_core_text('Giv varen et faktureringsinterval under Varer og lager.', 'Set a billing interval on the product under Products & inventory.')); ?></li>
            <li><?php echo esc_html(zerobizo_core_text('Åbn Abonnementsfakturering, vælg kunde og vare, og angiv den første fakturadato.', 'Open Subscription billing, select a customer and product, and set the first invoice date.')); ?></li>
            <li><?php echo esc_html(zerobizo_core_text('Windows-programmet opretter og sender en ny faktura pr. periode. Der kan du også se fakturaerne og sætte abonnementer på pause eller stoppe dem.', 'The Windows program creates and sends a new invoice per period. You can also view invoices and pause or stop subscriptions there.')); ?></li>
        </ol>
        <p><?php echo esc_html(zerobizo_core_text('Fakturering udføres i det lokale program med den gemte mailkonto.', 'Billing runs in the local program using the saved email account.')); ?></p>
    </div>
    <?php
}
